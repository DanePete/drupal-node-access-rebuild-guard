<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard;

/**
 * One rebuild window: from the moment grants were deleted until they were back.
 *
 * Several rebuilds that overlap share one window, counted as participants, so
 * the window only closes once the last of them is done.
 */
final class RebuildWindow {

  public function __construct(
    public readonly int $id,
    public readonly int $started,
    public readonly int $heartbeat,
    public readonly int $ended,
    public readonly RebuildMode $mode,
    public readonly string $origin,
    public readonly int $participants,
    public readonly ?Outcome $outcome,
    public readonly int $protectedResponses,
    public readonly ?InvalidationScope $scope,
    public readonly int $invalidatedTags,
    public readonly int $followupDue,
    public readonly int $followupDone,
    public readonly ?Outcome $lateOutcome,
    public readonly int $lateFinish,
  ) {}

  /**
   * Creates a window from a database row.
   *
   * @param array<string, mixed>|object $row
   *   A row of the node_access_rebuild_guard_window table.
   */
  public static function fromRow(array|object $row): self {
    $row = (array) $row;
    return new self(
      id: (int) $row['id'],
      started: (int) $row['started'],
      heartbeat: (int) $row['heartbeat'],
      ended: (int) $row['ended'],
      mode: RebuildMode::tryFrom((string) $row['mode']) ?? RebuildMode::Unwatched,
      origin: (string) $row['origin'],
      participants: (int) $row['participants'],
      outcome: Outcome::tryFrom((string) $row['outcome']),
      protectedResponses: (int) $row['protected_responses'],
      scope: InvalidationScope::tryFrom((string) $row['scope']),
      invalidatedTags: (int) $row['invalidated_tags'],
      followupDue: (int) $row['followup_due'],
      followupDone: (int) $row['followup_done'],
      lateOutcome: Outcome::tryFrom((string) $row['late_outcome']),
      lateFinish: (int) $row['late_finish'],
    );
  }

  /**
   * Whether the window is still open.
   */
  public function isOpen(): bool {
    return $this->ended === 0;
  }

  /**
   * Whether an open window has gone quiet for longer than allowed.
   *
   * A stale window is no longer protected: a rebuild that died must never
   * leave the site uncacheable for good.
   *
   * @param int $now
   *   The current Unix timestamp.
   * @param int $stale_after
   *   Seconds without a heartbeat after which the window counts as abandoned.
   */
  public function isStale(int $now, int $stale_after): bool {
    return $this->isOpen() && ($now - $this->heartbeat) > $stale_after;
  }

  /**
   * Returns how long the window lasted, or has lasted so far, in seconds.
   *
   * @param int $now
   *   The current Unix timestamp, used while the window is open.
   */
  public function duration(int $now): int {
    $end = $this->isOpen() ? $now : $this->ended;
    return max(0, $end - $this->started);
  }

}
