<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Help page.
 */
class HelpHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name !== 'help.page.node_access_rebuild_guard') {
      return NULL;
    }
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t('When content access permissions are rebuilt, Drupal first deletes every grant and then writes them back node by node. Listings and pages rendered in between come out empty or incomplete, and the caches keep them that way after the rebuild has ended, because grants are a cache context rather than a cache tag, the value of that context for a user stays the same during a rebuild, and nothing invalidates them. To visitors this looks like lost content.') . '</p>';
    $output .= '<p>' . $this->t('Node Access Rebuild Guard watches every rebuild, whether it was started from the <a href=":rebuild">Rebuild permissions</a> form, from Drush or by installing or uninstalling a module. While a rebuild runs, responses that depend on content access are kept out of the page cache, the dynamic page cache, the render cache (Views output included) and the Views results cache. When it ends, successfully or not, the affected caches are invalidated, and search indexes that check content access are queued for reindexing.', [
      ':rebuild' => Url::fromRoute('node.configure_rebuild_confirm')->toString(),
    ]) . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2>';
    $output .= '<dl>';
    $output .= '<dt>' . $this->t('Checking on a rebuild') . '</dt>';
    $output .= '<dd>' . $this->t('The <a href=":status">Status report</a> shows whether a rebuild is running, how the last one ended and how many responses it kept out of the caches. The <a href=":log">Content access rebuilds</a> report lists recent rebuilds.', [
      ':status' => Url::fromRoute('system.status')->toString(),
      ':log' => Url::fromRoute('node_access_rebuild_guard.log')->toString(),
    ]) . '</dd>';
    $output .= '<dt>' . $this->t('A rebuild that died') . '</dt>';
    $output .= '<dd>' . $this->t('A rebuild that stops reporting progress for longer than the stale limit is closed as abandoned, so the site never stays uncacheable. An administrator can also release it at once. Either way the caches are invalidated, and core keeps asking for the permissions to be rebuilt.') . '</dd>';
    $output .= '<dt>' . $this->t('From the command line') . '</dt>';
    $output .= '<dd>' . $this->t('With Drush, <code>node-access-rebuild-guard:status</code> reports the same as the status report, and can fail a deploy script on a problem; <code>node-access-rebuild-guard:rebuild</code> rebuilds, optionally only when needed; <code>node-access-rebuild-guard:release</code> releases a rebuild that died.') . '</dd>';
    $output .= '<dt>' . $this->t('Choosing what to invalidate') . '</dt>';
    $output .= '<dd>' . $this->t('On the <a href=":settings">settings page</a>, choose whether a finished rebuild invalidates only content listings, all rendered HTML, or every cached response, and add cache tags of your own. A busy site can also let output be reused for a short while during a long rebuild instead of rendering it for every request, and a rebuild that withdraws access can invalidate the caches as it starts.', [
      ':settings' => Url::fromRoute('node_access_rebuild_guard.settings')->toString(),
    ]) . '</dd>';
    $output .= '</dl>';
    return $output;
  }

}
