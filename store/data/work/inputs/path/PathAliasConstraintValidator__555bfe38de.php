<?php

namespace Drupal\path\Plugin\Validation\Constraint;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Constraint validator for changing path aliases in pending revisions.
 */
class PathAliasConstraintValidator extends ConstraintValidator
{
    /**
     * {@inheritdoc}
     */
    public function validate($value, Constraint $constraint): void {
      $entity = !empty($value->getParent()) ? $value->getEntity() : NULL;
  
      if ($entity && !$entity->isNew() && !$entity->isDefaultRevision()) {
        /** @var \Drupal\Core\Entity\ContentEntityInterface $original */
        $original = \Drupal::service('entity_type.manager')->getStorage($entity->getEntityTypeId())->loadUnchanged($entity->id());
        $entity_langcode = $entity->language()->getId();
  
        // Only add the violation if the current translation does not have the
        // same path alias.
        if ($original->hasTranslation($entity_langcode)) {
          if ($value->alias != $original->getTranslation($entity_langcode)->path->alias) {
            $this->context->addViolation($constraint->message);
          }
        }
      }
    }
}
