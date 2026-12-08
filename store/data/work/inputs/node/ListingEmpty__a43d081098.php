<?php

namespace Drupal\node\Plugin\views\area;

use Drupal\Core\Url;
use Drupal\views\Attribute\ViewsArea;
use Drupal\views\Plugin\views\area\AreaPluginBase;

/**
 * Defines an area plugin to display a node/add link.
 *
 * @ingroup views_area_handlers
 */
#[ViewsArea("node_listing_empty")]
class ListingEmpty extends AreaPluginBase {

  /**
   * {@inheritdoc}
   */
  public function render($empty = FALSE) {
    $account = \Drupal::currentUser();
    if (!$empty || !empty($this->options['empty'])) {
      $element = [
        '#theme' => 'links',
        '#links' => [
          [
            'url' => Url::fromRoute('entity.node.add_page'),
            'title' => $this->t('Add content'),
          ],
        ],
        '#access' => \Drupal::accessManager()->checkNamedRoute('entity.node.add_page', [], $account),
      ];
      return $element;
    }
    return [];
  }

}
