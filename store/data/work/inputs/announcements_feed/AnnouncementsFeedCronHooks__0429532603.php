<?php

namespace Drupal\announcements_feed\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Cron hook implementations for announcements_feed.
 */
class AnnouncementsFeedCronHooks {

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $interval = \Drupal::configFactory()->get('announcements_feed.settings')->get('cron_interval');
    $store = \Drupal::service('keyvalue')->get('announcements_feed');
    $last_check = (int) $store->get('last_fetch', 0);
    $time = \Drupal::time()->getRequestTime();
    if ($time - $last_check > $interval) {
      \Drupal::service('announcements_feed.fetcher')->fetch(TRUE);
      $store->set('last_fetch', $time);
    }
  }

}
