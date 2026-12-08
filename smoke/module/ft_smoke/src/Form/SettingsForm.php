<?php

declare(strict_types=1);

namespace Drupal\ft_smoke\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Settings for the smoke module.
 */
final class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ft_smoke_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['ft_smoke.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $last_run = \Drupal::state()->get('ft_smoke.last_run', 0);
    $form['last_run'] = [
      '#type' => 'item',
      '#title' => $this->t('Last run'),
      '#markup' => $last_run ? \Drupal::service('date.formatter')->format($last_run, 'medium') : $this->t('Never'),
    ];
    $form['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enabled'),
      '#default_value' => $this->config('ft_smoke.settings')->get('enabled'),
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('ft_smoke.settings')
      ->set('enabled', (bool) $form_state->getValue('enabled'))
      ->save();
    \Drupal::state()->set('ft_smoke.last_run', \Drupal::time()->getRequestTime());
    parent::submitForm($form, $form_state);
  }

}
