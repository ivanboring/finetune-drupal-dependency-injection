<?php

namespace Drupal\system\Plugin\Condition;

use Drupal\Core\Condition\Attribute\Condition;
use Drupal\Core\Condition\ConditionPluginBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Provides a 'Request Path' condition.
 */
#[Condition(
  id: "request_path",
  label: new TranslatableMarkup("Request Path"),
)]
class RequestPath extends ConditionPluginBase
{
    /**
     * {@inheritdoc}
     */
    public function defaultConfiguration() {
      return ['pages' => ''] + parent::defaultConfiguration();
    }
    /**
     * {@inheritdoc}
     */
    public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
      $form['pages'] = [
        '#type' => 'textarea',
        '#title' => $this->t('Pages'),
        '#default_value' => $this->configuration['pages'],
        '#description' => $this->t("Specify pages by using their paths. Enter one path per line. The '*' character is a wildcard. An example path is %user-wildcard for every user page. %front is the front page.", [
          '%user-wildcard' => '/user/*',
          '%front' => '<front>',
        ]),
      ];
      return parent::buildConfigurationForm($form, $form_state);
    }
    /**
     * {@inheritdoc}
     */
    public function validateConfigurationForm(array &$form, FormStateInterface $form_state) {
      $paths = array_map('trim', explode("\n", $form_state->getValue('pages')));
      foreach ($paths as $path) {
        if (empty($path) || $path === '<front>' || str_starts_with($path, '/')) {
          continue;
        }
        $form_state->setErrorByName('pages', $this->t("The path %path requires a leading forward slash when used with the Pages setting.", ['%path' => $path]));
      }
    }
    /**
     * {@inheritdoc}
     */
    public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
      $this->configuration['pages'] = $form_state->getValue('pages');
      parent::submitConfigurationForm($form, $form_state);
    }
    /**
     * {@inheritdoc}
     */
    public function summary() {
      if (empty($this->configuration['pages'])) {
        return $this->t('No page is specified');
      }
      $pages = array_map('trim', explode("\n", $this->configuration['pages']));
      $pages = implode(', ', $pages);
      if (!empty($this->configuration['negate'])) {
        return $this->t('Do not return true on the following pages: @pages', ['@pages' => $pages]);
      }
      return $this->t('Return true on the following pages: @pages', ['@pages' => $pages]);
    }
    /**
     * {@inheritdoc}
     */
    public function evaluate() {
      // Convert path to lowercase. This allows comparison of the same path
      // with different case. Ex: /Page, /page, /PAGE.
      $pages = mb_strtolower($this->configuration['pages']);
      if (!$pages) {
        return TRUE;
      }
  
      $request = \Drupal::service('request_stack')->getCurrentRequest();
      // Compare the lowercase path alias (if any) and internal path.
      $path = \Drupal::service('path.current')->getPath($request);
      // Do not trim a trailing slash if that is the complete path.
      $path = $path === '/' ? $path : rtrim($path, '/');
      $path_alias = mb_strtolower(\Drupal::service('path_alias.manager')->getAliasByPath($path));
  
      return \Drupal::service('path.matcher')->matchPath($path_alias, $pages) || (($path != $path_alias) && \Drupal::service('path.matcher')->matchPath($path, $pages));
    }
    /**
     * {@inheritdoc}
     */
    public function getCacheContexts() {
      $contexts = parent::getCacheContexts();
      $contexts[] = 'url.path';
      return $contexts;
    }
}
