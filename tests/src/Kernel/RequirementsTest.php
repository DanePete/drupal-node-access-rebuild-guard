<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\GrantsHealth;
use Drupal\node_access_rebuild_guard\Hook\RequirementsHooks;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\Tests\node_access_rebuild_guard\Traits\MutableTime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the status report entries.
 */
#[CoversClass(RequirementsHooks::class)]
#[CoversClass(GrantsHealth::class)]
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class RequirementsTest extends GuardKernelTestBase {

  /**
   * Before any rebuild the guard just says it is watching.
   */
  public function testNoRebuildYet(): void {
    $requirements = $this->requirements();
    $this->assertSame(RequirementSeverity::OK, $requirements['node_access_rebuild_guard']['severity']);
    $this->assertSame('Watching', (string) $requirements['node_access_rebuild_guard']['value']);
    $this->assertArrayNotHasKey('node_access_rebuild_guard_records', $requirements);
  }

  /**
   * A running rebuild is a warning that says what is being protected.
   */
  public function testRunningRebuild(): void {
    $this->guard()->begin(RebuildMode::Batch, 'route:node.configure_rebuild_confirm');
    MutableTime::advance(90);
    $entry = $this->requirements()['node_access_rebuild_guard'];
    $this->assertSame(RequirementSeverity::Warning, $entry['severity']);
    $this->assertSame('Rebuild in progress', (string) $entry['value']);
    $this->assertStringContainsString('1 min 30 sec ago (Batch, from the Rebuild permissions form)', (string) $entry['description']);
  }

  /**
   * A rebuild that stopped responding is an error.
   */
  public function testStaleRebuild(): void {
    $this->guard()->begin(RebuildMode::Batch, 'cli');
    MutableTime::advance(3600);
    $entry = $this->requirements()['node_access_rebuild_guard'];
    $this->assertSame(RequirementSeverity::Error, $entry['severity']);
    $this->assertSame('Rebuild stopped responding', (string) $entry['value']);
    $this->assertStringContainsString('no progress for 1 hour', (string) $entry['description']);
  }

  /**
   * A completed rebuild is reported as such.
   */
  public function testCompletedRebuild(): void {
    $guard = $this->guard();
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Completed);
    $entry = $this->requirements()['node_access_rebuild_guard'];
    $this->assertSame(RequirementSeverity::OK, $entry['severity']);
    $this->assertSame('Last rebuild: Completed', (string) $entry['value']);
    $this->assertStringContainsString('A second invalidation', (string) $entry['description']);
  }

  /**
   * A failed rebuild with grants still missing is an error with a way out.
   */
  public function testFailedRebuildStillNeeded(): void {
    $guard = $this->guard();
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Failed);
    \Drupal::service(NodeAccessRebuild::class)->setNeedsRebuild(TRUE);
    $entry = $this->requirements()['node_access_rebuild_guard'];
    $this->assertSame(RequirementSeverity::Error, $entry['severity']);
    $this->assertStringContainsString('may be incomplete until permissions are', (string) $entry['description']);
    $this->assertStringContainsString('/admin/reports/status/rebuild', (string) $entry['description']);

    // Rebuilt by hand since: only a warning about the past failure remains.
    \Drupal::service(NodeAccessRebuild::class)->setNeedsRebuild(FALSE);
    $this->assertSame(RequirementSeverity::Warning, $this->requirements()['node_access_rebuild_guard']['severity']);
  }

  /**
   * An emptied grants table is detected.
   */
  public function testMissingRecords(): void {
    $this->createAcmeNodes(2);
    $this->assertArrayNotHasKey('node_access_rebuild_guard_records', $this->requirements());
    \Drupal::service('database')->truncate('node_access')->execute();
    $entry = $this->requirements()['node_access_rebuild_guard_records'];
    $this->assertSame(RequirementSeverity::Error, $entry['severity']);
    $this->assertSame('Missing', (string) $entry['value']);
  }

  /**
   * An empty table during a healthy rebuild is reported, not as an error.
   *
   * A rebuild deletes every record before it writes them back; until a batch
   * has written the first ones the table is empty. That is the rebuild doing
   * its job, so it must not fail a deploy check. Once the rebuild stops
   * reporting progress, or has ended, an empty table is an error again.
   */
  public function testEmptyTableDuringRebuild(): void {
    $this->createAcmeNodes(2);
    $guard = $this->guard();
    $id = $guard->begin(RebuildMode::Batch, 'route:node.configure_rebuild_confirm');
    \Drupal::service('database')->truncate('node_access')->execute();

    $entry = $this->requirements()['node_access_rebuild_guard_records'];
    $this->assertSame(RequirementSeverity::Info, $entry['severity']);
    $this->assertSame('Rebuilding', (string) $entry['value']);

    // Stopped responding: the records may never come back on their own.
    MutableTime::advance(3600);
    $entry = $this->requirements()['node_access_rebuild_guard_records'];
    $this->assertSame(RequirementSeverity::Error, $entry['severity']);
    $this->assertSame('Missing', (string) $entry['value']);

    // Ended without writing them back.
    $guard->finish($id, Outcome::Failed);
    $entry = $this->requirements()['node_access_rebuild_guard_records'];
    $this->assertSame(RequirementSeverity::Error, $entry['severity']);
    $this->assertSame('Missing', (string) $entry['value']);
  }

  /**
   * An empty table is not a problem when it cannot hide anything.
   */
  public function testEmptyTableWithoutContentIsFine(): void {
    // No published node.
    \Drupal::service('database')->truncate('node_access')->execute();
    $this->assertArrayNotHasKey('node_access_rebuild_guard_records', $this->requirements());
    $this->createAcmeNodes(1)[0]->setUnpublished()->save();
    \Drupal::service('database')->truncate('node_access')->execute();
    $this->assertArrayNotHasKey('node_access_rebuild_guard_records', $this->requirements());
  }

  /**
   * Core as the guard expects it raises no integration warning.
   */
  public function testCoreIntegrationIsRecognized(): void {
    $this->assertArrayNotHasKey('node_access_rebuild_guard_core', $this->requirements());
  }

  /**
   * A batch rebuild core queued unrecognizably is reported until one is not.
   */
  public function testUnknownBatchLayoutIsReported(): void {
    $this->guard()->recordUnknownBatchLayout(7);
    $requirement = $this->requirements()['node_access_rebuild_guard_core'] ?? NULL;
    $this->assertIsArray($requirement);
    $this->assertSame(RequirementSeverity::Warning, $requirement['severity']);
    $this->assertStringContainsString('does not recognize', (string) $requirement['description']);

    $this->guard()->recordKnownBatchLayout();
    $this->assertArrayNotHasKey('node_access_rebuild_guard_core', $this->requirements());
  }

  /**
   * Returns the module's runtime requirements.
   *
   * @return array<string, array<string, mixed>>
   *   Requirements.
   */
  protected function requirements(): array {
    return \Drupal::service(RequirementsHooks::class)->runtimeRequirements();
  }

}
