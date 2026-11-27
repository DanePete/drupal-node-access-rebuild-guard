<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Functional;

use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeAccessRebuild;
use Drupal\node_access_rebuild_guard_test\Hook\GrantsHooks;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\WaitTerminateTestTrait;
use Drupal\Tests\node_access_rebuild_guard\Traits\RolePermissionsTrait;
use Drupal\user\RoleInterface;
use Drush\TestTraits\DrushTestTrait;
use Psr\Http\Message\ResponseInterface;

/**
 * Rebuilds content access permissions while visitors request listings.
 *
 * The same scenarios run with and without the guard: the subclass without it
 * proves the bug against real core behavior, the subclass with it proves the
 * fix. Visitors are plain HTTP requests to the test site, anonymous or with a
 * session cookie, sent between batch requests or from inside an immediate
 * rebuild through the test module's probe fault.
 */
abstract class RebuildScenarioTestBase extends BrowserTestBase {

  use RolePermissionsTrait;

  use DrushTestTrait;
  use WaitTerminateTestTrait;

  /**
   * Nodes created for every scenario.
   */
  protected const NODE_COUNT = 30;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'views',
    'page_cache',
    'dynamic_page_cache',
    'node_access_rebuild_guard_test',
  ];

  /**
   * A user who may rebuild permissions.
   */
  protected AccountInterface $administrator;

  /**
   * A signed-in user without any access bypass.
   */
  protected AccountInterface $editor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    $this->grantRolePermissions(RoleInterface::ANONYMOUS_ID, ['access content']);
    $this->grantRolePermissions(RoleInterface::AUTHENTICATED_ID, ['access content']);
    // Cacheable responses then say "public" to proxies, so a protected one
    // saying "no-cache" is visible in the headers.
    $this->config('system.performance')->set('cache.page.max_age', 300)->save();
    for ($i = 1; $i <= static::NODE_COUNT; $i++) {
      $this->drupalCreateNode(['type' => 'article', 'title' => 'acme-' . $i]);
    }
    // Installing the grant module flagged a rebuild; the nodes created since
    // already have their grants.
    \Drupal::service(NodeAccessRebuild::class)->setNeedsRebuild(FALSE);
    $this->administrator = $this->drupalCreateUser([
      'access administration pages',
      'administer site configuration',
      'access site reports',
      'rebuild node access permissions',
    ]);
    $this->editor = $this->drupalCreateUser();
    $this->setWaitForTerminate();
  }

  /**
   * Starts a rebuild from the "Rebuild permissions" form, without processing.
   *
   * The form deletes every grant and queues the batch; the browser then sits
   * on the first batch page, which processes nothing. That is the state
   * visitors meet between two batch requests.
   */
  protected function startUiBatchRebuild(): void {
    $this->drupalLogin($this->administrator);
    $this->maximumMetaRefreshCount = 0;
    $this->drupalGet('admin/reports/status/rebuild');
    $this->submitForm([], 'Rebuild permissions');
    $this->assertStringContainsString('/batch', $this->getSession()->getCurrentUrl());
    $this->assertSame(0, $this->grantRows(), 'The form deleted every grant.');
  }

  /**
   * Lets the batch run to the end, as the administrator's browser would.
   */
  protected function finishUiBatchRebuild(): void {
    $this->maximumMetaRefreshCount = NULL;
    $this->checkForMetaRefresh();
    $this->assertSession()->pageTextContains('The content access permissions have been rebuilt.');
    $this->assertSame(static::NODE_COUNT, $this->grantRows());
  }

  /**
   * Arms the probe fault for the node with this title.
   *
   * @param string $title
   *   The node during whose grants the probe fires.
   * @param array<string, string|null> $requests
   *   Paths keyed by label; a label starting with "editor" sends the editor's
   *   session cookie.
   * @param string|null $editor_cookie
   *   The editor's "name=value" session cookie.
   */
  protected function armProbe(string $title, array $requests, ?string $editor_cookie = NULL): void {
    $prepared = [];
    foreach ($requests as $label => $path) {
      $prepared[$label] = [
        'url' => $this->buildUrl((string) $path),
        'cookie' => str_starts_with($label, 'editor') ? $editor_cookie : NULL,
      ];
    }
    $state = \Drupal::service('state');
    $state->delete(GrantsHooks::PROBE_RESULTS);
    $state->set(GrantsHooks::FAULT, ['title' => $title, 'action' => 'probe', 'requests' => $prepared]);
  }

  /**
   * Returns what the probe saw, keyed by label.
   *
   * @return array<string, array<string, mixed>>
   *   Probe results.
   */
  protected function probeResults(): array {
    $state = \Drupal::service('state');
    $state->resetCache();
    $results = $state->get(GrantsHooks::PROBE_RESULTS);
    $this->assertIsArray($results, 'The probe fired during the rebuild.');
    foreach ($results as $label => $result) {
      // Listings must answer 200, so an error page never passes for an empty
      // listing; a node page may be denied.
      if ($label !== 'node') {
        $this->assertSame(200, $result['status'], "Status of the $label probe");
      }
    }
    return $results;
  }

  /**
   * Requests a path outside the test browser, anonymously or with a cookie.
   *
   * @param string $path
   *   The path.
   * @param string|null $cookie
   *   A "name=value" session cookie, or NULL for an anonymous visitor.
   * @param int $status
   *   The status code the response must have, so that an error page can
   *   never pass for an empty listing.
   */
  protected function visit(string $path, ?string $cookie = NULL, int $status = 200): ResponseInterface {
    $headers = $cookie !== NULL ? ['Cookie' => $cookie] : [];
    $response = \Drupal::service('http_client')->request('GET', $this->buildUrl($path), [
      'headers' => $headers,
      'http_errors' => FALSE,
      'allow_redirects' => FALSE,
    ]);
    $this->assertSame($status, $response->getStatusCode(), "Status of $path");
    return $response;
  }

  /**
   * Logs a user in, returns the session cookie and frees the browser again.
   */
  protected function sessionCookieFor(AccountInterface $account): string {
    $this->drupalLogin($account);
    $name = $this->getSessionName();
    $value = $this->getSession()->getCookie($name);
    $this->assertNotEmpty($value);
    // Forget the cookie in the browser without ending the session.
    $this->getSession()->setCookie($name);
    $this->loggedInUser = FALSE;
    return $name . '=' . $value;
  }

  /**
   * Returns the numbers of the acme titles in a page, sorted.
   *
   * @return list<int>
   *   Title numbers.
   */
  protected function titles(string $html): array {
    preg_match_all('/\bacme-(\d+)\b/', $html, $matches);
    $numbers = array_map('intval', array_unique($matches[1]));
    sort($numbers);
    return $numbers;
  }

  /**
   * Returns the numbers one to the node count.
   *
   * @return list<int>
   *   Title numbers.
   */
  protected function allTitles(): array {
    return range(1, static::NODE_COUNT);
  }

  /**
   * Counts the rows of the grants table.
   */
  protected function grantRows(): int {
    return (int) \Drupal::service('database')->select('node_access')->countQuery()->execute()?->fetchField();
  }

  /**
   * Counts the render cache entries whose cache ID starts with a prefix.
   *
   * Views stores its rendered output under "view:VIEW_ID:…"; a row there
   * outlives the response that wrote it, whatever its headers said.
   */
  protected function renderCacheRows(string $prefix): int {
    $database = \Drupal::service('database');
    if (!$database->schema()->tableExists('cache_render')) {
      return 0;
    }
    return (int) $database->select('cache_render', 'c')
      ->condition('cid', $database->escapeLike($prefix) . '%', 'LIKE')
      ->countQuery()
      ->execute()?->fetchField();
  }

  /**
   * Rebuilds immediately from Drush, as "drush php:eval" scripts do.
   */
  protected function drushImmediateRebuild(int $expected_exit = 0): void {
    $this->drush('php:eval', ['\Drupal::service(\Drupal\node\NodeAccessRebuild::class)->rebuild();'], [], NULL, NULL, $expected_exit);
  }

}
