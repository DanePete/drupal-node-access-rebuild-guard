<?php

/**
 * @file
 * Documents the events and services Node Access Rebuild Guard provides.
 *
 * The module defines no hooks. It dispatches two events, subscribed to by
 * class name, and offers its guard to code that rebuilds grants itself.
 */

declare(strict_types=1);

/**
 * @defgroup node_access_rebuild_guard_api Node Access Rebuild Guard API
 * @{
 * Events and services around content access rebuilds.
 *
 * @section events Events
 * \Drupal\node_access_rebuild_guard\Event\RebuildStartedEvent is dispatched
 * when a rebuild window opens, before any grant is deleted.
 *
 * \Drupal\node_access_rebuild_guard\Event\RebuildFinishedEvent is dispatched
 * when a window closes, whatever the outcome, just before the caches are
 * invalidated. Add cache tags of your own, purge an external cache that does
 * not follow Drupal's cache tags, or queue reindexing in a search backend
 * other than Search API, whose content access indexes the module already
 * queues:
 * @code
 * namespace Drupal\acme_listing\EventSubscriber;
 *
 * use Drupal\node_access_rebuild_guard\Event\RebuildFinishedEvent;
 * use Symfony\Component\EventDispatcher\EventSubscriberInterface;
 *
 * final class AcmeRebuildSubscriber implements EventSubscriberInterface {
 *
 *   public static function getSubscribedEvents(): array {
 *     return [RebuildFinishedEvent::class => 'onRebuildFinished'];
 *   }
 *
 *   public function onRebuildFinished(RebuildFinishedEvent $event): void {
 *     // A custom block listing teasers carries its own tag.
 *     $event->addCacheTags(['acme_teasers']);
 *     if (!$event->outcome->isSuccessful()) {
 *       // The grants are incomplete; tell someone.
 *     }
 *   }
 *
 * }
 * @endcode
 * An exception thrown by a subscriber is logged and does not stop the
 * invalidation.
 *
 * @section custom_rebuilds Rebuilding grants yourself
 * Every rebuild through \Drupal\node\NodeAccessRebuild is guarded. Code that
 * deletes and rewrites grants on its own, for example through the grant
 * storage, wraps that work in a window:
 * @code
 * $guard = \Drupal::service(\Drupal\node_access_rebuild_guard\RebuildGuard::class);
 * $id = $guard->begin(\Drupal\node_access_rebuild_guard\RebuildMode::Immediate, 'acme_sync');
 * try {
 *   foreach ($nids as $nid) {
 *     // Rewrite the grants of one node.
 *     $guard->heartbeat();
 *   }
 *   $guard->finish($id, \Drupal\node_access_rebuild_guard\Outcome::Completed);
 * }
 * catch (\Throwable $e) {
 *   $guard->finish($id, \Drupal\node_access_rebuild_guard\Outcome::Failed);
 *   throw $e;
 * }
 * @endcode
 * Every begin() must be matched by one finish(), from any process: a batch
 * can carry the ID to its finished callback. A window that is never finished
 * is closed as abandoned after the stale limit.
 *
 * @section raw_queries Reading grants directly
 * Code that reads {node_access} with its own queries, without the node_access
 * query tag, can keep its output out of the caches during a rebuild:
 * @code
 * \Drupal::service(\Drupal\node_access_rebuild_guard\ResponseProtector::class)
 *   ->protectFor(\Drupal::currentUser());
 * @endcode
 * @}
 */
