<?php

namespace Drupal\content_moderation\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\content_moderation\ViewsData;

/**
 * Hook implementations for content_moderation.
 */
class ContentModerationViewsHooks {

  /**
   * Implements hook_views_data().
   */
  #[Hook('views_data')]
  public function viewsData(): array {
    $viewsData = new ViewsData(
      \Drupal::entityTypeManager(),
      \Drupal::service('content_moderation.moderation_information')
    );
    return $viewsData->getViewsData();
  }

}
