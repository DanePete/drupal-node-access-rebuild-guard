<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * How a rebuild window, or one rebuild taking part in it, ended.
 */
enum Outcome: string {

  // Every node got its grants back.
  case Completed = 'completed';

  // The rebuild threw, the batch reported failure, or the process died.
  case Failed = 'failed';

  // Nothing touched the window for longer than the stale limit.
  case Abandoned = 'abandoned';

  // An administrator ended the window by hand.
  case Released = 'released';

  /**
   * Returns how bad the outcome is, so overlapping rebuilds report the worst.
   */
  public function severity(): int {
    return match ($this) {
      self::Completed => 0,
      self::Failed => 1,
      self::Abandoned => 2,
      self::Released => 3,
    };
  }

  /**
   * Returns the worse of this outcome and another.
   */
  public function worst(?Outcome $other): self {
    if ($other === NULL || $this->severity() >= $other->severity()) {
      return $this;
    }
    return $other;
  }

  /**
   * Whether the grants table can be trusted after this outcome.
   */
  public function isSuccessful(): bool {
    return $this === self::Completed;
  }

  /**
   * Returns a human-readable label.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Completed => new TranslatableMarkup('Completed'),
      self::Failed => new TranslatableMarkup('Failed'),
      self::Abandoned => new TranslatableMarkup('Abandoned'),
      self::Released => new TranslatableMarkup('Released by an administrator'),
    };
  }

}
