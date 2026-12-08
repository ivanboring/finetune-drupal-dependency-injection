<?php

namespace Drupal\user\Plugin\migrate\destination;

use Drupal\migrate\Attribute\MigrateDestination;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\migrate\Row;
use Drupal\migrate\Plugin\migrate\destination\DestinationBase;

/**
 * Migration destination for user data.
 */
#[MigrateDestination('user_data')]
class UserData extends DestinationBase
{
    /**
     * {@inheritdoc}
     */
    public function import(Row $row, array $old_destination_id_values = []) {
      $uid = $row->getDestinationProperty('uid');
      $module = $row->getDestinationProperty('module');
      $key = $row->getDestinationProperty('key');
      \Drupal::service('user.data')->set($module, $uid, $key, $row->getDestinationProperty('settings'));
  
      return [$uid, $module, $key];
    }
    /**
     * {@inheritdoc}
     */
    public function getIds() {
      $ids['uid']['type'] = 'integer';
      $ids['module']['type'] = 'string';
      $ids['key']['type'] = 'string';
      return $ids;
    }
    /**
     * {@inheritdoc}
     */
    public function fields() {
      return [
        'uid' => 'The user id.',
        'module' => 'The module name responsible for the settings.',
        'key' => 'The setting key to save under.',
        'settings' => 'The settings to save.',
      ];
    }
}
