<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Functional;

use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\RebuildWindow;
use Drupal\node_access_rebuild_guard\RebuildWindowStorage;
use Drupal\node_access_rebuild_guard_test\Hook\GrantsHooks;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests rebuilds that die halfway: the site must never stay uncacheable.
 */
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class InterruptedRebuildTest extends RebuildScenarioTestBase {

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
   * A batch whose grant module throws halfway, then is left for dead.
   */
  public function testBatchThatDiesHalfway(): void {
    // Batches go oldest first, so acme-1 to acme-11 get their grants back.
    \Drupal::service('state')->set(GrantsHooks::FAULT, ['title' => 'acme-12', 'action' => 'throw']);
    $this->startUiBatchRebuild();
    $this->maximumMetaRefreshCount = NULL;
    $this->checkForMetaRefresh();
    $this->assertSession()->statusCodeEquals(500);
    $this->assertSame(11, $this->grantRows());

    // The batch never reaches its finished callback, so the window stays open
    // and keeps the incomplete listing out of the caches.
    $window = $this->guard()->openWindow();
    $this->assertNotNull($window);
    $during = $this->visit('acme-listing');
    $this->assertSame(range(1, 11), $this->titles((string) $during->getBody()));
    $this->assertStringStartsWith('UNCACHEABLE', $during->getHeaderLine('X-Drupal-Cache'));

    // Nobody resumes the batch. Past the stale limit the window stops
    // protecting at once, without waiting for anyone to close it.
    $this->ageWindow($window, 601);
    $first = $this->visit('acme-listing');
    $this->assertSame('MISS', $first->getHeaderLine('X-Drupal-Cache'));
    $this->assertSame(range(1, 11), $this->titles((string) $first->getBody()), 'What is there is shown: the guard never hides content.');
    // That request closed the window as abandoned once it had responded,
    // invalidating the caches; from then on caching is back to normal.
    $closed = $this->window($window->id);
    $this->assertSame(Outcome::Abandoned, $closed->outcome);
    $this->assertSame('MISS', $this->visit('acme-listing')->getHeaderLine('X-Drupal-Cache'));
    $this->assertSame('HIT', $this->visit('acme-listing')->getHeaderLine('X-Drupal-Cache'));

    // Core still asks for a rebuild, and the status report says why.
    $this->assertTrue(\Drupal::service(NodeAccessRebuild::class)->needsRebuild());
    $this->drupalGet('admin/reports/status');
    $this->assertSession()->pageTextContains('Last rebuild: Abandoned');
    $this->assertSession()->pageTextContains('may be incomplete until permissions are rebuilt');

    // A second rebuild puts everything right, the half listing included.
    $this->startUiBatchRebuild();
    $this->finishUiBatchRebuild();
    $this->assertSame($this->allTitles(), $this->titles((string) $this->visit('acme-listing')->getBody()));
    $this->assertFalse(\Drupal::service(NodeAccessRebuild::class)->needsRebuild());
  }

  /**
   * An immediate rebuild whose process dies, as on a fatal error or timeout.
   */
  public function testImmediateRebuildWhoseProcessDies(): void {
    // Immediate rebuilds go newest first: acme-30 to acme-16 are done.
    \Drupal::service('state')->set(GrantsHooks::FAULT, ['title' => 'acme-15', 'action' => 'exit']);
    $this->drushImmediateRebuild(1);

    // Neither catch nor finally ran, but the shutdown function did.
    $window = $this->guard()->lastClosedWindow();
    $this->assertNotNull($window);
    $this->assertSame(Outcome::Failed, $window->outcome);
    $this->assertNull($this->guard()->openWindow());
    $this->assertSame(15, $this->grantRows());
    $this->assertTrue(\Drupal::service(NodeAccessRebuild::class)->needsRebuild());

    // Nothing is left uncacheable.
    $this->assertSame('MISS', $this->visit('acme-listing')->getHeaderLine('X-Drupal-Cache'));
    $this->assertSame('HIT', $this->visit('acme-listing')->getHeaderLine('X-Drupal-Cache'));
  }

  /**
   * An immediate rebuild whose grant module throws.
   */
  public function testImmediateRebuildThatThrows(): void {
    \Drupal::service('state')->set(GrantsHooks::FAULT, ['title' => 'acme-15', 'action' => 'throw']);
    $this->drushImmediateRebuild(1);
    $this->assertStringContainsString('Acme grant module failed for acme-15', $this->getErrorOutput());
    $this->assertSame(Outcome::Failed, $this->guard()->lastClosedWindow()?->outcome);
    $this->assertNull($this->guard()->openWindow());
  }

  /**
   * Makes a window look as if nothing had reported progress for a while.
   */
  protected function ageWindow(RebuildWindow $window, int $seconds): void {
    \Drupal::service('database')->update(RebuildWindowStorage::TABLE)
      ->fields(['heartbeat' => \Drupal::time()->getCurrentTime() - $seconds])
      ->condition('id', $window->id)
      ->execute();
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
