<?php

declare(strict_types=1);

namespace Drupal\di_playground\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Lets visitors send feedback about the page they came from.
 *
 * A form. FormBase already declares $requestStack and $configFactory, so the
 * refactor must assign those rather than redeclare them.
 */
class FeedbackForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'di_playground_feedback';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['page'] = [
      '#type' => 'value',
      '#value' => \Drupal::request()->headers->get('referer', ''),
    ];
    $form['name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Your name'),
      '#default_value' => \Drupal::currentUser()->isAuthenticated() ? \Drupal::currentUser()->getDisplayName() : '',
    ];
    $form['message'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Feedback'),
      '#required' => TRUE,
    ];
    $form['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Send'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (\Drupal::configFactory()->get('di_playground.settings')->get('log_feedback')) {
      \Drupal::logger('di_playground')->info('Feedback from @name about @page: @message', [
        '@name' => $form_state->getValue('name') ?: $this->t('anonymous'),
        '@page' => $form_state->getValue('page') ?: '-',
        '@message' => $form_state->getValue('message'),
      ]);
    }
    \Drupal::messenger()->addStatus($this->t('Thank you for your feedback.'));
  }

}
