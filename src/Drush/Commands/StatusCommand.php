<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\Drush\Commands;

use Consolidation\OutputFormatters\FormatterManager;
use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\node_access_rebuild_guard\GrantsHealth;
use Drupal\node_access_rebuild_guard\GrantsRepair;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Formatters\FormatterTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shows the state of content access rebuilds.
 */
#[AsCommand(
  name: self::NAME,
  description: 'Show whether a content access rebuild is running, how the last one ended and what it protected.',
  aliases: ['narg-status'],
)]
#[CLI\Formatter(returnType: PropertyList::class, defaultFormatter: 'table')]
#[CLI\FieldLabels(labels: [
  'state' => 'State',
  'window' => 'Window',
  'mode' => 'Mode',
  'origin' => 'Started from',
  'started' => 'Started',
  'last_progress' => 'Last progress',
  'protected' => 'Responses kept out of caches',
  'last_outcome' => 'Last outcome',
  'last_ended' => 'Last ended',
  'last_protected' => 'Last: responses kept out of caches',
  'last_invalidated' => 'Last: cache tags invalidated',
  'followup_due' => 'Second invalidation due',
  'core_needs_rebuild' => 'Core flags a rebuild',
  'records' => 'Content access records',
  'auto_repair_attempts' => 'Automatic repair attempts',
  'problems' => 'Problems',
])]
final class StatusCommand extends Command {

  use AutowireTrait;
  use FormatterTrait;

  public const NAME = 'node-access-rebuild-guard:status';

  public function __construct(
    protected readonly FormatterManager $formatterManager,
    protected readonly RebuildGuard $guard,
    protected readonly GrantsHealth $health,
    protected readonly GrantsRepair $repair,
    protected readonly TimeInterface $time,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this
      ->addOption('fail-on-problems', NULL, InputOption::VALUE_NONE, 'Exit with status 1 when a problem is found, for deploy and post-clone checks.')
      ->addUsage('node-access-rebuild-guard:status')
      ->addUsage('node-access-rebuild-guard:status --fail-on-problems --format=json');
  }

  /**
   * {@inheritdoc}
   */
  public function execute(InputInterface $input, OutputInterface $output): int {
    $data = $this->doExecute();
    $this->writeFormattedOutput($input, $output, new PropertyList($data));
    return $input->getOption('fail-on-problems') && $data['problems'] !== 'none' ? self::FAILURE : self::SUCCESS;
  }

  /**
   * Gathers the status.
   *
   * @return array<string, string|int>
   *   Status fields.
   */
  public function doExecute(): array {
    $now = (int) $this->time->getCurrentTime();
    $open = $this->guard->openWindow();
    $last = $this->guard->lastClosedWindow();
    $problems = [];

    $data = ['state' => 'idle'];
    if ($open !== NULL) {
      $stale = $open->isStale($now, $this->guard->staleAfter());
      $data = [
        'state' => $stale ? 'stale' : 'rebuilding',
        'window' => $open->id,
        'mode' => $open->mode->value,
        'origin' => $open->origin,
        'started' => $this->date($open->started),
        'last_progress' => $this->date($open->heartbeat),
        'protected' => $open->protectedResponses,
      ];
      if ($stale) {
        $problems[] = 'a rebuild stopped reporting progress';
      }
    }
    if ($last !== NULL) {
      $data += [
        'last_outcome' => $last->outcome->value ?? 'unknown',
        'last_ended' => $this->date($last->ended),
        'last_protected' => $last->protectedResponses,
        'last_invalidated' => $last->invalidatedTags,
      ];
    }
    $due = $this->guard->followupDue();
    if ($due !== NULL) {
      $data['followup_due'] = $this->date($due);
    }
    $needs_rebuild = $this->guard->coreNeedsRebuild();
    $data['core_needs_rebuild'] = $needs_rebuild ? 'yes' : 'no';
    if ($needs_rebuild && $open === NULL) {
      $problems[] = 'content access permissions need to be rebuilt';
    }
    $missing = $this->health->recordsMissing();
    if ($missing && $data['state'] === 'rebuilding') {
      // A healthy rebuild deleted them and is writing them back: a deploy
      // check run meanwhile must not fail on it.
      $data['records'] = 'rebuilding';
    }
    else {
      $data['records'] = $missing ? 'missing' : 'present';
      if ($missing) {
        $problems[] = 'content access records are missing';
      }
    }
    $data['auto_repair_attempts'] = $this->repair->attempts()['attempts'];
    $data['problems'] = $problems ? implode('; ', $problems) : 'none';
    return $data;
  }

  /**
   * Formats a timestamp as ISO 8601 in UTC, which scripts can parse.
   */
  protected function date(int $timestamp): string {
    return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
  }

}
