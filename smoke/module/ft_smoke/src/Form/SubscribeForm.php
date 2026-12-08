<?php

declare(strict_types=1);

namespace Drupal\ft_smoke\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Newsletter subscription form.
 */
final class SubscribeForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ft_smoke_subscribe';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $terms = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->loadByProperties(['vid' => 'tags']);
    $form['email'] = [
      '#type' => 'email',
      '#title' => $this->t('Email'),
      '#element_validate' => [[static::class, 'validateEmailDomain']],
    ];
    $form['topic'] = [
      '#type' => 'select',
      '#title' => $this->t('Topic'),
      '#options' => array_map(static fn ($term) => $term->label(), $terms),
    ];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Subscribe'),
    ];
    return $form;
  }

  /**
   * Element validate callback: rejects addresses that are not valid.
   */
  public static function validateEmailDomain(array &$element, FormStateInterface $form_state): void {
    if (!\Drupal::service('email.validator')->isValid((string) $element['#value'])) {
      $form_state->setError($element, t('Enter a valid email address.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    \Drupal::messenger()->addStatus($this->t('Subscribed.'));
  }

}
