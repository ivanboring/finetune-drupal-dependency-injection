<?php

namespace Drupal\link\Plugin\Validation\Constraint;

use Drupal\link\LinkItemInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * Validates the LinkAccess constraint.
 */
class LinkAccessConstraintValidator extends ConstraintValidator
{
    /**
     * {@inheritdoc}
     */
    public function validate($value, Constraint $constraint): void {
      if (!$value instanceof LinkItemInterface) {
        throw new UnexpectedValueException($value, LinkItemInterface::class);
      }
      if ($value->isEmpty()) {
        return;
      }
  
      try {
        $url = $value->getUrl();
      }
      // If the URL is malformed this constraint cannot check access.
      catch (\InvalidArgumentException) {
        return;
      }
      // Disallow URLs if the current user doesn't have the 'link to any page'
      // permission nor can access this URI.
      $allowed = \Drupal::service('current_user')->hasPermission('link to any page') || $url->access();
      if (!$allowed) {
        $this->context->buildViolation($constraint->message, ['@uri' => $value->uri])
          ->atPath('uri')
          ->addViolation();
      }
    }
}
