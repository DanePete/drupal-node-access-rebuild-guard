<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Batch\BatchStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\State\StateInterface;
use Drupal\node\NodeAccessRebuild;
use Drupal\node\NodeGrantDatabaseStorageInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Wraps core's node access rebuild in a rebuild window.
 *
 * Core gives no signal when a rebuild ends, so this decorator supplies one for
 * both paths: an immediate rebuild ends when rebuild() returns, throws or the
 * process dies; a batch rebuild ends in batchFinished(), success or not. The
 * batch callbacks core registers ('Drupal\node\NodeAccessRebuild:batch…')
 * resolve to this service through the container, and stay valid if this
 * module is uninstalled while a batch is still running.
 *
 * It extends the core class only so it can stand in wherever that class is
 * type-hinted; all work is delegated to the decorated service. Should core
 * change how it queues the batch, the guard says so on the status report and
 * falls back to protecting until the stale limit, rather than either breaking
 * the rebuild or silently ending protection early.
 */
class GuardedNodeAccessRebuild extends NodeAccessRebuild {

  /**
   * Key under which window IDs ride along in the batch set's results.
   */
  public const RESULTS_KEY = 'node_access_rebuild_guard';

  public function __construct(
    #[AutowireDecorated]
    protected readonly NodeAccessRebuild $inner,
    protected readonly RebuildGuard $guard,
    protected readonly RouteMatchInterface $routeMatch,
    #[Autowire(service: 'logger.channel.node_access_rebuild_guard')]
    protected readonly LoggerInterface $logger,
    #[AutowireServiceClosure('batch.storage')]
    protected readonly \Closure $batchStorage,
    StateInterface $state,
    ModuleHandlerInterface $moduleHandler,
    EntityTypeManagerInterface $entityTypeManager,
    NodeGrantDatabaseStorageInterface $grantStorage,
    MessengerInterface $messenger,
  ) {
    // The parent is initialized too, so that any method core adds later and
    // this class does not override still has working dependencies.
    parent::__construct($state, $moduleHandler, $entityTypeManager, $grantStorage, $messenger);
  }

  /**
   * {@inheritdoc}
   *
   * @param mixed ...$args
   *   Arguments a later core version may add; passed on unchanged.
   */
  public function needsRebuild(mixed ...$args): bool {
    return $this->inner->needsRebuild(...$args);
  }

  /**
   * {@inheritdoc}
   *
   * @param bool $rebuild
   *   Whether the grants need a rebuild.
   * @param mixed ...$args
   *   Arguments a later core version may add; passed on unchanged.
   */
  public function setNeedsRebuild(bool $rebuild = TRUE, mixed ...$args): void {
    $this->inner->setNeedsRebuild($rebuild, ...$args);
  }

