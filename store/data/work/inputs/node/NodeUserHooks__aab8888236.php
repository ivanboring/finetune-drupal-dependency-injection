<?php

declare(strict_types=1);

namespace Drupal\node\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\user\UserInterface;

/**
 * Hook implementations for the node module.
 */
class NodeUserHooks {

  /**
   * Implements hook_user_cancel().
   *
   * Unpublish nodes (current revisions).
   */
  #[Hook('user_cancel')]
  public function userCancelBlockUnpublish($edit, UserInterface $account, $method): void {
    if ($method === 'user_cancel_block_unpublish') {
      $nids = \Drupal::service('entity_type.manager')->getStorage('node')->getQuery()
        ->accessCheck(FALSE)
        ->condition('uid', $account->id())
        ->execute();
      \Drupal::service(\Drupal\node\NodeBulkUpdate::class)->process($nids, ['status' => 0], NULL, TRUE);
    }
  }

  /**
   * Implements hook_user_cancel().
   *
   * Anonymize all of the nodes for this old account.
   */
  #[Hook('user_cancel')]
  public function userCancelReassign($edit, UserInterface $account, $method): void {
    if ($method === 'user_cancel_reassign') {
      $query = \Drupal::service('entity_type.manager')->getStorage('node')->getQuery()
        ->allRevisions()
        ->accessCheck(FALSE)
        ->condition('uid', $account->id());
      $vids = array_keys($query->execute());
      \Drupal::service(\Drupal\node\NodeBulkUpdate::class)->process($vids, ['uid' => 0, 'revision_uid' => 0], NULL, TRUE, TRUE);
    }
  }

}
