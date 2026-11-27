<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Kernel;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\node\NodeAccessControlHandlerInterface;
use Drupal\node\NodeAccessRebuild;

/**
 * A core rebuild service that queues its batch somewhere else.
 *
 * Stands in for a future core release that renames the batch set and moves
 * its callbacks, so the guard can be shown not to mistake that for core bug
 * 2 and not to stop protecting early. The work itself is core's.
 */
class MovedBatchNodeAccessRebuild extends NodeAccessRebuild {

  /**
   * {@inheritdoc}
   */
  public function rebuild(bool $batch_mode = FALSE): void {
    if (!$batch_mode) {
      parent::rebuild();
      return;
    }
    $this->setNeedsRebuild(TRUE);
    $handler = $this->entityTypeManager->getAccessControlHandler('node');
    assert($handler instanceof NodeAccessControlHandlerInterface);
    $handler->deleteGrants();
    if (!BatchBuilder::isSetIdRegistered('rebuild_grants')) {
      batch_set((new BatchBuilder())
        ->addOperation([self::class, 'writeGrants'])
        ->setFinishCallback([self::class, 'finishRebuild'])
        ->registerSetId('rebuild_grants')
        ->toArray());
    }
  }

  /**
   * Batch operation: writes the grants of every node at once.
   *
   * @param array<mixed> $context
   *   The batch context.
   */
  public static function writeGrants(array &$context): void {
    $entity_type_manager = \Drupal::entityTypeManager();
    $handler = $entity_type_manager->getAccessControlHandler('node');
    assert($handler instanceof NodeAccessControlHandlerInterface);
    /** @var \Drupal\node\NodeInterface $node */
    foreach ($entity_type_manager->getStorage('node')->loadMultiple() as $node) {
      \Drupal::service('node.grant_storage')->write($node, $handler->acquireGrants($node));
    }
  }

  /**
   * Batch finished callback.
   */
  public static function finishRebuild(bool $success): void {
    if ($success) {
      \Drupal::state()->delete(self::STATE_KEY);
    }
  }

}
