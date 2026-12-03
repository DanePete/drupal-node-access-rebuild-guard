<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\GrantsHealth;
use Drupal\node_access_rebuild_guard\OriginLabel;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\RebuildWindow;

/**
 * Status report entries.
 */
class RequirementsHooks {

  use StringTranslationTrait;

  public function __construct(
    protected readonly RebuildGuard $guard,
    protected readonly GrantsHealth $health,
    protected readonly DateFormatterInterface $dateFormatter,
    protected readonly TimeInterface $time,
    protected readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   Requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $requirements = [];
    $now = (int) $this->time->getCurrentTime();
    $open = $this->guard->openWindow();
    $last = $this->guard->lastClosedWindow();
    $needs_rebuild = $this->guard->coreNeedsRebuild();

    if ($open !== NULL && !$open->isStale($now, $this->guard->staleAfter())) {
      $requirement = [
        'value' => $this->t('Rebuild in progress'),
        'description' => $this->t('A content access rebuild started @ago ago (@mode, from @origin). Responses that depend on content access are not being cached: @count so far. The caches are invalidated when it ends.', [
          '@ago' => $this->dateFormatter->formatInterval(max(1, $now - $open->started)),
          '@mode' => $open->mode->label(),
          '@origin' => OriginLabel::label($open->origin),
          '@count' => $open->protectedResponses,
        ]),
        'severity' => RequirementSeverity::Warning,
      ];
    }
    elseif ($open !== NULL) {
      $requirement = [
        'value' => $this->t('Rebuild stopped responding'),
        'description' => $this->t('A content access rebuild has reported no progress for @ago, longer than the stale limit, so caching has resumed. It will be closed as abandoned, and the caches invalidated, on the next request or cron run. @release', [
          '@ago' => $this->dateFormatter->formatInterval(max(1, $now - $open->heartbeat)),
          '@release' => $this->releaseLink(),
        ]),
        'severity' => RequirementSeverity::Error,
      ];
    }
    elseif ($last !== NULL) {
      $successful = $last->outcome?->isSuccessful() ?? FALSE;
      $requirement = [
        'value' => $this->t('Last rebuild: @outcome', [
          '@outcome' => $last->outcome?->label() ?? $this->t('Unknown'),
        ]),
        'description' => $this->lastWindowDescription($last, $now),
        'severity' => $successful ? RequirementSeverity::OK : RequirementSeverity::Warning,
      ];
      if (!$successful && $needs_rebuild) {
        $requirement['severity'] = RequirementSeverity::Error;
        $requirement['description'] = $this->t('@summary The content access records may be incomplete until permissions are <a href=":rebuild">rebuilt</a>.', [
          '@summary' => $requirement['description'],
          ':rebuild' => Url::fromRoute('node.configure_rebuild_confirm')->toString(),
        ]);
      }
    }
    else {
      $requirement = [
        'value' => $this->t('Watching'),
        'description' => $this->t('No content access rebuild has run since the guard was installed.'),
        'severity' => RequirementSeverity::OK,
      ];
    }

    if (($due = $this->guard->followupDue()) !== NULL) {
      $requirement['description'] = $this->t('@summary A second invalidation, for requests that were already running during the rebuild, is due in @in.', [
        '@summary' => $requirement['description'],
        '@in' => $this->dateFormatter->formatInterval(max(1, $due - $now)),
      ]);
    }

    $requirements['node_access_rebuild_guard'] = [
      'title' => $this->t('Node access rebuild guard'),
    ] + $requirement;

    if ($this->health->recordsMissing() && $open !== NULL && !$open->isStale($now, $this->guard->staleAfter())) {
      // A rebuild deletes every record before writing them back, so until it
      // has written the first ones the table is empty by design. Only a
      // rebuild that stopped reporting progress, or has ended, leaves it so.
      $requirements['node_access_rebuild_guard_records'] = [
        'title' => $this->t('Content access records'),
        'value' => $this->t('Rebuilding'),
        'description' => $this->t('There are no content access records yet because the running rebuild deleted them before writing them back. Only users who bypass content access see content until it has written them.'),
        'severity' => RequirementSeverity::Info,
      ];
    }
    elseif ($this->health->recordsMissing()) {
      $requirements['node_access_rebuild_guard_records'] = [
        'title' => $this->t('Content access records'),
        'value' => $this->t('Missing'),
        'description' => $this->t('A module that controls content access is installed and published content exists, but there are no content access records at all, so only users who bypass content access see any content. A rebuild that died after deleting the grants, or a database import without the node_access table, leaves this state. <a href=":rebuild">Rebuild permissions</a>.', [
          ':rebuild' => Url::fromRoute('node.configure_rebuild_confirm')->toString(),
        ]),
        'severity' => RequirementSeverity::Error,
      ];
    }

    $problems = $this->coreIntegrationProblems();
    if ($problems !== []) {
      $requirements['node_access_rebuild_guard_core'] = [
        'title' => $this->t('Node access rebuild guard: core integration'),
        'value' => $this->t('Not recognized'),
        'description' => $this->t('This version of Drupal core does not work the way Node Access Rebuild Guard expects, so content access rebuilds may not be fully guarded. @problems Look for a newer release of the module.', [
          '@problems' => implode(' ', $problems),
        ]),
        'severity' => RequirementSeverity::Warning,
      ];
    }

    return $requirements;
  }

