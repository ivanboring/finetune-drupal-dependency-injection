<?php

declare(strict_types=1);

namespace Drupal\di_playground\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Lists the newest articles with their creation dates.
 *
 * A block plugin: it doesn't implement ContainerFactoryPluginInterface yet.
 */
#[Block(
  id: 'di_playground_recent_articles',
  admin_label: new TranslatableMarkup('Recent articles (DI playground)'),
)]
class RecentArticlesBlock extends BlockBase {

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $items = [];
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    foreach ($storage->loadMultiple(array_keys(\Drupal::service('di_playground.article_stats')->recentTitles())) as $node) {
      $items[] = $this->t('@title (@date)', [
        '@title' => $node->label(),
        '@date' => \Drupal::service('date.formatter')->format($node->getCreatedTime(), 'short'),
      ]);
    }
    return [
      '#theme' => 'item_list',
      '#items' => $items,
      '#empty' => $this->t('No articles yet.'),
      '#cache' => ['tags' => ['node_list'], 'contexts' => ['user.permissions']],
    ];
  }

}
