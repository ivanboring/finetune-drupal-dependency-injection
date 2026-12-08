<?php

namespace Drupal\views\Plugin\views\argument_default;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\views\Attribute\ViewsArgumentDefault;
use Drupal\views\Plugin\views\argument\Date as DateArgument;
use Drupal\Core\Cache\CacheableDependencyInterface;

/**
 * The current date argument default handler.
 */
#[ViewsArgumentDefault(
  id: 'date',
  title: new TranslatableMarkup('Current date'),
)]
class Date extends ArgumentDefaultPluginBase implements CacheableDependencyInterface {

  /**
   * {@inheritdoc}
   */
  public function getArgument(): string {

    // The Date argument handlers provide their own format strings, otherwise
    // use a default.
    $format = $this->argument instanceof DateArgument ? $this->argument->getArgFormat() : 'Y-m-d';

    $request_time = \Drupal::service('datetime.time')->getRequestTime();

    return \Drupal::service('date.formatter')->format($request_time, 'custom', $format);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts() {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge() {
    return 0;
  }

}
