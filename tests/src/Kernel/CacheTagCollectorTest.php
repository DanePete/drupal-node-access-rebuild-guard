<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Kernel;

use Drupal\node_access_rebuild_guard\CacheTagCollector;
use Drupal\node_access_rebuild_guard\InvalidationScope;
use Drupal\node_access_rebuild_guard\NodeAccessViews;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests which tags each invalidation scope covers.
 */
#[CoversClass(CacheTagCollector::class)]
#[CoversClass(NodeAccessViews::class)]
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class CacheTagCollectorTest extends GuardKernelTestBase {

  /**
   * Every scope covers listings, bundles, 4xx pages and node access views.
   */
  public function testScopes(): void {
    // A users view is not filtered by node access, so its tag stays out.
    View::create([
      'id' => 'northwind_people',
      'label' => 'Northwind people',
      'base_table' => 'users_field_data',
      'display' => [
        'default' => [
          'display_plugin' => 'default',
          'id' => 'default',
          'display_options' => [],
        ],
      ],
    ])->save();
    // A second enabled node view, made here rather than relying on the views
    // core ships, which differ between major versions.
    View::create([
      'id' => 'acme_recent',
      'label' => 'Acme recent',
      'base_table' => 'node_field_data',
      'display' => [
        'default' => [
          'display_plugin' => 'default',
          'id' => 'default',
          'display_options' => [],
        ],
      ],
    ])->save();
    // A disabled node view is skipped.
    View::create([
      'id' => 'acme_archive',
      'label' => 'Acme archive',
      'base_table' => 'node_field_data',
      'status' => FALSE,
      'display' => [
        'default' => [
          'display_plugin' => 'default',
          'id' => 'default',
          'display_options' => [],
        ],
      ],
    ])->save();

    $collector = \Drupal::service(CacheTagCollector::class);
    $listings = $collector->collect(InvalidationScope::Listings);
    foreach (['4xx-response', 'config:views.view.acme_listing', 'node_list', 'node_list:article', 'node_list:page'] as $tag) {
      $this->assertContains($tag, $listings);
    }
    $this->assertContains('config:views.view.acme_recent', $listings);
    $this->assertNotContains('config:views.view.northwind_people', $listings);
    $this->assertNotContains('config:views.view.acme_archive', $listings);
    $this->assertNotContains('rendered', $listings);
    $this->assertNotContains('http_response', $listings);

    $this->assertEqualsCanonicalizing([...$listings, 'rendered'], $collector->collect(InvalidationScope::Rendered));
    $this->assertEqualsCanonicalizing([...$listings, 'rendered', 'http_response'], $collector->collect(InvalidationScope::Responses));
  }

  /**
   * The default scope is every response, and the setting changes it.
   */
  public function testConfiguredScope(): void {
    $collector = \Drupal::service(CacheTagCollector::class);
    $this->assertSame(InvalidationScope::Responses, $collector->scope());
    $this->config('node_access_rebuild_guard.settings')->set('scope', 'listings')->save();
    $this->assertSame(InvalidationScope::Listings, $collector->scope());
  }

  /**
   * Extra tags are added once, after the others.
   */
  public function testExtraTags(): void {
    $this->config('node_access_rebuild_guard.settings')->set('extra_tags', ['northwind_block', 'node_list'])->save();
    $tags = \Drupal::service(CacheTagCollector::class)->collect(InvalidationScope::Listings);
    $this->assertContains('northwind_block', $tags);
    $this->assertCount(1, array_keys($tags, 'node_list', TRUE));
  }

  /**
   * Without Views there are no view tags, and nothing breaks.
   */
  public function testWithoutViews(): void {
    \Drupal::service('module_installer')->uninstall(['node_access_rebuild_guard_test', 'views']);
    $tags = \Drupal::service(CacheTagCollector::class)->collect(InvalidationScope::Listings);
    $this->assertEqualsCanonicalizing(['4xx-response', 'node_list', 'node_list:article', 'node_list:page'], $tags);
    $this->assertSame([], \Drupal::service(NodeAccessViews::class)->cacheTags());
  }

}
