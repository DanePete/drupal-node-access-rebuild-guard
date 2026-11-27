<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Unit;

use Drupal\node_access_rebuild_guard\InvalidationScope;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\node_access_rebuild_guard\RebuildWindow;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the window value object.
 */
#[CoversClass(RebuildWindow::class)]
#[Group('node_access_rebuild_guard')]
final class RebuildWindowTest extends UnitTestCase {

  /**
   * A database row with string values, as PDO returns them.
   *
   * @var array<string, string>
   */
  protected const ROW = [
    'id' => '7',
    'started' => '1800000000',
    'heartbeat' => '1800000300',
    'ended' => '0',
    'mode' => 'batch',
    'origin' => 'route:node.configure_rebuild_confirm',
    'participants' => '2',
    'outcome' => '',
    'protected_responses' => '41',
    'scope' => '',
    'invalidated_tags' => '0',
    'followup_due' => '0',
    'followup_done' => '0',
    'late_outcome' => '',
    'late_finish' => '0',
  ];

  /**
   * Rows are typed on the way in, empty strings becoming NULL.
   */
  public function testFromRow(): void {
    $window = RebuildWindow::fromRow(self::ROW);
    $this->assertSame(7, $window->id);
    $this->assertSame(RebuildMode::Batch, $window->mode);
    $this->assertSame(2, $window->participants);
    $this->assertNull($window->outcome);
    $this->assertNull($window->scope);
    $this->assertNull($window->lateOutcome);
    $this->assertSame(41, $window->protectedResponses);
    $this->assertTrue($window->isOpen());

    $closed = RebuildWindow::fromRow((object) ([
      'ended' => '1800000400',
      'outcome' => 'failed',
      'scope' => 'rendered',
      'late_outcome' => 'completed',
    ] + self::ROW));
    $this->assertFalse($closed->isOpen());
    $this->assertSame(Outcome::Failed, $closed->outcome);
    $this->assertSame(InvalidationScope::Rendered, $closed->scope);
    $this->assertSame(Outcome::Completed, $closed->lateOutcome);
  }

  /**
   * Unknown stored values degrade to safe defaults rather than errors.
   */
  public function testUnknownValues(): void {
    $window = RebuildWindow::fromRow(['mode' => 'teleport', 'outcome' => 'exploded', 'scope' => 'galaxy'] + self::ROW);
    $this->assertSame(RebuildMode::Unwatched, $window->mode);
    $this->assertNull($window->outcome);
    $this->assertNull($window->scope);
  }

  /**
   * Staleness is measured from the last heartbeat, with the limit inclusive.
   */
  public function testIsStale(): void {
    $window = RebuildWindow::fromRow(self::ROW);
    $this->assertFalse($window->isStale(1800000300, 600));
    $this->assertFalse($window->isStale(1800000900, 600));
    $this->assertTrue($window->isStale(1800000901, 600));
    // A clock behind the heartbeat, as on another server, is not stale.
    $this->assertFalse($window->isStale(1800000000, 600));

    $closed = RebuildWindow::fromRow(['ended' => '1800000400'] + self::ROW);
    $this->assertFalse($closed->isStale(1900000000, 600), 'A closed window is never stale.');
  }

  /**
   * Duration runs to now while open and to the end once closed.
   */
  public function testDuration(): void {
    $open = RebuildWindow::fromRow(self::ROW);
    $this->assertSame(250, $open->duration(1800000250));
    $this->assertSame(0, $open->duration(1799999000), 'Never negative, even with clock skew.');
    $closed = RebuildWindow::fromRow(['ended' => '1800000400'] + self::ROW);
    $this->assertSame(400, $closed->duration(1900000000));
  }

}
