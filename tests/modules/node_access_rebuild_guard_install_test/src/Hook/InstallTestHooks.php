<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard_install_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;

/**
 * Makes this module a grant module, without changing who sees what.
 */
class InstallTestHooks {

  /**
   * Implements hook_node_grants().
   *
   * @return array<string, list<int>>
   *   Grants.
   */
  #[Hook('node_grants')]
  public function nodeGrants(AccountInterface $account, string $operation): array {
    return ['northwind' => [1]];
  }

}
