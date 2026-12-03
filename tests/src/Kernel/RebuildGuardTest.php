<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Kernel;

use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\Event\RebuildFinishedEvent;
use Drupal\node_access_rebuild_guard\Event\RebuildStartedEvent;
use Drupal\node_access_rebuild_guard\InvalidationScope;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\node_access_rebuild_guard\RebuildWindowStorage;
use Drupal\Tests\node_access_rebuild_guard\Traits\InvalidatedTagsSpy;
use Drupal\Tests\node_access_rebuild_guard\Traits\MutableTime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the life cycle of rebuild windows.
 */
#[CoversClass(RebuildGuard::class)]
#[CoversClass(RebuildWindowStorage::class)]
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class RebuildGuardTest extends GuardKernelTestBase {

  /**
   * A window opens, is flagged, and closes with the caches invalidated.
   */
  public function testOpenAndClose(): void {
    $started = [];
    $finished = [];
    $dispatcher = \Drupal::service('event_dispatcher');
    $dispatcher->addListener(RebuildStartedEvent::class, function (RebuildStartedEvent $event) use (&$started): void {
      $started[] = $event->window->id;
    });
    $dispatcher->addListener(RebuildFinishedEvent::class, function (RebuildFinishedEvent $event) use (&$finished): void {
      $finished[] = [$event->window->id, $event->outcome, $event->late];
    });
    $this->plantCacheItem('listing', ['node_list']);
    $this->plantCacheItem('unrelated', ['config:system.site']);

    $guard = $this->guard();
    $id = $guard->begin(RebuildMode::Immediate, 'cli');
    $this->assertSame([$id], $started);
    $this->assertSame($id, \Drupal::service('state')->get(RebuildGuard::STATE_WINDOW));
    $this->assertSame($id, $guard->activeWindow()?->id);
    $this->assertTrue($guard->holdsWindow());
    // Nothing is invalidated when the window opens: pages cached before the
    // rebuild show the old, complete state and are better than a cold cache.
    $this->assertTrue($this->cacheItemIsValid('listing'));

    MutableTime::advance(42);
    $guard->finish($id, Outcome::Completed);

    $window = $this->window($id);
    $this->assertFalse($window->isOpen());
    $this->assertSame(self::START + 42, $window->ended);
    $this->assertSame(42, $window->duration(self::START + 1000));
    $this->assertSame(Outcome::Completed, $window->outcome);
    $this->assertSame(0, $window->participants);
    $this->assertSame(InvalidationScope::Responses, $window->scope);
    // node_list, node_list:article, node_list:page, 4xx-response and the acme
    // listing view, plus rendered and http_response.
    $this->assertGreaterThanOrEqual(7, $window->invalidatedTags);
    $this->assertNull(\Drupal::service('state')->get(RebuildGuard::STATE_WINDOW));
    $this->assertNull($guard->activeWindow());
    $this->assertFalse($guard->holdsWindow());
    $this->assertSame([[$id, Outcome::Completed, FALSE]], $finished);
    $this->assertFalse($this->cacheItemIsValid('listing'));
    // The default scope invalidates every cached response, not every cache
    // item: a config-only cache entry survives.
    $this->assertTrue($this->cacheItemIsValid('unrelated'));
  }

  /**
   * Overlapping rebuilds share a window that closes after the last one.
   */
  public function testOverlappingRebuildsShareWindow(): void {
    $guard = $this->guard();
    $first = $guard->begin(RebuildMode::Batch, 'route:node.configure_rebuild_confirm');
    MutableTime::advance(5);
    $second = $guard->begin(RebuildMode::Immediate, 'cli');
    $this->assertSame($first, $second);
    $this->assertSame(2, $this->window($first)->participants);
    $this->assertSame(RebuildMode::Batch, $this->window($first)->mode);

    $this->plantCacheItem('listing', ['node_list']);
    $guard->finish($second, Outcome::Failed);
    $this->assertTrue($this->window($first)->isOpen(), 'The window stays open while the batch still runs.');
    $this->assertTrue($this->cacheItemIsValid('listing'));
    $this->assertNotNull($guard->activeWindow());

    $guard->finish($first, Outcome::Completed);
    $window = $this->window($first);
    $this->assertFalse($window->isOpen());
    // The worst outcome wins: one of the rebuilds failed.
    $this->assertSame(Outcome::Failed, $window->outcome);
    $this->assertFalse($this->cacheItemIsValid('listing'));
  }

  /**
   * A window that goes quiet stops protecting and is closed as abandoned.
   */
  public function testStaleWindowIsAbandoned(): void {
    $guard = $this->guard();
    $id = $guard->begin(RebuildMode::Batch, 'route:node.configure_rebuild_confirm');
    $this->plantCacheItem('listing', ['node_list']);

    // Exactly at the limit the window still counts as alive.
    MutableTime::advance(600);
    $this->assertNotNull($guard->activeWindow());
    $guard->maintain();
    $this->assertTrue($this->window($id)->isOpen());

    // One second later it no longer protects anything, before anyone has
    // even closed it: a dead rebuild must not keep the site uncacheable.
    MutableTime::advance(16);
    $this->assertNull($guard->activeWindow());
    $this->assertTrue($this->window($id)->isOpen());

    $guard->maintain();
    $window = $this->window($id);
    $this->assertFalse($window->isOpen());
    $this->assertSame(Outcome::Abandoned, $window->outcome);
    $this->assertFalse($this->cacheItemIsValid('listing'));
    $this->assertNull(\Drupal::service('state')->get(RebuildGuard::STATE_WINDOW));
  }

  /**
   * Heartbeats keep a long rebuild alive past the stale limit.
   */
  public function testHeartbeatKeepsWindowAlive(): void {
    $guard = $this->guard();
    $id = $guard->begin(RebuildMode::Immediate, 'cli');
    for ($i = 0; $i < 5; $i++) {
      MutableTime::advance(500);
      $guard->heartbeat();
    }
    $this->assertSame(self::START + 2500, $this->window($id)->heartbeat);
    $this->assertNotNull($guard->activeWindow(), 'A rebuild that keeps reporting progress for 40 minutes is still protected.');

    // Heartbeats are throttled: two within five seconds write once.
    MutableTime::advance(2);
    $guard->heartbeat();
    $this->assertSame(self::START + 2500, $this->window($id)->heartbeat);
  }

  /**
   * The stale limit comes from configuration.
   */
  public function testStaleLimitIsConfigurable(): void {
    $this->config('node_access_rebuild_guard.settings')->set('stale_after', 60)->save();
    $guard = $this->guard();
    $guard->begin(RebuildMode::Batch, 'cli');
    MutableTime::advance(61);
    $this->assertNull($guard->activeWindow());
  }

  /**
   * A new rebuild after a dead one closes the dead window without a flush.
   */
  public function testNewRebuildSupersedesStaleWindow(): void {
    $guard = $this->guard();
    $old = $guard->begin(RebuildMode::Batch, 'route:node.configure_rebuild_confirm');
    MutableTime::advance(1000);
    $this->plantCacheItem('listing', ['node_list']);

    $new = $guard->begin(RebuildMode::Immediate, 'cli');
    $this->assertNotSame($old, $new);
    $this->assertSame(Outcome::Abandoned, $this->window($old)->outcome);
    $this->assertSame(0, $this->window($old)->invalidatedTags);
    // Flushing now would only make pages render from the grants that are
    // about to be deleted; the new window invalidates when it closes.
    $this->assertTrue($this->cacheItemIsValid('listing'));
    $this->assertSame($new, $guard->activeWindow()?->id);
  }

  /**
   * A rebuild that finishes after its window closed invalidates again.
   */
  public function testLateFinishInvalidatesAgain(): void {
    $finished = [];
    \Drupal::service('event_dispatcher')->addListener(RebuildFinishedEvent::class, function (RebuildFinishedEvent $event) use (&$finished): void {
      $finished[] = [$event->outcome, $event->late];
    });
    $guard = $this->guard();
    $id = $guard->begin(RebuildMode::Batch, 'route:node.configure_rebuild_confirm');
    MutableTime::advance(700);
    $guard->maintain();
    $this->assertSame(Outcome::Abandoned, $this->window($id)->outcome);

    $this->plantCacheItem('listing', ['node_list']);
    MutableTime::advance(30);
    $guard->finish($id, Outcome::Completed);
    $window = $this->window($id);
    $this->assertSame(Outcome::Abandoned, $window->outcome);
    $this->assertSame(Outcome::Completed, $window->lateOutcome);
    $this->assertSame(self::START + 730, $window->lateFinish);
    $this->assertFalse($this->cacheItemIsValid('listing'));
    $this->assertSame([[Outcome::Abandoned, FALSE], [Outcome::Completed, TRUE]], $finished);
  }

  /**
   * Finishing a window nobody recorded still invalidates.
   */
  public function testFinishingUnknownWindowRecordsUnwatchedRebuild(): void {
    $this->plantCacheItem('listing', ['node_list']);
    $this->guard()->finish(9999, Outcome::Completed);
    $last = $this->guard()->lastClosedWindow();
    $this->assertNotNull($last);
    $this->assertSame(RebuildMode::Unwatched, $last->mode);
    $this->assertSame('missing window 9999', $last->origin);
    $this->assertFalse($this->cacheItemIsValid('listing'));
  }

  /**
   * A short window gets a second invalidation once a request could be done.
   */
  public function testSecondInvalidationAfterShortWindow(): void {
    $guard = $this->guard();
    $id = $guard->begin(RebuildMode::Immediate, 'cli');
    MutableTime::advance(3);
    $guard->finish($id, Outcome::Completed);
    $this->assertSame(self::START + 120, $guard->followupDue());
    $this->assertSame(self::START + 120, $this->window($id)->followupDue);

    // A request that read "no window" before the grants were deleted stores
    // its half-empty listing after the first invalidation.
    $this->plantCacheItem('racing', ['node_list']);
    // A menu or a teaser it left out after a single node's access check is
    // cached under no listing tag (StraddlingRequestTest renders one).
    $this->plantCacheItem('page', ['config:system.menu.main', 'rendered', 'http_response']);
    MutableTime::advance(100);
    $guard->maintain();
    $this->assertTrue($this->cacheItemIsValid('racing'), 'Not yet due.');
    $this->assertTrue($this->cacheItemIsValid('page'), 'Not yet due.');

    MutableTime::advance(17);
    $guard->maintain();
    $this->assertFalse($this->cacheItemIsValid('racing'));
    $this->assertFalse($this->cacheItemIsValid('page'), 'The second pass invalidates the same tags as the first.');
    $this->assertNull($guard->followupDue());
    $this->assertSame(self::START + 120, $this->window($id)->followupDone);

    // It runs once.
    $this->plantCacheItem('later', ['node_list']);
    $guard->maintain();
    $this->assertTrue($this->cacheItemIsValid('later'));
  }

  /**
   * No second invalidation when no request could span the window.
   */
  public function testNoSecondInvalidationAfterLongWindow(): void {
    $guard = $this->guard();
    $id = $guard->begin(RebuildMode::Batch, 'cli');
    for ($i = 0; $i < 3; $i++) {
      MutableTime::advance(60);
      $guard->heartbeat([$id]);
    }
    $guard->finish($id, Outcome::Completed);
    $this->assertNull($guard->followupDue());
    $this->assertSame(0, $this->window($id)->followupDue);
  }

  /**
   * With output reuse, a long window gets a second invalidation after all.
   *
   * Reused output is not kept out of the page cache, which ignores max-age.
   * A request that ran its listing query just before the last grants were
   * written, and stored its page after the invalidation at the close, would
   * keep the incomplete listing. Such a request is over by the close plus
   * the longest request time, however long the window was.
   */
  public function testSecondInvalidationAfterLongWindowWithReuse(): void {
    $this->config('node_access_rebuild_guard.settings')->set('render_max_age', 60)->save();
    $guard = $this->guard();
    $id = $guard->begin(RebuildMode::Batch, 'cli');
    for ($i = 0; $i < 3; $i++) {
      MutableTime::advance(60);
      $guard->heartbeat([$id]);
    }
    $guard->finish($id, Outcome::Completed);
    $this->assertSame(self::START + 180 + 120, $guard->followupDue());

    // The page that request stores after the close.
    $this->plantCacheItem('page', ['node_list', 'rendered', 'http_response']);
    MutableTime::advance(121);
    $guard->maintain();
    $this->assertFalse($this->cacheItemIsValid('page'));
    $this->assertNull($guard->followupDue());
  }

  /**
   * A zero request time turns the second invalidation off.
   */
  public function testSecondInvalidationCanBeTurnedOff(): void {
    $this->config('node_access_rebuild_guard.settings')->set('max_request_time', 0)->save();
    $guard = $this->guard();
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Completed);
    $this->assertNull($guard->followupDue());
  }

  /**
   * A rebuild that starts cancels the pending second pass of the last one.
   */
  public function testNewWindowCancelsPendingSecondInvalidation(): void {
    $guard = $this->guard();
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Completed);
    $this->assertNotNull($guard->followupDue());
    $second = $guard->begin(RebuildMode::Immediate, 'cli');
    $this->assertNull($guard->followupDue());

    // While a window is open a due pass would be pointless, and a pass that
    // came due during it is dropped.
    \Drupal::service('state')->set(RebuildGuard::STATE_FOLLOWUP, [
      'id' => 1,
      'due' => self::START,
      'tags' => ['node_list'],
    ]);
    $this->plantCacheItem('listing', ['node_list']);
    $guard->maintain();
    $this->assertTrue($this->cacheItemIsValid('listing'));
    $this->assertNull($guard->followupDue());
    $guard->finish($second, Outcome::Completed);
  }

  /**
   * An administrator can release every open window.
   */
  public function testRelease(): void {
    $guard = $this->guard();
    $this->assertNull($guard->release());
    $id = $guard->begin(RebuildMode::Batch, 'route:node.configure_rebuild_confirm');
    $this->plantCacheItem('listing', ['node_list']);
    $released = $guard->release();
    $this->assertSame($id, $released?->id);
    $this->assertSame(Outcome::Released, $this->window($id)->outcome);
    $this->assertNull($guard->activeWindow());
    $this->assertFalse($this->cacheItemIsValid('listing'));

    // The batch that was in fact still running finishes late.
    $guard->finish($id, Outcome::Completed);
    $this->assertSame(Outcome::Completed, $this->window($id)->lateOutcome);
  }

  /**
   * Subscribers can add tags, and a failing subscriber cannot stop the flush.
   */
  public function testFinishedEventSubscribers(): void {
    $dispatcher = \Drupal::service('event_dispatcher');
    $dispatcher->addListener(RebuildFinishedEvent::class, function (): void {
      throw new \RuntimeException('Northwind purge endpoint is down.');
    }, 10);
    $dispatcher->addListener(RebuildFinishedEvent::class, function (RebuildFinishedEvent $event): void {
      $event->addCacheTags(['acme_custom_listing', 'node_list']);
    }, 20);
    $this->plantCacheItem('custom', ['acme_custom_listing']);
    $this->plantCacheItem('listing', ['node_list']);

    $guard = $this->guard();
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Completed);
    $this->assertFalse($this->cacheItemIsValid('custom'));
    $this->assertFalse($this->cacheItemIsValid('listing'));
  }

  /**
   * Extra tags from configuration are invalidated with the rest.
   */
  public function testExtraTagsFromConfiguration(): void {
    $this->config('node_access_rebuild_guard.settings')->set('extra_tags', ['northwind_block'])->save();
    $this->plantCacheItem('block', ['northwind_block']);
    $guard = $this->guard();
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Completed);
    $this->assertFalse($this->cacheItemIsValid('block'));
  }

  /**
   * Only the newest 50 windows are kept.
   */
  public function testHistoryIsPruned(): void {
    $guard = $this->guard();
    for ($i = 0; $i < 55; $i++) {
      MutableTime::advance(1);
      $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Completed);
    }
    $history = $guard->history(100);
    $this->assertCount(50, $history);
    $this->assertSame(55, $history[0]->id);
    $this->assertSame(6, $history[49]->id);
  }

  /**
   * Cron closes stale windows that State no longer points at.
   */
  public function testOrphanedWindowIsClosedByCron(): void {
    // A database import can bring an open row along without the State key.
    $storage = \Drupal::service(RebuildWindowStorage::class);
    $orphan = $storage->open(self::START - 5000, RebuildMode::Batch, 'route:node.configure_rebuild_confirm');
    $this->assertNull($this->guard()->activeWindow());
    \Drupal::service('module_handler')->invoke('node_access_rebuild_guard', 'cron');
    $this->assertSame(Outcome::Abandoned, $this->window($orphan)->outcome);
  }

  /**
   * A State key that points at a closed window is cleared.
   */
  public function testStaleStateMirrorIsRepaired(): void {
    $guard = $this->guard();
    $id = $guard->begin(RebuildMode::Immediate, 'cli');
    $guard->finish($id, Outcome::Completed);
    \Drupal::service('state')->set(RebuildGuard::STATE_WINDOW, $id);
    $this->assertNull($guard->activeWindow(), 'A flag pointing at a closed window protects nothing.');
    $guard->maintain();
    $this->assertNull(\Drupal::service('state')->get(RebuildGuard::STATE_WINDOW));
  }

  /**
   * Invalidating as a window opens is off by default and can be turned on.
   */
  public function testInvalidateOnStart(): void {
    $guard = $this->guard();
    $this->createAcmeNodes(1);
    InvalidatedTagsSpy::$tags = [];
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Completed);
    $this->assertContains('node_list', $this->invalidatedTags(), 'Off by default: only the close invalidates.');

    $this->config('node_access_rebuild_guard.settings')->set('invalidate_on_start', TRUE)->save();
    InvalidatedTagsSpy::$tags = [];
    $this->plantCacheItem('listing', ['node_list']);
    $id = $guard->begin(RebuildMode::Immediate, 'cli');
    // A page cached before a rebuild that withdraws access stops being
    // served at once, rather than at the end of the window.
    $this->assertFalse($this->cacheItemIsValid('listing'));
    $this->assertContains('node_list', $this->invalidatedTags());
    $this->assertContains('http_response', $this->invalidatedTags());
    // Joining the open window does not invalidate again.
    InvalidatedTagsSpy::$tags = [];
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Completed);
    $this->assertSame([], InvalidatedTagsSpy::$tags);
    $guard->finish($id, Outcome::Completed);
  }

  /**
   * A window that ends unsuccessfully leaves core's flag set.
   *
   * Core sets the flag before deleting the grants and clears it once they are
   * all written, but a second rebuild call in the same request can clear it
   * while a batch is still pending (core bug 2). Whichever way a window ends
   * unsuccessfully, the status report must keep saying the grants need work.
   */
  public function testUnsuccessfulCloseFlagsRebuild(): void {
    $state = \Drupal::service('state');
    $guard = $this->guard();
    foreach ([Outcome::Failed, Outcome::Released] as $outcome) {
      $state->delete(NodeAccessRebuild::STATE_KEY);
      $id = $guard->begin(RebuildMode::Batch, 'cli');
      if ($outcome === Outcome::Released) {
        $guard->release();
      }
      else {
        $guard->finish($id, $outcome);
      }
      $this->assertTrue($state->get(NodeAccessRebuild::STATE_KEY), $outcome->value);
    }

    $state->delete(NodeAccessRebuild::STATE_KEY);
    $guard->begin(RebuildMode::Batch, 'cli');
    MutableTime::advance(601);
    $guard->maintain();
    $this->assertSame(Outcome::Abandoned, $guard->lastClosedWindow()?->outcome);
    $this->assertTrue($state->get(NodeAccessRebuild::STATE_KEY), 'abandoned');

    // Success leaves the flag to core.
    $state->delete(NodeAccessRebuild::STATE_KEY);
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Completed);
    $this->assertNull($state->get(NodeAccessRebuild::STATE_KEY));
  }

}
