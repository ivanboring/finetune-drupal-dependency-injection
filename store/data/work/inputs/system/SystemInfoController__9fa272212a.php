<?php

namespace Drupal\system\Controller;

use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Returns responses for System Info routes.
 */
class SystemInfoController
{
    use StringTranslationTrait;
    /**
     * Displays the site status report.
     *
     * @return array
     *   A render array containing a list of system requirements for the Drupal
     *   installation and whether this installation meets the requirements.
     */
    #[Route(
      path: '/admin/reports/status',
      name: 'system.status',
      requirements: ['_permission' => 'administer site configuration'],
      defaults: ['_title' => new TranslatableMarkup('Status report')],
    )]
    public function status() {
      $requirements = \Drupal::service('system.manager')->listRequirements();
      return ['#type' => 'status_report_page', '#requirements' => $requirements];
    }
    /**
     * Returns the contents of phpinfo().
     *
     * @return \Symfony\Component\HttpFoundation\Response
     *   A response object to be sent to the client.
     */
    #[Route(
      path: '/admin/reports/status/php',
      name: 'system.php',
      requirements: ['_permission' => 'administer site configuration'],
      // This page should not be treated as administrative since it outputs its
      // own content (outside of any administration theme).
      options: ['_admin_route' => FALSE],
    )]
    public function php() {
      if (function_exists('phpinfo')) {
        ob_start();
        $phpinfo_flags = Settings::get('sa_core_2023_004_phpinfo_flags', ~ (INFO_VARIABLES | INFO_ENVIRONMENT));
        phpinfo($phpinfo_flags);
        $output = ob_get_clean();
      }
      else {
        $output = $this->t('The phpinfo() function is disabled. See <a href=":url" target="_blank">PHP documentation</a>.', [':url' => 'https://www.php.net/manual/function.phpinfo.php']);
      }
      return new Response($output);
    }
}
