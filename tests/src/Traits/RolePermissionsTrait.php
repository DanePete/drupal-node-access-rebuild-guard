<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Traits;

use Drupal\user\Entity\Role;

/**
 * Grants permissions to a role.
 *
 * The user_role_grant_permissions() function is deprecated from Drupal 11.5.
 */
trait RolePermissionsTrait {

  /**
   * Grants permissions to an existing role.
   *
   * @param string $role_id
   *   The role ID.
   * @param list<string> $permissions
   *   The permissions.
   */
  protected function grantRolePermissions(string $role_id, array $permissions): void {
    $role = Role::load($role_id);
    $this->assertNotNull($role, "Role $role_id exists.");
    foreach ($permissions as $permission) {
      $role->grantPermission($permission);
    }
    $role->save();
  }

}
