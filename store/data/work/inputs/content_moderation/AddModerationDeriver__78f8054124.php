<?php

declare(strict_types=1);

namespace Drupal\content_moderation\Plugin\ConfigAction;

// cspell:ignore inflector

use Drupal\Component\Plugin\Derivative\DeriverBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\Discovery\ContainerDeriverInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\String\Inflector\EnglishInflector;

/**
 * Deriver for moderation config actions plugins.
 */
final class AddModerationDeriver extends DeriverBase implements ContainerDeriverInterface {

  use StringTranslationTrait;

  /**
   * {@inheritdoc}
   */
  public function getDerivativeDefinitions($base_plugin_definition) {
    $inflector = new EnglishInflector();

    foreach (\Drupal::service(EntityTypeManagerInterface::class)->getDefinitions() as $id => $entity_type) {
      if ($bundle_entity_type = $entity_type->getBundleEntityType()) {
        /** @var \Drupal\Core\Entity\EntityTypeInterface $bundle_entity_type */
        $bundle_entity_type = \Drupal::service(EntityTypeManagerInterface::class)->getDefinition($bundle_entity_type);
        // Convert unique plugin IDs, like `taxonomy_vocabulary`, into strings
        // like `TaxonomyVocabulary`.
        $suffix = Container::camelize($bundle_entity_type->id());
        [$suffix] = $inflector->pluralize($suffix);
        $this->derivatives["add{$suffix}"] = [
          'target_entity_type' => $id,
          'admin_label' => $this->t('Add moderation to all @bundles', [
            '@bundles' => $bundle_entity_type->getPluralLabel() ?: $bundle_entity_type->id(),
          ]),
        ] + $base_plugin_definition;
      }
    }
    return parent::getDerivativeDefinitions($base_plugin_definition);
  }

}
