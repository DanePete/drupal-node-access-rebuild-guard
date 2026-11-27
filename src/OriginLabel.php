<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Turns a stored origin into words for people.
 *
 * Origins are stored as short machine values ('cli', 'route:<name>',
 * 'uninstall:<modules>') so scripts can read them through Drush; screens show
 * them as text, and never as one long unbreakable token that would push a
 * phone-width layout sideways.
 */
final class OriginLabel {

  /**
   * Returns the label for an origin.
   */
  public static function label(string $origin): TranslatableMarkup {
    if (str_starts_with($origin, 'uninstall:')) {
      return new TranslatableMarkup('uninstalling @modules', [
        '@modules' => str_replace(',', ', ', substr($origin, strlen('uninstall:'))),
      ]);
    }
    if (str_starts_with($origin, 'route:')) {
      $route = substr($origin, strlen('route:'));
      return match ($route) {
        'node.configure_rebuild_confirm' => new TranslatableMarkup('the Rebuild permissions form'),
        'system.modules_list' => new TranslatableMarkup('the Extend page'),
        'system.modules_uninstall_confirm' => new TranslatableMarkup('the Uninstall page'),
        'system.batch_page.html', 'system.batch_page.json' => new TranslatableMarkup('a batch'),
        'system.db_update' => new TranslatableMarkup('update.php'),
        'system.run_cron', 'system.cron' => new TranslatableMarkup('cron'),
        'config.sync' => new TranslatableMarkup('a configuration import'),
        // A zero-width space after each dot lets a long route name wrap.
        default => new TranslatableMarkup('the page with route @route', ['@route' => str_replace('.', ".\u{200B}", $route)]),
      };
    }
    return match ($origin) {
      'cli' => new TranslatableMarkup('the command line'),
      'batch' => new TranslatableMarkup('a batch queued earlier'),
      'web' => new TranslatableMarkup('a web request'),
      default => new TranslatableMarkup('elsewhere (@origin)', ['@origin' => $origin]),
    };
  }

}
