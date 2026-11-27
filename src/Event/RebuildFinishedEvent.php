<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\Core\Cache\Cache;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildWindow;

/**
 * Dispatched when a rebuild window closes, just before caches are invalidated.
 *
 * Subscribe to this class name to invalidate extra cache tags, purge an
 * external cache or queue search reindexing. It is dispatched for every way a
 * window can end, failure included: even a half-finished rebuild has changed
 * which content each user may see.
 */
final class RebuildFinishedEvent extends Event {

  /**
   * Constructs the event.
   *
   * @param \Drupal\node_access_rebuild_guard\RebuildWindow $window
   *   The window as it was when it closed.
   * @param \Drupal\node_access_rebuild_guard\Outcome $outcome
   *   How it ended.
   * @param list<string> $cacheTags
   *   The tags about to be invalidated.
   * @param bool $late
   *   TRUE when a rebuild finished after its window had already been closed,
   *   for example a batch that resumed after it was marked abandoned.
   */
  public function __construct(
    public readonly RebuildWindow $window,
    public readonly Outcome $outcome,
    protected array $cacheTags,
    public readonly bool $late = FALSE,
  ) {}

  /**
   * Returns the tags that will be invalidated.
   *
   * @return list<string>
   *   Cache tags.
   */
  public function getCacheTags(): array {
    return $this->cacheTags;
  }

  /**
   * Adds tags to invalidate.
   *
   * @param list<string> $tags
   *   Cache tags.
   */
  public function addCacheTags(array $tags): void {
    $this->cacheTags = Cache::mergeTags($this->cacheTags, $tags);
  }

}
