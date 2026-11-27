<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Kernel;

use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\GrantsRepair;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\node_access_rebuild_guard_test\Hook\GrantsHooks;
use Drupal\Tests\node_access_rebuild_guard\Traits\MutableTime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the optional automatic repair of lost grants.
 */
#[CoversClass(GrantsRepair::class)]
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class GrantsRepairTest extends GuardKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createAcmeNodes(4);
    \Drupal::service(NodeAccessRebuild::class)->setNeedsRebuild(FALSE);
  }

  /**
   * Off by default: an emptied table is reported, not touched.
   */
  public function testOffByDefault(): void {
    $this->emptyGrants();
    $this->assertSame('missing', $this->repair()->reason());
    $this->assertFalse($this->repair()->run());
    $this->assertSame(0, $this->grantRows());
  }

  /**
   * When enabled, an emptied table is rebuilt, inside a guarded window.
   */
  public function testRepairsMissingRecords(): void {
    $this->enable();
    $this->emptyGrants();
    $this->assertTrue($this->repair()->run());
    $this->assertSame(4, $this->grantRows());
    $this->assertSame(Outcome::Completed, $this->guard()->lastClosedWindow()?->outcome);
    $this->assertNull($this->repair()->reason());
    // The next run sees healthy records and resets the counter.
    $this->assertFalse($this->repair()->run());
    $this->assertSame(0, $this->repair()->attempts()['attempts']);
  }

  /**
   * A watched rebuild that failed is repaired.
   */
  public function testRepairsInterruptedRebuild(): void {
    $this->enable();
    \Drupal::service('state')->set(GrantsHooks::FAULT, ['title' => 'acme-2', 'action' => 'throw']);
    try {
      \Drupal::service(NodeAccessRebuild::class)->rebuild();
    }
    catch (\RuntimeException) {
      // The broken grant module, once.
    }
    $this->assertSame('interrupted', $this->repair()->reason());
    $this->assertTrue($this->repair()->run());
    $this->assertSame(4, $this->grantRows());
    $this->assertFalse(\Drupal::service(NodeAccessRebuild::class)->needsRebuild());
  }

  /**
   * A rebuild flagged only because a grant module was installed is left alone.
   */
  public function testLeavesPendingRebuildToAdministrator(): void {
    $this->enable();
    \Drupal::service(NodeAccessRebuild::class)->setNeedsRebuild(TRUE);
    $this->assertNull($this->repair()->reason());
    $this->assertFalse($this->repair()->run());
  }

  /**
   * A rebuild that keeps failing is tried three times, an hour apart.
   */
  public function testAttemptsAreBounded(): void {
    $this->enable();
    $this->emptyGrants();
    $rebuilds = 0;
    for ($hour = 0; $hour < 6; $hour++) {
      // The grant module fails on every node, every time.
      \Drupal::service('state')->set(GrantsHooks::FAULT, ['title' => 'acme-4', 'action' => 'throw']);
      if ($this->repair()->run()) {
        $rebuilds++;
      }
      // Within the hour nothing more happens.
      MutableTime::advance(1800);
      $this->assertFalse($this->repair()->run());
      MutableTime::advance(1800);
    }
    $this->assertSame(0, $rebuilds, 'run() reports FALSE when the rebuild threw.');
    $this->assertSame(GrantsRepair::MAX_ATTEMPTS, $this->repair()->attempts()['attempts']);
    $failed = array_filter($this->guard()->history(50), static fn ($w) => $w->outcome === Outcome::Failed);
    $this->assertCount(GrantsRepair::MAX_ATTEMPTS, $failed);
  }

  /**
   * Nothing runs while a rebuild is already underway.
   */
  public function testWaitsForRunningRebuild(): void {
    $this->enable();
    $this->guard()->begin(RebuildMode::Batch, 'cli');
    $this->emptyGrants();
    // The open window counts: the batch will put the grants back.
    $this->assertSame('missing', $this->repair()->reason());
    \Drupal::service('module_handler')->invoke('node_access_rebuild_guard', 'cron');
    $this->assertSame(0, $this->grantRows());
  }

  /**
   * Cron runs the repair from the command line.
   */
  public function testCronRunsRepair(): void {
    $this->enable();
    $this->emptyGrants();
    \Drupal::service('module_handler')->invoke('node_access_rebuild_guard', 'cron');
    $this->assertSame(4, $this->grantRows());
  }

  /**
   * Turns repair on.
   */
  protected function enable(): void {
    $this->config('node_access_rebuild_guard.settings')->set('auto_repair', TRUE)->save();
  }

  /**
   * Empties the grants table, as a bad database import does.
   */
  protected function emptyGrants(): void {
    \Drupal::service('database')->truncate('node_access')->execute();
  }

  /**
   * Returns the repair service.
   */
  protected function repair(): GrantsRepair {
    return \Drupal::service(GrantsRepair::class);
  }

}
