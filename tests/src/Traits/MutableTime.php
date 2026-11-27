<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Traits;

use Drupal\Component\Datetime\TimeInterface;

/**
 * A clock the tests move by hand, so staleness never needs a real wait.
 *
 * The time lives in a static property so it survives container rebuilds.
 */
final class MutableTime implements TimeInterface {

  /**
   * The current Unix time, or NULL for the real clock.
   */
  public static ?int $now = NULL;

  /**
   * Moves the clock forward.
   */
  public static function advance(int $seconds): void {
    self::$now = (self::$now ?? time()) + $seconds;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestTime(): int {
    return self::$now ?? time();
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestMicroTime(): float {
    return (float) $this->getRequestTime();
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime(): int {
    return self::$now ?? time();
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentMicroTime(): float {
    return (float) $this->getCurrentTime();
  }

}
