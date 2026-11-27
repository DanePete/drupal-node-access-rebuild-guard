<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * How much cached output is thrown away when a rebuild window ends.
 *
 * Grants are a cache context, not a cache tag, so nothing in core can target
 * exactly the output that depended on them. Every scope invalidates the node
 * list tags, cached 4xx responses and the Views that filter by node access;
 * the wider scopes add the tags that every HTML render, or every response,
 * carries.
 */
enum InvalidationScope: string {

  case Listings = 'listings';

  case Rendered = 'rendered';

  case Responses = 'responses';

  /**
   * Returns the catch-all tags this scope adds to the listing tags.
   *
   * @return list<string>
   *   Cache tags.
   */
  public function broadTags(): array {
    return match ($this) {
      self::Listings => [],
      // Every render cache item and every HTML response carries 'rendered'.
      self::Rendered => ['rendered'],
      // Every cacheable response, JSON:API and REST included, carries
      // 'http_response'.
      self::Responses => ['rendered', 'http_response'],
    };
  }

  /**
   * Returns a human-readable label.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Listings => new TranslatableMarkup('Content listings only'),
      self::Rendered => new TranslatableMarkup('Listings and all rendered HTML'),
      self::Responses => new TranslatableMarkup('Listings and every cached response'),
    };
  }

}
