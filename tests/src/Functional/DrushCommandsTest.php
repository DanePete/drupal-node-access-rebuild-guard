<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Functional;

use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\node_access_rebuild_guard\RebuildWindowStorage;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\node_access_rebuild_guard\Traits\RolePermissionsTrait;
use Drupal\user\RoleInterface;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the node-access-rebuild-guard Drush commands.
 */
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class DrushCommandsTest extends BrowserTestBase {

  use RolePermissionsTrait;

  use DrushTestTrait;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'views',
    'node_access_rebuild_guard_test',
    'node_access_rebuild_guard',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalCreateContentType(['type' => 'article']);
    $this->grantRolePermissions(RoleInterface::ANONYMOUS_ID, ['access content']);
    for ($i = 1; $i <= 25; $i++) {
      $this->drupalCreateNode(['type' => 'article', 'title' => 'acme-' . $i]);
    }
    \Drupal::service(NodeAccessRebuild::class)->setNeedsRebuild(FALSE);
  }

  /**
   * The status command reports state, as a table or JSON, with an exit code.
   */
  public function testStatus(): void {
    $status = $this->guardStatus();
    $this->assertSame('idle', $status['state']);
    $this->assertSame('no', $status['core_needs_rebuild']);
    $this->assertSame('present', $status['records']);
    $this->assertSame('none', $status['problems']);
    $this->drush('node-access-rebuild-guard:status', [], ['fail-on-problems' => NULL]);

    $this->drush('narg-status');
    $this->assertStringContainsString('Content access records', $this->getOutput());

    \Drupal::service(NodeAccessRebuild::class)->setNeedsRebuild(TRUE);
    $this->assertSame('content access permissions need to be rebuilt', $this->guardStatus()['problems']);
    $this->drush('node-access-rebuild-guard:status', [], ['fail-on-problems' => NULL, 'format' => 'json'], NULL, NULL, 1);

    \Drupal::service('database')->truncate('node_access')->execute();
    $this->assertSame('missing', $this->guardStatus()['records']);

    $guard = \Drupal::service(RebuildGuard::class);
    $id = $guard->begin(RebuildMode::Batch, 'cli');
    $status = $this->guardStatus();
    $this->assertSame('rebuilding', $status['state']);
    $this->assertSame('batch', $status['mode']);
    $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $status['started']);
    // A healthy rebuild has emptied the table on purpose: a deploy script
    // checking the site meanwhile must not fail.
    $this->assertSame('rebuilding', $status['records']);
    $this->assertSame('none', $status['problems']);
    $this->drush('node-access-rebuild-guard:status', [], ['fail-on-problems' => NULL]);

    // Once it stops reporting progress, the empty table is a problem again.
    \Drupal::service('database')->update(RebuildWindowStorage::TABLE)
      ->fields(['heartbeat' => \Drupal::time()->getCurrentTime() - 3600])
      ->condition('id', $id)
      ->execute();
    $status = $this->guardStatus();
    $this->assertSame('missing', $status['records']);
    $this->assertStringContainsString('content access records are missing', (string) $status['problems']);
    $this->drush('node-access-rebuild-guard:status', [], ['fail-on-problems' => NULL], NULL, NULL, 1);
  }

  /**
   * The rebuild command rebuilds under the guard and summarizes the window.
   */
  public function testRebuild(): void {
    $this->drush('node-access-rebuild-guard:rebuild');
    $this->assertStringContainsString('Rebuild completed', $this->getErrorOutput());
    $window = \Drupal::service(RebuildGuard::class)->lastClosedWindow();
    $this->assertSame(Outcome::Completed, $window?->outcome);
    $this->assertSame(RebuildMode::Immediate, $window->mode);
    $this->assertSame(25, $this->grantRows());

    // Nothing flagged and records present: --if-needed does nothing.
    $before = $window->id;
    $this->drush('node-access-rebuild-guard:rebuild', [], ['if-needed' => NULL]);
    $this->assertStringContainsString('do not need to be rebuilt', $this->getErrorOutput());
    $this->assertSame($before, \Drupal::service(RebuildGuard::class)->lastClosedWindow()?->id);

    // Records lost in an import: --if-needed rebuilds.
    \Drupal::service('database')->truncate('node_access')->execute();
    $this->drush('node-access-rebuild-guard:rebuild', [], ['if-needed' => NULL]);
    $this->assertSame(25, $this->grantRows());
  }

  /**
   * A rebuild that joins one still running succeeds, and says why it stays.
   *
   * A deploy script may rebuild while an administrator's batch rebuild from
   * the form is still going. The command's own rebuild writes every grant, but
   * the window stays open for the batch; that is no failure of the command.
   */
  public function testRebuildWhileAnotherIsRunning(): void {
    $id = \Drupal::service(RebuildGuard::class)->begin(RebuildMode::Batch, 'route:node.configure_rebuild_confirm');
    \Drupal::service('database')->truncate('node_access')->execute();

    $this->drush('node-access-rebuild-guard:rebuild');
    // Drush wraps the message, so only its first words are compared.
    $this->assertStringContainsString('[OK] Content access permissions were rebuilt.', $this->getErrorOutput());
    $this->assertSame(25, $this->grantRows());
    $window = \Drupal::service(RebuildWindowStorage::class)->load($id);
    $this->assertNotNull($window);
    $this->assertTrue($window->isOpen(), 'The window waits for the batch.');
    $this->assertSame(1, $window->participants);
  }

  /**
   * A batch rebuild that joins one still running succeeds as well.
   */
  public function testBatchRebuildWhileAnotherIsRunning(): void {
    $id = \Drupal::service(RebuildGuard::class)->begin(RebuildMode::Batch, 'route:node.configure_rebuild_confirm');
    \Drupal::service('database')->truncate('node_access')->execute();

    $this->drush('node-access-rebuild-guard:rebuild', [], ['batch' => NULL]);
    $this->assertStringContainsString('[OK] Content access permissions were rebuilt.', $this->getErrorOutput());
    $this->assertSame(25, $this->grantRows());
    $window = \Drupal::service(RebuildWindowStorage::class)->load($id);
    $this->assertNotNull($window);
    $this->assertTrue($window->isOpen(), 'The window waits for the other rebuild.');
    $this->assertSame(1, $window->participants);
  }

  /**
   * The batch option runs core's batch through Drush's batch runner.
   */
  public function testBatchRebuild(): void {
    $this->drush('narg-rebuild', [], ['batch' => NULL]);
    $this->assertStringContainsString('Rebuild completed', $this->getErrorOutput());
    $window = \Drupal::service(RebuildGuard::class)->lastClosedWindow();
    $this->assertSame(RebuildMode::Batch, $window?->mode);
    $this->assertSame(Outcome::Completed, $window->outcome);
    $this->assertSame(25, $this->grantRows());
    $this->assertFalse(\Drupal::service(NodeAccessRebuild::class)->needsRebuild());
  }

  /**
   * The release command ends a stuck window.
   */
  public function testRelease(): void {
    $this->drush('node-access-rebuild-guard:release', [], ['yes' => NULL]);
    $this->assertStringContainsString('No content access rebuild is running.', $this->getErrorOutput());

    $id = \Drupal::service(RebuildGuard::class)->begin(RebuildMode::Batch, 'cli');
    $this->drush('node-access-rebuild-guard:release', [], ['yes' => NULL]);
    $this->assertStringContainsString("Released rebuild window $id", $this->getErrorOutput());
    $this->assertSame(Outcome::Released, \Drupal::service(RebuildWindowStorage::class)->load($id)?->outcome);
  }

  /**
   * Runs the status command and decodes its JSON.
   *
   * @return array<string, string|int>
   *   The status fields.
   *
   * @phpstan-impure
   */
  protected function guardStatus(): array {
    $this->drush('node-access-rebuild-guard:status', [], ['format' => 'json']);
    $status = json_decode($this->getOutput(), TRUE);
    $this->assertIsArray($status);
    return $status;
  }

  /**
   * Counts the rows of the grants table.
   */
  protected function grantRows(): int {
    return (int) \Drupal::service('database')->select('node_access')->countQuery()->execute()?->fetchField();
  }

}
