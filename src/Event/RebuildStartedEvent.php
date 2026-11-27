<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\Event;

use Drupal\node_access_rebuild_guard\RebuildWindow;
use Drupal\Component\EventDispatcher\Event;

/**
 * Dispatched when a rebuild window opens, before any grant is deleted.
 *
 * Subscribe to this class name. Responses that depend on node access are kept
 * out of the caches from this point until the window closes.
 */
final class RebuildStartedEvent extends Event {

  public function __construct(
    public readonly RebuildWindow $window,
  ) {}

}
