<?php

declare(strict_types=1);

namespace Drupal\navigation;

use Drupal\Core\Security\Attribute\TrustedCallback;
use Drupal\shortcut\ShortcutLazyBuilders;

/**
 * Lazy Builders for Navigation shortcuts links.
 *
 * @internal
 * @see \Drupal\shortcut\ShortcutLazyBuilders
 */
final class ShortcutLazyBuilder {

  /**
   * The #lazy_builder callback; builds shortcut navigation links.
   *
   * @param string $label
   *   (Optional) The links label. Defaults to "Shortcuts".
   *
   * @return array
   *   A renderable array of shortcut links.
   */
  #[TrustedCallback]
  public function lazyLinks(string $label = 'Shortcuts') {
    $shortcut_links = \Drupal::service('shortcut.lazy_builders')->lazyLinks();

    if (empty($shortcut_links['shortcuts']['#links'])) {
      return [
        '#cache' => $shortcut_links['#cache'],
      ];
    }
    $shortcuts_items = [
      [
        'title' => $label,
        'class' => 'shortcuts',
        'icon' => [
          'icon_id' => 'shortcuts',
        ],
        'below' => $shortcut_links['shortcuts']['#links'],
      ],
    ];

    return [
      '#theme' => 'navigation_menu',
      '#menu_name' => 'shortcuts',
      '#title' => $label,
      '#items' => $shortcuts_items,
      '#cache' => $shortcut_links['#cache'],
    ];
  }

}
