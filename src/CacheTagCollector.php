<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Works out which cache tags to invalidate when a rebuild window closes.
 */
class CacheTagCollector {

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly EntityTypeBundleInfoInterface $bundleInfo,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly NodeAccessViews $nodeAccessViews,
  ) {}

  /**
   * Returns the configured invalidation scope.
   */
  public function scope(): InvalidationScope {
    $value = $this->configFactory->get('node_access_rebuild_guard.settings')->get('scope');
    return InvalidationScope::tryFrom((string) $value) ?? InvalidationScope::Responses;
  }

  /**
   * Returns the tags to invalidate for a scope.
   *
   * @return list<string>
   *   Cache tags, without duplicates.
   */
  public function collect(InvalidationScope $scope): array {
    $node_type = $this->entityTypeManager->getDefinition('node');
    // The same list tags core invalidates when a node is saved: a rebuild
    // changes which nodes a listing may show, as a save does.
    $tags = array_values($node_type->getListCacheTags());
    foreach (array_keys($this->bundleInfo->getBundleInfo('node')) as $bundle) {
      $tags = Cache::mergeTags($tags, array_values($node_type->getBundleListCacheTags((string) $bundle)));
    }
    // A node page denied during the rebuild is cached as a 403.
    $tags = Cache::mergeTags($tags, ['4xx-response']);
    $tags = Cache::mergeTags($tags, $this->nodeAccessViews->cacheTags());
    $tags = Cache::mergeTags($tags, $scope->broadTags());
    $extra = $this->configFactory->get('node_access_rebuild_guard.settings')->get('extra_tags');
    if (is_array($extra)) {
      $tags = Cache::mergeTags($tags, array_values(array_filter(array_map('strval', $extra))));
    }
    return $tags;
  }

}
