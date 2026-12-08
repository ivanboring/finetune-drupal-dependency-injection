<?php

namespace Drupal\menu_link_content\Plugin\Validation\Constraint;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Constraint validator for changing menu link parents in pending revisions.
 */
class MenuTreeHierarchyConstraintValidator extends ConstraintValidator
{
    /**
     * {@inheritdoc}
     */
    public function validate($entity, Constraint $constraint): void {
      if ($entity && !$entity->isNew() && !$entity->isDefaultRevision()) {
        $original = \Drupal::entityTypeManager()->getStorage($entity->getEntityTypeId())->loadUnchanged($entity->id());
  
        // Ensure that empty items do not affect the comparison checks below.
        // @todo Remove this filtering when
        //   https://www.drupal.org/project/drupal/issues/3039031 is fixed.
        $entity->parent->filterEmptyItems();
        if (($entity->parent->isEmpty() !== $original->parent->isEmpty()) || !$entity->parent->equals($original->parent)) {
          $this->context->buildViolation($constraint->message)
            ->atPath('menu_parent')
            ->addViolation();
        }
        if (!$entity->weight->equals($original->weight)) {
          $this->context->buildViolation($constraint->message)
            ->atPath('weight')
            ->addViolation();
        }
      }
    }
}
