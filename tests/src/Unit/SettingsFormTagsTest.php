<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\Unit;

use Drupal\node_access_rebuild_guard\Form\SettingsForm;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the conversion between the tags textarea and configuration.
 */
#[CoversClass(SettingsForm::class)]
#[Group('node_access_rebuild_guard')]
final class SettingsFormTagsTest extends UnitTestCase {

  /**
   * Text becomes a clean list of tags.
   *
   * @param string $text
   *   Textarea input.
   * @param list<string> $expected
   *   Stored tags.
   */
  #[DataProvider('textProvider')]
  public function testTextToTags(string $text, array $expected): void {
    $this->assertSame($expected, SettingsForm::textToTags($text));
  }

  /**
   * Textarea inputs and the tags they store.
   *
   * @return array<string, array{0: string, 1: list<string>}>
   *   Cases.
   */
  public static function textProvider(): array {
    return [
      'empty' => ['', []],
      'blank lines' => ["\n \r\n\t\n", []],
      'one' => ['acme_listing', ['acme_listing']],
      'trimmed' => ["  acme_listing  \n", ['acme_listing']],
      'windows line ends' => [implode("\r\n", ['acme_listing', 'northwind:block']), ['acme_listing', 'northwind:block']],
      'duplicates' => ["acme_listing\nacme_listing\nnode_list", ['acme_listing', 'node_list']],
      // Kept as typed, so the schema's validation reports it.
      'inner space' => ['acme listing', ['acme listing']],
    ];
  }

  /**
   * Tags become one per line, and back again unchanged.
   */
  public function testRoundTrip(): void {
    $tags = ['node_list', 'config:views.view.acme_listing', 'northwind_block'];
    $this->assertSame(implode("\n", $tags), SettingsForm::tagsToText($tags));
    $this->assertSame($tags, SettingsForm::textToTags(SettingsForm::tagsToText($tags)));
    $this->assertSame('', SettingsForm::tagsToText([]));
  }

}
