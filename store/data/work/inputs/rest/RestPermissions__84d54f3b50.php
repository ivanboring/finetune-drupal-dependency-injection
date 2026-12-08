<?php

namespace Drupal\rest;

use Drupal\Component\Utility\NestedArray;

/**
 * Provides rest module permissions.
 */
class RestPermissions
{
    /**
     * Returns an array of REST permissions.
     *
     * @return array
     *   An array of permissions keyed by permission name.
     */
    public function permissions() {
      $permissions = [];
      /** @var \Drupal\rest\RestResourceConfigInterface[] $resource_configs */
      $resource_configs = \Drupal::entityTypeManager()->getStorage('rest_resource_config')->loadMultiple();
      foreach ($resource_configs as $resource_config) {
        $plugin = $resource_config->getResourcePlugin();
  
        // Add the rest resource configuration entity as a dependency to the
        // permissions.
        $permissions += array_map(function (array $permission_info) use ($resource_config) {
          $merge_info['dependencies'][$resource_config->getConfigDependencyKey()] = [
            $resource_config->getConfigDependencyName(),
          ];
          return NestedArray::mergeDeep($permission_info, $merge_info);
        }, $plugin->permissions());
      }
      return $permissions;
    }
}
