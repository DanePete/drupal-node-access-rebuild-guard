<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Unit;

use Drupal\node_access_rebuild_guard\InvalidationScope;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how outcomes combine and what each scope invalidates.
 */
#[CoversClass(Outcome::class)]
#[CoversClass(InvalidationScope::class)]
#[Group('node_access_rebuild_guard')]
final class OutcomeTest extends UnitTestCase {

  /**
   * The worse outcome wins, whichever side it is on.
   */
  #[DataProvider('worstProvider')]
  public function testWorst(Outcome $a, ?Outcome $b, Outcome $expected): void {
    $this->assertSame($expected, $a->worst($b));
    if ($b !== NULL) {
      $this->assertSame($expected, $b->worst($a));
    }
  }

  /**
   * Pairs of outcomes and the worse of each pair.
   *
   * @return array<string, array{0: \Drupal\node_access_rebuild_guard\Outcome, 1: \Drupal\node_access_rebuild_guard\Outcome|null, 2: \Drupal\node_access_rebuild_guard\Outcome}>
   *   Cases.
   */
  public static function worstProvider(): array {
    return [
      'nothing yet' => [Outcome::Completed, NULL, Outcome::Completed],
      'same' => [Outcome::Completed, Outcome::Completed, Outcome::Completed],
      'failure beats success' => [Outcome::Completed, Outcome::Failed, Outcome::Failed],
      'abandoned beats failed' => [Outcome::Failed, Outcome::Abandoned, Outcome::Abandoned],
      'released beats abandoned' => [Outcome::Abandoned, Outcome::Released, Outcome::Released],
      'released beats success' => [Outcome::Completed, Outcome::Released, Outcome::Released],
    ];
  }

  /**
   * Only a completed rebuild leaves trustworthy grants.
   */
  public function testIsSuccessful(): void {
    $this->assertTrue(Outcome::Completed->isSuccessful());
    foreach ([Outcome::Failed, Outcome::Abandoned, Outcome::Released] as $outcome) {
      $this->assertFalse($outcome->isSuccessful(), $outcome->value);
    }
  }

  /**
   * Severities are distinct and ordered.
   */
  public function testSeveritiesAreOrdered(): void {
    $severities = array_map(static fn (Outcome $o): int => $o->severity(), Outcome::cases());
    $this->assertSame([0, 1, 2, 3], $severities);
  }

  /**
   * Each scope adds exactly the catch-all tags it promises.
   */
  public function testScopeTags(): void {
    $this->assertSame([], InvalidationScope::Listings->broadTags());
    $this->assertSame(['rendered'], InvalidationScope::Rendered->broadTags());
    $this->assertSame(['rendered', 'http_response'], InvalidationScope::Responses->broadTags());
  }

}
