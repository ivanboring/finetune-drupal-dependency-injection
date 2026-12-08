<?php

declare(strict_types=1);

namespace Drupal\file\Plugin\Validation\Constraint;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validator for the FileIsImageConstraint.
 */
class FileIsImageConstraintValidator extends BaseFileConstraintValidator
{
    /**
     * {@inheritdoc}
     */
    public function validate(mixed $value, Constraint $constraint): void {
      $file = $this->assertValueIsFile($value);
      if (!$constraint instanceof FileIsImageConstraint) {
        throw new UnexpectedTypeException($constraint, FileIsImageConstraint::class);
      }
  
      $image = \Drupal::service('image.factory')->get($file->getFileUri());
      if (!$image->isValid()) {
        $supportedExtensions = \Drupal::service('image.factory')->getSupportedExtensions();
        $this->context->addViolation($constraint->message, ['%types' => implode(', ', $supportedExtensions)]);
      }
    }
}
