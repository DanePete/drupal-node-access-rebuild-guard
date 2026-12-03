<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\Drush\Commands;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\State\StateInterface;
use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard\GrantsHealth;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drush\Commands\AutowireTrait;
use Drush\Style\DrushStyle;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Rebuilds content access permissions under the guard.
 *
 * Any rebuild is guarded, including "drush php:eval" calls to core's service;
 * this command adds --if-needed for deploy scripts and a summary of the
 * window afterwards.
 */
#[AsCommand(
  name: self::NAME,
  description: 'Rebuild content access permissions, keeping node-access-dependent output out of the caches meanwhile and invalidating the caches afterwards.',
  aliases: ['narg-rebuild'],
)]
final class RebuildCommand extends Command {

  use AutowireTrait;

  public const NAME = 'node-access-rebuild-guard:rebuild';

  public function __construct(
    protected readonly NodeAccessRebuild $nodeAccessRebuild,
    protected readonly RebuildGuard $guard,
    protected readonly GrantsHealth $health,
    protected readonly TimeInterface $time,
    protected readonly StateInterface $state,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this
      ->addOption('if-needed', NULL, InputOption::VALUE_NONE, 'Only rebuild when core flags the permissions as needing it, or the content access records are missing.')
      ->addOption('batch', NULL, InputOption::VALUE_NONE, 'Rebuild in batches, each in its own process, as the web form does. Slower, but memory use stays flat on very large sites.')
      ->addUsage('node-access-rebuild-guard:rebuild')
      ->addUsage('node-access-rebuild-guard:rebuild --if-needed')
      ->addUsage('node-access-rebuild-guard:rebuild --batch');
  }

  /**
   * {@inheritdoc}
   */
  public function execute(InputInterface $input, OutputInterface $output): int {
    $io = new DrushStyle($input, $output);
    if ($input->getOption('if-needed') && !$this->nodeAccessRebuild->needsRebuild() && !$this->health->recordsMissing()) {
      $io->success('Content access permissions do not need to be rebuilt.');
      return self::SUCCESS;
    }

    $before = $this->guard->lastClosedWindow()->id ?? 0;
    if ($input->getOption('batch')) {
      $this->nodeAccessRebuild->rebuild(TRUE);
      if (batch_get()) {
        drush_backend_batch_process();
      }
    }
    else {
      $this->nodeAccessRebuild->rebuild(FALSE);
    }

    $window = $this->guard->lastClosedWindow();
    if ($window === NULL || $window->id <= $before) {
      // An immediate rebuild that returns has written every grant, and a batch
      // has when core's finished callback cleared the flag its start set; it
      // only joined a window that a rebuild started earlier still holds open.
      if ($input->getOption('batch')) {
        // The batch ran in other processes; read the flag as they left it.
        $this->state->resetCache();
      }
      $rebuilt = !$input->getOption('batch') || !$this->nodeAccessRebuild->needsRebuild();
      if ($rebuilt && $this->guard->openWindow() !== NULL) {
        $io->success('Content access permissions were rebuilt. Another content access rebuild is still running, so responses stay out of the caches until it ends and the caches are invalidated then.');
        return self::SUCCESS;
      }
      $io->warning('The rebuild did not finish in this process; see node-access-rebuild-guard:status.');
      return self::FAILURE;
    }
    $now = (int) $this->time->getCurrentTime();
    $message = sprintf(
      'Rebuild %s after %d s. %d responses were kept out of the caches; %d cache tags were invalidated.',
      $window->outcome->value ?? 'unknown',
      $window->duration($now),
      $window->protectedResponses,
      $window->invalidatedTags,
    );
    if ($window->outcome?->isSuccessful()) {
      $io->success($message);
      return self::SUCCESS;
    }
    $io->error($message);
    return self::FAILURE;
  }

}
