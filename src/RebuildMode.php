<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The two ways core rebuilds node access grants.
 */
enum RebuildMode: string {

  // Spread over several requests by the Batch API: the grants table stays
  // partly empty between those requests.
  case Batch = 'batch';

  // Done inside one request or process, from newest node to oldest.
  case Immediate = 'immediate';

  // A rebuild this module did not see start, for example a batch queued before
  // the module was installed.
  case Unwatched = 'unwatched';

  // Not a rebuild: a grant module was uninstalled, which changes who may see
  // what at once, while core 11.4 neither rebuilds nor flags a rebuild.
  case Uninstall = 'uninstall';

  /**
   * Returns a human-readable label.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Batch => new TranslatableMarkup('Batch'),
      self::Immediate => new TranslatableMarkup('Immediate'),
      self::Unwatched => new TranslatableMarkup('Not watched from the start'),
      self::Uninstall => new TranslatableMarkup('Grant module uninstalled'),
    };
  }

}
