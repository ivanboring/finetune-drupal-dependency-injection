<?php

namespace Drupal\comment\Plugin\Menu\LocalTask;

use Drupal\Core\Menu\LocalTaskDefault;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides a local task that shows the amount of unapproved comments.
 */
class UnapprovedComments extends LocalTaskDefault
{
    use StringTranslationTrait;
    /**
     * {@inheritdoc}
     */
    public function getTitle(?Request $request = NULL) {
      return $this->t('Unapproved comments (@count)', ['@count' => \Drupal::entityTypeManager()->getStorage('comment')->getUnapprovedCount()]);
    }
}
