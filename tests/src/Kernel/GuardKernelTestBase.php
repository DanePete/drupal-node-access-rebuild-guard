<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\RebuildWindow;
use Drupal\node_access_rebuild_guard\RebuildWindowStorage;
use Drupal\Tests\node_access_rebuild_guard\Traits\InvalidatedTagsSpy;
use Drupal\Tests\node_access_rebuild_guard\Traits\MutableTime;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Symfony\Component\Routing\Route;

/**
 * Shared set-up: nodes, a grant module and a clock the test controls.
 */
abstract class GuardKernelTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'views',
    'node_access_rebuild_guard',
    'node_access_rebuild_guard_test',
  ];

  /**
   * The time every test starts at.
   */
  protected const START = 1_800_000_000;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('datetime.time', MutableTime::class)->setPublic(TRUE);
    $container->register('node_access_rebuild_guard_test.tags_spy', InvalidatedTagsSpy::class)
      ->addTag('cache_tags_invalidator');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    MutableTime::$now = self::START;
    InvalidatedTagsSpy::$tags = [];
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('node_access_rebuild_guard', [RebuildWindowStorage::TABLE]);
    $this->installConfig(['system', 'filter', 'node', 'views', 'node_access_rebuild_guard']);
    if (\Drupal::service('module_handler')->moduleExists('node_access_rebuild_guard_test')) {
      $this->installConfig(['node_access_rebuild_guard_test']);
    }
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Basic page'])->save();
    Role::create(['id' => RoleInterface::ANONYMOUS_ID, 'label' => 'Anonymous'])
      ->grantPermission('access content')
      ->save();
    Role::create(['id' => RoleInterface::AUTHENTICATED_ID, 'label' => 'Authenticated'])
      ->grantPermission('access content')
      ->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    MutableTime::$now = NULL;
    InvalidatedTagsSpy::$tags = [];
    parent::tearDown();
  }

  /**
   * Creates published acme nodes and returns them in creation order.
   *
   * @return list<\Drupal\node\NodeInterface>
   *   The nodes.
   */
  protected function createAcmeNodes(int $count, string $prefix = 'acme-'): array {
    $nodes = [];
    for ($i = 1; $i <= $count; $i++) {
      $node = Node::create([
        'type' => 'article',
        'title' => $prefix . $i,
        'status' => NodeInterface::PUBLISHED,
      ]);
      $node->save();
      $nodes[] = $node;
    }
    return $nodes;
  }

  /**
   * Stores a cache item tagged with the given tags, to watch invalidations.
   *
   * @param string $cid
   *   The cache ID.
   * @param list<string> $tags
   *   Cache tags.
   */
  protected function plantCacheItem(string $cid, array $tags): void {
    \Drupal::service('cache.default')->set($cid, 'acme', Cache::PERMANENT, $tags);
  }

  /**
   * Whether a planted cache item is still valid.
   */
  protected function cacheItemIsValid(string $cid): bool {
    return \Drupal::service('cache.default')->get($cid) !== FALSE;
  }

  /**
   * Returns the tags invalidated since the spy was last emptied.
   *
   * @return list<string>
   *   Tags, without duplicates.
   */
  protected function invalidatedTags(): array {
    return array_values(array_unique(InvalidatedTagsSpy::$tags));
  }

  /**
   * Returns the guard.
   */
  protected function guard(): RebuildGuard {
    return \Drupal::service(RebuildGuard::class);
  }

  /**
   * Loads a window.
   */
  protected function window(int $id): RebuildWindow {
    $window = \Drupal::service(RebuildWindowStorage::class)->load($id);
    $this->assertNotNull($window, "Window $id exists.");
    return $window;
  }

  /**
   * Counts the rows of the grants table.
   */
  protected function grantRows(): int {
    return (int) \Drupal::service('database')->select('node_access')->countQuery()->execute()?->fetchField();
  }

  /**
   * Runs the queued batch in this process, as Drush does.
   */
  protected function processBatch(): void {
    // batch_process() records the page it was started from and the theme;
    // tests that call this install a theme in setUp().
    $request = \Drupal::service('request_stack')->getCurrentRequest();
    $this->assertNotNull($request);
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'system.status');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('/admin/reports/status'));
    \Drupal::service('current_route_match')->resetRouteMatch();

    $batch = &batch_get();
    $batch['progressive'] = FALSE;
    batch_process();
  }

}
