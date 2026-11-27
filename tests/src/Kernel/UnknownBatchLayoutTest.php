<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\GuardedNodeAccessRebuild;
use Drupal\node_access_rebuild_guard\Hook\RequirementsHooks;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\ResponseProtector;
use Drupal\Tests\node_access_rebuild_guard\Traits\InvalidatedTagsSpy;
use Drupal\Tests\node_access_rebuild_guard\Traits\MutableTime;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the guard against a core that queues its batch differently.
 *
 * If core moves the batch callbacks, they no longer reach the decorator, so
 * the guard cannot see the batch end. It must neither take that for core bug
 * 2, which would end protection before the batch had even started, nor stay
 * silent about it.
 */
#[CoversClass(GuardedNodeAccessRebuild::class)]
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class UnknownBatchLayoutTest extends GuardKernelTestBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // The guard decorates whatever class core's service has.
    $container->getDefinition(NodeAccessRebuild::class)->setClass(MovedBatchNodeAccessRebuild::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    \Drupal::service('theme_installer')->install(['stark']);
  }

  /**
   * An unrecognized batch is protected until the stale limit, and reported.
   */
  public function testUnrecognizedBatchDegradesSafely(): void {
    $this->createAcmeNodes(3);
    $rebuild = \Drupal::service(NodeAccessRebuild::class);
    $this->assertInstanceOf(GuardedNodeAccessRebuild::class, $rebuild);
    $rebuild->rebuild(TRUE);

    $window = $this->guard()->activeWindow();
    $this->assertNotNull($window, 'The window stays open rather than failing at once.');
    $this->assertSame($window->id, $this->guard()->unknownBatchLayout()['window'] ?? NULL);
    $this->assertTrue(\Drupal::service(ResponseProtector::class)->applies(User::getAnonymousUser()));
    $requirements = \Drupal::service(RequirementsHooks::class)->runtimeRequirements();
    $this->assertArrayHasKey('node_access_rebuild_guard_core', $requirements);

    // The rebuild itself is untouched.
    $this->processBatch();
    $this->assertSame(3, $this->grantRows());
    $this->assertFalse($rebuild->needsRebuild());

    // Its end is invisible to the guard, so the window lasts until the stale
    // limit, and the caches are invalidated then.
    $this->assertTrue($this->window($window->id)->isOpen());
    InvalidatedTagsSpy::$tags = [];
    MutableTime::advance(601);
    $this->guard()->maintain();
    $this->assertSame(Outcome::Abandoned, $this->window($window->id)->outcome);
    $this->assertContains('node_list', $this->invalidatedTags());
    // That rebuild may well have succeeded, so core's flag is left alone.
    $this->assertFalse($rebuild->needsRebuild());
  }

}
