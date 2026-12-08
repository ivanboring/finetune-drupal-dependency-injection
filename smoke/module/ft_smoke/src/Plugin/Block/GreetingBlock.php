<?php

declare(strict_types=1);

namespace Drupal\ft_smoke\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Greets the current user by name.
 */
#[Block(
  id: 'ft_smoke_greeting',
  admin_label: new TranslatableMarkup('Greeting'),
)]
final class GreetingBlock extends BlockBase {

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $account = \Drupal::currentUser();
    $site_name = \Drupal::config('system.site')->get('name');
    return [
      '#markup' => $this->t('Hello @name, welcome to @site.', [
        '@name' => $account->getDisplayName(),
        '@site' => $site_name,
      ]),
      '#cache' => [
        'contexts' => ['user'],
        'tags' => ['config:system.site'],
      ],
    ];
  }

}
