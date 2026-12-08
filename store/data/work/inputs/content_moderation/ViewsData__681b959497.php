<?php

namespace Drupal\content_moderation;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Provides the content_moderation views integration.
 *
 * @internal
 */
class ViewsData {

  use StringTranslationTrait;

  /**
   * Returns the views data.
   *
   * @return array
   *   The views data.
   */
  public function getViewsData() {
    $data = [];

    $entity_types_with_moderation = array_filter(\Drupal::entityTypeManager()->getDefinitions(), function (EntityTypeInterface $type) {
      return \Drupal::service('content_moderation.moderation_information')->isModeratedEntityType($type);
    });

    foreach ($entity_types_with_moderation as $entity_type) {
      $table = $entity_type->getDataTable() ?: $entity_type->getBaseTable();

      $data[$table]['moderation_state'] = [
        'title' => $this->t('Moderation state'),
        'field' => [
          'id' => 'moderation_state_field',
          'default_formatter' => 'content_moderation_state',
          'field_name' => 'moderation_state',
        ],
        'filter' => ['id' => 'moderation_state_filter', 'allow empty' => TRUE],
        'sort' => ['id' => 'moderation_state_sort'],
      ];

      $revision_table = $entity_type->getRevisionDataTable() ?: $entity_type->getRevisionTable();
      if ($revision_table !== NULL) {
        $data[$revision_table]['moderation_state'] = [
          'title' => $this->t('Moderation state'),
          'field' => [
            'id' => 'moderation_state_field',
            'default_formatter' => 'content_moderation_state',
            'field_name' => 'moderation_state',
          ],
          'filter' => ['id' => 'moderation_state_filter', 'allow empty' => TRUE],
          'sort' => ['id' => 'moderation_state_sort'],
        ];
      }
    }

    return $data;
  }

}
