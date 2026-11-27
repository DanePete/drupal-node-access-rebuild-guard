<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\Drush\Commands;

use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drush\Commands\AutowireTrait;
use Drush\Style\DrushStyle;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Releases a rebuild window whose rebuild is known to have died.
 */
#[AsCommand(
  name: self::NAME,
  description: 'Release a content access rebuild that has died, so caching resumes now instead of after the stale limit. Invalidates the caches.',
  aliases: ['narg-release'],
)]
final class ReleaseCommand extends Command {

  use AutowireTrait;

  public const NAME = 'node-access-rebuild-guard:release';

  public function __construct(
    protected readonly RebuildGuard $guard,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addUsage('node-access-rebuild-guard:release --yes');
  }

  /**
   * {@inheritdoc}
   */
  public function execute(InputInterface $input, OutputInterface $output): int {
    $io = new DrushStyle($input, $output);
    $window = $this->guard->openWindow();
    if ($window === NULL) {
      $io->success('No content access rebuild is running.');
      return self::SUCCESS;
    }
    if (!$io->confirm(sprintf('Release rebuild window %d, started %s from %s? Caching resumes at once, but the content access records stay incomplete until permissions are rebuilt.', $window->id, gmdate('Y-m-d H:i:s', $window->started) . ' UTC', $window->origin))) {
      return self::FAILURE;
    }
    $this->guard->release();
    $io->success(sprintf('Released rebuild window %d and invalidated the caches. Rebuild the permissions to restore the content access records.', $window->id));
    return self::SUCCESS;
  }

}
