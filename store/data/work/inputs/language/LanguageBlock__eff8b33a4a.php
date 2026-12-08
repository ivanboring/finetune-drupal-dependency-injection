<?php

namespace Drupal\language\Plugin\Block;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\CacheOptionalInterface;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\language\Plugin\Derivative\LanguageBlock as LanguageBlockDeriver;

/**
 * Provides a 'Language switcher' block.
 */
#[Block(
  id: "language_block",
  admin_label: new TranslatableMarkup("Language switcher"),
  category: new TranslatableMarkup("System"),
  deriver: LanguageBlockDeriver::class
)]
class LanguageBlock extends BlockBase implements ContainerFactoryPluginInterface, CacheOptionalInterface {

  /**
   * {@inheritdoc}
   */
  protected function blockAccess(AccountInterface $account) {
    $access = \Drupal::service('language_manager')->isMultilingual() ? AccessResult::allowed() : AccessResult::forbidden();
    return $access->addCacheTags(['config:configurable_language_list']);
  }

  /**
   * {@inheritdoc}
   */
  public function build() {
    $build = [];
    $type = $this->getDerivativeId();
    $route_match = \Drupal::routeMatch();
    // If there is no route match, for example when creating blocks on 404 pages
    // for logged-in users with big_pipe enabled using the front page instead.
    if (\Drupal::service(\Drupal\Core\Path\PathMatcherInterface::class)->isFrontPage() || !$route_match->getRouteObject()) {
      // We are skipping the route match on both 404 and front page.
      // Example: If on front page, there is no route match like when creating
      // blocks on 404 pages for logged-in users with big_pipe enabled, use the
      // front page.
      $url = Url::fromRoute('<front>');
    }
    else {
      $url = Url::fromRouteMatch($route_match);
    }
    $links = \Drupal::service('language_manager')->getLanguageSwitchLinks($type, $url);

    // In any render cache items wrapping this block, account for variations
    // by user access to each switcher link, the current path and query
    // arguments, and language negotiation.
    $cache_metadata = BubbleableMetadata::createFromRenderArray($build)
      ->addCacheContexts(['url.path', 'url.query_args', 'url.site', 'languages:' . $type]);
    if (isset($links->links)) {
      $build = [
        '#theme' => 'links__language_block',
        '#links' => $links->links,
        '#wrapper_attributes' => [
          'class' => [
            "language-switcher-{$links->method_id}",
          ],
        ],
        '#set_active_class' => TRUE,
      ];

      foreach ($links->links as $link) {
        if ($link['url'] instanceof Url) {
          $cache_metadata->addCacheableDependency($link['url']->access(NULL, TRUE));
        }
      }
    }
    $cache_metadata->applyTo($build);

    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public function createPlaceholder(): bool {
    return TRUE;
  }

}
