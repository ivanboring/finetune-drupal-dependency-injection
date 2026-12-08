<?php

namespace Drupal\views\Plugin\views\filter;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\views\Attribute\ViewsFilter;

/**
 * Filter to show only the latest translation affected revision of an entity.
 *
 * @ingroup views_filter_handlers
 */
#[ViewsFilter("latest_translation_affected_revision")]
class LatestTranslationAffectedRevision extends FilterPluginBase implements ContainerFactoryPluginInterface {

  /**
   * {@inheritdoc}
   */
  public function adminSummary() {
  }

  /**
   * {@inheritdoc}
   */
  protected function operatorForm(&$form, FormStateInterface $form_state) {
  }

  /**
   * {@inheritdoc}
   */
  public function canExpose() {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function query() {
    /** @var \Drupal\views\Plugin\views\query\Sql $query */
    $query = $this->query;
    $query_base_table = $this->relationship ?: $this->view->storage->get('base_table');

    $entity_type = \Drupal::entityTypeManager()->getDefinition($this->getEntityType());
    $keys = $entity_type->getKeys();

    $subquery = $query->getConnection()->select($query_base_table, 'base_table');
    $subquery->addExpression("MAX(base_table.{$keys['revision']})", $keys['revision']);
    $subquery->fields('base_table', [$keys['id'], 'langcode']);
    $subquery->groupBy("base_table.{$keys['id']}");
    $subquery->groupBy('base_table.langcode');
    $subquery->condition('base_table.revision_translation_affected', '1');

    $definition = [
      'table formula' => $subquery,
      'type' => 'INNER',
      'field' => $keys['id'],
      'left_table' => $query_base_table,
      'left_field' => $keys['id'],
      'extra' => [
        ['left_field' => $keys['revision'], 'field' => $keys['revision'], 'operator' => '='],
        ['left_field' => 'langcode', 'field' => 'langcode', 'operator' => '='],
      ],
    ];

    $join = \Drupal::service('plugin.manager.views.join')->createInstance('standard', $definition);
    $query->addTable($query_base_table, $this->relationship, $join);
    $query->addWhere($this->options['group'], "$query_base_table.revision_translation_affected", '1', '=');
  }

}
