<?php

declare(strict_types=1);

namespace Drupal\Tests\node_access_rebuild_guard\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node_access_rebuild_guard\Outcome;
use Drupal\node_access_rebuild_guard\RebuildGuard;
use Drupal\node_access_rebuild_guard\RebuildMode;
use Drupal\node_access_rebuild_guard\RebuildWindowStorage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks every screen in the admin theme: accessibility, phone width, keys.
 *
 * Accessibility is checked with axe-core against WCAG 2.2 A and AA, when
 * core's JavaScript dependencies are installed (they are where Nightwatch
 * runs). Screenshots of each screen at desktop and phone width go to the
 * browser output directory for the design review.
 */
#[Group('node_access_rebuild_guard')]
#[RunTestsInSeparateProcesses]
final class AdminScreensTest extends WebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'help', 'language', 'node_access_rebuild_guard'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Default Admin ships with Drupal 11.4 and 12; Claro is gone from 12.
    \Drupal::service('theme_installer')->install(['default_admin']);
    $this->config('system.theme')->set('admin', 'default_admin')->save();
    $this->drupalLogin($this->drupalCreateUser([
      'view the administration theme',
      'access administration pages',
      'administer site configuration',
      'access site reports',
      'access help pages',
      'administer node access rebuild guard',
    ]));
  }

  /**
   * Every screen, in every state it has.
   */
  public function testScreens(): void {
    $this->checkScreen('admin/config/system/node-access-rebuild-guard', 'settings');
    $this->checkScreen('admin/reports/node-access-rebuilds', 'report-empty');
    $this->checkScreen('admin/reports/node-access-rebuilds/release', 'release-none');
    $this->checkScreen('admin/help/node_access_rebuild_guard', 'help');

    $guard = \Drupal::service(RebuildGuard::class);
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Completed);
    $guard->finish($guard->begin(RebuildMode::Batch, 'route:node.configure_rebuild_confirm'), Outcome::Failed);
    $open = $guard->begin(RebuildMode::Batch, 'route:node.configure_rebuild_confirm');
    $this->checkScreen('admin/reports/node-access-rebuilds', 'report-running');
    $this->checkScreen('admin/reports/node-access-rebuilds/release', 'release-open');
    // The status report is core's page: only the guard's own entry is ours to
    // judge, at phone width as well.
    $this->checkScreen('admin/reports/status', 'status-running', '.system-status-report__row', 'Node access rebuild guard');

    \Drupal::service('database')->update(RebuildWindowStorage::TABLE)
      ->fields(['heartbeat' => \Drupal::time()->getCurrentTime() - 3600])
      ->condition('id', $open)
      ->execute();
    $this->checkScreen('admin/reports/node-access-rebuilds', 'report-stale');
  }

  /**
   * The screens in core's new default admin theme, right to left.
   */
  public function testScreensInDefaultAdminThemeRightToLeft(): void {
    ConfigurableLanguage::createFromLangcode('ar')->save();
    $this->config('system.site')->set('default_langcode', 'ar')->save();
    \Drupal::service('theme_installer')->install(['default_admin']);
    $this->config('system.theme')->set('admin', 'default_admin')->save();
    $this->rebuildContainer();

    $guard = \Drupal::service(RebuildGuard::class);
    $guard->finish($guard->begin(RebuildMode::Immediate, 'cli'), Outcome::Failed);
    $guard->begin(RebuildMode::Batch, 'route:node.configure_rebuild_confirm');

    foreach ([
      'admin/config/system/node-access-rebuild-guard' => 'rtl-settings',
      'admin/reports/node-access-rebuilds' => 'rtl-report',
      'admin/reports/node-access-rebuilds/release' => 'rtl-release',
    ] as $path => $name) {
      $this->checkScreen($path, $name);
      $this->assertSame('rtl', $this->getSession()->evaluateScript('document.documentElement.getAttribute("dir")'), "$name is laid out right to left.");
    }
  }

  /**
   * The settings form works from the keyboard alone.
   *
   * Real key strokes through WebDriver, not synthetic events, so the browser
   * performs the default actions: Space selects a radio, Enter submits.
   */
  public function testSettingsFormByKeyboard(): void {
    $this->drupalGet('admin/config/system/node-access-rebuild-guard');
    $page = $this->getSession()->getPage();
    /** @var \Drupal\FunctionalJavascriptTests\DrupalSelenium2Driver $driver */
    $driver = $this->getSession()->getDriver();
    $webdriver = $driver->getWebDriverSession();

    $listings = $page->findField('edit-scope-listings');
    $this->assertNotNull($listings);
    $this->getSession()->executeScript('document.getElementById("edit-scope-listings").focus();');
    $webdriver->element('xpath', $listings->getXpath())->postValue(['text' => ' ']);
    $this->assertTrue($listings->isChecked(), 'Space selects the focused radio.');

    $stale = $page->findField('edit-stale-after');
    $this->assertNotNull($stale);
    // Focus is visible: the admin theme draws an outline or a box shadow.
    $this->getSession()->executeScript('document.getElementById("edit-stale-after").focus();');
    $focus_style = $this->getSession()->evaluateScript('(function (s) { return s.outlineStyle + "|" + s.boxShadow; })(getComputedStyle(document.activeElement))');
    $this->assertNotSame('none|none', $focus_style, 'The focused field shows a focus indicator.');
    $stale->setValue('900');
    // Enter in a text field submits the form.
    $webdriver->element('xpath', $stale->getXpath())->postValue(['text' => "\u{E007}"]);
    $this->assertSession()->waitForText('The configuration options have been saved.');
    $config = $this->config('node_access_rebuild_guard.settings');
    $this->assertSame('listings', $config->get('scope'));
    $this->assertSame(900, $config->get('stale_after'));
  }

  /**
   * Checks one screen at desktop and phone width.
   */
  protected function checkScreen(string $path, string $name, string $scope = 'main', string $scope_text = ''): void {
    // Elements whose right edge may not pass the viewport: everything inside
    // the scope elements that contain the given text.
    $roots = 'Array.from(document.querySelectorAll(' . json_encode($scope) . ')).filter(function (r) { return r.textContent.indexOf(' . json_encode($scope_text) . ') !== -1; })';
    $session = $this->getSession();
    foreach (['desktop' => [1280, 900], 'phone' => [375, 812]] as $size => [$width, $height]) {
      $session->resizeWindow($width, $height);
      $this->drupalGet($path);
      $this->assertNotNull($this->assertSession()->waitForElementVisible('css', 'main'), "$name renders.");
      $this->assertSession()->pageTextNotContains('The website encountered an unexpected error.');
      $this->assertGreaterThan(0, $session->evaluateScript($roots . '.length'), "$name has the content to check.");
      $culprits = $session->evaluateScript($roots . '.flatMap(function (r) { return Array.from(r.querySelectorAll("*")); }).filter(function (e) { return e.getBoundingClientRect().right > document.documentElement.clientWidth + 1; }).slice(-5).map(function (e) { return e.tagName + "." + e.className + ": " + (e.textContent || "").trim().slice(0, 60); }).join(" | ")');
      $this->assertSame('', $culprits, "$name runs past the right edge at $size width.");
      $this->createScreenshot($this->screenshotPath("$name-$size"));
      $this->assertNoAxeViolations($name . " ($size)", $roots);
    }
  }

  /**
   * Runs axe-core on the page, if it is installed, and fails on violations.
   */
  protected function assertNoAxeViolations(string $label, string $roots): void {
    $axe = DRUPAL_ROOT . '/core/node_modules/axe-core/axe.min.js';
    if (!is_file($axe)) {
      // Without core's JavaScript dependencies there is no axe; the layout and
      // keyboard checks above still run.
      return;
    }
    $session = $this->getSession();
    $session->executeScript((string) file_get_contents($axe));
    $session->executeScript('window.__nargAxe = undefined; axe.run(' . $roots . '[0] || document, {runOnly: {type: "tag", values: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"]}}).then(function (r) { window.__nargAxe = r.violations.map(function (v) { return v.id + ": " + v.help + " (" + v.nodes.map(function (n) { return n.target.join(" "); }).join(", ") + ")"; }); });');
    $this->assertTrue($session->wait(20000, 'window.__nargAxe !== undefined'), "axe finished on $label.");
    $violations = $session->evaluateScript('window.__nargAxe');
    $this->assertSame([], $violations, "WCAG 2.2 AA violations on $label.");
  }

  /**
   * Returns where to put a screenshot.
   */
  protected function screenshotPath(string $name): string {
    $directory = getenv('BROWSERTEST_OUTPUT_DIRECTORY') ?: sys_get_temp_dir();
    return rtrim($directory, '/') . '/node_access_rebuild_guard-' . $name . '.png';
  }

}
