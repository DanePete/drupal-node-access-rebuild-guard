<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\Tests\node_access_rebuild_guard\Traits\RolePermissionsTrait;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests a rebuild driven by core's JavaScript batch runner.
 *
 * With JavaScript the batch runs through AJAX calls to the batch page instead
 * of meta refreshes; the window must open and close the same way.
 */
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class JavascriptBatchRebuildTest extends WebDriverTestBase {

  use RolePermissionsTrait;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'views',
    'page_cache',
    'node_access_rebuild_guard_test',
    'node_access_rebuild_guard',
  ];

  /**
   * The progress bar runs the batch to the end and the window closes.
   */
  public function testJavascriptBatch(): void {
    $this->drupalCreateContentType(['type' => 'article']);
    $this->grantRolePermissions(RoleInterface::ANONYMOUS_ID, ['access content']);
    // More than one batch operation's worth, so several AJAX calls run.
    for ($i = 1; $i <= 45; $i++) {
      $this->drupalCreateNode(['type' => 'article', 'title' => 'acme-' . $i]);
    }
    \Drupal::service(NodeAccessRebuild::class)->setNeedsRebuild(FALSE);

    $this->drupalLogin($this->drupalCreateUser([
      'access administration pages',
      'administer site configuration',
      'access site reports',
      'rebuild node access permissions',
    ]));
    $this->drupalGet('admin/reports/status/rebuild');
    $this->getSession()->getPage()->pressButton('Rebuild permissions');

    // The batch page redirects to the status report when it is done.
    $this->assertSession()->waitForText('The content access permissions have been rebuilt.', 30000);
    $this->assertSession()->addressEquals('admin/reports/status');

    \Drupal::service('state')->resetCache();
    $window = \Drupal::service(RebuildGuard::class)->lastClosedWindow();
    $this->assertNotNull($window);
    $this->assertSame(RebuildMode::Batch, $window->mode);
    $this->assertSame(Outcome::Completed, $window->outcome);
    $this->assertNull(\Drupal::service(RebuildGuard::class)->openWindow());
    $this->assertSame(45, (int) \Drupal::service('database')->select('node_access')->countQuery()->execute()?->fetchField());

    // The status report, rendered after the batch, shows the finished window.
    $this->assertSession()->pageTextContains('Last rebuild: Completed');
  }

}
