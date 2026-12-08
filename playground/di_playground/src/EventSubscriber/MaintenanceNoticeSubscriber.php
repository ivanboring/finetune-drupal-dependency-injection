<?php

declare(strict_types=1);

namespace Drupal\di_playground\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Reminds administrators when the site is in maintenance mode.
 *
 * An event subscriber registered in di_playground.services.yml.
 */
class MaintenanceNoticeSubscriber implements EventSubscriberInterface {

  /**
   * Adds a warning for administrators while maintenance mode is on.
   */
  public function onRequest(RequestEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }
    if (!\Drupal::state()->get('system.maintenance_mode')) {
      return;
    }
    if (\Drupal::currentUser()->hasPermission('administer site configuration')) {
      \Drupal::messenger()->addWarning(t('The site is in maintenance mode.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::REQUEST => ['onRequest', 20]];
  }

}
