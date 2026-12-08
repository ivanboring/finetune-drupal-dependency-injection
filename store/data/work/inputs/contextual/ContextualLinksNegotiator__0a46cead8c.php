<?php

namespace Drupal\contextual\Theme;

use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Theme\ThemeNegotiatorInterface;

/**
 * Set the theme according to the parameter passed to the controller.
 */
final class ContextualLinksNegotiator implements ThemeNegotiatorInterface {

  public function applies(RouteMatchInterface $route_match): bool {
    return $route_match->getRouteName() === 'contextual.render';
  }

  public function determineActiveTheme(RouteMatchInterface $route_match): string {
    $request = \Drupal::service('request_stack')->getCurrentRequest();
    $theme = $request?->query->get('theme', '') ?? '';

    if (\Drupal::service('theme_handler')->themeExists($theme)) {
      return $theme;
    }

    return \Drupal::configFactory()->get('system.theme')->get('default');
  }

}
