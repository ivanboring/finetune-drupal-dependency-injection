<?php

declare(strict_types=1);

namespace Drupal\di_playground\Plugin\QueueWorker;

use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Deletes unpublished drafts nobody has touched for a year.
 *
 * A queue worker plugin; each item is a node ID.
 */
#[QueueWorker(
  id: 'di_playground_stale_draft_cleaner',
  title: new TranslatableMarkup('Stale draft cleaner'),
  cron: ['time' => 30],
)]
class StaleDraftCleaner extends QueueWorkerBase {

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $node = \Drupal::entityTypeManager()->getStorage('node')->load($data);
    if (!$node) {
      return;
    }
    $year_ago = \Drupal::time()->getRequestTime() - 365 * 86400;
    if ($node->isPublished() || $node->getChangedTime() > $year_ago) {
      return;
    }
    $node->delete();
    \Drupal::logger('di_playground')->notice('Deleted stale draft @id.', ['@id' => $data]);
  }

}
