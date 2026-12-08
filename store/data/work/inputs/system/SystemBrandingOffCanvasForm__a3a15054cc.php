<?php

namespace Drupal\system\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\PluginFormBase;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * The settings_tray form handler for the SystemBrandingBlock.
 *
 * @internal
 */
class SystemBrandingOffCanvasForm extends PluginFormBase
{
    use StringTranslationTrait;
    /**
     * The block plugin.
     *
     * @var \Drupal\Core\Block\BlockPluginInterface
     */
    protected $plugin;
    /**
     * {@inheritdoc}
     */
    public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
      $form = $this->plugin->buildConfigurationForm($form, $form_state);
  
      $form['block_branding']['#type'] = 'details';
      $form['block_branding']['#weight'] = 10;
  
      // Unset links to Site Information form, we can make these changes here.
      unset($form['block_branding']['use_site_name']['#description'], $form['block_branding']['use_site_slogan']['#description']);
  
      $site_config = \Drupal::service('config.factory')->getEditable('system.site');
      // Load the immutable config to load the overrides.
      $site_config_immutable = \Drupal::service('config.factory')->get('system.site');
      $form['site_information'] = [
        '#type' => 'details',
        '#title' => $this->t('Site details'),
        '#open' => TRUE,
        '#access' => \Drupal::service('current_user')->hasPermission('administer site configuration') && !$site_config_immutable->hasOverrides('name') && !$site_config_immutable->hasOverrides('slogan'),
      ];
      $form['site_information']['site_name'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Site name'),
        '#default_value' => $site_config->get('name'),
        '#required' => TRUE,
      ];
      $form['site_information']['site_slogan'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Slogan'),
        '#default_value' => $site_config->get('slogan'),
        '#description' => $this->t("How this is used depends on your site's theme."),
      ];
  
      return $form;
    }
    /**
     * {@inheritdoc}
     */
    public function validateConfigurationForm(array &$form, FormStateInterface $form_state) {
      $this->plugin->validateConfigurationForm($form, $form_state);
    }
    /**
     * {@inheritdoc}
     */
    public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
      $site_config = \Drupal::service('config.factory')->get('system.site');
      if (AccessResult::allowedIf(!$site_config->hasOverrides('name') && !$site_config->hasOverrides('slogan'))->isAllowed()) {
        $site_info = $form_state->getValue('site_information');
        \Drupal::service('config.factory')->getEditable('system.site')
          ->set('name', $site_info['site_name'])
          ->set('slogan', $site_info['site_slogan'])
          ->save();
      }
  
      $this->plugin->submitConfigurationForm($form, $form_state);
    }
}
