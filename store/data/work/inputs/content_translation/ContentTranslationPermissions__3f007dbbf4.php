<?php

namespace Drupal\content_translation;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Provides dynamic permissions for the content_translation module.
 */
class ContentTranslationPermissions
{
    use StringTranslationTrait;
    /**
     * Returns an array of content translation permissions.
     *
     * @return array
     *   An associative array of permissions keyed by permission name.
     */
    public function contentPermissions() {
      $permissions = [];
      // Create a translate permission for each enabled entity type and
      // (optionally) bundle.
      foreach (\Drupal::service('entity_type.manager')->getDefinitions() as $entity_type_id => $entity_type) {
        if ($permission_granularity = $entity_type->getPermissionGranularity()) {
          switch ($permission_granularity) {
            case 'bundle':
              foreach (\Drupal::service('entity_type.bundle.info')->getBundleInfo($entity_type_id) as $bundle => $bundle_info) {
                if (\Drupal::service('content_translation.manager')->isEnabled($entity_type_id, $bundle)) {
                  $permissions["translate $bundle $entity_type_id"] = $this->buildBundlePermission($entity_type, $bundle, $bundle_info);
                }
              }
              break;
  
            case 'entity_type':
              if (\Drupal::service('content_translation.manager')->isEnabled($entity_type_id)) {
                $permissions["translate $entity_type_id"] = [
                  'title' => $this->t('Translate @entity_label', ['@entity_label' => $entity_type->getSingularLabel()]),
                  'dependencies' => ['module' => [$entity_type->getProvider()]],
                ];
              }
              break;
          }
        }
      }
  
      return $permissions;
    }
    /**
     * Builds a content translation permission array for a bundle.
     *
     * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
     *   The entity type.
     * @param string $bundle
     *   The bundle to build the translation permission for.
     * @param array $bundle_info
     *   The bundle info.
     *
     * @return array
     *   The permission details, keyed by 'title' and 'dependencies'.
     */
    private function buildBundlePermission(EntityTypeInterface $entity_type, string $bundle, array $bundle_info) {
      $permission = [
        'title' => $this->t('Translate %bundle_label @entity_label', [
          '@entity_label' => $entity_type->getSingularLabel(),
          '%bundle_label' => $bundle_info['label'] ?? $bundle,
        ]),
      ];
  
      // If the entity type uses bundle entities, add a dependency on the bundle.
      $bundle_entity_type = $entity_type->getBundleEntityType();
      if ($bundle_entity_type && $bundle_entity = \Drupal::service('entity_type.manager')->getStorage($bundle_entity_type)->load($bundle)) {
        $permission['dependencies'][$bundle_entity->getConfigDependencyKey()][] = $bundle_entity->getConfigDependencyName();
      }
      else {
        $permission['dependencies']['module'][] = $entity_type->getProvider();
      }
      return $permission;
    }
}
