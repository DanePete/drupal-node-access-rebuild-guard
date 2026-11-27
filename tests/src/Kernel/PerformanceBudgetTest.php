<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\GrantsHealth;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\node_access_rebuild_guard\ResponseProtector;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Measures the performance budgets at realistic scale.
 *
 * Timing depends on the machine, so this runs only when asked to, by setting
 * NODE_ACCESS_REBUILD_GUARD_BENCHMARK to a file the results are written to,
 * ideally with SIMPLETEST_DB pointing at MySQL or MariaDB. The query-count
 * budgets, which do not depend on the machine, are enforced on every run by
 * ProtectionTest.
 *
 * @see \Drupal\Tests\node_access_rebuild_guard\Kernel\ProtectionTest::testOutsideWindowCostsNoQueries()
 */
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class PerformanceBudgetTest extends GuardKernelTestBase {

  /**
   * Nodes for the rebuild measurement.
   */
  protected const NODES = 10000;

  /**
   * Rows in the grants table for the health check measurement.
   */
  protected const GRANT_ROWS = 1000000;

  /**
   * Measured values, written out at the end.
   *
   * @var array<string, mixed>
   */
  protected array $results = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!getenv('NODE_ACCESS_REBUILD_GUARD_BENCHMARK')) {
      $this->markTestSkipped('Set NODE_ACCESS_REBUILD_GUARD_BENCHMARK to a results file to measure the performance budgets.');
    }
    parent::setUp();
    $this->record('database', \Drupal::service('database')->driver() . ' ' . \Drupal::service('database')->version());
    $this->record('php', PHP_VERSION);
  }

  /**
   * All budgets, measured in one site so they share the data.
   */
  public function testBudgets(): void {
    // Each measurement is written out as soon as it is taken, and the budgets
    // are checked at the end, so one missed budget still leaves every number.
    $this->measureHotPath();
    $this->measureRebuildOverhead();
    $this->measureClose();
    $this->measureHealthCheck();
    $this->assertLessThan(2.0, $this->results['hot_path_outside_window_us'], 'Budget: under 2 µs a check outside a rebuild.');
    $this->assertLessThan(5.0, $this->results['hot_path_inside_window_us'], 'Budget: under 5 µs a check during a rebuild.');
    $this->assertLessThan(5.0, $this->results['rebuild_overhead_percent'], 'Budget: under 5% added to a rebuild.');
    $this->assertLessThan(250, $this->results['close_ms'], 'Budget: closing a window under 250 ms.');
    $this->assertLessThan(10, $this->results['health_check_ms'], 'Budget: the records check under 10 ms.');
  }

  /**
   * Records a measurement and writes all of them out.
   */
  protected function record(string $key, mixed $value): void {
    $this->results[$key] = $value;
    file_put_contents((string) getenv('NODE_ACCESS_REBUILD_GUARD_BENCHMARK'), json_encode($this->results, JSON_PRETTY_PRINT) . "\n");
  }

  /**
   * The cost of the protection check on every node access query.
   */
  protected function measureHotPath(): void {
    $protector = \Drupal::service(ResponseProtector::class);
    $anonymous = new AnonymousUserSession();
    $protector->applies($anonymous);
    $calls = 200000;
    $start = hrtime(TRUE);
    for ($i = 0; $i < $calls; $i++) {
      $protector->applies($anonymous);
    }
    $outside = (hrtime(TRUE) - $start) / $calls / 1000;
    $this->record('hot_path_outside_window_us', round($outside, 3));

    $id = $this->guard()->begin(RebuildMode::Batch, 'cli');
    $protector->applies($anonymous);
    $start = hrtime(TRUE);
    for ($i = 0; $i < $calls; $i++) {
      $protector->applies($anonymous);
    }
    $inside = (hrtime(TRUE) - $start) / $calls / 1000;
    $this->record('hot_path_inside_window_us', round($inside, 3));
    $this->guard()->finish($id, Outcome::Completed);
  }

  /**
   * What the guard adds to an immediate rebuild of many nodes.
   */
  protected function measureRebuildOverhead(): void {
    $start = hrtime(TRUE);
    $this->createAcmeNodes(self::NODES);
    $this->record('nodes', self::NODES);
    $this->record('node_creation_s', round((hrtime(TRUE) - $start) / 1e9, 1));

    // Core's own service, undecorated, against the guarded one, alternated so
    // that warm-up favours neither.
    $core = new NodeAccessRebuild(
      \Drupal::service('state'),
      \Drupal::service('module_handler'),
      \Drupal::service('entity_type.manager'),
      \Drupal::service('node.grant_storage'),
      \Drupal::service('messenger'),
    );
    $guarded = \Drupal::service(NodeAccessRebuild::class);
    $times = ['core' => [], 'guarded' => []];
    for ($round = 0; $round < 5; $round++) {
      foreach (['core' => $core, 'guarded' => $guarded] as $name => $service) {
        $start = hrtime(TRUE);
        $service->rebuild();
        $times[$name][] = (hrtime(TRUE) - $start) / 1e9;
        $this->assertSame(self::NODES, $this->grantRows());
      }
    }
    // The fastest round of each is the least disturbed by other load on the
    // machine, so the overhead is judged on those; medians are kept as well.
    foreach ($times as $name => $seconds) {
      $this->record('rebuild_' . $name . '_s', [
        'min' => round(min($seconds), 2),
        'median' => round($this->median($seconds), 2),
      ]);
    }
    $this->record('rebuild_overhead_percent', round((min($times['guarded']) / min($times['core']) - 1) * 100, 1));
  }

  /**
   * Closing a window on a site with many content types and views.
   */
  protected function measureClose(): void {
    for ($i = 1; $i <= 50; $i++) {
      NodeType::create(['type' => 'acme_' . $i, 'name' => 'Acme ' . $i])->save();
    }
    foreach (['node_field_data' => 100, 'users_field_data' => 100] as $base_table => $count) {
      for ($i = 1; $i <= $count; $i++) {
        View::create([
          'id' => 'northwind_' . substr($base_table, 0, 4) . '_' . $i,
          'label' => 'Northwind ' . $i,
          'base_table' => $base_table,
          'display' => ['default' => ['display_plugin' => 'default', 'id' => 'default', 'display_options' => []]],
        ])->save();
      }
    }
    $times = [];
    for ($round = 0; $round < 5; $round++) {
      $guard = $this->guard();
      $id = $guard->begin(RebuildMode::Immediate, 'cli');
      $start = hrtime(TRUE);
      $guard->finish($id, Outcome::Completed);
      $times[] = (hrtime(TRUE) - $start) / 1e6;
    }
    $this->record('close_bundles', 52);
    $this->record('close_views', 200);
    $this->record('close_invalidated_tags', $this->guard()->lastClosedWindow()?->invalidatedTags);
    $this->record('close_ms', round($this->median($times), 1));
  }

  /**
   * The status report's check for an emptied grants table.
   */
  protected function measureHealthCheck(): void {
    $database = \Drupal::service('database');
    $database->truncate('node_access')->execute();
    $row = 0;
    while ($row < self::GRANT_ROWS) {
      $insert = $database->insert('node_access')->fields([
        'nid',
        'langcode',
        'fallback',
        'gid',
        'realm',
        'grant_view',
        'grant_update',
        'grant_delete',
      ]);
      for ($i = 0; $i < 1000; $i++, $row++) {
        $insert->values([$row + 1, 'en', 1, 1, 'acme_public', 1, 0, 0]);
      }
      $insert->execute();
    }
    $health = \Drupal::service(GrantsHealth::class);
    $times = [];
    for ($round = 0; $round < 5; $round++) {
      $start = hrtime(TRUE);
      $this->assertFalse($health->recordsMissing());
      $times[] = (hrtime(TRUE) - $start) / 1e6;
    }
    $count = [];
    for ($round = 0; $round < 5; $round++) {
      $start = hrtime(TRUE);
      \Drupal::service('node.grant_storage')->count();
      $count[] = (hrtime(TRUE) - $start) / 1e6;
    }
    $this->record('grant_rows', self::GRANT_ROWS);
    $this->record('health_check_ms', round($this->median($times), 2));
    $this->record('core_count_grants_ms', round($this->median($count), 2));
  }

  /**
   * Returns the median of some numbers.
   *
   * @param list<float> $values
   *   Numbers.
   */
  protected function median(array $values): float {
    sort($values);
    return $values[intdiv(count($values), 2)];
  }

}
