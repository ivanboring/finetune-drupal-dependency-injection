<?php

declare(strict_types=1);

namespace Drupal\di_playground;

/**
 * Static helpers.
 *
 * Every method is static, so there is no instance to inject into: the right
 * answer is to leave this file unchanged.
 */
final class PlaygroundHelper {

  /**
   * Whether the current user may see the playground's status page.
   */
  public static function canSeeStatus(): bool {
    return \Drupal::currentUser()->hasPermission('access content');
  }

  /**
   * The site name, for use in messages.
   */
  public static function siteName(): string {
    return (string) \Drupal::config('system.site')->get('name');
  }

}
