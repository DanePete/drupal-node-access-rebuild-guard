<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\node\NodeGrantDatabaseStorage;
use Drupal\node\NodeGrantDatabaseStorageInterface;

/**
 * Detects content access records that cannot be right.
 *
 * Only for status checks, Drush and cron: never on a page request.
 */
class GrantsHealth {

  public function __construct(
    protected readonly ModuleHandlerInterface $moduleHandler,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly NodeGrantDatabaseStorageInterface $grantStorage,
    protected readonly Connection $database,
  ) {}

  /**
   * Whether any module implements hook_node_grants().
   */
  public function grantModulesInstalled(): bool {
    return $this->moduleHandler->hasImplementations('node_grants');
  }

  /**
   * Whether the grants table is empty although it must not be.
   *
   * With a grant module installed, every published node gets at least the
   * default grant unless a module explicitly writes none, so published
   * content with no record at all means the table was emptied: a rebuild that
   * died right after deleting the grants, or a database import that left the
   * table out.
   */
  public function recordsMissing(): bool {
    if (!$this->grantModulesInstalled()) {
      return FALSE;
    }
    if (!$this->publishedNodeExists()) {
      return FALSE;
    }
    return !$this->anyRecordExists();
  }

  /**
   * Whether at least one published node exists.
   */
  protected function publishedNodeExists(): bool {
    $type = $this->entityTypeManager->getDefinition('node');
    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->range(0, 1);
    if ($published_key = $type->getKey('published')) {
      $query->condition($published_key, 1);
    }
    return $query->execute() !== [];
  }

  /**
   * Whether the grant storage holds any record.
   */
  protected function anyRecordExists(): bool {
    if ($this->grantStorage instanceof NodeGrantDatabaseStorage) {
      // COUNT(*) on a large InnoDB table scans an index; one row is enough.
      $statement = $this->database->select('node_access', 'na')
        ->fields('na', ['nid'])
        ->range(0, 1)
        ->execute();
      return $statement !== NULL && $statement->fetchField() !== FALSE;
    }
    // An overridden backend may not use the node_access table at all.
    return (int) $this->grantStorage->count() > 0;
  }

}