  /**
   * Lists what the guard relies on in core and could not find.
   *
   * Core can change any of it in a minor release. When it does, the guard
   * keeps the rebuild working and protects for as long as it can; this is
   * where an administrator learns that the protection is degraded.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup>
   *   One sentence per problem.
   */
  protected function coreIntegrationProblems(): array {
    $problems = [];
    $missing = array_values(array_filter(
      ['rebuild', 'batchOperation', 'batchFinished', 'needsRebuild', 'setNeedsRebuild'],
      static fn (string $method): bool => !method_exists(NodeAccessRebuild::class, $method),
    ));
    if ($missing !== []) {
      $problems[] = $this->t('The core rebuild service has no @methods method.', ['@methods' => implode(', ', $missing)]);
    }
    if (!$this->moduleHandler->hasImplementations('query_node_access_alter', 'node')) {
      $problems[] = $this->t('Core no longer filters content listings through the node_access query tag, which is where listings are protected.');
    }
    if (($layout = $this->guard->unknownBatchLayout()) !== NULL) {
      $problems[] = $this->t('Since @date, core has queued batch rebuilds in a way the module does not recognize, so they are protected only until the stale limit and the caches are invalidated then, not when the batch ends.', [
        '@date' => $this->dateFormatter->format($layout['since'], 'short'),
      ]);
    }
    return $problems;
  }

  /**
   * Summarizes a closed window.
   */
  protected function lastWindowDescription(RebuildWindow $window, int $now): TranslatableMarkup {
    return $this->t('Ended @ago ago after @duration (@mode, from @origin). @count responses were kept out of the caches while it ran; @tags cache tags were invalidated when it ended.', [
      '@ago' => $this->dateFormatter->formatInterval(max(1, $now - $window->ended)),
      '@duration' => $this->dateFormatter->formatInterval(max(1, $window->duration($now))),
      '@mode' => $window->mode->label(),
      '@origin' => OriginLabel::label($window->origin),
      '@count' => $window->protectedResponses,
      '@tags' => $window->invalidatedTags,
    ]);
  }

  /**
   * Returns a link to release the window, if the viewer may use it.
   */
  protected function releaseLink(): TranslatableMarkup|string {
    $url = Url::fromRoute('node_access_rebuild_guard.release');
    if (!$url->access()) {
      return '';
    }
    return $this->t('<a href=":url">Release it now</a>.', [':url' => $url->toString()]);
  }

}
