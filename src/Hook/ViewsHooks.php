<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\node_access_rebuild_guard\NodeAccessViews;
use Drupal\node_access_rebuild_guard\ResponseProtector;
use Drupal\views\ViewExecutable;

/**
 * Keeps Views' own results cache from storing a half-rebuilt listing.
 *
 * Two caches of Views ignore the max-age that the node_access query alter
 * bubbles. The results cache (the "Tag based" and "Time based" plugins) is
 * written with the view's tags and a fixed lifetime, so while a window is open
 * the view runs with the "none" cache plugin for this execution only and gets
 * its own plugin back as soon as it has executed. The render cache entry of
 * the view's output takes its cacheability from the view element, so the
 * element's max-age is set as well.
 */
class ViewsHooks {

  /**
   * Cache options of views running without caching, keyed by object ID.
   *
   * @var array<int, array<string, mixed>>
   */
  protected array $suspended = [];

  public function __construct(
    protected readonly ResponseProtector $protector,
    protected readonly NodeAccessViews $nodeAccessViews,
  ) {}

  /**
   * Implements hook_views_pre_execute().
   */
  #[Hook('views_pre_execute')]
  public function viewsPreExecute(ViewExecutable $view): void {
    // The window check first: outside a rebuild it is all that runs.
    if (!empty($view->live_preview) || !$this->protector->applies($view->getUser()) || !$this->nodeAccessViews->usesNodeAccess($view)) {
      return;
    }
    $this->protector->protect();
    // The view's output is render-cached under the view element's own #cache,
    // which the output shares by reference. The max-age bubbled from the
    // query lands in the parent's render context instead, so the element is
    // marked here or Views would store the half-rebuilt listing.
    $view->element['#cache']['max-age'] = $this->protector->renderMaxAge();
    $cache = $view->display_handler->getOption('cache');
    if (!is_array($cache) || ($cache['type'] ?? 'none') === 'none') {
      return;
    }
    $this->suspended[spl_object_id($view)] = $cache;
    $view->display_handler->setOption('cache', ['type' => 'none', 'options' => []]);
  }

  /**
   * Implements hook_views_post_execute().
   */
  #[Hook('views_post_execute')]
  public function viewsPostExecute(ViewExecutable $view): void {
    $key = spl_object_id($view);
    if (isset($this->suspended[$key])) {
      // setOption() writes through to the view's config entity in memory;
      // restoring keeps a later save in this request from storing "none".
      $view->display_handler->setOption('cache', $this->suspended[$key]);
    }
    unset($this->suspended[$key]);
  }

}
