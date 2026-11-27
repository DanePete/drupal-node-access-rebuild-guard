<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\node\NodeInterface;
use GuzzleHttp\ClientInterface;

/**
 * A made-up grant module, plus faults the tests inject into a rebuild.
 *
 * Grants: every account gets acme_public:1; accounts with "view acme private
 * content" also get acme_private:1. A published node is in acme_private when
 * its title is listed in the FAULT_PRIVATE state key, otherwise in
 * acme_public.
 *
 * Faults fire once, while grants are acquired for the node with the given
 * title, that is, in the middle of a rebuild:
 * - probe: request the given URLs from this process, anonymously or with a
 *   session cookie, and store what came back. The web server answers while
 *   the grants table is half rebuilt, which is what a real visitor would see.
 * - throw: throw an exception, like a broken grant module.
 * - exit: end the process, like a fatal error or a time limit.
 */
class GrantsHooks {

  public const FAULT = 'node_access_rebuild_guard_test.fault';

  public const PROBE_RESULTS = 'node_access_rebuild_guard_test.probe_results';

  public const PRIVATE_TITLES = 'node_access_rebuild_guard_test.private_titles';

  public function __construct(
    protected readonly StateInterface $state,
    protected readonly ClientInterface $httpClient,
  ) {}

  /**
   * Implements hook_node_grants().
   *
   * @return array<string, list<int>>
   *   Grants.
   */
  #[Hook('node_grants')]
  public function nodeGrants(AccountInterface $account, string $operation): array {
    $grants = ['acme_public' => [1]];
    if ($account->hasPermission('view acme private content')) {
      $grants['acme_private'] = [1];
    }
    return $grants;
  }

  /**
   * Implements hook_node_access_records().
   *
   * @return list<array<string, mixed>>
   *   Grant records.
   */
  #[Hook('node_access_records')]
  public function nodeAccessRecords(NodeInterface $node): array {
    $this->fault($node);
    if (!$node->isPublished()) {
      return [];
    }
    $private = in_array($node->label(), (array) $this->state->get(self::PRIVATE_TITLES, []), TRUE);
    return [
      [
        'realm' => $private ? 'acme_private' : 'acme_public',
        'gid' => 1,
        'grant_view' => 1,
        'grant_update' => 0,
        'grant_delete' => 0,
      ],
    ];
  }

  /**
   * Fires the injected fault for this node, once.
   */
  protected function fault(NodeInterface $node): void {
    $fault = $this->state->get(self::FAULT);
    if (!is_array($fault) || ($fault['title'] ?? NULL) !== $node->label()) {
      return;
    }
    $this->state->delete(self::FAULT);
    switch ($fault['action'] ?? '') {
      case 'probe':
        $results = [];
        foreach ((array) ($fault['requests'] ?? []) as $label => $request) {
          $headers = [];
          if (!empty($request['cookie'])) {
            $headers['Cookie'] = (string) $request['cookie'];
          }
          $response = $this->httpClient->request('GET', (string) $request['url'], [
            'headers' => $headers,
            'http_errors' => FALSE,
            'allow_redirects' => FALSE,
          ]);
          $results[$label] = [
            'status' => $response->getStatusCode(),
            'page_cache' => $response->getHeaderLine('X-Drupal-Cache'),
            'dynamic_cache' => $response->getHeaderLine('X-Drupal-Dynamic-Cache'),
            'cache_control' => $response->getHeaderLine('Cache-Control'),
            'body' => (string) $response->getBody(),
          ];
        }
        $this->state->set(self::PROBE_RESULTS, $results);
        break;

      case 'throw':
        throw new \RuntimeException('Acme grant module failed for ' . $node->label());

      case 'exit':
        exit(3);
    }
  }

}
