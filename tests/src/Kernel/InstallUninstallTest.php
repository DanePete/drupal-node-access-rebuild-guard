<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Kernel;

use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\GrantsRepair;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\node_access_rebuild_guard\RebuildWindowStorage;
use Drupal\Tests\node_access_rebuild_guard\Traits\InvalidatedTagsSpy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests install defaults and that uninstalling leaves nothing behind.
 */
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class InstallUninstallTest extends GuardKernelTestBase {

  /**
   * The shipped defaults are valid and as documented.
   */
  public function testDefaults(): void {
    $config = $this->config('node_access_rebuild_guard.settings');
    $this->assertSame('responses', $config->get('scope'));
    $this->assertSame([], $config->get('extra_tags'));
    $this->assertSame(600, $config->get('stale_after'));
    $this->assertSame(120, $config->get('max_request_time'));
    $this->assertFalse($config->get('auto_repair'));
    $this->assertSame(0, $config->get('render_max_age'));
    $this->assertFalse($config->get('invalidate_on_start'));
    $this->assertTrue($config->get('reindex_search'));
    $violations = \Drupal::service('config.typed')->createFromNameAndData('node_access_rebuild_guard.settings', $config->getRawData())->validate();
    $this->assertCount(0, $violations);
  }

  /**
   * Out-of-range and malformed values are rejected by the schema.
   */
  public function testValidation(): void {
    $typed = \Drupal::service('config.typed');
    $valid = $this->config('node_access_rebuild_guard.settings')->getRawData();
    $cases = [
      'scope' => ['everything', 'The value you selected is not a valid choice.'],
      'stale_after' => [59, 'This value should be between 60 and 86400.'],
      'max_request_time' => [3601, 'This value should be between 0 and 3600.'],
      'extra_tags' => [['acme listing'], '"acme listing" is not a valid cache tag: cache tags cannot contain spaces.'],
      'render_max_age' => [301, 'This value should be between 0 and 300.'],
      'invalidate_on_start' => ['yes', 'This value should be of the correct primitive type.'],
    ];
    foreach ($cases as $key => [$value, $message]) {
      $violations = $typed->createFromNameAndData('node_access_rebuild_guard.settings', [$key => $value] + $valid)->validate();
      $this->assertGreaterThan(0, $violations->count(), $key);
      $this->assertSame($message, html_entity_decode(strip_tags((string) $violations->get(0)->getMessage())), $key);
    }
  }

  /**
   * Uninstalling removes the table, the State keys and the configuration.
   */
  public function testUninstall(): void {
    $guard = $this->guard();
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Completed);
    $guard->begin(RebuildMode::Batch, 'cli');
    $state = \Drupal::service('state');
    $state->set(GrantsRepair::STATE, ['attempts' => 1, 'last' => self::START]);
    $state->set(RebuildGuard::STATE_FOLLOWUP, ['id' => 1, 'due' => self::START + 60, 'tags' => ['node_list']]);
    $state->set(RebuildGuard::STATE_LAYOUT, ['since' => self::START, 'window' => 1]);
    $this->assertNotNull($state->get(RebuildGuard::STATE_WINDOW));
    $this->plantCacheItem('listing', ['node_list']);
    $this->assertFalse(\Drupal::service(NodeAccessRebuild::class)->needsRebuild());
    InvalidatedTagsSpy::$tags = [];

    \Drupal::service('module_installer')->uninstall(['node_access_rebuild_guard']);

    // The open window was released, so what it protected was invalidated by
    // tag, which a CDN purged by tag needs (emptying the bins, as uninstalling
    // does, sends no tag), and the records it was rebuilding are flagged.
    $this->assertFalse($this->cacheItemIsValid('listing'));
    $this->assertContains('node_list', $this->invalidatedTags());
    \Drupal::service('state')->resetCache();
    $this->assertTrue(\Drupal::service(NodeAccessRebuild::class)->needsRebuild());
    $this->assertFalse(\Drupal::service('database')->schema()->tableExists(RebuildWindowStorage::TABLE));
    $state = \Drupal::service('state');
    $state->resetCache();
    $this->assertNull($state->get(RebuildGuard::STATE_WINDOW));
    $this->assertNull($state->get(RebuildGuard::STATE_FOLLOWUP));
    $this->assertNull($state->get(RebuildGuard::STATE_LAYOUT));
    $this->assertNull($state->get(GrantsRepair::STATE));
    $this->assertTrue($this->config('node_access_rebuild_guard.settings')->isNew());
    $this->assertFalse(\Drupal::hasService(RebuildGuard::class));
  }

}
