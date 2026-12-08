<?php

namespace Drupal\views\Plugin\views\argument;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\views\Attribute\ViewsArgument;

/**
 * Argument handler to accept an entity reference ID value.
 *
 * This handler accepts entity reference ID values. The definition defines the
 * `target_entity_type_id` parameter to determine what kind of ID to load.
 * Entity ID values that are directly part of an entity are handled by
 * EntityArgument.
 *
 * @see \Drupal\views\Plugin\views\argument\EntityArgument
 *
 * @ingroup views_argument_handlers
 */
#[ViewsArgument(
  id: 'entity_target_id'
)]
class EntityReferenceArgument extends NumericArgument implements ContainerFactoryPluginInterface {

  /**
   * {@inheritdoc}
   */
  public function titleQuery() {
    $titles = [];

    $entities = \Drupal::service('entity_type.manager')->getStorage($this->definition['target_entity_type_id'])->loadMultiple($this->value);
    foreach ($entities as $entity) {
      $titles[$entity->id()] = \Drupal::service(\Drupal\Core\Entity\EntityRepositoryInterface::class)->getTranslationFromContext($entity)->label();
    }
    return $titles;
  }

  /**
   * {@inheritdoc}
   */
  public function summaryName($data) {
    $id = $data->{$this->name_alias};
    $entity = $id ? \Drupal::service('entity_type.manager')->getStorage($this->definition['target_entity_type_id'])->load($id) : NULL;
    if ($entity) {
      return \Drupal::service(\Drupal\Core\Entity\EntityRepositoryInterface::class)->getTranslationFromContext($entity)->label();
    }
    if (($id === NULL || $id === '') && isset($this->definition['empty field name'])) {
      return $this->definition['empty field name'];
    }
    return $id;
  }

}
