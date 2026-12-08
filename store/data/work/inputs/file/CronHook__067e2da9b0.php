<?php

declare(strict_types=1);

namespace Drupal\file\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\file\FileInterface;

/**
 * Implements hook_cron().
 */
#[Hook('cron')]
class CronHook {

  /**
   * Implements hook_cron().
   */
  public function __invoke(): void {
    $age = \Drupal::configFactory()->get('system.file')->get('temporary_maximum_age');
    $fileStorage = \Drupal::entityTypeManager()->getStorage('file');
    // Only delete temporary files if older than $age. Note that automatic
    // cleanup is disabled if $age set to 0.
    if ($age) {
      $fids = $fileStorage->getQuery()->accessCheck(FALSE)->condition('status', FileInterface::STATUS_PERMANENT, '<>')->condition('changed', \Drupal::time()->getRequestTime() - $age, '<')->range(0, 100)->execute();
      /** @var \Drupal\file\FileInterface[] $files */
      $files = $fileStorage->loadMultiple($fids);
      foreach ($files as $file) {
        $references = \Drupal::service('file.usage')->listUsage($file);
        if (empty($references)) {
          if (!file_exists($file->getFileUri())) {
            if (!\Drupal::service('stream_wrapper_manager')->isValidUri($file->getFileUri())) {
              \Drupal::service('logger.channel.file')->warning('Temporary file "%path" that was deleted during garbage collection did not exist on the filesystem. This could be caused by a missing stream wrapper.', ['%path' => $file->getFileUri()]);
            }
            else {
              \Drupal::service('logger.channel.file')->warning('Temporary file "%path" that was deleted during garbage collection did not exist on the filesystem.', ['%path' => $file->getFileUri()]);
            }
          }
          // Delete the file entity. If the file does not exist, this will
          // generate a second notice in the watchdog.
          $file->delete();
        }
        else {
          \Drupal::service('logger.channel.file')->info('Did not delete temporary file "%path" during garbage collection because it is in use by the following modules: %modules.', [
            '%path' => $file->getFileUri(),
            '%modules' => implode(', ', array_keys($references)),
          ]);
        }
      }
    }
  }

}
