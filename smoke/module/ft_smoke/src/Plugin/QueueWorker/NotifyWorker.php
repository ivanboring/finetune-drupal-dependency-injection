<?php

declare(strict_types=1);

namespace Drupal\ft_smoke\Plugin\QueueWorker;

use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Sends a greeting mail for each queued item.
 */
#[QueueWorker(
  id: 'ft_smoke_notify',
  title: new TranslatableMarkup('Smoke notifier'),
  cron: ['time' => 30],
)]
final class NotifyWorker extends QueueWorkerBase {

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $greeting = \Drupal::service('ft_smoke.greeter')->greet($data['name']);
    \Drupal::service('plugin.manager.mail')->mail('ft_smoke', 'notify', $data['mail'], 'en', ['message' => $greeting]);
  }

}
