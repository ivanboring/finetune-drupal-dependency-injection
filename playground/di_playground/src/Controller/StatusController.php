<?php

declare(strict_types=1);

namespace Drupal\di_playground\Controller;

use Drupal\Core\Controller\ControllerBase;

/**
 * Shows a few numbers about the site.
 *
 * A controller. ControllerBase already declares $entityTypeManager and
 * $moduleHandler without a type, so redeclaring them with one is a fatal error.
 */
class StatusController extends ControllerBase {

  /**
   * Builds the status page.
   */
  public function status(): array {
    $nodes = \Drupal::entityTypeManager()->getStorage('node')->getQuery()
      ->accessCheck(TRUE)
      ->count()
      ->execute();
    $sessions = \Drupal::database()->select('sessions')->countQuery()->execute()->fetchField();
    return [
      '#theme' => 'item_list',
      '#items' => [
        $this->t('Content items: @count', ['@count' => $nodes]),
        $this->t('Active sessions: @count', ['@count' => $sessions]),
        $this->t('Enabled modules: @count', ['@count' => count(\Drupal::moduleHandler()->getModuleList())]),
        $this->t('Recent articles this week: @count', ['@count' => \Drupal::service('di_playground.article_stats')->countRecent()]),
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

}
