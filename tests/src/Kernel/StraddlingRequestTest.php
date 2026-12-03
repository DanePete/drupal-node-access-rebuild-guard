<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Kernel;

use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\NodeAccessControlHandlerInterface;
use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\Tests\node_access_rebuild_guard\Traits\MutableTime;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests output stored by a request that spanned a whole short rebuild.
 *
 * Such a request read "no window" before the grants were deleted, so nothing
 * protected it; it checked access against the half-written grants table and
 * stored what it rendered after the window's invalidation. Only the second
 * invalidation can remove that entry.
 */
#[CoversClass(RebuildGuard::class)]
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class StraddlingRequestTest extends GuardKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'link',
    'menu_link_content',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Installing a theme rebuilds the container, so it happens before any
    // test holds a service.
    \Drupal::service('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    $this->installEntitySchema('menu_link_content');
    \Drupal::service('router.builder')->rebuild();
  }

  /**
   * A menu rendered from the half-written grants is invalidated the 2nd time.
   *
   * Core checks a menu link to a node through the node's access, which reads
   * the grants table but carries no list tag: the menu is cached under its
   * menu's tag and "rendered". So the second invalidation has to reach the
   * broad tags too, or the main navigation stays without the link until the
   * next full cache clear.
   */
  public function testMenuStoredBySpanningRequestIsInvalidated(): void {
    [$node] = $this->createAcmeNodes(1);
    MenuLinkContent::create([
      'title' => 'Acme news',
      'link' => ['uri' => 'entity:node/' . $node->id()],
      'menu_name' => 'main',
    ])->save();
    $this->assertStringContainsString('Acme news', $this->renderMainMenu());

    // A short immediate rebuild: the window opens and closes at START, so
    // the second invalidation is due at START + 120.
    \Drupal::service(NodeAccessRebuild::class)->rebuild();
    $this->assertSame(self::START + 120, $this->guard()->followupDue());

    // The spanning request: it checks access while the grants are deleted,
    // unprotected, and its render cache write lands after the close.
    $access_handler = \Drupal::entityTypeManager()->getAccessControlHandler('node');
    $this->assertInstanceOf(NodeAccessControlHandlerInterface::class, $access_handler);
    \Drupal::database()->truncate('node_access')->execute();
    $access_handler->resetCache();
    $this->assertStringNotContainsString('Acme news', $this->renderMainMenu());
    \Drupal::service('node.grant_storage')->write($node, $access_handler->acquireGrants($node));
    $access_handler->resetCache();
    $this->assertStringNotContainsString('Acme news', $this->renderMainMenu(), 'The grants are back, but the menu without the link is cached.');

    MutableTime::advance(121);
    $this->guard()->maintain();
    $this->assertNull($this->guard()->followupDue());
    $this->assertStringContainsString('Acme news', $this->renderMainMenu(), 'The second invalidation removed the menu the spanning request stored.');
  }

  /**
   * Renders the main menu the way the menu block does, render cached.
   */
  protected function renderMainMenu(): string {
    $menu_tree = \Drupal::menuTree();
    $tree = $menu_tree->load('main', $menu_tree->getCurrentRouteMenuTreeParameters('main'));
    $tree = $menu_tree->transform($tree, [
      ['callable' => 'menu.default_tree_manipulators:checkAccess'],
      ['callable' => 'menu.default_tree_manipulators:generateIndexAndSort'],
    ]);
    $build = [
      '#cache' => ['keys' => ['node_access_rebuild_guard_test', 'main_menu']],
      'menu' => $menu_tree->build($tree),
    ];
    return (string) \Drupal::service('renderer')->renderInIsolation($build);
  }

}
