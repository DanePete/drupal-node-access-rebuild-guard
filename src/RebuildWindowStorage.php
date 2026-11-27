<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Database\StatementInterface;

/**
 * Reads and writes rebuild windows in the module's own table.
 *
 * A table rather than key-value storage because counters are incremented by
 * concurrent requests, and only an UPDATE with an expression is atomic.
 */
class RebuildWindowStorage {

  public const TABLE = 'node_access_rebuild_guard_window';

  public function __construct(
    protected readonly Connection $database,
  ) {}

  /**
   * Opens a window and returns its ID.
   */
  public function open(int $now, RebuildMode $mode, string $origin): int {
    return (int) $this->database->insert(self::TABLE)
      ->fields([
        'started' => $now,
        'heartbeat' => $now,
        'ended' => 0,
        'mode' => $mode->value,
        'origin' => mb_substr($origin, 0, 128),
        'participants' => 1,
      ])
      ->execute();
  }

  /**
   * Records a closed window for a rebuild that was not watched from its start.
   */
  public function recordUnwatched(int $now, string $origin, Outcome $outcome, RebuildMode $mode = RebuildMode::Unwatched): int {
    return (int) $this->database->insert(self::TABLE)
      ->fields([
        'started' => $now,
        'heartbeat' => $now,
        'ended' => $now,
        'mode' => $mode->value,
        'origin' => mb_substr($origin, 0, 128),
        'participants' => 0,
        'outcome' => $outcome->value,
      ])
      ->execute();
  }

  /**
   * Adds a participant to an open window.
   */
  public function join(int $id, int $now): void {
    $this->database->update(self::TABLE)
      ->expression('participants', '[participants] + 1')
      ->fields(['heartbeat' => $now])
      ->condition('id', $id)
      ->condition('ended', 0)
      ->execute();
  }

  /**
   * Removes a participant and returns how many are left.
   */
  public function leave(int $id, int $now, Outcome $outcome): int {
    $window = $this->load($id);
    if ($window === NULL || !$window->isOpen()) {
      return 0;
    }
    $this->database->update(self::TABLE)
      ->expression('participants', '[participants] - 1')
      ->fields([
        'heartbeat' => $now,
        'outcome' => $outcome->worst($window->outcome)->value,
      ])
      ->condition('id', $id)
      ->condition('ended', 0)
      ->execute();
    return max(0, $window->participants - 1);
  }

  /**
   * Records that the rebuild is still working.
   */
  public function touch(int $id, int $now): void {
    $this->database->update(self::TABLE)
      ->fields(['heartbeat' => $now])
      ->condition('id', $id)
      ->condition('ended', 0)
      ->execute();
  }

  /**
   * Closes a window, returning FALSE if another process closed it first.
   */
  public function close(int $id, int $now, Outcome $outcome): bool {
    $window = $this->load($id);
    if ($window === NULL || !$window->isOpen()) {
      return FALSE;
    }
    // The ended = 0 condition makes this a compare-and-set: of two processes
    // closing the same window, only one sees a row change.
    $changed = $this->database->update(self::TABLE)
      ->fields([
        'ended' => max($now, $window->started),
        'participants' => 0,
        'outcome' => $outcome->worst($window->outcome)->value,
      ])
      ->condition('id', $id)
      ->condition('ended', 0)
      ->execute();
    return $changed > 0;
  }

  /**
   * Records what was invalidated when the window closed.
   */
  public function recordInvalidation(int $id, InvalidationScope $scope, int $tag_count, int $followup_due): void {
    $this->database->update(self::TABLE)
      ->fields([
        'scope' => $scope->value,
        'invalidated_tags' => $tag_count,
        'followup_due' => $followup_due,
      ])
      ->condition('id', $id)
      ->execute();
  }

  /**
   * Records that the second, delayed invalidation ran.
   */
  public function recordFollowup(int $id, int $now): void {
    $this->database->update(self::TABLE)
      ->fields(['followup_done' => $now])
      ->condition('id', $id)
      ->execute();
  }

  /**
   * Records a rebuild that finished after its window had already closed.
   */
  public function recordLateFinish(int $id, int $now, Outcome $outcome): void {
    $this->database->update(self::TABLE)
      ->fields([
        'late_outcome' => $outcome->value,
        'late_finish' => $now,
      ])
      ->condition('id', $id)
      ->execute();
  }

  /**
   * Counts a response that was kept out of the caches.
   */
  public function incrementProtected(int $id): void {
    $this->database->update(self::TABLE)
      ->expression('protected_responses', '[protected_responses] + 1')
      ->condition('id', $id)
      ->execute();
  }

  /**
   * Loads one window.
   */
  public function load(int $id): ?RebuildWindow {
    $row = $this->statement($this->database->select(self::TABLE, 'w')
      ->fields('w')
      ->condition('id', $id))
      ->fetchAssoc();
    return $row ? RebuildWindow::fromRow($row) : NULL;
  }

  /**
   * Returns the newest windows first.
   *
   * @return list<\Drupal\node_access_rebuild_guard\RebuildWindow>
   *   The windows.
   */
  public function history(int $limit, bool $closed_only = FALSE): array {
    $query = $this->database->select(self::TABLE, 'w')
      ->fields('w')
      ->orderBy('id', 'DESC')
      ->range(0, $limit);
    if ($closed_only) {
      $query->condition('ended', 0, '>');
    }
    $windows = [];
    foreach ($this->statement($query)->fetchAll(FetchAs::Associative) as $row) {
      $windows[] = RebuildWindow::fromRow($row);
    }
    return $windows;
  }

  /**
   * Returns the IDs of windows that are still open, oldest first.
   *
   * @return list<int>
   *   Window IDs.
   */
  public function openIds(): array {
    $ids = $this->statement($this->database->select(self::TABLE, 'w')
      ->fields('w', ['id'])
      ->condition('ended', 0)
      ->orderBy('id'))
      ->fetchCol();
    return array_values(array_map('intval', $ids));
  }

  /**
   * Deletes all but the newest closed windows.
   */
  public function prune(int $keep): void {
    $ids = $this->statement($this->database->select(self::TABLE, 'w')
      ->fields('w', ['id'])
      ->condition('ended', 0, '>')
      ->orderBy('id', 'DESC')
      ->range($keep, 1000))
      ->fetchCol();
    if ($ids) {
      $this->database->delete(self::TABLE)
        ->condition('id', $ids, 'IN')
        ->execute();
    }
  }

  /**
   * Executes a select query.
   *
   * Select::execute() is typed as possibly returning NULL, which it only does
   * for other query types.
   *
   * @return \Drupal\Core\Database\StatementInterface<mixed>
   *   The executed statement.
   */
  protected function statement(SelectInterface $query): StatementInterface {
    $statement = $query->execute();
    if ($statement === NULL) {
      throw new \UnexpectedValueException('A select query returned no statement.');
    }
    return $statement;
  }

}
