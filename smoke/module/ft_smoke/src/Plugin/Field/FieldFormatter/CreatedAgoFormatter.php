<?php

declare(strict_types=1);

namespace Drupal\ft_smoke\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Shows a timestamp as "3 hours ago".
 */
#[FieldFormatter(
  id: 'ft_smoke_created_ago',
  label: new TranslatableMarkup('Time ago (smoke)'),
  field_types: ['created', 'timestamp'],
)]
final class CreatedAgoFormatter extends FormatterBase {

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $elements = [];
    foreach ($items as $delta => $item) {
      $elements[$delta] = [
        '#markup' => \Drupal::service('date.formatter')->formatTimeDiffSince($item->value),
      ];
    }
    return $elements;
  }

}
