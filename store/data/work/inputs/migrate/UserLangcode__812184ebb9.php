<?php

namespace Drupal\migrate\Plugin\migrate\process;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * Provides a process plugin for the user langcode.
 */
#[MigrateProcess('user_langcode')]
class UserLangcode extends ProcessPluginBase implements ContainerFactoryPluginInterface {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    $this->configuration += ['fallback_to_site_default' => TRUE];

    // If the user's language is empty, then default to English and set the
    // user's preferred_langcode and preferred_admin_langcode to the default
    // language.
    if (empty($value)) {
      return $this->configuration['fallback_to_site_default']
        ? \Drupal::service('language_manager')->getDefaultLanguage()->getId()
        : 'en';
    }
    // If the user's language does not exist, then use the default language.
    elseif (\Drupal::service('language_manager')->getLanguage($value) === NULL) {
      return \Drupal::service('language_manager')->getDefaultLanguage()->getId();
    }

    // If the langcode is a valid one, then just return it.
    return $value;
  }

}
