<?php

namespace Drupal\field_ui;

use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Provides dynamic permissions of the field_ui module.
 */
class FieldUiPermissions
{
    use StringTranslationTrait;
    /**
     * Returns an array of field UI permissions.
     *
     * @return array
     *   An array of field UI permissions keyed by permission name.
     */
    public function fieldPermissions() {
      $permissions = [];
  
      foreach (\Drupal::entityTypeManager()->getDefinitions() as $entity_type_id => $entity_type) {
        if ($entity_type->get('field_ui_base_route')) {
          // The permissions depend on the module that provides the entity.
          $dependencies = ['module' => [$entity_type->getProvider()]];
          // Create a permission for each fieldable entity to manage
          // the fields and the display.
          $permissions['administer ' . $entity_type_id . ' fields'] = [
            'title' => $this->t('%entity_label: Administer fields', ['%entity_label' => $entity_type->getLabel()]),
            'restrict access' => TRUE,
            'dependencies' => $dependencies,
          ];
          $permissions['administer ' . $entity_type_id . ' form display'] = [
            'title' => $this->t('%entity_label: Administer form display', ['%entity_label' => $entity_type->getLabel()]),
            'dependencies' => $dependencies,
          ];
          $permissions['administer ' . $entity_type_id . ' display'] = [
            'title' => $this->t('%entity_label: Administer display', ['%entity_label' => $entity_type->getLabel()]),
            'dependencies' => $dependencies,
          ];
        }
      }
  
      return $permissions;
    }
}
