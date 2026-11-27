<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\EventSubscriber;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node_access_rebuild_guard\Event\RebuildFinishedEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Queues content for reindexing in search indexes that check content access.
 *
 * Search API's "Content access" processor copies a node's grants from the
 * node_access table into the index when the node is indexed. Nothing tells
 * the index when a rebuild changes those grants, so an item indexed during a
 * rebuild keeps the half-written grants, and one indexed before keeps the old
 * access, which can surface revoked content in search results. Marking the
 * items as updated lets cron reindex them in its usual batches.
 *
 * Search API is optional: none of its classes is loaded unless its index
 * entity type exists.
 */
class SearchApiReindexSubscriber implements EventSubscriberInterface {

  /**
   * The datasources whose items the "Content access" processor handles.
   */
  protected const DATASOURCES = ['entity:node', 'entity:comment'];

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'logger.channel.node_access_rebuild_guard')]
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * Marks the affected items of every content access index for reindexing.
   */
  public function onRebuildFinished(RebuildFinishedEvent $event): void {
    if (!$this->configFactory->get('node_access_rebuild_guard.settings')->get('reindex_search') || !$this->entityTypeManager->hasDefinition('search_api_index')) {
      return;
    }
    /** @var \Drupal\search_api\IndexInterface $index */
    foreach ($this->entityTypeManager->getStorage('search_api_index')->loadMultiple() as $index) {
      if (!$index->status() || $index->isReadOnly() || !$index->isValidProcessor('content_access') || !$index->hasValidTracker()) {
        continue;
      }
      $datasources = array_intersect(self::DATASOURCES, $index->getDatasourceIds());
      foreach ($datasources as $datasource_id) {
        $index->getTrackerInstance()->trackAllItemsUpdated($datasource_id);
      }
      if ($datasources !== []) {
        $this->logger->info('Content in search index @index was queued for reindexing after node access rebuild window @id.', [
          '@index' => $index->id(),
          '@id' => $event->window->id,
        ]);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [RebuildFinishedEvent::class => 'onRebuildFinished'];
  }

}
