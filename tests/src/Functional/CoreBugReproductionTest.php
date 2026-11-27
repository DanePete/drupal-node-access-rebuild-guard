<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Functional;

use Drupal\node_access_rebuild_guard_test\Hook\GrantsHooks;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Reproduces the bug on plain core, without the guard installed.
 *
 * Each test renders a listing while a rebuild has deleted the grants, lets
 * the rebuild finish, and shows that the empty or incomplete listing is still
 * being served from the caches afterwards. If core ever fixes this, these
 * tests fail, and the guard can be retired.
 */
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class CoreBugReproductionTest extends RebuildScenarioTestBase {

  /**
   * A batch rebuild from the "Rebuild permissions" form.
   */
  public function testBatchRebuildFromForm(): void {
    $editor_cookie = $this->sessionCookieFor($this->editor);
    $this->startUiBatchRebuild();

    // A visitor arrives between two batch requests.
    $during = $this->visit('acme-listing');
    $this->assertSame('MISS', $during->getHeaderLine('X-Drupal-Cache'));
    $this->assertSame([], $this->titles((string) $during->getBody()));
    $this->assertStringContainsString('acme-listing-empty', (string) $during->getBody());
    // Core stores that empty page, and Views keeps the empty listing in the
    // render cache as well.
    $this->assertSame('HIT', $this->visit('acme-listing')->getHeaderLine('X-Drupal-Cache'));
    $this->assertGreaterThan(0, $this->renderCacheRows('view:acme_listing:'));

    $node_page = $this->visit('node/12', NULL, 403);
    $this->assertSame(403, $node_page->getStatusCode(), 'The node page is denied while its grants are missing.');
    $titles_page = $this->visit('acme-titles');
    $this->assertSame([], $this->titles((string) $titles_page->getBody()));
    $editor_during = $this->visit('acme-listing', $editor_cookie);
    $this->assertSame([], $this->titles((string) $editor_during->getBody()));
    $this->assertSame('MISS', $editor_during->getHeaderLine('X-Drupal-Dynamic-Cache'));

    $this->finishUiBatchRebuild();

    // Every grant is back, and still the caches serve the empty state.
    $after = $this->visit('acme-listing');
    $this->assertSame('HIT', $after->getHeaderLine('X-Drupal-Cache'));
    $this->assertSame([], $this->titles((string) $after->getBody()), 'The listing stays empty after the rebuild.');
    $node_after = $this->visit('node/12', NULL, 403);
    $this->assertSame(403, $node_after->getStatusCode(), 'The node page stays denied after the rebuild.');
    $this->assertSame('HIT', $node_after->getHeaderLine('X-Drupal-Cache'));
    $this->assertSame([], $this->titles((string) $this->visit('acme-titles')->getBody()));
    $editor_after = $this->visit('acme-listing', $editor_cookie);
    $this->assertSame('HIT', $editor_after->getHeaderLine('X-Drupal-Dynamic-Cache'));
    $this->assertSame([], $this->titles((string) $editor_after->getBody()), 'Signed-in users get the empty listing from the dynamic page cache.');
  }

  /**
   * An immediate rebuild from Drush, with visitors arriving midway.
   */
  public function testImmediateRebuildFromDrush(): void {
    $editor_cookie = $this->sessionCookieFor($this->editor);
    // Newest first: when acme-15 is reached, acme-16 to acme-30 are done.
    $this->armProbe('acme-15', ['anonymous' => 'acme-listing', 'editor' => 'acme-listing'], $editor_cookie);

    $this->drushImmediateRebuild();

    $probe = $this->probeResults();
    $half = range(16, static::NODE_COUNT);
    $this->assertSame('MISS', $probe['anonymous']['page_cache']);
    $this->assertSame($half, $this->titles($probe['anonymous']['body']));
    $this->assertSame($half, $this->titles($probe['editor']['body']));

    $this->assertSame(static::NODE_COUNT, $this->grantRows());
    $after = $this->visit('acme-listing');
    $this->assertSame('HIT', $after->getHeaderLine('X-Drupal-Cache'));
    $this->assertSame($half, $this->titles((string) $after->getBody()), 'Half the content stays missing after the rebuild.');
    $this->assertSame($half, $this->titles((string) $this->visit('acme-listing', $editor_cookie)->getBody()));
  }

  /**
   * A grant module that rebuilds as it is installed.
   *
   * Plenty of grant modules call the rebuild from hook_install().
   */
  public function testRebuildTriggeredByModuleInstall(): void {
    $this->armProbe('acme-15', ['anonymous' => 'acme-listing']);

    \Drupal::service('module_installer')->install(['node_access_rebuild_guard_install_test']);
    $this->rebuildContainer();

    $half = range(16, static::NODE_COUNT);
    $this->assertSame($half, $this->titles($this->probeResults()['anonymous']['body']));
    // Installing a module rebuilds the router, which invalidates every cached
    // response (the http_response tag), so the page itself is rendered anew.
    // The view inside it still comes from the render and Views caches, whose
    // entries carry no such tag.
    $after = $this->visit('acme-listing');
    $this->assertSame('MISS', $after->getHeaderLine('X-Drupal-Cache'));
    $this->assertSame($half, $this->titles((string) $after->getBody()), 'Half the content stays missing after the install.');
    $this->assertSame('HIT', $this->visit('acme-listing')->getHeaderLine('X-Drupal-Cache'));
  }

  /**
   * Content restricted by a rebuild stays visible in the caches.
   *
   * The same mechanism in reverse: pages cached before the rebuild keep
   * showing what the new grants hide.
   */
  public function testRestrictedContentStaysVisibleAfterRebuild(): void {
    $this->assertContains(7, $this->titles((string) $this->visit('acme-listing')->getBody()));
    $this->assertSame(200, $this->visit('node/7')->getStatusCode());

    \Drupal::service('state')->set(GrantsHooks::PRIVATE_TITLES, ['acme-7']);
    $this->drushImmediateRebuild();

    $listing = $this->visit('acme-listing');
    $this->assertSame('HIT', $listing->getHeaderLine('X-Drupal-Cache'));
    $this->assertContains(7, $this->titles((string) $listing->getBody()), 'A listing cached before the rebuild still shows the now-private node.');
    $this->assertSame(200, $this->visit('node/7')->getStatusCode(), 'The now-private node page is still served from the page cache.');
  }

}
