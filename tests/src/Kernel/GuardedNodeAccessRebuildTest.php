<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Kernel;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\node\NodeAccessControlHandlerInterface;
use Drupal\node\NodeAccessRebuild;
use Drupal\node\NodeInterface;
use Drupal\node_access_rebuild_guard\GuardedNodeAccessRebuild;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\node_access_rebuild_guard\RebuildWindowStorage;
use Drupal\node_access_rebuild_guard\ResponseProtector;
use Drupal\node_access_rebuild_guard_test\Hook\GrantsHooks;
use Drupal\Tests\node_access_rebuild_guard\Traits\InvalidatedTagsSpy;
use Drupal\Tests\node_access_rebuild_guard\Traits\MutableTime;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that core's rebuild, by every path, runs inside a window.
 */
#[CoversClass(GuardedNodeAccessRebuild::class)]
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class GuardedNodeAccessRebuildTest extends GuardKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // batch_process() records the active theme. Installing one rebuilds the
    // container, so it happens here, before any test holds a service.
    \Drupal::service('theme_installer')->install(['stark']);
  }

  /**
   * Core's service is the decorator, wherever it is fetched or injected.
   */
  public function testServiceIsDecorated(): void {
    $this->assertInstanceOf(GuardedNodeAccessRebuild::class, \Drupal::service(NodeAccessRebuild::class));
    // The batch callbacks core registers resolve to it as well.
    $callable = \Drupal::service('callable_resolver')->getCallableFromDefinition(NodeAccessRebuild::class . ':batchFinished');
    $this->assertIsArray($callable);
    $this->assertInstanceOf(GuardedNodeAccessRebuild::class, $callable[0]);
  }

  /**
   * An immediate rebuild opens a window, restores the grants and closes it.
   */
  public function testImmediateRebuild(): void {
    $this->createAcmeNodes(5);
    $this->plantCacheItem('listing', ['node_list']);

    \Drupal::service(NodeAccessRebuild::class)->rebuild();

    $window = $this->guard()->lastClosedWindow();
    $this->assertNotNull($window);
    $this->assertSame(RebuildMode::Immediate, $window->mode);
    $this->assertSame('cli', $window->origin);
    $this->assertSame(Outcome::Completed, $window->outcome);
    $this->assertNull($this->guard()->openWindow());
    $this->assertSame(5, $this->grantRows());
    $this->assertFalse(\Drupal::service(NodeAccessRebuild::class)->needsRebuild());
    $this->assertFalse($this->cacheItemIsValid('listing'));
  }

  /**
   * A grant module that throws mid-rebuild fails the window, which closes.
   */
  public function testImmediateRebuildThatThrows(): void {
    $this->createAcmeNodes(5);
    $this->plantCacheItem('listing', ['node_list']);
    // Immediate rebuilds go newest first, so acme-3 is the third node done.
    \Drupal::service('state')->set(GrantsHooks::FAULT, ['title' => 'acme-3', 'action' => 'throw']);

    try {
      \Drupal::service(NodeAccessRebuild::class)->rebuild();
      $this->fail('The exception reached the caller.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('Acme grant module failed for acme-3', $e->getMessage());
    }

    $window = $this->guard()->lastClosedWindow();
    $this->assertSame(Outcome::Failed, $window?->outcome);
    $this->assertNull($this->guard()->activeWindow(), 'A failed rebuild leaves nothing protected.');
    // Two nodes got their grants back before the failure.
    $this->assertSame(2, $this->grantRows());
    // Core still knows the grants need a rebuild.
    $this->assertTrue(\Drupal::service(NodeAccessRebuild::class)->needsRebuild());
    $this->assertFalse($this->cacheItemIsValid('listing'));
  }

  /**
   * A batch rebuild keeps its window open until the batch has finished.
   */
  public function testBatchRebuild(): void {
    $this->createAcmeNodes(45);
    \Drupal::service(NodeAccessRebuild::class)->rebuild(TRUE);

    // The grants are gone and the batch has not run yet: the in-between state
    // a visitor meets between two batch requests.
    $this->assertSame(0, $this->grantRows());
    $window = $this->guard()->activeWindow();
    $this->assertNotNull($window);
    $this->assertSame(RebuildMode::Batch, $window->mode);
    $this->assertTrue(\Drupal::service(ResponseProtector::class)->applies(User::getAnonymousUser()));

    $batch = &batch_get();
    $this->assertSame([GuardedNodeAccessRebuild::RESULTS_KEY => [$window->id]], $batch['sets'][0]['results']);

    $this->plantCacheItem('listing', ['node_list']);
    MutableTime::advance(30);
    $this->processBatch();

    $closed = $this->guard()->lastClosedWindow();
    $this->assertSame($window->id, $closed?->id);
    $this->assertSame(Outcome::Completed, $closed->outcome);
    $this->assertSame(30, $closed->duration(0));
    $this->assertSame(45, $this->grantRows());
    $this->assertFalse(\Drupal::service(NodeAccessRebuild::class)->needsRebuild());
    $this->assertFalse($this->cacheItemIsValid('listing'));
    $this->assertFalse(\Drupal::service(ResponseProtector::class)->applies(User::getAnonymousUser()));
  }

  /**
   * Batch operations report progress for the window they carry.
   */
  public function testBatchOperationsHeartbeat(): void {
    $this->createAcmeNodes(3);
    $rebuild = \Drupal::service(NodeAccessRebuild::class);
    $rebuild->rebuild(TRUE);
    $id = $this->guard()->activeWindow()?->id;
    $this->assertNotNull($id);

    MutableTime::advance(500);
    $context = [
      'sandbox' => [],
      'results' => [GuardedNodeAccessRebuild::RESULTS_KEY => [$id]],
      'finished' => 1,
      'message' => '',
    ];
    $rebuild->batchOperation($context);
    $this->assertSame(MutableTime::$now, $this->window($id)->heartbeat);
    $this->assertSame(3, $this->grantRows());
  }

  /**
   * A node deleted during a batch rebuild does not keep the batch running.
   *
   * Core counts the nodes once, when the batch starts, and reports the batch
   * finished only when it has processed that many. With one of them deleted
   * meanwhile, every later operation finds no node left and reports the same
   * fraction again, so the batch would run, and keep the window alive, for as
   * long as anything calls it.
   */
  public function testBatchEndsWhenNodeIsDeletedMidway(): void {
    $nodes = $this->createAcmeNodes(45);
    $rebuild = $this->decorator();
    $rebuild->rebuild(TRUE);
    $id = (int) $this->guard()->activeWindow()?->id;

    $context = [
      'sandbox' => [],
      'results' => [GuardedNodeAccessRebuild::RESULTS_KEY => [$id]],
      'finished' => 1,
      'message' => '',
    ];
    $calls = 0;
    do {
      if ($calls === 1) {
        // An editor deletes a node the batch has not reached yet.
        $nodes[39]->delete();
      }
      // The Batch API resets the value before every call.
      $context['finished'] = 1;
      $rebuild->batchOperation($context);
      $calls++;
    } while ($context['finished'] < 1 && $calls < 10);

    $this->assertGreaterThanOrEqual(1, $context['finished'], 'The batch reports that it has finished.');
    // Three operations of 20 cover the 44 nodes left; the fourth finds none.
    $this->assertSame(4, $calls);
    $this->assertSame(44, $this->grantRows());

    $rebuild->batchFinished(TRUE, $context['results']);
    $this->assertSame(Outcome::Completed, $this->window($id)->outcome);
    $this->assertNull($this->guard()->activeWindow());
    $this->assertFalse($rebuild->needsRebuild());
  }

  /**
   * A batch that reports failure fails its window.
   */
  public function testBatchFinishedWithFailure(): void {
    $this->createAcmeNodes(3);
    $rebuild = $this->decorator();
    $rebuild->rebuild(TRUE);
    $id = (int) $this->guard()->activeWindow()?->id;

    $rebuild->batchFinished(FALSE, [GuardedNodeAccessRebuild::RESULTS_KEY => [$id]]);
    $this->assertSame(Outcome::Failed, $this->window($id)->outcome);
    $this->assertTrue($rebuild->needsRebuild());
  }

  /**
   * A batch queued before the guard was installed is still cleaned up after.
   */
  public function testBatchQueuedBeforeInstallIsRecorded(): void {
    $this->decorator()->batchFinished(TRUE, []);
    $last = $this->guard()->lastClosedWindow();
    $this->assertSame(RebuildMode::Unwatched, $last?->mode);
    $this->assertSame(Outcome::Completed, $last->outcome);
  }

  /**
   * The guard relies on the callbacks core queues; a change must fail here.
   *
   * If core renames or moves them, the guard can no longer see a batch end.
   * It then degrades safely (see UnknownBatchLayoutTest), but this test is
   * what makes CI on the next core minor or major say so loudly.
   */
  public function testCoreBatchCallbacks(): void {
    $this->createAcmeNodes(1);
    $this->assertFalse(BatchBuilder::isSetIdRegistered('rebuild'));
    \Drupal::service(NodeAccessRebuild::class)->rebuild(TRUE);

    $this->assertTrue(BatchBuilder::isSetIdRegistered('rebuild'), "Core registers its batch set under the ID 'rebuild'.");
    $batch = &batch_get();
    $this->assertCount(1, $batch['sets']);
    $this->assertSame(NodeAccessRebuild::class . ':batchFinished', $batch['sets'][0]['finished']);
    $this->assertSame(NodeAccessRebuild::class . ':batchOperation', $batch['sets'][0]['operations'][0][0]);
    $this->assertNull($this->guard()->unknownBatchLayout());
  }

  /**
   * Core queues its batch once per process; the guard fills the gap.
   *
   * A second rebuild(TRUE) after the first batch has run deletes every grant,
   * queues nothing and lets core clear its "needs rebuild" flag. Without the
   * guard the site would believe the grants were rebuilt, with an empty table.
   */
  public function testSecondBatchRebuildInOneProcessIsRepaired(): void {
    $this->createAcmeNodes(3);
    $rebuild = \Drupal::service(NodeAccessRebuild::class);
    $rebuild->rebuild(TRUE);
    $this->processBatch();
    $this->assertSame(3, $this->grantRows());
    $this->plantCacheItem('listing', ['node_list']);

    $rebuild->rebuild(TRUE);
    $this->assertEmpty(batch_get(), 'Core queued no batch to restore the grants.');
    $this->assertSame(3, $this->grantRows(), 'The guard rebuilt the grants core deleted.');
    $this->assertFalse($rebuild->needsRebuild());
    $last = $this->guard()->lastClosedWindow();
    $this->assertSame(RebuildMode::Batch, $last?->mode);
    $this->assertSame(Outcome::Completed, $last->outcome);
    $this->assertFalse($this->cacheItemIsValid('listing'));
    $this->assertNull($this->guard()->unknownBatchLayout(), 'Not mistaken for a change in core.');
  }

  /**
   * Two batch rebuilds requested in one request share the one queued batch.
   *
   * Core's second call skips queueing a second set, as documented, but also
   * clears the "needs rebuild" flag while the batch has yet to run. The guard
   * sets it again, so a batch that then fails is not taken for a success.
   */
  public function testTwoBatchRequestsInOneRequest(): void {
    $this->createAcmeNodes(3);
    $rebuild = \Drupal::service(NodeAccessRebuild::class);
    $rebuild->rebuild(TRUE);
    $rebuild->rebuild(TRUE);
    $id = (int) $this->guard()->activeWindow()?->id;
    $this->assertSame(2, $this->window($id)->participants);
    $batch = &batch_get();
    $this->assertCount(1, $batch['sets']);
    $this->assertSame([$id, $id], $batch['sets'][0]['results'][GuardedNodeAccessRebuild::RESULTS_KEY]);
    $this->assertSame(0, $this->grantRows());
    $this->assertTrue($rebuild->needsRebuild(), 'The flag stays set while the batch is pending.');

    $this->processBatch();
    $this->assertSame(Outcome::Completed, $this->window($id)->outcome);
    $this->assertFalse($this->window($id)->isOpen());
    $this->assertSame(3, $this->grantRows());
    $this->assertFalse($rebuild->needsRebuild());
  }

  /**
   * A second call after batch_process() stored the batch reaches the store.
   *
   * Core's batch_process() saves a progressive batch before redirecting to it,
   * so a window ID added to the static copy afterwards would never reach the
   * requests that process the batch, and the window would only close at the
   * stale limit, as abandoned, after a rebuild that succeeded.
   */
  public function testCallAfterBatchWasStored(): void {
    $this->createAcmeNodes(3);
    $rebuild = \Drupal::service(NodeAccessRebuild::class);
    $rebuild->rebuild(TRUE);
    $id = (int) $this->guard()->activeWindow()?->id;

    // What batch_process() does before it redirects to the batch page.
    $storage = \Drupal::service('batch.storage');
    $batch = &batch_get();
    $batch['progressive'] = TRUE;
    $batch['id'] = $storage->getId();
    $storage->create($batch);

    $rebuild->rebuild(TRUE);
    $stored = $storage->load($batch['id']);
    $this->assertSame([$id, $id], $stored['sets'][0]['results'][GuardedNodeAccessRebuild::RESULTS_KEY]);
  }

  /**
   * Immediate rebuild progress keeps the window alive.
   */
  public function testImmediateRebuildHeartbeat(): void {
    $this->createAcmeNodes(2);
    $guard = $this->guard();
    $id = $guard->begin(RebuildMode::Immediate, 'cli');
    MutableTime::advance(300);
    // Core acquires grants node by node; each acquisition is a heartbeat.
    $node = \Drupal::service('entity_type.manager')->getStorage('node')->load(1);
    $this->assertInstanceOf(NodeInterface::class, $node);
    $handler = \Drupal::service('entity_type.manager')->getAccessControlHandler('node');
    $this->assertInstanceOf(NodeAccessControlHandlerInterface::class, $handler);
    $handler->acquireGrants($node);
    $this->assertSame(MutableTime::$now, $this->window($id)->heartbeat);
    $guard->finish($id, Outcome::Completed);
  }

  /**
   * Uninstalling the last grant module rebuilds, as core means to.
   *
   * Core 11.4 asks whether the module implements hook_node_grants() after it
   * has left the hook list, so it neither rebuilds nor sets the "needs
   * rebuild" flag (CoreBugReproductionTest shows that on core alone). The
   * guard asks before the module leaves, then does what core intended.
   */
  public function testUninstallingLastGrantModule(): void {
    $this->createAcmeNodes(3);
    \Drupal::service(NodeAccessRebuild::class)->rebuild();
    InvalidatedTagsSpy::$tags = [];

    \Drupal::service('module_installer')->uninstall(['node_access_rebuild_guard_test']);

    // The stale rows of the removed module are gone; only the default grant,
    // which lets everyone view published content, is left.
    $this->assertSame(1, $this->grantRows());
    $this->assertFalse(\Drupal::service(NodeAccessRebuild::class)->needsRebuild());
    [$rebuilt, $uninstalled] = \Drupal::service(RebuildGuard::class)->history(2);
    $this->assertSame(RebuildMode::Uninstall, $uninstalled->mode);
    $this->assertSame('uninstall:node_access_rebuild_guard_test', $uninstalled->origin);
    $this->assertSame(RebuildMode::Immediate, $rebuilt->mode);
    $this->assertSame(Outcome::Completed, $rebuilt->outcome);
    // Core empties every cache bin after an uninstall but sends no tag
    // invalidation, which is what a CDN purged by tag needs.
    $tags = $this->invalidatedTags();
    $this->assertContains('node_list', $tags);
    $this->assertContains('node_list:article', $tags);
    $this->assertContains('http_response', $tags);
    $this->assertNull(\Drupal::service(RebuildGuard::class)->openWindow());
  }

  /**
   * The uninstall's second invalidation survives the rebuild that follows it.
   *
   * A request that began before the uninstall still runs the removed module's
   * grants against a table that now holds only the default grant, so it can
   * store an empty listing after the uninstall's invalidation. The rebuild of
   * the default grant that follows invalidates nothing, since no grant module
   * is left, so it must not cancel the pending second pass either.
   */
  public function testUninstallKeepsSecondInvalidation(): void {
    $this->createAcmeNodes(3);
    \Drupal::service(NodeAccessRebuild::class)->rebuild();
    // Let the second pass of that rebuild run first.
    MutableTime::advance(200);
    \Drupal::service(RebuildGuard::class)->maintain();
    $this->assertNull(\Drupal::service(RebuildGuard::class)->followupDue());

    \Drupal::service('module_installer')->uninstall(['node_access_rebuild_guard_test']);
    $guard = \Drupal::service(RebuildGuard::class);
    $this->assertSame(self::START + 200 + 120, $guard->followupDue());

    $this->plantCacheItem('racing', ['node_list']);
    MutableTime::advance(121);
    $guard->maintain();
    $this->assertFalse($this->cacheItemIsValid('racing'));
    $this->assertNull($guard->followupDue());
  }

  /**
   * Uninstalling a module without grants changes nothing.
   */
  public function testUninstallingOtherModuleIsIgnored(): void {
    \Drupal::service('module_installer')->install(['help']);
    $before = \Drupal::service(RebuildGuard::class)->lastClosedWindow()?->id;
    \Drupal::service('module_installer')->uninstall(['help']);
    $this->assertSame($before, \Drupal::service(RebuildGuard::class)->lastClosedWindow()?->id);
  }

  /**
   * A batch rebuild with no grant module finishes at once.
   */
  public function testBatchRebuildWithoutGrantModules(): void {
    \Drupal::service('module_installer')->uninstall(['node_access_rebuild_guard_test']);
    InvalidatedTagsSpy::$tags = [];
    $rebuild = \Drupal::service(NodeAccessRebuild::class);
    $rebuild->rebuild(TRUE);
    $this->assertEmpty(batch_get());
    $this->assertNull(\Drupal::service(RebuildGuard::class)->openWindow());
    $last = \Drupal::service(RebuildGuard::class)->lastClosedWindow();
    $this->assertSame(Outcome::Completed, $last?->outcome);
    // Nothing cached depends on the grants without a grant module, so the
    // rebuild is recorded but costs no cold cache.
    $this->assertSame([], $this->invalidatedTags());
    $this->assertSame(0, $last->invalidatedTags);
  }

  /**
   * A grant module that rebuilds from hook_install() is guarded too.
   */
  public function testInstallTriggeredRebuild(): void {
    $this->createAcmeNodes(3);
    InvalidatedTagsSpy::$tags = [];
    \Drupal::service('module_installer')->install(['node_access_rebuild_guard_install_test']);
    $window = \Drupal::service(RebuildGuard::class)->lastClosedWindow();
    $this->assertSame(Outcome::Completed, $window?->outcome);
    $this->assertSame(RebuildMode::Immediate, $window->mode);
    $this->assertSame(3, $this->grantRows());
    // An install rebuilds the router, which invalidates http_response, but
    // nothing in core invalidates the listings rendered during the rebuild.
    $this->assertContains('node_list', $this->invalidatedTags());
    $this->assertContains('node_list:article', $this->invalidatedTags());
  }

  /**
   * A broken guard never stops a rebuild.
   */
  public function testBrokenGuardNeverBreaksRebuild(): void {
    $this->createAcmeNodes(4);
    \Drupal::service('database')->schema()->dropTable(RebuildWindowStorage::TABLE);
    $rebuild = \Drupal::service(NodeAccessRebuild::class);
    $rebuild->rebuild();
    $this->assertSame(4, $this->grantRows());
    $this->assertFalse($rebuild->needsRebuild());

    $rebuild->rebuild(TRUE);
    $this->processBatch();
    $this->assertSame(4, $this->grantRows());
    $this->assertFalse($rebuild->needsRebuild());
  }

  /**
   * Returns core's rebuild service, which the guard decorates.
   */
  protected function decorator(): GuardedNodeAccessRebuild {
    $service = \Drupal::service(NodeAccessRebuild::class);
    $this->assertInstanceOf(GuardedNodeAccessRebuild::class, $service);
    return $service;
  }

}
