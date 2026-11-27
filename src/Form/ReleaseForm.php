<?php

declare(strict_types=1);

namespace Drupal\node_access_rebuild_guard\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\node_access_rebuild_guard\OriginLabel;
use Drupal\node_access_rebuild_guard\RebuildGuard;

/**
 * Confirms releasing a rebuild window that has stopped responding.
 *
 * Its services are protected and not readonly, because a form object is
 * serialized with its form state.
 */
class ReleaseForm extends ConfirmFormBase {

  public function __construct(
    protected RebuildGuard $guard,
    protected DateFormatterInterface $dateFormatter,
    protected TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'node_access_rebuild_guard_release';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Release the running content access rebuild?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('Only do this when you know the rebuild has died, for example because its process was killed. Caching resumes at once and the caches are invalidated, but the content access records stay incomplete until permissions are rebuilt. If the rebuild is in fact still running, it will invalidate the caches again when it finishes.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Release');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('node_access_rebuild_guard.log');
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
    $window = $this->guard->openWindow();
    if ($window === NULL) {
      $form['none'] = [
        '#markup' => '<p>' . $this->t('No content access rebuild is running.') . '</p>',
      ];
      $form['back'] = [
        '#type' => 'link',
        '#title' => $this->t('Back to content access rebuilds'),
        '#url' => $this->getCancelUrl(),
      ];
      // The answer changes the moment a rebuild starts.
      $form['#cache']['max-age'] = 0;
      return $form;
    }
    $form = parent::buildForm($form, $form_state);
    // It ends cache protection while grants may still be missing.
    $form['actions']['submit']['#button_type'] = 'danger';
    $now = (int) $this->time->getCurrentTime();
    $form['window'] = [
      '#theme' => 'item_list',
      '#weight' => -10,
      '#items' => [
        $this->t('Started @ago ago (@mode, from @origin).', [
          '@ago' => $this->dateFormatter->formatInterval(max(1, $now - $window->started)),
          '@mode' => $window->mode->label(),
          '@origin' => OriginLabel::label($window->origin),
        ]),
        $this->t('Last progress @ago ago.', [
          '@ago' => $this->dateFormatter->formatInterval(max(1, $now - $window->heartbeat)),
        ]),
      ],
    ];
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($this->guard->release() !== NULL) {
      $this->messenger()->addStatus($this->t('The rebuild was released and the caches were invalidated. Rebuild the permissions to restore the content access records.'));
    }
    else {
      $this->messenger()->addStatus($this->t('No content access rebuild was running.'));
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
