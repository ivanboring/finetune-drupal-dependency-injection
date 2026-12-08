<?php

declare(strict_types=1);

namespace Drupal\di_playground\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Settings for the playground.
 *
 * A config form: the refactor must keep the two arguments ConfigFormBase's
 * constructor needs and pass them on.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'di_playground_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['di_playground.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('di_playground.settings');
    $form['recent_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Articles in the recent articles block'),
      '#min' => 1,
      '#max' => 50,
      '#default_value' => $config->get('recent_limit'),
    ];
    $form['log_feedback'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Log feedback messages'),
      '#default_value' => $config->get('log_feedback'),
      '#disabled' => !\Drupal::moduleHandler()->moduleExists('dblog'),
      '#description' => \Drupal::moduleHandler()->moduleExists('dblog') ? '' : $this->t('Enable the Database Logging module to use this.'),
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('di_playground.settings')
      ->set('recent_limit', (int) $form_state->getValue('recent_limit'))
      ->set('log_feedback', (bool) $form_state->getValue('log_feedback'))
      ->save();
    \Drupal::service('cache_tags.invalidator')->invalidateTags(['node_list']);
    parent::submitForm($form, $form_state);
  }

}
