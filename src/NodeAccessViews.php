<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\views\Plugin\views\query\Sql;
use Drupal\views\ViewExecutable;
use Drupal\views\ViewsData;

/**
 * Knows which views are filtered by node access.
 *
 * Views is optional, so its data service is injected only when it exists.
 */
class NodeAccessViews {

  /**
   * How many views to load at a time.
   */
  protected const CHUNK = 50;

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ModuleHandlerInterface $moduleHandler,
    protected readonly ?ViewsData $viewsData = NULL,
  ) {}

  /**
   * Whether an executing view's query will be filtered by node access.
   *
   * The SQL query plugin only adds the access tag when it executes, after
   * hook_views_pre_execute(), so this makes the same decision from the Views
   * data of the base table, as the plugin will.
   */
  public function usesNodeAccess(ViewExecutable $view): bool {
    $query = $view->getQuery();
    if (!$query instanceof Sql || !empty($query->options['disable_sql_rewrite'])) {
      return FALSE;
    }
    return $this->baseTableUsesNodeAccess((string) $view->storage->get('base_table'));
  }

  /**
   * Returns the config tags of every enabled view filtered by node access.
   *
   * Node listings already carry node_list, but a view whose base table only
   * borrows the node_access query tag may not, so its own tag is added too.
   *
   * @return list<string>
   *   Cache tags.
   */
  public function cacheTags(): array {
    if ($this->viewsData === NULL || !$this->moduleHandler->moduleExists('views')) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('view');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', TRUE)
      ->execute();
    $tags = [];
    // In chunks, so a site with hundreds of views never holds them all.
    foreach (array_chunk($ids, self::CHUNK) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $view) {
        if ($this->baseTableUsesNodeAccess((string) $view->get('base_table'))) {
          $tags = Cache::mergeTags($tags, array_values($view->getCacheTagsToInvalidate()));
        }
      }
      $storage->resetCache($chunk);
    }
    return $tags;
  }

  /**
   * Whether queries on a Views base table carry the node_access tag.
   */
  protected function baseTableUsesNodeAccess(string $base_table): bool {
    if ($this->viewsData === NULL) {
      return FALSE;
    }
    $data = $this->viewsData->get($base_table);
    return ($data['table']['base']['access query tag'] ?? NULL) === 'node_access';
  }

}
