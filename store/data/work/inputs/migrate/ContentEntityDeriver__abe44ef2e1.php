<?php

namespace Drupal\migrate\Plugin\migrate\source;

use Drupal\Component\Plugin\Derivative\DeriverBase;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Plugin\Discovery\ContainerDeriverInterface;

/**
 * Deriver for content entity source plugins.
 */
class ContentEntityDeriver extends DeriverBase implements ContainerDeriverInterface {

  /**
   * {@inheritdoc}
   */
  public function getDerivativeDefinitions($base_plugin_definition): ?array {
    $this->derivatives = [];
    foreach (\Drupal::entityTypeManager()->getDefinitions() as $id => $definition) {
      if ($definition instanceof ContentEntityTypeInterface) {
        $this->derivatives[$id] = $base_plugin_definition;
        // Provide entity_type so the source can be used apart from a deriver.
        $this->derivatives[$id]['entity_type'] = $id;
      }
    }
    return parent::getDerivativeDefinitions($base_plugin_definition);
  }

}
