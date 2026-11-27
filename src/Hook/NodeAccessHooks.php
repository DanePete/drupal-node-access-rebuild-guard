<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\node\NodeInterface;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\ResponseProtector;

/**
 * The points where output starts to depend on the grants table.
 */
class NodeAccessHooks {

  public function __construct(
    protected readonly ResponseProtector $protector,
    protected readonly RebuildGuard $guard,
    protected readonly AccountProxyInterface $currentUser,
  ) {}

  /**
   * Implements hook_query_TAG_alter() for the node_access tag.
   *
   * Every listing filtered by node access passes through here: Views, entity
   * queries with access checking, search and taxonomy listings. Core's own
   * alter of the same tag adds the grants condition; this one only makes the
   * result uncacheable while the grants are being rebuilt.
   */
  #[Hook('query_node_access_alter')]
  public function queryNodeAccessAlter(AlterableInterface $query): void {
    $account = $query->getMetaData('account');
    if (!$account instanceof AccountInterface) {
      $account = $this->currentUser;
    }
    $this->protector->protectFor($account);
  }

  /**
   * Implements hook_node_access().
   *
   * A single node's access is read from the same grants, so a node page or a
   * referenced teaser checked during the rebuild can be denied and cached as
   * a 403. The short max-age here is merged into the access result where
   * core's combining rules allow; the kill switch covers the cases where they
   * drop it.
   */
  #[Hook('node_access')]
  public function nodeAccess(NodeInterface $node, string $operation, AccountInterface $account): AccessResultInterface {
    if ($this->protector->protectFor($account)) {
      return AccessResult::neutral()->setCacheMaxAge($this->protector->renderMaxAge());
    }
    return AccessResult::neutral();
  }

  /**
   * Implements hook_node_access_records_alter().
   *
   * Grants are acquired once per node during a rebuild, which makes this the
   * natural heartbeat for an immediate rebuild running in this process.
   *
   * @param array<int, array<string, mixed>> $grants
   *   The grants for the node; left untouched.
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   */
  #[Hook('node_access_records_alter')]
  public function nodeAccessRecordsAlter(array &$grants, NodeInterface $node): void {
    if ($this->guard->holdsWindow()) {
      $this->guard->heartbeat();
    }
  }

}
