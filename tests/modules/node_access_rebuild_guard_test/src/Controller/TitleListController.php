<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard_test\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Security\TrustedCallbackInterface;

/**
 * A hand-built listing, the kind a custom block or controller renders.
 *
 * It uses an access-checked entity query and a render cache key, like most
 * custom listings do, so it is cached by the render cache as well as by the
 * page caches.
 */
class TitleListController extends ControllerBase implements TrustedCallbackInterface {

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['preRender'];
  }

  /**
   * Lists the titles of the nodes the current user may see.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function build(): array {
    return [
      '#cache' => ['keys' => ['acme_titles']],
      '#pre_render' => [[static::class, 'preRender']],
    ];
  }

  /**
   * Runs the query only when the render cache misses.
   *
   * @param array<string, mixed> $element
   *   The element.
   *
   * @return array<string, mixed>
   *   The element with the list.
   */
  public static function preRender(array $element): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->sort('nid')
      ->execute();
    $items = [];
    foreach ($storage->loadMultiple($ids) as $node) {
      $items[] = $node->label();
    }
    $element['list'] = [
      '#theme' => 'item_list',
      '#items' => $items,
      '#empty' => 'acme-titles-empty',
      '#attributes' => ['class' => ['acme-titles']],
    ];
    // Merged into what the renderer already put there.
    CacheableMetadata::createFromRenderArray($element)
      ->addCacheTags(\Drupal::entityTypeManager()->getDefinition('node')->getListCacheTags())
      ->addCacheContexts(['user.node_grants:view'])
      ->applyTo($element);
    return $element;
  }

}
