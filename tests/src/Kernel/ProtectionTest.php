<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Render\RenderContext;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node_access_rebuild_guard\EventSubscriber\TerminateSubscriber;
use Drupal\node_access_rebuild_guard\Hook\NodeAccessHooks;
use Drupal\node_access_rebuild_guard\Hook\ViewsHooks;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\node_access_rebuild_guard\RebuildWindowStorage;
use Drupal\node_access_rebuild_guard\ResponseProtector;
use Drupal\Tests\node_access_rebuild_guard\Traits\MutableTime;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\views\Plugin\views\cache\CachePluginBase;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Tests what is kept out of the caches, when, and what it costs.
 */
#[CoversClass(ResponseProtector::class)]
#[CoversClass(NodeAccessHooks::class)]
#[CoversClass(ViewsHooks::class)]
#[CoversClass(TerminateSubscriber::class)]
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class ProtectionTest extends GuardKernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createAcmeNodes(3);
    \Drupal::service('current_user')->setAccount(new AnonymousUserSession());
  }

  /**
   * Outside a window the guard leaves listings exactly as core makes them.
   */
  public function testNothingIsProtectedOutsideWindow(): void {
    $metadata = $this->runListingQuery();
    $this->assertSame(Cache::PERMANENT, $metadata->getCacheMaxAge());
    $this->assertContains('user.node_grants:view', $metadata->getCacheContexts());
    $this->assertNull($this->killSwitchVerdict());
    $this->assertFalse(\Drupal::service(ResponseProtector::class)->isProtected());
  }

  /**
   * During a window a node access listing is uncacheable everywhere.
   */
  public function testListingIsProtectedDuringWindow(): void {
    $this->guard()->begin(RebuildMode::Batch, 'cli');
    $metadata = $this->runListingQuery();
    $this->assertSame(0, $metadata->getCacheMaxAge(), 'max-age 0 bubbles to the render cache.');
    $this->assertSame(ResponsePolicyInterface::DENY, $this->killSwitchVerdict(), 'The page cache kill switch is triggered.');
    $this->assertTrue(\Drupal::service(ResponseProtector::class)->isProtected());
  }

  /**
   * An account that bypasses node access sees the same list either way.
   */
  public function testBypassAccountIsNotProtected(): void {
    \Drupal::service('current_user')->setAccount($this->createUser(['bypass node access']));
    $this->guard()->begin(RebuildMode::Batch, 'cli');
    $this->assertSame(Cache::PERMANENT, $this->runListingQuery()->getCacheMaxAge());
    $this->assertNull($this->killSwitchVerdict());
  }

  /**
   * A query run for another account is judged by that account.
   */
  public function testQueryAccountMetadataIsUsed(): void {
    \Drupal::service('current_user')->setAccount($this->createUser(['bypass node access']));
    $this->guard()->begin(RebuildMode::Batch, 'cli');
    $query = \Drupal::service('database')->select('node_field_data', 'n')
      ->fields('n', ['nid'])
      ->addTag('node_access')
      ->addMetaData('account', new AnonymousUserSession());
    $context = new RenderContext();
    \Drupal::service('renderer')->executeInRenderContext($context, fn () => $query->execute()?->fetchCol());
    $this->assertSame(0, $context->pop()->getCacheMaxAge());
  }

  /**
   * Without a grant module the grants table cannot change any listing.
   */
  public function testNothingIsProtectedWithoutGrantModules(): void {
    \Drupal::service('module_installer')->uninstall(['node_access_rebuild_guard_test']);
    // Uninstalling the last grant module rebuilds, and core's status message
    // about it triggers the page cache kill switch for the rest of this
    // request, so the guard's own part is checked through the protector.
    $this->assertContains('Content permissions have been rebuilt.', array_map('strval', \Drupal::messenger()->messagesByType('status')));
    \Drupal::service('current_user')->setAccount(new AnonymousUserSession());
    \Drupal::service(RebuildGuard::class)->begin(RebuildMode::Batch, 'cli');
    $this->assertSame(Cache::PERMANENT, $this->runListingQuery()->getCacheMaxAge());
    $this->assertFalse(\Drupal::service(ResponseProtector::class)->isProtected());
  }

  /**
   * Single-node access checks make the response uncacheable during a window.
   *
   * Core's access result combining drops a max-age 0 that is not the
   * deciding result (node's own hook_node_access() answers first), so the
   * guard does not rely on the result: it triggers the kill switch and
   * bubbles max-age 0 into the render context the check runs in.
   */
  public function testNodeAccessCheckIsProtected(): void {
    $node = \Drupal::service('entity_type.manager')->getStorage('node')->load(1);
    $this->assertNotNull($node);
    $anonymous = new AnonymousUserSession();
    $check = function () use ($node, $anonymous): BubbleableMetadata {
      \Drupal::service('entity_type.manager')->getAccessControlHandler('node')->resetCache();
      $context = new RenderContext();
      \Drupal::service('renderer')->executeInRenderContext($context, function () use ($node, $anonymous): void {
        $this->assertTrue($node->access('view', $anonymous));
      });
      return $context->isEmpty() ? new BubbleableMetadata() : $context->pop();
    };

    $this->assertSame(Cache::PERMANENT, $check()->getCacheMaxAge());
    $this->assertNull($this->killSwitchVerdict());

    $this->guard()->begin(RebuildMode::Batch, 'cli');
    $this->assertSame(0, $check()->getCacheMaxAge());
    $this->assertSame(ResponsePolicyInterface::DENY, $this->killSwitchVerdict());
  }

  /**
   * The Views results cache is neither read nor written during a window.
   */
  public function testViewsResultsCacheIsSkippedDuringWindow(): void {
    $guard = $this->guard();
    $id = $guard->begin(RebuildMode::Batch, 'cli');
    $view = $this->executeListing();
    $this->assertCount(3, $view->result);
    $this->assertSame('tag', $view->display_handler->getOption('cache')['type'], "The view's own cache plugin is back after execution.");
    $this->assertFalse(\Drupal::service('cache.data')->get($this->resultsKey($view)), 'No results were cached.');
    $this->assertSame('tag', $view->storage->getDisplay('default')['display_options']['cache']['type'], 'The config entity in memory was restored.');

    $guard->finish($id, Outcome::Completed);
    $view = $this->executeListing();
    $this->assertNotFalse(\Drupal::service('cache.data')->get($this->resultsKey($view)), 'Outside a window results are cached again.');
  }

  /**
   * A view's own render cache entry is not written during a window.
   *
   * Views renders its output under the view element's #cache, which the
   * output shares by reference. The max-age the query bubbles lands in the
   * parent's render context instead, so without marking the element, an
   * empty listing rendered during the window would be stored permanently.
   */
  public function testViewElementIsMarkedDuringWindow(): void {
    $view = $this->executeListing();
    $this->assertNotSame(0, $view->element['#cache']['max-age'] ?? Cache::PERMANENT);

    $this->guard()->begin(RebuildMode::Batch, 'cli');
    $view = $this->executeListing();
    $this->assertSame(0, $view->element['#cache']['max-age']);
  }

  /**
   * A busy site can reuse output for a while instead of rendering it always.
   *
   * Only with the "every cached response" scope, whose invalidation at the
   * end reaches every page stored in the meantime.
   */
  public function testShortReuseDuringWindow(): void {
    $this->config('node_access_rebuild_guard.settings')->set('render_max_age', 60)->save();
    $this->guard()->begin(RebuildMode::Batch, 'cli');

    $this->assertSame(60, $this->runListingQuery()->getCacheMaxAge());
    $this->assertSame(60, $this->executeListing()->element['#cache']['max-age']);
    $this->assertNull($this->killSwitchVerdict(), 'Pages are cached as usual.');
    $this->assertTrue(\Drupal::service(ResponseProtector::class)->isProtected(), 'The response is still counted.');

    // With a narrower scope the stored pages would outlive the window.
    $this->config('node_access_rebuild_guard.settings')->set('scope', 'listings')->save();
    $this->assertSame(0, $this->runListingQuery()->getCacheMaxAge());
    $this->assertSame(ResponsePolicyInterface::DENY, $this->killSwitchVerdict());
  }

  /**
   * Outside a window the guard costs no database query at all.
   *
   * The hot path reads State from memory. This guards the performance budget
   * so that a regression fails the suite.
   */
  public function testOutsideWindowCostsNoQueries(): void {
    // The first State read of a process may load the key.
    $this->runListingQuery();
    Database::startLog('budget');
    for ($i = 0; $i < 100; $i++) {
      $this->runListingQuery();
    }
    $this->assertSame(0, $this->countGuardQueries(Database::getLog('budget')));
  }

  /**
   * During a window the guard reads its window row once per process.
   */
  public function testInsideWindowCostsOneQueryPerProcess(): void {
    $this->guard()->begin(RebuildMode::Batch, 'cli');
    Database::startLog('budget');
    for ($i = 0; $i < 100; $i++) {
      $this->runListingQuery();
    }
    $this->assertSame(1, $this->countGuardQueries(Database::getLog('budget')));
  }

  /**
   * A protected request reads the window once and writes one counter.
   */
  public function testProtectedRequestQueryBudget(): void {
    // begin() leaves nothing loaded, as at the start of a request.
    $this->guard()->begin(RebuildMode::Batch, 'cli');
    Database::startLog('request');
    for ($i = 0; $i < 20; $i++) {
      $this->runListingQuery();
    }
    $this->terminate(new Response());
    $log = Database::getLog('request');
    $reads = 0;
    $writes = 0;
    foreach ($log as $entry) {
      $sql = (string) $entry['query'];
      if (str_contains($sql, 'node_access_rebuild_guard_window')) {
        str_starts_with(ltrim($sql), 'SELECT') ? $reads++ : $writes++;
      }
    }
    $this->assertSame(1, $reads, 'The window row is read once per request.');
    $this->assertSame(1, $writes, 'One counter update per protected request.');
  }

  /**
   * A protected request is counted once, after the response has been sent.
   */
  public function testProtectedRequestIsCountedOnceAtTerminate(): void {
    $id = $this->guard()->begin(RebuildMode::Batch, 'cli');
    for ($i = 0; $i < 5; $i++) {
      $this->runListingQuery();
    }
    $this->assertSame(0, $this->window($id)->protectedResponses, 'Nothing is written while the page renders.');
    $this->terminate(new Response());
    $this->assertSame(1, $this->window($id)->protectedResponses);
    $this->terminate(new Response());
    $this->assertSame(1, $this->window($id)->protectedResponses, 'Counted once.');
  }

  /**
   * A database error while counting does not skip the maintenance.
   *
   * The counter update is the first write after the response; a deadlock or
   * a lost connection there must neither escape kernel.terminate nor keep a
   * stale window from being closed.
   */
  public function testCountingErrorDoesNotSkipMaintenance(): void {
    $guard = $this->guard();
    $id = $guard->begin(RebuildMode::Batch, 'cli');
    $failing = new class(\Drupal::database()) extends RebuildWindowStorage {

      /**
       * {@inheritdoc}
       */
      public function incrementProtected(int $id): void {
        throw new DatabaseExceptionWrapper('Deadlock found when trying to get lock');
      }

    };
    $protector = new ResponseProtector(
      $guard,
      \Drupal::moduleHandler(),
      \Drupal::service('page_cache_kill_switch'),
      \Drupal::service('renderer'),
      $failing,
      \Drupal::configFactory(),
    );
    $this->assertTrue($protector->protectFor(new AnonymousUserSession()));
    // The rebuild died meanwhile; this request is the first to notice.
    MutableTime::advance(601);

    $subscriber = new TerminateSubscriber(
      fn (): ResponseProtector => $protector,
      fn (): RebuildGuard => $guard,
      \Drupal::service('logger.channel.node_access_rebuild_guard'),
    );
    $subscriber->onTerminate(new TerminateEvent(\Drupal::service('http_kernel'), new Request(), new Response()));

    $this->assertSame(Outcome::Abandoned, $this->window($id)->outcome);
    $this->assertNull($guard->openWindow());
  }

  /**
   * A page cache hit is not counted and does no maintenance.
   */
  public function testPageCacheHitSkipsBookkeeping(): void {
    $id = $this->guard()->begin(RebuildMode::Batch, 'cli');
    $this->runListingQuery();
    $hit = new Response();
    $hit->headers->set('X-Drupal-Cache', 'HIT');
    $this->terminate($hit);
    $this->assertSame(0, $this->window($id)->protectedResponses);
  }

  /**
   * Runs an access-checked node query in a render context.
   */
  protected function runListingQuery(): BubbleableMetadata {
    $context = new RenderContext();
    \Drupal::service('renderer')->executeInRenderContext($context, function (): array {
      return \Drupal::service('entity_type.manager')->getStorage('node')->getQuery()
        ->accessCheck(TRUE)
        ->execute();
    });
    return $context->isEmpty() ? new BubbleableMetadata() : $context->pop();
  }

  /**
   * Returns what the page cache kill switch says about a response.
   */
  protected function killSwitchVerdict(): ?string {
    return \Drupal::service('page_cache_kill_switch')->check(new Response(), new Request());
  }

  /**
   * Executes the acme listing view as the current user.
   */
  protected function executeListing(): ViewExecutable {
    $view = Views::getView('acme_listing');
    $this->assertNotNull($view);
    $view->setDisplay('page_1');
    $context = new RenderContext();
    \Drupal::service('renderer')->executeInRenderContext($context, fn () => $view->execute());
    return $view;
  }

  /**
   * Returns the key under which the view's results cache plugin stores.
   */
  protected function resultsKey(ViewExecutable $view): string {
    $plugin = $view->display_handler->getPlugin('cache');
    $this->assertInstanceOf(CachePluginBase::class, $plugin);
    return $plugin->generateResultsKey();
  }

  /**
   * Counts logged queries that the guard itself issued.
   *
   * @param array<int, array<string, mixed>> $log
   *   A database query log.
   */
  protected function countGuardQueries(array $log): int {
    $count = 0;
    foreach ($log as $entry) {
      $sql = (string) $entry['query'];
      if (str_contains($sql, 'node_access_rebuild_guard') || (str_contains($sql, 'key_value') && str_contains(implode(',', array_map('strval', (array) $entry['args'])), 'node_access_rebuild_guard'))) {
        $count++;
      }
    }
    return $count;
  }

  /**
   * Dispatches kernel.terminate as the end of a request would.
   */
  protected function terminate(Response $response): void {
    $event = new TerminateEvent(\Drupal::service('http_kernel'), new Request(), $response);
    \Drupal::service('event_dispatcher')->dispatch($event, KernelEvents::TERMINATE);
  }

}
