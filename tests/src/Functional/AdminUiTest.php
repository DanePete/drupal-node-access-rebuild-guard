<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Functional;

use Drupal\Component\Utility\Html;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\node_access_rebuild_guard\RebuildWindowStorage;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\WaitTerminateTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings form, the report, the release form and their access.
 */
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class AdminUiTest extends BrowserTestBase {

  use WaitTerminateTestTrait;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'help', 'block', 'node_access_rebuild_guard'];

  /**
   * Every route denies anonymous users and users without the permission.
   */
  public function testRouteAccess(): void {
    $paths = [
      'admin/config/system/node-access-rebuild-guard' => 'administer node access rebuild guard',
      'admin/reports/node-access-rebuilds' => 'access site reports',
      'admin/reports/node-access-rebuilds/release' => 'administer node access rebuild guard',
    ];
    foreach (array_keys($paths) as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    $this->drupalLogin($this->drupalCreateUser(['access administration pages']));
    foreach (array_keys($paths) as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }

    foreach ($paths as $path => $permission) {
      $this->drupalLogin($this->drupalCreateUser([$permission]));
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
    }

    // A reports reader cannot release or reconfigure.
    $this->drupalLogin($this->drupalCreateUser(['access site reports']));
    $this->drupalGet('admin/reports/node-access-rebuilds/release');
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('admin/config/system/node-access-rebuild-guard');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * The settings form saves valid values and explains invalid ones.
   */
  public function testSettingsForm(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer node access rebuild guard']));
    $this->drupalGet('admin/config/system/node-access-rebuild-guard');
    $session = $this->assertSession();
    $session->fieldValueEquals('scope', 'responses');
    $session->checkboxNotChecked('auto_repair');
    // Every field has a visible label.
    $labels = [
      'When a rebuild ends',
      'Caches to invalidate',
      'Additional cache tags',
      'Stale limit',
      'Longest request time',
      'Rebuild lost content access records on cron',
      'While a rebuild runs',
      'Reuse output for',
      'Also invalidate the caches when a rebuild starts',
    ];
    foreach ($labels as $label) {
      $session->pageTextContains($label);
    }

    $this->submitForm([
      'scope' => 'rendered',
      'extra_tags' => implode("\n", ['northwind_block', '', '  acme_teasers  ', 'northwind_block']),
      'stale_after' => '900',
      'max_request_time' => '0',
      'auto_repair' => TRUE,
    ], 'Save configuration');
    $session->pageTextContains('The configuration options have been saved.');
    $config = $this->config('node_access_rebuild_guard.settings');
    $this->assertSame('rendered', $config->get('scope'));
    $this->assertSame(['northwind_block', 'acme_teasers'], $config->get('extra_tags'));
    $this->assertSame(900, $config->get('stale_after'));
    $this->assertSame(0, $config->get('max_request_time'));
    $this->assertTrue($config->get('auto_repair'));
    $session->fieldValueEquals('extra_tags', "northwind_block\nacme_teasers");

    $this->submitForm(['extra_tags' => 'acme teasers'], 'Save configuration');
    $session->pageTextContains('is not a valid cache tag: cache tags cannot contain spaces.');
    $this->assertSame(['northwind_block', 'acme_teasers'], $this->config('node_access_rebuild_guard.settings')->get('extra_tags'));

    // The browser's own number limits are checked by the server too.
    $this->submitForm(['extra_tags' => '', 'stale_after' => '30'], 'Save configuration');
    $session->pageTextContains('must be higher than or equal to 60');
    $this->assertSame(900, $this->config('node_access_rebuild_guard.settings')->get('stale_after'));

    // Reusing output needs the scope that removes what was stored meanwhile.
    $this->submitForm(['stale_after' => '900', 'render_max_age' => '30'], 'Save configuration');
    $session->pageTextContains('Output can only be reused during a rebuild when "Listings and every cached response" is chosen');
    $this->assertSame(0, $this->config('node_access_rebuild_guard.settings')->get('render_max_age'));
    $this->submitForm(['scope' => 'responses', 'render_max_age' => '30', 'invalidate_on_start' => TRUE], 'Save configuration');
    $session->pageTextContains('The configuration options have been saved.');
    $config = $this->config('node_access_rebuild_guard.settings');
    $this->assertSame(30, $config->get('render_max_age'));
    $this->assertTrue($config->get('invalidate_on_start'));
    // The Search API option is only offered where Search API is installed.
    $session->fieldNotExists('reindex_search');
  }

  /**
   * The report lists rebuilds, and an open one can be released.
   */
  public function testReportAndRelease(): void {
    $tasks = $this->drupalPlaceBlock('local_tasks_block');
    $this->drupalPlaceBlock('local_actions_block');
    $this->drupalLogin($this->drupalCreateUser(['access site reports', 'administer node access rebuild guard']));
    $this->drupalGet('admin/reports/node-access-rebuilds');
    $this->assertSession()->pageTextContains('No content access rebuild has run since the guard was installed.');
    // The report and the settings are tabs of one another; neither is an
    // "add" action, which admin themes mark with a plus sign.
    $this->assertSession()->elementExists('css', '#block-' . Html::getId((string) $tasks->id()) . ' a[href$="/admin/config/system/node-access-rebuild-guard"]');
    $this->assertSession()->elementNotExists('css', '.action-links a');
    // Rebuilding is offered only to those who may rebuild.
    $this->assertSession()->linkNotExists('Rebuild permissions');
    $rebuilder = $this->drupalCreateUser(['access site reports', 'rebuild node access permissions']);
    $this->drupalLogin($rebuilder);
    $this->drupalGet('admin/reports/node-access-rebuilds');
    $this->assertSession()->linkByHrefExists('admin/reports/status/rebuild');
    $this->assertSession()->elementNotExists('css', '.action-links a');
    $this->drupalLogin($this->drupalCreateUser(['access site reports', 'administer node access rebuild guard']));
    $this->drupalGet('admin/reports/node-access-rebuilds/release');
    $this->assertSession()->pageTextContains('No content access rebuild is running.');
    $this->assertSession()->buttonNotExists('Release');

    $guard = \Drupal::service(RebuildGuard::class);
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Failed);
    $open = $guard->begin(RebuildMode::Batch, 'route:node.configure_rebuild_confirm');

    $this->drupalGet('admin/reports/node-access-rebuilds');
    $session = $this->assertSession();
    $session->pageTextContains('A content access rebuild is running.');
    $session->elementTextContains('css', 'table caption', 'Recent content access rebuilds, newest first.');
    $session->elementsCount('css', 'tbody tr', 2);
    $session->elementTextContains('css', 'tbody tr:nth-child(1)', 'Running');
    $session->elementTextContains('css', 'tbody tr:nth-child(1)', 'The Rebuild permissions form');
    $session->elementTextContains('css', 'tbody tr:nth-child(2)', 'Failed');
    $session->elementTextContains('css', 'tbody tr:nth-child(2)', 'Immediate');
    $session->elementTextContains('css', 'tbody tr:nth-child(2)', 'The command line');
    $this->assertSession()->elementExists('css', 'th[scope="col"]');

    $this->clickLink('Release it');
    $session->pageTextContains('Release the running content access rebuild?');
    $session->pageTextContains('Only do this when you know the rebuild has died');
    $this->submitForm([], 'Release');
    $session->pageTextContains('The rebuild was released and the caches were invalidated.');
    $session->addressEquals('admin/reports/node-access-rebuilds');
    $window = \Drupal::service(RebuildWindowStorage::class)->load($open);
    $this->assertSame(Outcome::Released, $window?->outcome);
    $session->elementTextContains('css', 'tbody tr:nth-child(1)', 'Released by an administrator');
  }

  /**
   * The status report shows the guard, and the help page explains it.
   */
  public function testStatusReportAndHelp(): void {
    // Each request's end-of-request maintenance must be over before the test
    // ages the window, or it would close the window as abandoned first.
    $this->setWaitForTerminate();
    $this->drupalLogin($this->drupalCreateUser([
      'administer site configuration',
      'access site reports',
      'access help pages',
      'administer node access rebuild guard',
    ]));
    $this->drupalGet('admin/reports/status');
    $this->assertSession()->pageTextContains('Node access rebuild guard');
    $this->assertSession()->pageTextContains('No content access rebuild has run since the guard was installed.');

    $guard = \Drupal::service(RebuildGuard::class);
    $guard->begin(RebuildMode::Batch, 'cli');
    $this->drupalGet('admin/reports/status');
    $this->assertSession()->pageTextContains('Rebuild in progress');

    // Gone quiet for an hour: an error, with the way out linked.
    \Drupal::service('database')->update(RebuildWindowStorage::TABLE)
      ->fields(['heartbeat' => \Drupal::time()->getCurrentTime() - 3600])
      ->execute();
    $this->drupalGet('admin/reports/status');
    $this->assertSession()->pageTextContains('Rebuild stopped responding');
    $this->assertSession()->linkExists('Release it now');

    $this->drupalGet('admin/help/node_access_rebuild_guard');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('grants are a cache context rather than a cache tag');
    $this->assertSession()->linkExists('Content access rebuilds');
  }

}
