<?php

declare(strict_types=1);

namespace Drupal\ft_smoke\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Logs node page views.
 */
final class RequestLogSubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::REQUEST => ['onRequest', 0]];
  }

  /**
   * Logs the path when a node page is requested.
   */
  public function onRequest(RequestEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }
    if (\Drupal::routeMatch()->getRouteName() === 'entity.node.canonical') {
      \Drupal::logger('ft_smoke')->info('Node viewed: @path', [
        '@path' => $event->getRequest()->getPathInfo(),
      ]);
    }
  }

}
