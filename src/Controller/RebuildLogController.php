<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Url;
use Drupal\node_access_rebuild_guard\OriginLabel;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\RebuildWindow;

/**
 * Lists recent content access rebuilds.
 */
class RebuildLogController extends ControllerBase {

  public function __construct(
    protected readonly RebuildGuard $guard,
    protected readonly DateFormatterInterface $dateFormatter,
    protected readonly TimeInterface $time,
  ) {}

  /**
   * Builds the report.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function overview(): array {
    $now = (int) $this->time->getCurrentTime();
    $build = [];
    $build['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('While content access permissions are rebuilt, responses that depend on them are kept out of the caches; when a rebuild ends, successfully or not, the caches that could hold the old or the partial state are invalidated.'),
    ];
    // Core's own form, offered to those who may use it. Not a local action:
    // admin themes mark those as "add" links.
    $rebuild = Url::fromRoute('node.configure_rebuild_confirm');
    $access = $rebuild->access($this->currentUser(), TRUE);
    if ($access->isAllowed()) {
      $build['rebuild'] = [
        '#type' => 'link',
        '#title' => $this->t('Rebuild permissions'),
        '#url' => $rebuild,
        '#attributes' => ['class' => ['button']],
      ];
    }
    CacheableMetadata::createFromObject($access)->applyTo($build);

    $open = $this->guard->openWindow();
    if ($open !== NULL) {
      $stale = $open->isStale($now, $this->guard->staleAfter());
      $text = $stale
        ? $this->t('A content access rebuild has reported no progress for @ago. Caching has resumed; it will be closed as abandoned on the next request or cron run.', [
          '@ago' => $this->dateFormatter->formatInterval(max(1, $now - $open->heartbeat)),
        ])
        : $this->t('A content access rebuild is running. Responses that depend on content access are not being cached: @count so far.', [
          '@count' => $open->protectedResponses,
        ]);
      $type = $stale ? 'error' : 'warning';
      $build['current'] = [
        '#theme' => 'status_messages',
        '#message_list' => [$type => [$text]],
        '#status_headings' => [
          'error' => $this->t('Error message'),
          'warning' => $this->t('Warning message'),
        ],
      ];
      $release = Url::fromRoute('node_access_rebuild_guard.release');
      if ($release->access()) {
        $build['release'] = [
          '#type' => 'link',
          '#title' => $this->t('Release it'),
          '#url' => $release,
          '#attributes' => ['class' => ['button', 'button--small']],
          '#prefix' => '<p>',
          '#suffix' => '</p>',
        ];
      }
    }

    $rows = [];
    foreach ($this->guard->history(50) as $window) {
      $rows[] = $this->row($window, $now);
    }
    $build['history'] = [
      '#type' => 'table',
      '#caption' => $this->t('Recent content access rebuilds, newest first.'),
      '#header' => [
        ['data' => $this->t('Started'), 'scope' => 'col'],
        ['data' => $this->t('Duration'), 'scope' => 'col', 'class' => ['priority-medium']],
        ['data' => $this->t('Mode'), 'scope' => 'col', 'class' => ['priority-low']],
        ['data' => $this->t('Started from'), 'scope' => 'col', 'class' => ['priority-low']],
        ['data' => $this->t('Outcome'), 'scope' => 'col'],
        ['data' => $this->t('Responses kept out of caches'), 'scope' => 'col'],
        ['data' => $this->t('Caches invalidated'), 'scope' => 'col', 'class' => ['priority-medium']],
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No content access rebuild has run since the guard was installed.'),
    ];
    // The report shows live state; it is an administrative page.
    $build['#cache']['max-age'] = 0;
    return $build;
  }

  /**
   * Builds one table row.
   *
   * @return array<int, mixed>
   *   Table cells.
   */
  protected function row(RebuildWindow $window, int $now): array {
    if ($window->isOpen()) {
      $outcome = $window->isStale($now, $this->guard->staleAfter())
        ? $this->t('Not responding')
        : $this->t('Running');
    }
    else {
      $outcome = $window->outcome?->label() ?? $this->t('Unknown');
      if ($window->lateOutcome !== NULL) {
        $outcome = $this->t('@outcome; finished later: @late', [
          '@outcome' => $outcome,
          '@late' => $window->lateOutcome->label(),
        ]);
      }
    }

    if ($window->isOpen()) {
      $invalidated = $this->t('When it ends');
    }
    elseif ($window->scope === NULL || $window->invalidatedTags === 0) {
      $invalidated = $this->t('None');
    }
    else {
      $invalidated = $this->formatPlural($window->invalidatedTags, '@scope (1 tag)', '@scope (@count tags)', [
        '@scope' => $window->scope->label(),
      ]);
      if ($window->followupDone > 0) {
        $invalidated = $this->t('@first, then again @after later', [
          '@first' => $invalidated,
          '@after' => $this->dateFormatter->formatInterval(max(1, $window->followupDone - $window->ended)),
        ]);
      }
      elseif ($window->followupDue > $now) {
        $invalidated = $this->t('@first; again in @in', [
          '@first' => $invalidated,
          '@in' => $this->dateFormatter->formatInterval(max(1, $window->followupDue - $now)),
        ]);
      }
    }

    return [
      $this->dateFormatter->format($window->started, 'short'),
      $this->dateFormatter->formatInterval(max(1, $window->duration($now))),
      $window->mode->label(),
      Unicode::ucfirst((string) OriginLabel::label($window->origin)),
      $outcome,
      $window->protectedResponses,
      $invalidated,
    ];
  }

}
