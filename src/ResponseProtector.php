<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Keeps output that depends on node access out of every cache during a window.
 *
 * Called from the node_access query alter, node access checks and Views. Each
 * call made while a window is open does three things: it triggers the page
 * cache kill switch, which also denies the dynamic page cache and makes
 * FinishResponseSubscriber send "Cache-Control: no-cache" to proxies; it
 * bubbles max-age 0 into the current render context, so the render cache does
 * not keep the element; and it notes the request, so the window can report
 * how many responses it protected. The kill switch is needed because the
 * internal page cache ignores max-age.
 *
 * A busy site can opt to reuse output for a short while instead: the max-age
 * bubbled is then the configured number of seconds and the kill switch is left
 * alone, so pages are cached as usual, with incomplete listings, until the
 * end-of-window invalidation removes them. That is only offered with the
 * "every cached response" scope, the one that reaches every such entry.
 */
class ResponseProtector {

  /**
   * The window the current request was protected for, if it was.
   */
  protected ?int $protectedWindow = NULL;

  /**
   * Whether protection applies, keyed by account ID and roles.
   *
   * @var array<string, bool>
   */
  protected array $applies = [];

  public function __construct(
    protected readonly RebuildGuard $guard,
    protected readonly ModuleHandlerInterface $moduleHandler,
    protected readonly KillSwitch $killSwitch,
    protected readonly RendererInterface $renderer,
    protected readonly RebuildWindowStorage $storage,
    protected readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Whether output built for this account depends on the grants being rebuilt.
   *
   * Mirrors the early returns of core's node_access query alter: accounts that
   * bypass node access, and sites without grant modules, see the same result
   * whatever the grants table holds.
   */
  public function applies(AccountInterface $account): bool {
    // The cheapest test first; outside a window this is all that runs.
    if ($this->guard->activeWindow() === NULL) {
      return FALSE;
    }
    // A listing page runs many node access queries for the same account, so
    // the answer is kept for the rest of the request.
    $key = (int) $account->id() . ':' . implode(',', $account->getRoles());
    return $this->applies[$key] ??= !$account->hasPermission('bypass node access')
      && $this->moduleHandler->hasImplementations('node_grants');
  }

  /**
   * Protects the current response if output for this account needs it.
   *
   * @return bool
   *   TRUE if the response was protected.
   */
  public function protectFor(AccountInterface $account): bool {
    if (!$this->applies($account)) {
      return FALSE;
    }
    $this->protect();
    return TRUE;
  }

  /**
   * Marks the current response and render context uncacheable.
   */
  public function protect(): void {
    $max_age = $this->renderMaxAge();
    if ($max_age === 0) {
      $this->killSwitch->trigger();
    }
    if ($this->renderer->hasRenderContext()) {
      $build = ['#cache' => ['max-age' => $max_age]];
      $this->renderer->render($build);
    }
    $window = $this->guard->activeWindow();
    if ($window !== NULL) {
      $this->protectedWindow = $window->id;
    }
  }

  /**
   * Returns how long protected output may be reused, in seconds.
   *
   * 0, the default, means not at all. Anything else applies only with the
   * "every cached response" scope.
   */
  public function renderMaxAge(): int {
    $config = $this->configFactory->get('node_access_rebuild_guard.settings');
    if ($config->get('scope') !== InvalidationScope::Responses->value) {
      return 0;
    }
    return max(0, (int) $config->get('render_max_age'));
  }

  /**
   * Whether the current request has been protected.
   */
  public function isProtected(): bool {
    return $this->protectedWindow !== NULL;
  }

  /**
   * Counts the current request against its window, once.
   */
  public function flush(): void {
    if ($this->protectedWindow !== NULL) {
      $this->storage->incrementProtected($this->protectedWindow);
      $this->protectedWindow = NULL;
    }
  }

}
