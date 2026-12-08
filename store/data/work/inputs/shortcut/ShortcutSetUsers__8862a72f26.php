<?php

namespace Drupal\shortcut\Plugin\migrate\destination;

use Drupal\migrate\Attribute\MigrateDestination;
use Drupal\user\Entity\User;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\migrate\Row;
use Drupal\migrate\Plugin\migrate\destination\DestinationBase;

/**
 * Migration destination for shortcut_set_users.
 */
#[MigrateDestination('shortcut_set_users')]
class ShortcutSetUsers extends DestinationBase
{
    /**
     * {@inheritdoc}
     */
    public function getIds() {
      return [
        'set_name' => [
          'type' => 'string',
        ],
        'uid' => [
          'type' => 'integer',
        ],
      ];
    }
    /**
     * {@inheritdoc}
     */
    public function fields() {
      return [
        'uid' => 'The users.uid for this set.',
        'source' => 'The shortcut_set.set_name that will be displayed for this user.',
      ];
    }
    /**
     * {@inheritdoc}
     */
    public function import(Row $row, array $old_destination_id_values = []) {
      /** @var \Drupal\shortcut\ShortcutSetInterface $set */
      $set = \Drupal::entityTypeManager()->getStorage('shortcut_set')->load($row->getDestinationProperty('set_name'));
      /** @var \Drupal\user\UserInterface $account */
      $account = User::load($row->getDestinationProperty('uid'));
      \Drupal::entityTypeManager()->getStorage('shortcut_set')->assignUser($set, $account);
  
      return [$set->id(), $account->id()];
    }
}
