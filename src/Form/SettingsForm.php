<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\ConfigTarget;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\node_access_rebuild_guard\InvalidationScope;

/**
 * Settings for what happens around a content access rebuild.
 *
 * Values are validated by the config schema's constraints.
 */
class SettingsForm extends ConfigFormBase {

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typedConfigManager,
    protected ModuleHandlerInterface $moduleHandler,
  ) {
    parent::__construct($config_factory, $typedConfigManager);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'node_access_rebuild_guard_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return list<string>
   *   Config names.
   */
  protected function getEditableConfigNames(): array {
    return ['node_access_rebuild_guard.settings'];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $options = [];
    $descriptions = [
      InvalidationScope::Listings->value => $this->t('The node list tags, cached 403 and 404 pages, and every view filtered by content access. The lightest option, but a node page or menu cached before the rebuild stays cached, so content the rebuild hides stays visible there.'),
      InvalidationScope::Rendered->value => $this->t('Also every render cache entry and every HTML page, through the "rendered" tag.'),
      InvalidationScope::Responses->value => $this->t('Also every other cached response, such as JSON:API and REST, through the "http_response" tag. Recommended: a rebuild can change what anyone may see anywhere.'),
    ];
    foreach (InvalidationScope::cases() as $scope) {
      $options[$scope->value] = $scope->label();
    }
    $form['intro'] = [
      '#markup' => '<p>' . $this->t('While content access permissions are rebuilt, responses that depend on them are kept out of the caches. These settings decide what is invalidated when a rebuild ends, how output is handled while it runs, and when a rebuild that stopped reporting progress counts as dead. Past rebuilds are listed under <a href=":report">Content access rebuilds</a>.', [
        ':report' => Url::fromRoute('node_access_rebuild_guard.log')->toString(),
      ]) . '</p>',
    ];
    $form['invalidation'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('When a rebuild ends'),
    ];
    $form['during'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('While a rebuild runs'),
    ];
    $form['timing'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Rebuilds that stop'),
    ];
    $form['repair'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Lost content access records'),
    ];
    $form['invalidation']['scope'] = [
      '#type' => 'radios',
      '#title' => $this->t('Caches to invalidate'),
      '#options' => $options,
      '#config_target' => 'node_access_rebuild_guard.settings:scope',
    ];
    foreach ($descriptions as $value => $description) {
      $form['invalidation']['scope'][$value]['#description'] = $description;
    }

    $form['invalidation']['extra_tags'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Additional cache tags'),
      '#description' => $this->t('One cache tag per line, invalidated together with the above, for example the tags of a block that lists content in a custom way.'),
      '#rows' => 3,
      '#config_target' => new ConfigTarget(
        'node_access_rebuild_guard.settings',
        'extra_tags',
        [static::class, 'tagsToText'],
        [static::class, 'textToTags'],
      ),
    ];

    if ($this->moduleHandler->moduleExists('search_api')) {
      $form['invalidation']['reindex_search'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Reindex content in search indexes that check content access'),
        '#description' => $this->t('Search API copies the content access records into the index, so items indexed during a rebuild, or before one that changed access, carry the wrong access. Queues the content items of every index with the "Content access" processor for reindexing; cron then indexes them in its usual batches.'),
        '#config_target' => 'node_access_rebuild_guard.settings:reindex_search',
      ];
    }

    $form['during']['render_max_age'] = [
      '#type' => 'number',
      '#title' => $this->t('Reuse output for'),
      '#field_suffix' => $this->t('seconds'),
      '#size' => 8,
      '#min' => 0,
      '#max' => 300,
      '#step' => 1,
      '#description' => $this->t('0, the default, renders every response that depends on content access afresh until the rebuild ends, which on a busy site can be heavy for the length of a long rebuild. Above 0, such output may be reused for that many seconds and pages are cached as usual, so visitors can see incomplete listings until the rebuild ends and the caches are invalidated. Requires "@scope" above.', [
        '@scope' => InvalidationScope::Responses->label(),
      ]),
      '#config_target' => new ConfigTarget(
        'node_access_rebuild_guard.settings',
        'render_max_age',
        toConfig: static fn (mixed $value): int => (int) $value,
      ),
    ];

    $form['during']['invalidate_on_start'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Also invalidate the caches when a rebuild starts'),
      '#description' => $this->t('Pages cached before a rebuild keep showing what it revokes until it ends. For a rebuild that withdraws access, this stops serving them at once, at the cost of a cold cache for the length of the rebuild.'),
      '#config_target' => 'node_access_rebuild_guard.settings:invalidate_on_start',
    ];

    $form['timing']['stale_after'] = [
      '#type' => 'number',
      '#title' => $this->t('Stale limit'),
      '#field_suffix' => $this->t('seconds'),
      '#size' => 8,
      '#min' => 60,
      '#max' => 86400,
      '#step' => 1,
      '#description' => $this->t('A rebuild that reports no progress for this long is treated as abandoned: caching resumes and the caches are invalidated. A batch rebuild reports progress with every batch request, an immediate rebuild every few seconds.'),
      '#config_target' => new ConfigTarget(
        'node_access_rebuild_guard.settings',
        'stale_after',
        toConfig: static fn (mixed $value): int => (int) $value,
      ),
    ];

    $form['timing']['max_request_time'] = [
      '#type' => 'number',
      '#title' => $this->t('Longest request time'),
      '#field_suffix' => $this->t('seconds'),
      '#size' => 8,
      '#min' => 0,
      '#max' => 3600,
      '#step' => 1,
      '#description' => $this->t("A page request that started just before a rebuild and ended after it can still store what it rendered from the half-empty grants. When a rebuild is shorter than this, the caches are invalidated a second time once this long has passed since it started. Set it to the longest a request can run on this site, usually PHP's max_execution_time. 0 turns the second invalidation off."),
      '#config_target' => new ConfigTarget(
        'node_access_rebuild_guard.settings',
        'max_request_time',
        toConfig: static fn (mixed $value): int => (int) $value,
      ),
    ];

    $form['repair']['auto_repair'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Rebuild lost content access records on cron'),
      '#description' => $this->t('When cron runs from the command line, rebuild the permissions if the content access records are missing altogether, or a watched rebuild failed or was abandoned. At most @max attempts, an hour apart. A rebuild requested because a module was just installed is left to you.', [
        '@max' => 3,
      ]),
      '#config_target' => 'node_access_rebuild_guard.settings:auto_repair',
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    // Pages stored while output is reused are only removed by the broadest
    // scope; with a narrower one they would outlive the rebuild.
    if ((int) $form_state->getValue('render_max_age') > 0 && $form_state->getValue('scope') !== InvalidationScope::Responses->value) {
      $form_state->setErrorByName('render_max_age', $this->t('Output can only be reused during a rebuild when "@scope" is chosen under %caches, because only that choice removes the pages cached in the meantime.', [
        '@scope' => InvalidationScope::Responses->label(),
        '%caches' => $this->t('Caches to invalidate'),
      ]));
    }
  }

  /**
   * Turns stored cache tags into the textarea value.
   *
   * @param list<string> $tags
   *   Stored tags.
   */
  public static function tagsToText(array $tags): string {
    return implode("\n", $tags);
  }

  /**
   * Turns the textarea value into cache tags.
   *
   * @return list<string>
   *   Tags without blank lines or duplicates.
   */
  public static function textToTags(string $text): array {
    $lines = array_map('trim', preg_split('/\R/', $text) ?: []);
    return array_values(array_unique(array_filter($lines, static fn (string $line): bool => $line !== '')));
  }

}
