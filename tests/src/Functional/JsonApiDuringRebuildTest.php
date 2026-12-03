<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Functional;

use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Serves JSON:API requests while the grants are being rebuilt.
 *
 * JSON:API checks access to each node inside its controller, which core runs
 * in a render context and whose response carries its own cacheability. Any
 * metadata rendered into that context fails the whole response, so the guard
 * must protect such a response without rendering into it.
 */
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class JsonApiDuringRebuildTest extends RebuildScenarioTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'views',
    'page_cache',
    'dynamic_page_cache',
    'serialization',
    'jsonapi',
    'node_access_rebuild_guard_test',
    'node_access_rebuild_guard',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // JSON:API adds the route of the article type created in the parent.
    \Drupal::service('router.builder')->rebuild();
  }

  /**
   * JSON:API requests answered from inside an immediate rebuild.
   */
  public function testJsonApiDuringImmediateRebuild(): void {
    $editor_cookie = $this->sessionCookieFor($this->editor);
    $nodes = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['title' => 'acme-20']);
    $node = reset($nodes);
    $this->assertNotFalse($node);
    $uuid = $node->uuid();
    $this->armProbe('acme-15', [
      'anonymous-list' => 'jsonapi/node/article',
      'anonymous-one' => "jsonapi/node/article/$uuid",
      'editor-list' => 'jsonapi/node/article',
      'editor-one' => "jsonapi/node/article/$uuid",
    ], $editor_cookie);

    $this->drushImmediateRebuild();

    // probeResults() asserts that every request answered 200.
    $probe = $this->probeResults();
    $half = range(16, static::NODE_COUNT);
    foreach (['anonymous-list', 'editor-list'] as $label) {
      $this->assertSame($half, $this->titles($probe[$label]['body']), $label);
    }
    foreach (['anonymous-one', 'editor-one'] as $label) {
      $this->assertSame([20], $this->titles($probe[$label]['body']), $label);
    }
    foreach ($probe as $label => $result) {
      $this->assertStringContainsString('no-cache', $result['cache_control'], "$label is not stored by proxies.");
    }
    $this->assertStringStartsWith('UNCACHEABLE', $probe['anonymous-list']['page_cache']);
    $this->assertStringStartsWith('UNCACHEABLE', $probe['editor-list']['dynamic_cache']);

    \Drupal::service('state')->resetCache();
    $this->assertSame(Outcome::Completed, \Drupal::service(RebuildGuard::class)->lastClosedWindow()?->outcome);
    $this->assertSame($this->allTitles(), $this->titles((string) $this->visit('jsonapi/node/article')->getBody()));
  }

}
