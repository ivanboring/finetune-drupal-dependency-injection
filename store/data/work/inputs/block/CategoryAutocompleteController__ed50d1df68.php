<?php

namespace Drupal\block\Controller;

use Drupal\Component\Utility\Html;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Returns autocomplete responses for block categories.
 */
class CategoryAutocompleteController
{
    /**
     * Retrieves suggestions for block category autocompletion.
     *
     * @param \Symfony\Component\HttpFoundation\Request $request
     *   The current request.
     *
     * @return \Symfony\Component\HttpFoundation\JsonResponse
     *   A JSON response containing autocomplete suggestions.
     */
    public function autocomplete(Request $request) {
      $typed_category = $request->query->get('q');
      $matches = [];
      foreach (\Drupal::service('plugin.manager.block')->getCategories() as $category) {
        if (stripos($category, $typed_category) === 0) {
          $matches[] = ['value' => $category, 'label' => Html::escape($category)];
        }
      }
      return new JsonResponse($matches);
    }
}
