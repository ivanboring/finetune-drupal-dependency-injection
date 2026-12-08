<?php

namespace Drupal\user\Plugin\views\argument;

use Drupal\views\Attribute\ViewsArgument;
use Drupal\views\Plugin\views\argument\ManyToOne;

/**
 * Allow role ID(s) as argument.
 *
 * @ingroup views_argument_handlers
 */
#[ViewsArgument(
 id: 'user__roles_rid'
)]
class RolesRid extends ManyToOne {

  /**
   * {@inheritdoc}
   */
  public function titleQuery() {
    $entities = \Drupal::entityTypeManager()->getStorage('user_role')->loadMultiple($this->value);
    $titles = [];
    foreach ($entities as $entity) {
      $titles[] = $entity->label();
    }
    return $titles;
  }

}
