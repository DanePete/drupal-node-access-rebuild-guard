<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Functional;

use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\node_access_rebuild_guard\RebuildWindow;
use Drupal\node_access_rebuild_guard\RebuildWindowStorage;
use Drupal\node_access_rebuild_guard_test\Hook\GrantsHooks;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Runs the scenarios of CoreBugReproductionTest with the guard installed.
 */
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class GuardPreventsStaleListingsTest extends RebuildScenarioTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'views',
    'page_cache',
    'dynamic_page_cache',
    'node_access_rebuild_guard_test',
    'node_access_rebuild_guard',
  ];

  /**
   * A batch rebuild from the "Rebuild permissions" form.
   */
  public function testBatchRebuildFromForm(): void {
    $editor_cookie = $this->sessionCookieFor($this->editor);
    // A page cached before the rebuild shows the old, complete state.
    $this->visit('acme-titles');
    $this->assertSame('HIT', $this->visit('acme-titles')->getHeaderLine('X-Drupal-Cache'));

    $this->startUiBatchRebuild();
    $window = $this->openWindow();
    $this->assertSame(RebuildMode::Batch, $window->mode);
    $this->assertSame('route:node.configure_rebuild_confirm', $window->origin);

    // The visitor sees the truth of the moment, and nobody keeps it.
    $during = $this->visit('acme-listing');
    $this->assertSame([], $this->titles((string) $during->getBody()));
    $this->assertStringStartsWith('UNCACHEABLE', $during->getHeaderLine('X-Drupal-Cache'));
    $this->assertStringContainsString('no-cache', $during->getHeaderLine('Cache-Control'), 'Proxies and CDNs are told not to store it either.');
    $this->assertStringStartsWith('UNCACHEABLE', $this->visit('acme-listing')->getHeaderLine('X-Drupal-Cache'));

    $node_page = $this->visit('node/12', NULL, 403);
    $this->assertSame(403, $node_page->getStatusCode());
    $this->assertStringStartsWith('UNCACHEABLE', $node_page->getHeaderLine('X-Drupal-Cache'));

    $editor_during = $this->visit('acme-listing', $editor_cookie);
    $this->assertSame([], $this->titles((string) $editor_during->getBody()));
    $this->assertStringStartsWith('UNCACHEABLE', $editor_during->getHeaderLine('X-Drupal-Dynamic-Cache'));
    // Views renders its output under the view element's own cache metadata;
    // an entry stored there would be served to later requests whatever the
    // headers of this one said.
    $this->assertSame(0, $this->renderCacheRows('view:acme_listing:'), 'No render cache entry of the listing was written during the window.');

    // Cached before the window: still served, complete.
    $titles_during = $this->visit('acme-titles');
    $this->assertSame('HIT', $titles_during->getHeaderLine('X-Drupal-Cache'));
    $this->assertSame($this->allTitles(), $this->titles((string) $titles_during->getBody()));

    $this->assertGreaterThanOrEqual(4, $this->window($window->id)->protectedResponses);

    $this->finishUiBatchRebuild();

    $closed = $this->window($window->id);
    $this->assertSame(Outcome::Completed, $closed->outcome);
    $this->assertFalse($closed->isOpen());

    $after = $this->visit('acme-listing');
    $this->assertSame('MISS', $after->getHeaderLine('X-Drupal-Cache'));
    $this->assertSame($this->allTitles(), $this->titles((string) $after->getBody()));
    $this->assertSame('HIT', $this->visit('acme-listing')->getHeaderLine('X-Drupal-Cache'), 'Caching works normally again.');
    $this->assertSame(200, $this->visit('node/12')->getStatusCode());
    $this->assertSame($this->allTitles(), $this->titles((string) $this->visit('acme-titles')->getBody()));
    $this->assertSame($this->allTitles(), $this->titles((string) $this->visit('acme-listing', $editor_cookie)->getBody()));
  }

  /**
   * An immediate rebuild from Drush, with visitors arriving midway.
   */
  public function testImmediateRebuildFromDrush(): void {
    $editor_cookie = $this->sessionCookieFor($this->editor);
    $this->armProbe('acme-15', ['anonymous' => 'acme-listing', 'editor' => 'acme-listing', 'node' => 'node/3'], $editor_cookie);

    $this->drushImmediateRebuild();

    $probe = $this->probeResults();
    $half = range(16, static::NODE_COUNT);
    $this->assertSame($half, $this->titles($probe['anonymous']['body']));
    $this->assertStringStartsWith('UNCACHEABLE', $probe['anonymous']['page_cache']);
    $this->assertStringContainsString('no-cache', $probe['anonymous']['cache_control']);
    $this->assertSame($half, $this->titles($probe['editor']['body']));
    $this->assertStringStartsWith('UNCACHEABLE', $probe['editor']['dynamic_cache']);
    $this->assertSame(403, $probe['node']['status']);
    $this->assertStringStartsWith('UNCACHEABLE', $probe['node']['page_cache']);

    $window = $this->lastWindow();
    $this->assertSame(RebuildMode::Immediate, $window->mode);
    $this->assertSame('cli', $window->origin);
    $this->assertSame(Outcome::Completed, $window->outcome);
    $this->assertSame(3, $window->protectedResponses);

    $this->assertSame($this->allTitles(), $this->titles((string) $this->visit('acme-listing')->getBody()));
    $this->assertSame($this->allTitles(), $this->titles((string) $this->visit('acme-listing', $editor_cookie)->getBody()));
    $this->assertSame(200, $this->visit('node/3')->getStatusCode());
  }

  /**
   * A grant module that rebuilds as it is installed.
   */
  public function testRebuildTriggeredByModuleInstall(): void {
    $this->armProbe('acme-15', ['anonymous' => 'acme-listing']);

    \Drupal::service('module_installer')->install(['node_access_rebuild_guard_install_test']);
    $this->rebuildContainer();

    $probe = $this->probeResults()['anonymous'];
    $this->assertSame(range(16, static::NODE_COUNT), $this->titles($probe['body']));
    $this->assertStringStartsWith('UNCACHEABLE', $probe['page_cache']);
    $this->assertSame(Outcome::Completed, $this->lastWindow()->outcome);
    $this->assertSame($this->allTitles(), $this->titles((string) $this->visit('acme-listing')->getBody()));
  }

  /**
   * With short reuse configured, pages are cached during the window.
   *
   * The trade a busy site can opt into: visitors may get the incomplete
   * listing for the rest of the window, the server renders it once, and the
   * invalidation at the end still leaves nothing stale behind.
   */
  public function testShortReuseDuringBatchRebuild(): void {
    $this->config('node_access_rebuild_guard.settings')->set('render_max_age', 60)->save();
    $this->startUiBatchRebuild();
    $this->assertNotNull($this->guard()->activeWindow());

    $during = $this->visit('acme-listing');
    $this->assertSame([], $this->titles((string) $during->getBody()));
    $this->assertSame('MISS', $during->getHeaderLine('X-Drupal-Cache'));
    $this->assertSame('HIT', $this->visit('acme-listing')->getHeaderLine('X-Drupal-Cache'));

    $this->finishUiBatchRebuild();

    $after = $this->visit('acme-listing');
    $this->assertSame('MISS', $after->getHeaderLine('X-Drupal-Cache'));
    $this->assertSame($this->allTitles(), $this->titles((string) $after->getBody()));
  }

  /**
   * Content restricted by a rebuild disappears from the caches.
   */
  public function testRestrictedContentDisappearsAfterRebuild(): void {
    $this->assertContains(7, $this->titles((string) $this->visit('acme-listing')->getBody()));
    $this->assertSame(200, $this->visit('node/7')->getStatusCode());

    \Drupal::service('state')->set(GrantsHooks::PRIVATE_TITLES, ['acme-7']);
    $this->drushImmediateRebuild();

    $titles = $this->titles((string) $this->visit('acme-listing')->getBody());
    $this->assertNotContains(7, $titles);
    $this->assertCount(static::NODE_COUNT - 1, $titles);
    $this->visit('node/7', NULL, 403);
  }

  /**
   * Returns the open window.
   */
  protected function openWindow(): RebuildWindow {
    $window = $this->guard()->openWindow();
    $this->assertNotNull($window);
    return $window;
  }

  /**
   * Returns the most recently closed window.
   */
  protected function lastWindow(): RebuildWindow {
    $window = $this->guard()->lastClosedWindow();
    $this->assertNotNull($window);
    return $window;
  }

  /**
   * Loads a window afresh.
   */
  protected function window(int $id): RebuildWindow {
    $window = \Drupal::service(RebuildWindowStorage::class)->load($id);
    $this->assertNotNull($window);
    return $window;
  }

  /**
   * Returns the guard, reading the state other processes wrote.
   */
  protected function guard(): RebuildGuard {
    \Drupal::service('state')->resetCache();
    return \Drupal::service(RebuildGuard::class);
  }

}
