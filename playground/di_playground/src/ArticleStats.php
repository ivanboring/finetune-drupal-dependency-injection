<?php

declare(strict_types=1);

namespace Drupal\di_playground;

/**
 * Counts and lists recently published articles.
 *
 * A service with no constructor arguments yet: the refactor adds them here and
 * in di_playground.services.yml. defaultLimit() is static, so its \Drupal call
 * has to stay.
 */
class ArticleStats {

  /**
   * Returns the number of published articles created in the last $days days.
   */
  public function countRecent(int $days = 7): int {
    $since = \Drupal::time()->getRequestTime() - $days * 86400;
    return (int) \Drupal::entityTypeManager()
      ->getStorage('node')
      ->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'article')
      ->condition('status', 1)
      ->condition('created', $since, '>=')
      ->count()
      ->execute();
  }

  /**
   * Returns the titles of the newest published articles, keyed by node ID.
   *
   * @return string[]
   */
  public function recentTitles(?int $limit = NULL): array {
    $limit ??= (int) \Drupal::config('di_playground.settings')->get('recent_limit');
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'article')
      ->condition('status', 1)
      ->sort('created', 'DESC')
      ->range(0, $limit)
      ->execute();
    $titles = [];
    foreach ($storage->loadMultiple($ids) as $id => $node) {
      $titles[$id] = $node->label();
    }
    return $titles;
  }

  /**
   * The configured default number of articles to list.
   */
  public static function defaultLimit(): int {
    return (int) (\Drupal::config('di_playground.settings')->get('recent_limit') ?: 5);
  }

}
