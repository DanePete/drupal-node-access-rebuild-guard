<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\State\StateInterface;
use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\Event\RebuildFinishedEvent;
use Drupal\node_access_rebuild_guard\Event\RebuildStartedEvent;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Tracks node access rebuild windows and cleans up the caches after them.
 *
 * A window opens just before a rebuild deletes the grants and closes when the
 * last overlapping rebuild has finished, failed, gone quiet for longer than
 * the stale limit, or been released by an administrator. While it is open,
 * ResponseProtector keeps node-access-dependent output out of the caches; when
 * it closes, the configured cache tags are invalidated, and invalidated once
 * more after the longest request time when a request could have spanned the
 * whole window.
 *
 * The table is the source of truth. State only mirrors the open window's ID,
 * because State is read from memory and so costs nothing on the hot path.
 *
 * Custom code that deletes and rewrites grants itself, rather than through
 * \Drupal\node\NodeAccessRebuild, can call begin() and finish() around its own
 * work to get the same protection.
 */
class RebuildGuard {

  /**
   * State key holding the ID of the open window, if any.
   */
  public const STATE_WINDOW = 'node_access_rebuild_guard.window';

  /**
   * State key holding the pending second invalidation, if any.
   */
  public const STATE_FOLLOWUP = 'node_access_rebuild_guard.followup';

  /**
   * State key recording that core queued a batch rebuild in an unknown way.
   */
  public const STATE_LAYOUT = 'node_access_rebuild_guard.unknown_batch_layout';

  /**
   * Lock that serializes opening, joining and closing windows.
   */
  protected const LOCK = 'node_access_rebuild_guard';

  /**
   * How many closed windows to keep for the report.
   */
  protected const HISTORY = 50;

  /**
   * Seconds between heartbeat writes from one process.
   */
  protected const HEARTBEAT_INTERVAL = 5;

  /**
   * Seconds a process may reuse a window it already loaded.
   */
  protected const RELOAD_INTERVAL = 15;

  /**
   * Participants this process holds, keyed by window ID.
   *
   * @var array<int, int>
   */
  protected array $held = [];

  /**
   * When this process last wrote a heartbeat.
   */
  protected int $lastHeartbeat = 0;

  /**
   * The flagged window, as last loaded by this process.
   */
  protected ?RebuildWindow $flagged = NULL;

  /**
   * When $flagged was loaded.
   */
  protected int $flaggedLoadedAt = 0;

