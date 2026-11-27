<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\Hook;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Module lifecycle hooks.
 */
class ModuleHooks {

  /**
   * Grant modules on their way out in this process.
   *
   * Static, because the container, and with it this object, is rebuilt
   * between hook_module_preuninstall() and hook_modules_uninstalled().
   *
   * @var list<string>
   */
  protected static array $leavingGrantModules = [];

  public function __construct(
    protected readonly RebuildGuard $guard,
    protected readonly ModuleHandlerInterface $moduleHandler,
    protected readonly NodeAccessRebuild $nodeAccessRebuild,
    #[Autowire(service: 'logger.channel.node_access_rebuild_guard')]
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * Implements hook_module_preuninstall().
   *
   * Protection ends with this module: if a rebuild is still running, release
   * its window now, while the services are still there, so that the caches it
   * kept clean are invalidated rather than trusted. For any other module,
   * remember whether it grants node access while it still can be asked.
   */
  #[Hook('module_preuninstall')]
  public function modulePreuninstall(string $module): void {
    if ($module === 'node_access_rebuild_guard') {
      if ($this->guard->openWindow() !== NULL) {
        $this->guard->release();
      }
      return;
    }
    if ($this->moduleHandler->hasImplementations('node_grants', $module)) {
      static::$leavingGrantModules[] = $module;
    }
  }

  /**
   * Implements hook_modules_uninstalled().
   *
   * Does what core's own implementation means to do, and in 11.4 cannot: it
   * asks whether the uninstalled modules grant node access after they have
   * already left the hook list, so it never learns that they did. With other
   * grant modules left, content only the removed ones granted is now hidden
   * from everyone until a rebuild, so the rebuild is flagged; with none left,
   * the rebuild is quick and runs at once.
   *
   * @param list<string> $modules
   *   The uninstalled modules.
   */
  #[Hook('modules_uninstalled')]
  public function modulesUninstalled(array $modules): void {
    $grant_modules = array_values(array_intersect(static::$leavingGrantModules, $modules));
    static::$leavingGrantModules = array_values(array_diff(static::$leavingGrantModules, $modules));
    if ($grant_modules === []) {
      return;
    }
    $this->guard->recordGrantModulesUninstalled($grant_modules);
    if ($this->moduleHandler->hasImplementations('node_grants')) {
      $this->nodeAccessRebuild->setNeedsRebuild(TRUE);
      $this->logger->warning('Grant modules were uninstalled (@modules). Content that only they granted access to is hidden until content access permissions are rebuilt.', [
        '@modules' => implode(', ', $grant_modules),
      ]);
    }
    else {
      // Only the default grant is written; should core already have rebuilt,
      // this repeats a step that takes milliseconds.
      $this->nodeAccessRebuild->rebuild();
    }
  }

}
