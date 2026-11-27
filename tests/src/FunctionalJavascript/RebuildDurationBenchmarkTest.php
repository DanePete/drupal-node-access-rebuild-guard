<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\Tests\node_access_rebuild_guard\Traits\RolePermissionsTrait;
use Drupal\user\RoleInterface;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Measures how long a rebuild takes from the form and from Drush.
 *
 * The length of a rebuild is how long a site renders node access output for
 * every request, so administrators need it to choose when and how to
 * rebuild. Skipped unless NODE_ACCESS_REBUILD_GUARD_BENCHMARK names a results
 * file; the results are written next to it, with "-durations" added.
 * NODE_ACCESS_REBUILD_GUARD_BENCHMARK_NODES sets the node count (10,000).
 */
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class RebuildDurationBenchmarkTest extends WebDriverTestBase {

  use DrushTestTrait;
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
    'node_access_rebuild_guard_test',
    'node_access_rebuild_guard',
  ];

  /**
   * Measurements so far, written out after each one.
   *
   * @var array<string, mixed>
   */
  protected array $results = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!getenv('NODE_ACCESS_REBUILD_GUARD_BENCHMARK')) {
      $this->markTestSkipped('Set NODE_ACCESS_REBUILD_GUARD_BENCHMARK to a results file to measure rebuild durations.');
    }
    parent::setUp();
  }

  /**
   * The browser batch, a Drush immediate rebuild and a Drush batch.
   */
  public function testDurations(): void {
    $nodes = (int) (getenv('NODE_ACCESS_REBUILD_GUARD_BENCHMARK_NODES') ?: 10000);
    $this->drupalCreateContentType(['type' => 'article']);
    $this->grantRolePermissions(RoleInterface::ANONYMOUS_ID, ['access content']);
    $start = hrtime(TRUE);
    for ($i = 1; $i <= $nodes; $i++) {
      $this->drupalCreateNode(['type' => 'article', 'title' => 'acme-' . $i]);
    }
    $this->record('nodes', $nodes);
    $this->record('node_creation_s', $this->since($start));
    \Drupal::service(NodeAccessRebuild::class)->setNeedsRebuild(FALSE);

    $this->drupalLogin($this->drupalCreateUser([
      'access administration pages',
      'administer site configuration',
      'access site reports',
      'rebuild node access permissions',
    ]));
    $this->drupalGet('admin/reports/status/rebuild');
    $start = hrtime(TRUE);
    $this->getSession()->getPage()->pressButton('Rebuild permissions');
    $this->assertSession()->waitForText('The content access permissions have been rebuilt.', 3600 * 1000);
    $this->record('form_batch_s', $this->since($start));
    $this->assertRebuilt($nodes);

    $start = hrtime(TRUE);
    $this->drush('node-access-rebuild-guard:rebuild');
    $this->record('drush_immediate_s', $this->since($start));
    $this->assertRebuilt($nodes);

    $start = hrtime(TRUE);
    $this->drush('node-access-rebuild-guard:rebuild', [], ['batch' => NULL]);
    $this->record('drush_batch_s', $this->since($start));
    $this->assertRebuilt($nodes);
  }

  /**
   * Asserts that the last rebuild completed and wrote every node's grants.
   */
  protected function assertRebuilt(int $nodes): void {
    \Drupal::service('state')->resetCache();
    $this->assertSame(Outcome::Completed, \Drupal::service(RebuildGuard::class)->lastClosedWindow()?->outcome);
    $this->assertSame($nodes, (int) \Drupal::service('database')->select('node_access')->countQuery()->execute()?->fetchField());
  }

  /**
   * Returns the seconds since an hrtime() reading.
   */
  protected function since(int|float $start): float {
    return round((hrtime(TRUE) - $start) / 1e9, 1);
  }

  /**
   * Records a measurement and writes all of them out.
   */
  protected function record(string $key, mixed $value): void {
    $this->results[$key] = $value;
    $file = preg_replace('/(\.json)?$/', '-durations.json', (string) getenv('NODE_ACCESS_REBUILD_GUARD_BENCHMARK'), 1);
    file_put_contents((string) $file, json_encode($this->results, JSON_PRETTY_PRINT) . "\n");
  }

}
