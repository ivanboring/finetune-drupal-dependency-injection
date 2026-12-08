<?php

namespace Drupal\system\Form;

use Drupal\Core\Entity\EntityDeleteForm;

/**
 * Builds a form to delete a date format.
 *
 * @internal
 */
class DateFormatDeleteForm extends EntityDeleteForm {

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Are you sure you want to delete the format %name : %format?', [
      '%name' => $this->entity->label(),
      '%format' => \Drupal::service('date.formatter')->format(\Drupal::service('datetime.time')->getRequestTime(), $this->entity->id()),
    ]);
  }

}
