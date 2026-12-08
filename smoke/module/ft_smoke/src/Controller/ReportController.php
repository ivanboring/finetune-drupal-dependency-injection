<?php

declare(strict_types=1);

namespace Drupal\ft_smoke\Controller;

use Drupal\Core\Controller\ControllerBase;

/**
 * Lists the latest content.
 */
final class ReportController extends ControllerBase {

  /**
   * Builds the report page.
   */
  public function overview(): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->sort('created', 'DESC')
      ->range(0, 10)
      ->execute();
    $items = [];
    foreach ($storage->loadMultiple($ids) as $node) {
      $items[] = $node->toLink()->toRenderable();
    }
    $list = ['#theme' => 'item_list', '#items' => $items];
    $filter = \Drupal::request()->query->get('filter');
    return [
      '#title' => $filter ? $this->t('Latest content matching @f', ['@f' => $filter]) : $this->t('Latest content'),
      '#markup' => \Drupal::service('renderer')->renderInIsolation($list),
    ];
  }

}
