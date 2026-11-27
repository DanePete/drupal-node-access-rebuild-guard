<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\node_access_rebuild_guard\GrantsRepair;
use Drupal\node_access_rebuild_guard\RebuildGuard;

/**
 * Cron housekeeping.
 */
class CronHooks {

  public function __construct(
    protected readonly RebuildGuard $guard,
    protected readonly GrantsRepair $repair,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Closes stale windows on sites without traffic, and orphaned ones a
   * database import may have brought along.
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->guard->maintain();
    $this->guard->abandonStale();
    // A full rebuild can take minutes, so it never runs inside a visitor's
    // request, which is where automated cron runs.
    if ($this->isCommandLine()) {
      $this->repair->run();
    }
  }

  /**
   * Whether cron runs from the command line.
   */
  protected function isCommandLine(): bool {
    return \PHP_SAPI === 'cli';
  }

}
