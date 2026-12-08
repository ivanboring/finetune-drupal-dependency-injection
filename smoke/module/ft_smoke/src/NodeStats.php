<?php

declare(strict_types=1);

namespace Drupal\ft_smoke;

/**
 * Counts recently created content.
 */
final class NodeStats {

  /**
   * Returns the number of nodes created in the last $days days.
   */
  public function countRecent(int $days = 7): int {
    $since = \Drupal::time()->getRequestTime() - $days * 86400;
    return (int) \Drupal::database()->select('node_field_data', 'n')
      ->condition('n.created', $since, '>=')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

}
