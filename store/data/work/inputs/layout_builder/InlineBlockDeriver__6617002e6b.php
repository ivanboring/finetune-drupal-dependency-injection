<?php

namespace Drupal\layout_builder\Plugin\Derivative;

use Drupal\Component\Plugin\Derivative\DeriverBase;
use Drupal\Core\Plugin\Discovery\ContainerDeriverInterface;

/**
 * Provides inline block plugin definitions for all block types.
 *
 * @internal
 *   Plugin derivers are internal.
 */
class InlineBlockDeriver extends DeriverBase implements ContainerDeriverInterface {

  /**
   * {@inheritdoc}
   */
  public function getDerivativeDefinitions($base_plugin_definition) {
    $this->derivatives = [];
    if (\Drupal::entityTypeManager()->hasDefinition('block_content_type')) {
      $block_content_types = \Drupal::entityTypeManager()->getStorage('block_content_type')->loadMultiple();
      foreach ($block_content_types as $id => $type) {
        $this->derivatives[$id] = $base_plugin_definition;
        $this->derivatives[$id]['admin_label'] = $type->label();
        $this->derivatives[$id]['config_dependencies'][$type->getConfigDependencyKey()][] = $type->getConfigDependencyName();
      }
    }
    return parent::getDerivativeDefinitions($base_plugin_definition);
  }

}
