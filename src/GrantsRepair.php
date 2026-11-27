<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\node\NodeAccessRebuild;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Optionally rebuilds content access records the site lost by accident.
 *
 * Off by default. When enabled it acts only on states nobody chose: a grants
 * table emptied while grant modules are installed, or a rebuild this module
 * watched fail or get abandoned while core still flags the permissions as
 * needing a rebuild. A rebuild flagged only because a grant module was just
 * installed is left to the administrator, who may still be configuring it.
 * Attempts are bounded, so a rebuild that fails every time cannot run on every
 * cron.
 */
class GrantsRepair {

  /**
   * State key holding the attempt counter.
   */
  public const STATE = 'node_access_rebuild_guard.repair';

  /**
   * Attempts before giving up until the records are healthy again.
   */
  public const MAX_ATTEMPTS = 3;

  /**
   * Seconds between attempts.
   */
  public const BACKOFF = 3600;

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly GrantsHealth $health,
    protected readonly RebuildGuard $guard,
    protected readonly NodeAccessRebuild $nodeAccessRebuild,
    protected readonly StateInterface $state,
    protected readonly TimeInterface $time,
    #[Autowire(service: 'logger.channel.node_access_rebuild_guard')]
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * Returns why the records need repair: 'missing', 'interrupted' or NULL.
   */
  public function reason(): ?string {
    if ($this->health->recordsMissing()) {
      return 'missing';
    }
    if ($this->guard->coreNeedsRebuild() && $this->guard->openWindow() === NULL) {
      $last = $this->guard->lastClosedWindow();
      if ($last !== NULL && !($last->outcome?->isSuccessful() ?? FALSE)) {
        return 'interrupted';
      }
    }
    return NULL;
  }

  /**
   * Returns the attempt counter.
   *
   * @return array{attempts: int, last: int}
   *   Attempts made and the time of the last one.
   */
  public function attempts(): array {
    $value = $this->state->get(self::STATE);
    return [
      'attempts' => (int) (is_array($value) ? ($value['attempts'] ?? 0) : 0),
      'last' => (int) (is_array($value) ? ($value['last'] ?? 0) : 0),
    ];
  }

  /**
   * Rebuilds the records if repair is enabled, needed and allowed now.
   *
   * @return bool
   *   TRUE if a rebuild ran.
   */
  public function run(): bool {
    if (!$this->configFactory->get('node_access_rebuild_guard.settings')->get('auto_repair')) {
      return FALSE;
    }
    // A rebuild underway puts the grants back itself.
    if ($this->guard->activeWindow() !== NULL) {
      return FALSE;
    }
    $reason = $this->reason();
    $attempts = $this->attempts();
    if ($reason === NULL) {
      if ($attempts['attempts'] > 0) {
        $this->state->delete(self::STATE);
      }
      return FALSE;
    }
    if ($attempts['attempts'] >= self::MAX_ATTEMPTS) {
      return FALSE;
    }
    $now = (int) $this->time->getCurrentTime();
    if ($attempts['attempts'] > 0 && $now - $attempts['last'] < self::BACKOFF) {
      return FALSE;
    }

    $attempt = $attempts['attempts'] + 1;
    $this->state->set(self::STATE, ['attempts' => $attempt, 'last' => $now]);
    $this->logger->warning('Content access records are @reason; rebuilding them (attempt @attempt of @max).', [
      '@reason' => $reason,
      '@attempt' => $attempt,
      '@max' => self::MAX_ATTEMPTS,
    ]);
    if ($attempt === self::MAX_ATTEMPTS) {
      $this->logger->warning('This is the last automatic attempt; if it fails, rebuild the permissions by hand.');
    }
    try {
      // The decorated service, so this rebuild is guarded like any other.
      $this->nodeAccessRebuild->rebuild(FALSE);
    }
    catch (\Throwable $e) {
      $this->logger->error('The automatic content access rebuild failed: @message', ['@message' => $e->getMessage()]);
      return FALSE;
    }
    return TRUE;
  }

}
