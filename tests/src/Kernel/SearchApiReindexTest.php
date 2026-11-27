<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Kernel;

use Drupal\node_access_rebuild_guard\EventSubscriber\SearchApiReindexSubscriber;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\IndexInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that search indexes holding content access are reindexed.
 *
 * Search API's "Content access" processor copies each node's grants into the
 * index, so a rebuild leaves the index with the grants of whenever the node
 * was last indexed. Skipped where Search API is not installed.
 */
#[CoversClass(SearchApiReindexSubscriber::class)]
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class SearchApiReindexTest extends GuardKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!\Drupal::service('extension.list.module')->exists('search_api')) {
      $this->markTestSkipped('Search API is not available.');
    }
    $this->enableModules(['search_api', 'search_api_test']);
    $this->installSchema('search_api', ['search_api_item']);
    $this->installEntitySchema('search_api_task');
    $this->installConfig(['search_api']);
    Server::create([
      'id' => 'acme_server',
      'name' => 'Acme server',
      'status' => TRUE,
      'backend' => 'search_api_test',
    ])->save();
    $this->createIndex('acme_content', TRUE);
    $this->createIndex('acme_plain', FALSE);
    $this->createAcmeNodes(3);
    foreach (['acme_content', 'acme_plain'] as $id) {
      $this->index($id)->indexItems();
      $this->assertSame(0, $this->remaining($id), "$id is fully indexed.");
    }
  }

  /**
   * A rebuild queues the content of indexes with the processor, only those.
   */
  public function testRebuildQueuesContentForReindexing(): void {
    $guard = $this->guard();
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Completed);

    $this->assertSame(3, $this->remaining('acme_content'));
    $this->assertSame(0, $this->remaining('acme_plain'), 'An index that does not store access is left alone.');
  }

  /**
   * The reindexing can be turned off.
   */
  public function testReindexingCanBeTurnedOff(): void {
    $this->config('node_access_rebuild_guard.settings')->set('reindex_search', FALSE)->save();
    $guard = $this->guard();
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Completed);
    $this->assertSame(0, $this->remaining('acme_content'));
  }

  /**
   * Creates an enabled node index on the test server.
   */
  protected function createIndex(string $id, bool $content_access): void {
    $index = Index::create([
      'id' => $id,
      'name' => $id,
      'status' => TRUE,
      'server' => 'acme_server',
      'datasource_settings' => ['entity:node' => []],
      'tracker_settings' => ['default' => []],
      // Indexed when the test says so, not at the end of the request.
      'options' => ['index_directly' => FALSE],
    ]);
    if ($content_access) {
      $index->addProcessor(\Drupal::service('search_api.plugin_helper')->createProcessorPlugin($index, 'content_access'));
    }
    $index->save();
  }

  /**
   * Loads an index.
   */
  protected function index(string $id): IndexInterface {
    $index = Index::load($id);
    $this->assertInstanceOf(IndexInterface::class, $index);
    return $index;
  }

  /**
   * Counts the items of an index that wait to be indexed.
   */
  protected function remaining(string $id): int {
    return (int) $this->index($id)->getTrackerInstance()->getRemainingItemsCount();
  }

}
