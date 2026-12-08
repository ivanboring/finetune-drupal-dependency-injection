<?php

declare(strict_types=1);

namespace Drupal\di_playground\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\node\NodeInterface;

/**
 * Hook implementations for the playground.
 *
 * A hook class: Drupal autowires it, so services go in as constructor
 * parameters, with no create() and no services.yml entry.
 */
class PlaygroundHooks {

  /**
   * Implements hook_ENTITY_TYPE_presave() for nodes.
   */
  #[Hook('node_presave')]
  public function nodePresave(NodeInterface $node): void {
    if ($node->bundle() !== 'article' || !$node->isNew()) {
      return;
    }
    if (\Drupal::currentUser()->hasPermission('bypass node access')) {
      return;
    }
    \Drupal::logger('di_playground')->info('New article "@title" by @user.', [
      '@title' => $node->label(),
      '@user' => \Drupal::currentUser()->getAccountName(),
    ]);
  }

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name !== 'help.page.di_playground') {
      return NULL;
    }
    $url = \Drupal::service('url_generator')->generateFromRoute('di_playground.settings');
    return '<p>' . t('Classes for trying out dependency injection. Settings: <a href=":url">DI playground</a>.', [':url' => $url]) . '</p>';
  }

}