  public function __construct(
    protected readonly RebuildWindowStorage $storage,
    protected readonly StateInterface $state,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly TimeInterface $time,
    #[Autowire(service: 'lock')]
    protected readonly LockBackendInterface $lock,
    protected readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected readonly CacheTagCollector $tagCollector,
    protected readonly EventDispatcherInterface $eventDispatcher,
    #[Autowire(service: 'logger.channel.node_access_rebuild_guard')]
    protected readonly LoggerInterface $logger,
    protected readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Opens a window, or joins the one already open, and returns its ID.
   *
   * Call this before any grant is deleted. Every call must be matched by one
   * call to finish() with the returned ID, from this process or another.
   *
   * @param \Drupal\node_access_rebuild_guard\RebuildMode $mode
   *   How the rebuild runs.
   * @param string $origin
   *   Where it was started from, for the report: 'cli', 'route:<name>' or a
   *   short label of your own. Never put personal data here.
   */
  public function begin(RebuildMode $mode, string $origin): int {
    $now = $this->now();
    $result = $this->withLock(function () use ($mode, $origin, $now): array {
      $superseded = [];
      foreach ($this->storage->openIds() as $open_id) {
        $open = $this->storage->load($open_id);
        if ($open === NULL) {
          continue;
        }
        if (!$open->isStale($now, $this->staleAfter())) {
          $this->storage->join($open->id, $now);
          $this->syncFlag();
          return ['id' => $open->id, 'opened' => FALSE, 'superseded' => []];
        }
        // A stale window is closed rather than joined, so its outcome says
        // that the earlier rebuild never finished.
        if ($this->storage->close($open->id, $now, Outcome::Abandoned)) {
          $superseded[] = $open->id;
        }
      }
      $id = $this->storage->open($now, $mode, $origin);
      $this->syncFlag();
      // The new window's own close invalidates everything again, unless no
      // grant module is left, as after uninstalling the last one: then its
      // close invalidates nothing and the pending pass must still run.
      if ($this->grantsMatter($mode)) {
        $this->state->delete(self::STATE_FOLLOWUP);
      }
      return ['id' => $id, 'opened' => TRUE, 'superseded' => $superseded];
    });

    $id = (int) $result['id'];
    $this->held[$id] = ($this->held[$id] ?? 0) + 1;
    $this->lastHeartbeat = $now;
    $this->flagged = NULL;

    foreach ($result['superseded'] as $superseded_id) {
      if ($window = $this->storage->load((int) $superseded_id)) {
        // No invalidation: the window opening now is about to delete the
        // grants again and invalidates when it closes.
        $this->afterClose($window, Outcome::Abandoned, invalidate: FALSE);
      }
    }

    if ($result['opened'] && ($window = $this->storage->load($id))) {
      $this->logger->info('Node access rebuild window @id opened (@mode, from @origin). Responses that depend on node access will not be cached until it closes.', [
        '@id' => $id,
        '@mode' => $mode->value,
        '@origin' => $origin,
      ]);
      $this->dispatch(new RebuildStartedEvent($window));
      if ($this->configFactory->get('node_access_rebuild_guard.settings')->get('invalidate_on_start') && $this->grantsMatter($mode)) {
        // Pages cached before the rebuild keep showing what it is about to
        // revoke until the window closes. Rendered from now on they are
        // protected, and partial grants only ever show less.
        $tags = $this->tagCollector->collect($this->tagCollector->scope());
        $this->cacheTagsInvalidator->invalidateTags($tags);
        $this->logger->info('Node access rebuild window @id: @count cache tags invalidated as it opened.', [
          '@id' => $id,
          '@count' => count($tags),
        ]);
      }
    }
    return $id;
  }

  /**
   * Ends one participant of a window.
   *
   * The window closes, and caches are invalidated, once its last participant
   * has finished. Finishing a window that is already closed still invalidates
   * the caches, because the grants changed after the earlier invalidation.
   *
   * @param int $id
   *   The ID begin() returned.
   * @param \Drupal\node_access_rebuild_guard\Outcome $outcome
   *   How this participant ended.
   */
  public function finish(int $id, Outcome $outcome): void {
    if (isset($this->held[$id]) && --$this->held[$id] <= 0) {
      unset($this->held[$id]);
    }
    $now = $this->now();
    $result = $this->withLock(function () use ($id, $outcome, $now): array {
      $window = $this->storage->load($id);
      if ($window === NULL) {
        return ['status' => 'missing'];
      }
      if (!$window->isOpen()) {
        $this->storage->recordLateFinish($id, $now, $outcome);
        return ['status' => 'late', 'window' => $this->storage->load($id)];
      }
      if ($this->storage->leave($id, $now, $outcome) > 0) {
        return ['status' => 'waiting'];
      }
      $this->storage->close($id, $now, $outcome);
      $this->syncFlag();
      return ['status' => 'closed', 'window' => $this->storage->load($id)];
    });
    $this->flagged = NULL;

    $window = $result['window'] ?? NULL;
    switch ($result['status']) {
      case 'closed':
        if ($window instanceof RebuildWindow) {
          $this->afterClose($window, $window->outcome ?? $outcome);
        }
        break;

      case 'late':
        if ($window instanceof RebuildWindow) {
          $this->logger->notice('A node access rebuild of window @id finished after the window had closed (@outcome). Caches were invalidated again.', [
            '@id' => $id,
            '@outcome' => $outcome->value,
          ]);
          $this->afterClose($window, $outcome, late: TRUE);
        }
        break;

      case 'missing':
        // The row was pruned or the table emptied, yet grants changed.
        $this->recordUnwatched($outcome, 'missing window ' . $id);
        break;
    }
  }

  /**
   * Records a rebuild that ended without having been watched from its start.
   *
   * For example a batch queued before this module was installed. The grants
   * still changed, so the caches are still invalidated.
   */
  public function recordUnwatched(Outcome $outcome, string $origin): void {
    $id = $this->storage->recordUnwatched($this->now(), $origin, $outcome);
    if ($window = $this->storage->load($id)) {
      $this->logger->notice('A node access rebuild this module had not seen start has ended (@outcome). Caches were invalidated.', [
        '@outcome' => $outcome->value,
      ]);
      $this->afterClose($window, $outcome);
    }
  }

  /**
   * Records that grant modules were uninstalled, and invalidates the caches.
   *
   * Grants from an uninstalled module stop counting at once: content only it
   * granted disappears for everyone, and with the last grant module gone,
   * content it hid appears. Core empties every Drupal cache bin at the end of
   * an uninstall, but sends no tag invalidation while doing so, so a reverse
   * proxy or CDN purged by cache tag would keep the old pages. The tags are
   * invalidated for those.
   *
   * @param list<string> $modules
   *   The uninstalled grant modules.
   */
  public function recordGrantModulesUninstalled(array $modules): void {
    $origin = 'uninstall:' . implode(',', $modules);
    $id = $this->storage->recordUnwatched($this->now(), $origin, Outcome::Completed, RebuildMode::Uninstall);
    if ($window = $this->storage->load($id)) {
      $this->logger->notice('Grant modules were uninstalled (@modules); content access changed, so the caches were invalidated.', [
        '@modules' => implode(', ', $modules),
      ]);
      $this->afterClose($window, Outcome::Completed);
    }
  }

  /**
   * Records that core queued a batch rebuild in a way this module cannot see.
   *
   * @param int $id
   *   The window left open for that rebuild.
   */
  public function recordUnknownBatchLayout(int $id): void {
    $known = $this->unknownBatchLayout();
    $this->state->set(self::STATE_LAYOUT, [
      'since' => $known['since'] ?? $this->now(),
      'window' => $id,
    ]);
  }

  /**
   * Records that core queued a batch rebuild the way this module expects.
   */
  public function recordKnownBatchLayout(): void {
    // Read from memory, so the common case writes nothing.
    if ($this->state->get(self::STATE_LAYOUT) !== NULL) {
      $this->state->delete(self::STATE_LAYOUT);
    }
  }

  /**
   * Returns when core was last seen queueing a batch rebuild unrecognizably.
   *
   * @return array{since: int, window: int}|null
   *   When it was first seen and the window it left open, or NULL.
   */
  public function unknownBatchLayout(): ?array {
    $value = $this->state->get(self::STATE_LAYOUT);
    if (!is_array($value) || !isset($value['since'])) {
      return NULL;
    }
    return ['since' => (int) $value['since'], 'window' => (int) ($value['window'] ?? 0)];
  }

  /**
   * Records that a rebuild holding a window is still working.
   *
   * @param list<int> $ids
   *   The windows to touch. Defaults to those this process holds, or else the
   *   open window.
   */
  public function heartbeat(array $ids = []): void {
    $now = $this->now();
    if ($now - $this->lastHeartbeat < self::HEARTBEAT_INTERVAL) {
      return;
    }
    if ($ids === []) {
      $ids = array_keys($this->held) ?: array_filter([$this->flaggedId()]);
    }
    foreach ($ids as $id) {
      $this->storage->touch((int) $id, $now);
    }
    $this->lastHeartbeat = $now;
    $this->flagged = NULL;
  }

  /**
   * Whether this process is running a rebuild that holds a window.
   */
  public function holdsWindow(): bool {
    return $this->held !== [];
  }

  /**
   * Returns the open window while it is protected, or NULL.
   *
   * This is on the hot path of every node access query, so it reads State
   * from memory and loads the window row at most once per reload interval.
   */
  public function activeWindow(): ?RebuildWindow {
    $window = $this->flaggedWindow();
    if ($window === NULL || !$window->isOpen() || $window->isStale($this->now(), $this->staleAfter())) {
      return NULL;
    }
    return $window;
  }

  /**
   * Returns the window State points at, loading it at most once a while.
   *
   * Shared by the hot path and the end-of-request maintenance, so a request
   * during a rebuild reads the row once.
   */
  protected function flaggedWindow(): ?RebuildWindow {
    $id = $this->flaggedId();
    if ($id === NULL) {
      return NULL;
    }
    $now = $this->now();
    if ($this->flagged === NULL || $this->flagged->id !== $id || ($now - $this->flaggedLoadedAt) > self::RELOAD_INTERVAL) {
      $this->flagged = $this->storage->load($id);
      $this->flaggedLoadedAt = $now;
    }
    return $this->flagged;
  }

  /**
   * Returns the open window even when it has gone stale, or NULL.
   */
  public function openWindow(): ?RebuildWindow {
    $ids = $this->storage->openIds();
    return $ids ? $this->storage->load(end($ids)) : NULL;
  }

  /**
   * Returns the most recently closed window, or NULL.
   */
  public function lastClosedWindow(): ?RebuildWindow {
    return $this->storage->history(1, TRUE)[0] ?? NULL;
  }

  /**
   * Returns recent windows, newest first.
   *
   * @return list<\Drupal\node_access_rebuild_guard\RebuildWindow>
   *   The windows.
   */
  public function history(int $limit = 20): array {
    return $this->storage->history($limit);
  }

  /**
   * Returns when the pending second invalidation is due, or NULL.
   */
  public function followupDue(): ?int {
    $followup = $this->state->get(self::STATE_FOLLOWUP);
    return is_array($followup) ? (int) ($followup['due'] ?? 0) : NULL;
  }

  /**
   * Whether core still flags the grants as needing a rebuild.
   */
  public function coreNeedsRebuild(): bool {
    return (bool) $this->state->get(NodeAccessRebuild::STATE_KEY, FALSE);
  }

  /**
   * Returns the configured stale limit in seconds.
   */
  public function staleAfter(): int {
    $value = (int) $this->configFactory->get('node_access_rebuild_guard.settings')->get('stale_after');
    return $value > 0 ? $value : 600;
  }

  /**
   * Closes the open window by hand and invalidates the caches.
   *
   * For a rebuild an operator knows has died, so the site does not wait out
   * the stale limit. A rebuild that is in fact still running finishes late,
   * which invalidates the caches again.
   *
   * @return \Drupal\node_access_rebuild_guard\RebuildWindow|null
   *   The released window, or NULL if none was open.
   *
   * @phpstan-impure
   */
  public function release(): ?RebuildWindow {
    $now = $this->now();
    $released = $this->withLock(function () use ($now): array {
      $released = [];
      foreach ($this->storage->openIds() as $id) {
        if ($this->storage->close($id, $now, Outcome::Released)) {
          $released[] = $id;
        }
      }
      $this->syncFlag();
      return $released;
    });
    $this->flagged = NULL;
    $last = NULL;
    foreach ($released as $id) {
      if ($window = $this->storage->load((int) $id)) {
        $this->logger->warning('Node access rebuild window @id was released by hand.', ['@id' => $id]);
        $this->afterClose($window, Outcome::Released);
        $last = $window;
      }
    }
    return $last;
  }

  /**
   * Closes windows that went stale and runs a due second invalidation.
   *
   * Runs at the end of every request and on cron. It reads State from memory
   * and touches the database only while a window is open or a pass is due.
   */
  public function maintain(): void {
    $now = $this->now();
    if ($this->flaggedId() !== NULL) {
      $window = $this->flaggedWindow();
      if ($window === NULL || !$window->isOpen()) {
        $this->withLock(fn () => $this->syncFlag());
        $this->flagged = NULL;
      }
      elseif ($window->isStale($now, $this->staleAfter())) {
        $this->abandon($window->id);
      }
    }

    $followup = $this->state->get(self::STATE_FOLLOWUP);
    if (is_array($followup) && $now >= (int) ($followup['due'] ?? 0)) {
      $this->state->delete(self::STATE_FOLLOWUP);
      // A window opened since will invalidate when it closes.
      if ($this->flaggedId() === NULL) {
        $tags = array_values(array_filter((array) ($followup['tags'] ?? []), 'is_string'));
        $this->cacheTagsInvalidator->invalidateTags($tags);
        $this->storage->recordFollowup((int) ($followup['id'] ?? 0), $now);
        $this->logger->info('Second cache invalidation after node access rebuild window @id ran (@count tags).', [
          '@id' => (int) ($followup['id'] ?? 0),
          '@count' => count($tags),
        ]);
      }
    }
  }

  /**
   * Closes every open window that went stale, flagged or not.
   *
   * Cron runs this so a window orphaned by a database import is closed too.
   */
  public function abandonStale(): void {
    $now = $this->now();
    foreach ($this->storage->openIds() as $id) {
      $window = $this->storage->load($id);
      if ($window !== NULL && $window->isStale($now, $this->staleAfter())) {
        $this->abandon($id);
      }
    }
  }

  /**
   * Closes one window as abandoned if it is still open and stale.
   */
  protected function abandon(int $id): void {
    $now = $this->now();
    $closed = $this->withLock(function () use ($id, $now): bool {
      $window = $this->storage->load($id);
      if ($window === NULL || !$window->isStale($now, $this->staleAfter())) {
        return FALSE;
      }
      $closed = $this->storage->close($id, $now, Outcome::Abandoned);
      $this->syncFlag();
      return $closed;
    });
    $this->flagged = NULL;
    if ($closed && ($window = $this->storage->load($id))) {
      $this->logger->warning('Node access rebuild window @id was abandoned: nothing reported progress for @seconds seconds. Caching resumed; the content access records may be incomplete until permissions are rebuilt.', [
        '@id' => $id,
        '@seconds' => $now - $window->heartbeat,
      ]);
      $this->afterClose($window, Outcome::Abandoned);
    }
  }

  /**
   * Invalidates the caches and records the result once a window has closed.
   */
  protected function afterClose(RebuildWindow $window, Outcome $outcome, bool $late = FALSE, bool $invalidate = TRUE): void {
    $now = $this->now();
    $scope = $this->tagCollector->scope();
    // Without a grant module nothing cached depends on the grants table, so
    // only an uninstall, which changes access by itself, needs invalidating.
    $invalidate = $invalidate && $this->grantsMatter($window->mode);
    $tags = $invalidate ? $this->tagCollector->collect($scope) : [];
    $event = new RebuildFinishedEvent($window, $outcome, $tags, $late);
    $this->dispatch($event);
    $tags = $invalidate ? $event->getCacheTags() : [];
    if ($tags !== []) {
      $this->cacheTagsInvalidator->invalidateTags($tags);
    }

    if (!$late && !$outcome->isSuccessful() && ($this->unknownBatchLayout()['window'] ?? NULL) !== $window->id) {
      // Core sets this flag before deleting the grants and clears it when it
      // has written them all, but a second rebuild call can clear it early
      // (core bug 2). Whatever ended this window, the grants may be partial.
      // A window left open only because the batch could not be watched is
      // the exception: its rebuild may well have succeeded.
      $this->state->set(NodeAccessRebuild::STATE_KEY, TRUE);
    }

    $due = 0;
    $settings = $this->configFactory->get('node_access_rebuild_guard.settings');
    $max_request_time = (int) $settings->get('max_request_time');
    if ($invalidate && $max_request_time > 0) {
      // A request that read "no window" just before the grants were deleted,
      // and stored what it rendered after the invalidation above, would leave
      // a stale entry behind. Such a request started before the window
      // opened, so it is over by started + max_request_time. After a late
      // finish the unprotected stretch ends now instead, and so it does when
      // output was reused: then nothing kept the page cache, which ignores
      // max-age, from storing a page rendered just before the last grants
      // were written by a request that ends after the invalidation above.
      // ResponseProtector::renderMaxAge() decides the same way.
      $reused = $settings->get('scope') === InvalidationScope::Responses->value && (int) $settings->get('render_max_age') > 0;
      $due = $late || $reused ? $now + $max_request_time : $window->started + $max_request_time;
      if ($due > $now) {
        // The same tags as now: such a request can have checked access to
        // single nodes as well as run listing queries, and a menu link or a
        // referenced teaser it dropped is cached under no listing tag.
        $this->state->set(self::STATE_FOLLOWUP, [
          'id' => $window->id,
          'due' => $due,
          'tags' => $tags,
        ]);
      }
      else {
        $due = 0;
      }
    }

    if (!$late) {
      $this->storage->recordInvalidation($window->id, $scope, count($tags), $due);
      $this->logger->log($outcome->isSuccessful() ? LogLevel::NOTICE : LogLevel::WARNING, 'Node access rebuild window @id closed: @outcome after @seconds seconds. @protected responses were kept out of the caches; @count cache tags were invalidated (@scope).', [
        '@id' => $window->id,
        '@outcome' => $outcome->value,
        '@seconds' => $window->duration($now),
        '@protected' => $window->protectedResponses,
        '@count' => count($tags),
        '@scope' => $scope->value,
      ]);
    }
    $this->storage->prune(self::HISTORY);
  }

  /**
   * Whether the end or start of a window can have changed cached output.
   */
  protected function grantsMatter(RebuildMode $mode): bool {
    return $mode === RebuildMode::Uninstall || $this->moduleHandler->hasImplementations('node_grants');
  }

  /**
   * Points the State mirror at the newest open window, or clears it.
   *
   * Callers hold the lock.
   */
  protected function syncFlag(): void {
    $open = $this->storage->openIds();
    if ($open === []) {
      $this->state->delete(self::STATE_WINDOW);
    }
    elseif ($this->state->get(self::STATE_WINDOW) !== end($open)) {
      $this->state->set(self::STATE_WINDOW, end($open));
    }
  }

  /**
   * Returns the window ID State points at, or NULL.
   */
  protected function flaggedId(): ?int {
    $id = $this->state->get(self::STATE_WINDOW);
    return is_numeric($id) && (int) $id > 0 ? (int) $id : NULL;
  }

  /**
   * Dispatches an event; a failing subscriber must not stop the cleanup.
   */
  protected function dispatch(object $event): void {
    try {
      $this->eventDispatcher->dispatch($event);
    }
    catch (\Throwable $e) {
      $this->logger->error('A subscriber to @event failed: @message', [
        '@event' => $event::class,
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Runs a callback while holding the window lock.
   *
   * The critical sections take milliseconds. If the lock cannot be had after
   * waiting, the callback runs anyway: losing track of a rebuild would be
   * worse than the race the lock guards against.
   *
   * @param callable(): T $callback
   *   The work to do.
   *
   * @return T
   *   The callback's return value.
   *
   * @template T
   */
  protected function withLock(callable $callback): mixed {
    $acquired = $this->lock->acquire(self::LOCK, 30.0);
    if (!$acquired) {
      $this->lock->wait(self::LOCK, 10);
      $acquired = $this->lock->acquire(self::LOCK, 30.0);
      if (!$acquired) {
        $this->logger->warning('Could not acquire the node access rebuild guard lock; continuing without it.');
      }
    }
    try {
      return $callback();
    }
    finally {
      if ($acquired) {
        $this->lock->release(self::LOCK);
      }
    }
  }

  /**
   * Returns the current time; long CLI rebuilds outlive the request time.
   */
  protected function now(): int {
    return (int) $this->time->getCurrentTime();
  }

}
