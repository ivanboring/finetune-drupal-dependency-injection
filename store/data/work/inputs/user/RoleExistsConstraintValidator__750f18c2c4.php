<?php

declare(strict_types = 1);

namespace Drupal\user\Plugin\Validation\Constraint;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates that a role exists.
 */
class RoleExistsConstraintValidator extends ConstraintValidator
{
    /**
     * {@inheritdoc}
     */
    public function validate($value, Constraint $constraint): void {
      assert($constraint instanceof RoleExistsConstraint);
  
      if (!is_string($value)) {
        throw new UnexpectedTypeException($value, 'string');
      }
  
      $roleStorage = \Drupal::service(EntityTypeManagerInterface::class)->getStorage('user_role');
      if (!$roleStorage->load($value)) {
        $this->context->addViolation($constraint->message, [
          '@rid' => $value,
        ]);
      }
    }
}
