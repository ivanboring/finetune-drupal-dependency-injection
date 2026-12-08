<?php

namespace Drupal\system\Controller;

use Drupal\Core\Config\PreExistingConfigException;
use Drupal\Core\Config\UnmetDependenciesException;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\Core\Extension\MissingDependencyException;
use Drupal\system\Form\ThemeExperimentalConfirmForm;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Controller for theme handling.
 */
class ThemeController extends ControllerBase {

  /**
   * Installs a theme.
   *
   * @param string $theme
   *   The theme name.
   *
   * @return \Symfony\Component\HttpFoundation\RedirectResponse|array
   *   Redirects back to the appearance admin page or the confirmation form
   *   if an experimental theme will be installed.
   */
  #[Route(
    path: '/admin/appearance/install',
    name: 'system.theme_install',
    requirements: [
      '_permission' => 'administer themes',
      '_csrf_token' => 'TRUE',
    ],
  )]
  public function install(#[MapQueryParameter] string $theme) {
    // Display confirmation form in case of experimental theme.
    if ($this->willInstallExperimentalTheme($theme)) {
      return $this->formBuilder()->getForm(ThemeExperimentalConfirmForm::class, $theme);
    }

    try {
      if (\Drupal::service('theme_installer')->install([$theme])) {
        $themes = \Drupal::service('theme_handler')->listInfo();
        $this->messenger()->addStatus($this->t('The %theme theme has been installed.', ['%theme' => $themes[$theme]->info['name']]));
      }
      else {
        $this->messenger()->addError($this->t('The %theme theme was not found.', ['%theme' => $theme]));
      }
    }
    catch (PreExistingConfigException $e) {
      $config_objects = $e->flattenConfigObjects($e->getConfigObjects());
      $this->messenger()->addError(
        $this->formatPlural(
          count($config_objects),
          'Unable to install @extension, %config_names already exists in active configuration.',
          'Unable to install @extension, %config_names already exist in active configuration.',
          [
            '%config_names' => implode(', ', $config_objects),
            '@extension' => $theme,
          ])
      );
    }
    catch (UnmetDependenciesException $e) {
      $this->messenger()->addError($e->getTranslatedMessage($this->getStringTranslation(), $theme));
    }
    catch (MissingDependencyException) {
      $this->messenger()->addError($this->t('Unable to install @theme due to missing module dependencies.', ['@theme' => $theme]));
    }

    // Process any batch queued by hook_themes_installed (e.g. locale's
    // langcode rewrite). batch_process() redirects to the batch page and
    // then to $redirect after completion, so it is returned directly.
    $batch = &batch_get();
    if (!empty($batch)) {
      return batch_process(Url::fromRoute('system.themes_page'));
    }

    return $this->redirect('system.themes_page');
  }

  /**
   * Checks if the given theme requires the installation of experimental themes.
   *
   * @param string $theme
   *   The name of the theme to check.
   *
   * @return bool
   *   Whether experimental themes will be installed.
   */
  protected function willInstallExperimentalTheme($theme) {
    $all_themes = \Drupal::service('extension.list.theme')->getList();
    if (!isset($all_themes[$theme])) {
      return FALSE;
    }
    $dependencies = array_keys($all_themes[$theme]->requires);
    $themes_to_enable = array_merge([$theme], $dependencies);

    foreach ($themes_to_enable as $name) {
      if (isset($all_themes[$name]) && $all_themes[$name]->isExperimental() && $all_themes[$name]->status === 0) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Set the default theme.
   *
   * @param string $theme
   *   The theme name.
   *
   * @return \Symfony\Component\HttpFoundation\RedirectResponse|array
   *   Redirects back to the appearance admin page or the confirmation form
   *   if an experimental theme will be installed.
   */
  #[Route(
    path: '/admin/appearance/default',
    name: 'system.theme_set_default',
    requirements: [
      '_permission' => 'administer themes',
      '_csrf_token' => 'TRUE',
    ],
    defaults: [
      '_title' => new TranslatableMarkup('Set as default theme'),
    ],
  )]
  public function setDefaultTheme(#[MapQueryParameter] string $theme) {
    $config = \Drupal::configFactory()->getEditable('system.theme');

    // Get current list of themes.
    $themes = \Drupal::service('theme_handler')->listInfo();
    // Display confirmation form if an experimental theme is being installed.
    if ($this->willInstallExperimentalTheme($theme)) {
      return $this->formBuilder()->getForm(ThemeExperimentalConfirmForm::class, $theme, TRUE);
    }

    // Check if the specified theme is one recognized by the system.
    // Or try to install the theme.
    if (isset($themes[$theme]) || \Drupal::service('theme_installer')->install([$theme])) {
      $themes = \Drupal::service('theme_handler')->listInfo();

      // Set the default theme.
      $config->set('default', $theme)->save();

      // The status message depends on whether an admin theme is currently in
      // use: a value of 0 means the admin theme is set to be the default
      // theme.
      $admin_theme = $config->get('admin');
      if (!empty($admin_theme) && $admin_theme != $theme) {
        $this->messenger()
          ->addStatus($this->t('Note that the administration theme is still set to the %admin_theme theme; consequently, the theme on this page remains unchanged. All non-administrative sections of the site, however, will show the selected %selected_theme theme by default.', [
            '%admin_theme' => $themes[$admin_theme]->info['name'],
            '%selected_theme' => $themes[$theme]->info['name'],
          ]));
      }
      else {
        $this->messenger()->addStatus($this->t('%theme is now the default theme.', ['%theme' => $themes[$theme]->info['name']]));
      }
    }
    else {
      $this->messenger()->addError($this->t('The %theme theme was not found.', ['%theme' => $theme]));
    }

    // Process any batch queued by hook_themes_installed (e.g. locale's
    // langcode rewrite). batch_process() redirects to the batch page and
    // then to $redirect after completion, so it is returned directly.
    $batch = &batch_get();
    if (!empty($batch)) {
      return batch_process(Url::fromRoute('system.themes_page'));
    }

    return $this->redirect('system.themes_page');
  }

}
