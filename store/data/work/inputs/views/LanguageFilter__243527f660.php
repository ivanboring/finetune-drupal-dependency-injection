<?php

namespace Drupal\views\Plugin\views\filter;

use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\PluginBase;

/**
 * Provides filtering by language.
 *
 * @ingroup views_filter_handlers
 */
#[ViewsFilter("language")]
class LanguageFilter extends InOperator implements ContainerFactoryPluginInterface {

  /**
   * {@inheritdoc}
   */
  public function getValueOptions() {
    if (!isset($this->valueOptions)) {
      $this->valueTitle = $this->t('Language');
      // Pass the current values so options that are already selected do not get
      // lost when there are changes in the language configuration.
      $this->valueOptions = $this->listLanguages(LanguageInterface::STATE_ALL | LanguageInterface::STATE_SITE_DEFAULT | PluginBase::INCLUDE_NEGOTIATED, array_keys($this->value));
    }
    return $this->valueOptions;
  }

  /**
   * {@inheritdoc}
   */
  public function query() {
    // No point in displaying the language filter on monolingual sites,
    // as only one language value is available.
    if (!\Drupal::languageManager()->isMultilingual()) {
      return;
    }

    parent::query();
  }

  /**
   * {@inheritdoc}
   */
  public function access(AccountInterface $account): bool {
    return \Drupal::languageManager()->isMultilingual() && parent::access($account);
  }

}
