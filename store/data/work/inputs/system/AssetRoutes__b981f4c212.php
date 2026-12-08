<?php

namespace Drupal\system\Routing;

use Symfony\Component\Routing\Route;

/**
 * Defines a routes' callback to register a URL for serving assets.
 */
class AssetRoutes
{
    /**
     * Returns an array of route objects.
     *
     * @return \Symfony\Component\Routing\Route[]
     *   An array of route objects.
     */
    public function routes(): array {
      $routes = [];
      // Generate assets. If clean URLs are disabled image derivatives will always
      // be served through the routing system. If clean URLs are enabled and the
      // image derivative already exists, PHP will be bypassed.
      $directory_path = \Drupal::service('stream_wrapper_manager')->getViaScheme('assets')->getDirectoryPath();
  
      $routes['system.css_asset'] = new Route(
        '/' . $directory_path . '/css/{file_name}',
        [
          '_controller' => 'Drupal\system\Controller\CssAssetController::deliver',
        ],
        [
          '_access' => 'TRUE',
        ]
      );
      $routes['system.js_asset'] = new Route(
        '/' . $directory_path . '/js/{file_name}',
        [
          '_controller' => 'Drupal\system\Controller\JsAssetController::deliver',
        ],
        [
          '_access' => 'TRUE',
        ]
      );
      return $routes;
    }
}
