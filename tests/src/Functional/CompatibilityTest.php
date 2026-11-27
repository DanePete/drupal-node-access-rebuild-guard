<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Functional;

use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Runs a guarded rebuild on a setup unlike the main scenarios.
 *
 * No internal page cache (the dynamic page cache still caches pages for
 * anonymous visitors), and a multilingual site with content in English,
 * French and Arabic, where core's node access query filters grants by
 * language. Stark, because it is the front-end theme both Drupal 11 and 12
 * ship.
 */
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class CompatibilityTest extends RebuildScenarioTestBase {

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
    'dynamic_page_cache',
    'language',
    'node_access_rebuild_guard_test',
    'node_access_rebuild_guard',
  ];

  /**
   * A multilingual site without the page cache, rebuilt from Drush.
   */
  public function testMultilingualWithoutPageCache(): void {
    // The testing profile turns the internal page cache on; turn it off.
    if (\Drupal::service('module_handler')->moduleExists('page_cache')) {
      \Drupal::service('module_installer')->uninstall(['page_cache']);
    }
    ConfigurableLanguage::createFromLangcode('fr')->save();
    ConfigurableLanguage::createFromLangcode('ar')->save();
    $this->rebuildContainer();
    $this->assertTrue(\Drupal::service('language_manager')->isMultilingual());
    // Move a third of the nodes to French and a third to Arabic, so that the
    // grants table holds rows in three languages.
    $storage = \Drupal::service('entity_type.manager')->getStorage('node');
    foreach ($storage->loadMultiple() as $node) {
      $langcode = match ((int) $node->id() % 3) {
        1 => 'fr',
        2 => 'ar',
        default => 'en',
      };
      $node->set('langcode', $langcode)->save();
    }
    $languages = (array) \Drupal::service('database')->select('node_access', 'na')
      ->fields('na', ['langcode'])
      // Leave out core's default grant row, which has no language.
      ->condition('nid', 0, '>')
      ->distinct()
      ->execute()?->fetchCol();
    sort($languages);
    $this->assertSame(['ar', 'en', 'fr'], $languages);

    $this->armProbe('acme-15', [
      'anonymous' => 'acme-listing',
      'anonymous-french' => 'fr/acme-listing',
    ]);
    $this->drushImmediateRebuild();

    $probe = $this->probeResults();
    $half = range(16, static::NODE_COUNT);
    foreach (['anonymous', 'anonymous-french'] as $label) {
      $this->assertSame($half, $this->titles($probe[$label]['body']), $label);
      // Without the page cache there is no X-Drupal-Cache header at all; the
      // dynamic page cache refuses the response instead.
      $this->assertSame('', $probe[$label]['page_cache'], $label);
      $this->assertStringStartsWith('UNCACHEABLE', $probe[$label]['dynamic_cache'], $label);
      $this->assertStringContainsString('no-cache', $probe[$label]['cache_control'], $label);
    }

    \Drupal::service('state')->resetCache();
    $this->assertSame(Outcome::Completed, \Drupal::service(RebuildGuard::class)->lastClosedWindow()?->outcome);
    foreach (['acme-listing', 'fr/acme-listing', 'ar/acme-listing'] as $path) {
      $this->assertSame($this->allTitles(), $this->titles((string) $this->visit($path)->getBody()), $path);
      $second = $this->visit($path);
      $this->assertSame('HIT', $second->getHeaderLine('X-Drupal-Dynamic-Cache'), "$path is cached again once the rebuild is over.");
      $this->assertSame($this->allTitles(), $this->titles((string) $second->getBody()), $path);
    }
    // The Arabic page is laid out right to left by the theme, untouched.
    $this->assertStringContainsString('dir="rtl"', (string) $this->visit('ar/acme-listing')->getBody());
  }

}
