<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Kernel;

use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\node_access_rebuild_guard\ResponseProtector;
use Drupal\Tests\node_access_rebuild_guard\Traits\InvalidatedTagsSpy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Routing\Route;

/**
 * Tests the guard with grant modules it knows nothing about.
 *
 * Core's own node_access_test module, which grants per author and per realm
 * group, alone and together with a second grant module: the guard only ever
 * relies on hook_node_grants() being implemented, never on what it returns.
 */
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class OtherGrantModulesTest extends GuardKernelTestBase {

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
    'node_access_test',
    'node_access_rebuild_guard',
  ];

  /**
   * Core's test grant module, rebuilt immediately and in batches.
   */
  public function testCoreGrantModule(): void {
    $this->createAcmeNodes(25);
    $rebuild = \Drupal::service(NodeAccessRebuild::class);
    $rebuild->rebuild();
    $rows = $this->grantRows();
    // node_access_test writes several records per node.
    $this->assertGreaterThan(25, $rows);
    $this->assertSame(Outcome::Completed, $this->guard()->lastClosedWindow()?->outcome);

    $rebuild->rebuild(TRUE);
    $this->assertSame(0, $this->grantRows());
    $this->assertTrue(\Drupal::service(ResponseProtector::class)->applies(new AnonymousUserSession()));
    $batch = &batch_get();
    $batch['progressive'] = FALSE;
    \Drupal::service('theme_installer')->install(['stark']);
    $request = \Drupal::service('request_stack')->getCurrentRequest();
    $this->assertNotNull($request);
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'system.status');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('/admin/reports/status'));
    \Drupal::service('current_route_match')->resetRouteMatch();
    batch_process();

    $this->assertSame($rows, $this->grantRows());
    $last = $this->guard()->lastClosedWindow();
    $this->assertSame(RebuildMode::Batch, $last?->mode);
    $this->assertSame(Outcome::Completed, $last->outcome);
  }

  /**
   * Two grant modules at once share one window per rebuild.
   */
  public function testTwoGrantModules(): void {
    \Drupal::service('module_installer')->install(['node_access_rebuild_guard_test']);
    $this->createAcmeNodes(10);
    \Drupal::service(NodeAccessRebuild::class)->rebuild();
    $window = $this->guard()->lastClosedWindow();
    $this->assertSame(Outcome::Completed, $window?->outcome);
    $this->assertCount(1, array_filter($this->guard()->history(50), static fn ($w) => $w->mode === RebuildMode::Immediate));
    // Records from both modules are there.
    $realms = (array) \Drupal::service('database')->select('node_access', 'na')
      ->fields('na', ['realm'])
      ->distinct()
      ->execute()?->fetchCol();
    $this->assertContains('acme_public', $realms);
    $this->assertContains('node_access_test', $realms);
  }

  /**
   * Uninstalling one of two grant modules flags the rebuild core forgets.
   *
   * Content that only the removed module granted is hidden from everyone
   * until the grants are rebuilt, and core 11.4 does not notice. The guard
   * flags the rebuild, as core means to, rather than running it: with grant
   * modules left it can take long, so it is the administrator's call.
   */
  public function testUninstallingOneOfTwoGrantModules(): void {
    \Drupal::service('module_installer')->install(['node_access_rebuild_guard_test']);
    $this->createAcmeNodes(4);
    \Drupal::service(NodeAccessRebuild::class)->rebuild();
    $rows = $this->grantRows();
    InvalidatedTagsSpy::$tags = [];

    \Drupal::service('module_installer')->uninstall(['node_access_rebuild_guard_test']);

    $rebuild = \Drupal::service(NodeAccessRebuild::class);
    $this->assertTrue($rebuild->needsRebuild());
    $this->assertSame($rows, $this->grantRows(), 'Nothing was rebuilt yet.');
    $last = $this->guard()->lastClosedWindow();
    $this->assertSame(RebuildMode::Uninstall, $last?->mode);
    $this->assertSame('uninstall:node_access_rebuild_guard_test', $last->origin);
    $this->assertContains('node_list', array_unique(InvalidatedTagsSpy::$tags));

    $rebuild->rebuild();
    $this->assertFalse($rebuild->needsRebuild());
    $realms = (array) \Drupal::service('database')->select('node_access', 'na')
      ->fields('na', ['realm'])
      ->distinct()
      ->execute()?->fetchCol();
    $this->assertNotContains('acme_public', $realms);
    $this->assertContains('node_access_test', $realms);
  }

}