  /**
   * {@inheritdoc}
   *
   * The trailing variadic on this and the other overrides keeps the class
   * loadable if core adds optional parameters: an exact copy of today's
   * signature would be a fatal error on every page that builds this service.
   *
   * @param bool $batch_mode
   *   Whether to rebuild in a batch.
   * @param mixed ...$args
   *   Arguments a later core version may add; passed on unchanged.
   */
  public function rebuild(bool $batch_mode = FALSE, mixed ...$args): void {
    $id = $this->safely(fn (): int => $this->guard->begin($batch_mode ? RebuildMode::Batch : RebuildMode::Immediate, $this->origin()));
    if ($id === NULL) {
      // The guard is broken, the rebuild is not: let it run unguarded.
      $this->inner->rebuild($batch_mode, ...$args);
      return;
    }
    // Core queues its batch set once per process. Whether it already has is
    // what tells core bug 2 apart from a change in how core queues it.
    $registered = $batch_mode && BatchBuilder::isSetIdRegistered('rebuild');
    $settled = FALSE;
    // Neither catch nor finally runs on a fatal error, a timeout or exit(),
    // but shutdown functions do.
    drupal_register_shutdown_function(function () use (&$settled, $id): void {
      if (!$settled) {
        $settled = TRUE;
        $this->safely(fn () => $this->guard->finish($id, Outcome::Failed));
      }
    });

    try {
      $this->inner->rebuild($batch_mode, ...$args);
      $queued = $batch_mode && $this->moduleHandler->hasImplementations('node_grants');
      if ($queued && !$this->attachToQueuedBatch($id)) {
        if (!$registered) {
          // Core queued no set this class recognizes, for no reason it is
          // known to have. Leave the window open: it protects until the stale
          // limit closes it, which invalidates the caches.
          $settled = TRUE;
          $this->safely(fn () => $this->guard->recordUnknownBatchLayout($id));
          $this->logger->warning('A batch rebuild of content access permissions was queued in a way this module does not recognize, so it cannot tell when the batch ends. Responses stay protected until the stale limit, and the caches are invalidated then. Update Node Access Rebuild Guard.');
          return;
        }
        // Core bug 2: called again after its batch already ran in this
        // process, core deleted every grant, queued nothing and reported the
        // permissions as rebuilt. Rebuild them now, inside the same window.
        $this->logger->warning('A batch rebuild of content access permissions was requested after an earlier one had already run in this process. Core deleted the grants without queueing a batch to restore them, so they were rebuilt immediately instead.');
        $this->inner->rebuild(FALSE);
        $queued = FALSE;
      }
    }
    catch (\Throwable $e) {
      $settled = TRUE;
      $this->safely(fn () => $this->guard->finish($id, Outcome::Failed));
      throw $e;
    }

    $settled = TRUE;
    if ($queued) {
      // batchFinished() ends this participant.
      $this->safely(fn () => $this->guard->recordKnownBatchLayout());
      if ($registered) {
        // Core skips the second set as documented, but also clears the flag
        // while the queued batch has yet to run; if that batch fails, nothing
        // would say the grants are incomplete.
        $this->inner->setNeedsRebuild(TRUE);
      }
      return;
    }
    $this->safely(fn () => $this->guard->finish($id, Outcome::Completed));
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $context
   *   The batch context.
   * @param mixed ...$args
   *   Arguments a later core version may add; passed on unchanged.
   */
  public function batchOperation(array &$context, mixed ...$args): void {
    $ids = $context['results'][self::RESULTS_KEY] ?? [];
    $this->safely(fn () => $this->guard->heartbeat(is_array($ids) ? array_values(array_map('intval', $ids)) : []));
    $before = $context['sandbox']['current_node'] ?? NULL;
    $this->inner->batchOperation($context, ...$args);
    // Core counts the nodes when the batch starts and reports it finished
    // only once it has processed that many. A node deleted meanwhile makes
    // every later call find no node left and report the same fraction again,
    // so the batch would never end and its heartbeat would keep the window
    // open for as long as anything calls it. No node after the last one
    // processed means every node has its grants.
    if ($before !== NULL && ($context['sandbox']['current_node'] ?? NULL) === $before && ($context['finished'] ?? 1) < 1) {
      $context['finished'] = 1;
    }
  }

  /**
   * {@inheritdoc}
   *
   * The Batch API passes the set's results, the unprocessed operations and
   * the elapsed time after $success; core's method ignores them, this one
   * reads the window IDs from the results.
   *
   * @param bool $success
   *   Whether every operation of the batch completed.
   * @param mixed ...$args
   *   The batch set's results first, then whatever else the Batch API passes;
   *   all passed on unchanged.
   */
  public function batchFinished(bool $success, mixed ...$args): void {
    try {
      $this->inner->batchFinished($success, ...$args);
    }
    finally {
      $outcome = $success ? Outcome::Completed : Outcome::Failed;
      $results = $args[0] ?? [];
      $ids = is_array($results) ? ($results[self::RESULTS_KEY] ?? []) : [];
      if (is_array($ids) && $ids !== []) {
        // One entry per rebuild() call that joined this batch, so each of
        // their participants ends here.
        foreach (array_map('intval', $ids) as $id) {
          $this->safely(fn () => $this->guard->finish($id, $outcome));
        }
      }
      else {
        // Queued before this module was installed, so never watched.
        $this->safely(fn () => $this->guard->recordUnwatched($outcome, 'batch'));
      }
    }
  }

  /**
   * Runs guard bookkeeping that must never break the rebuild it watches.
   *
   * @param callable(): T $callback
   *   The bookkeeping.
   *
   * @return T|null
   *   Its result, or NULL if it failed.
   *
   * @template T
   */
  protected function safely(callable $callback): mixed {
    try {
      return $callback();
    }
    catch (\Throwable $e) {
      $this->logger->error('Node access rebuild guard bookkeeping failed; the rebuild itself carries on: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }
  }

  /**
   * Adds a window ID to the queued rebuild batch set, if there is one.
   *
   * The ID travels in the set's results, which the Batch API stores with the
   * batch and passes to the finished callback, however many requests or
   * processes the batch takes.
   */
  protected function attachToQueuedBatch(int $id): bool {
    $batch = &batch_get();
    if (!is_array($batch) || empty($batch['sets'])) {
      return FALSE;
    }
    $attached = FALSE;
    foreach ($batch['sets'] as &$set) {
      if (!empty($set['success']) || !$this->isRebuildSet($set)) {
        continue;
      }
      $set['results'][self::RESULTS_KEY][] = $id;
      $attached = TRUE;
      // One set rebuilds every node; holding more than one would only delay
      // the window's close.
      break;
    }
    unset($set);
    if ($attached && !empty($batch['progressive']) && isset($batch['id'])) {
      // batch_process() has already stored this batch, so a change to the
      // static copy alone would never reach the requests that process it.
      // While the batch is being processed, the Batch API stores it again at
      // the end of the request, with the same change.
      $storage = ($this->batchStorage)();
      if ($storage instanceof BatchStorageInterface) {
        $storage->update($batch);
      }
    }
    return $attached;
  }

  /**
   * Whether a batch set is a node access rebuild.
   *
   * @param array<string, mixed> $set
   *   A batch set.
   */
  protected function isRebuildSet(array $set): bool {
    $finished = $set['finished'] ?? NULL;
    if (!is_string($finished) || !str_ends_with($finished, ':batchFinished')) {
      return FALSE;
    }
    $class = substr($finished, 0, -strlen(':batchFinished'));
    return is_a($class, NodeAccessRebuild::class, TRUE);
  }

  /**
   * Describes where the rebuild was started, without personal data.
   */
  protected function origin(): string {
    if (\PHP_SAPI === 'cli') {
      return 'cli';
    }
    $route = $this->routeMatch->getRouteName();
    return $route !== NULL ? 'route:' . $route : 'web';
  }

}
