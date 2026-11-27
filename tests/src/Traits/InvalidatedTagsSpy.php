<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Traits;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;

/**
 * Records every cache tag invalidated, across container rebuilds.
 *
 * Kernel tests keep their cache bins in memory, and a module install or
 * uninstall replaces them, so a planted cache item disappears whether or not
 * anything invalidated it. The invalidator is what proves that something did.
 */
class InvalidatedTagsSpy implements CacheTagsInvalidatorInterface {

  /**
   * Tags in the order they were invalidated, duplicates included.
   *
   * @var list<string>
   */
  public static array $tags = [];

  /**
   * {@inheritdoc}
   */
  public function invalidateTags(array $tags): void {
    foreach ($tags as $tag) {
      static::$tags[] = (string) $tag;
    }
  }

}
