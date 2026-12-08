<?php

declare(strict_types=1);

namespace Drupal\file\Plugin\Validation\Constraint;

use Drupal\Core\File\FileSystemInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validator for the FileExtensionSecureConstraint.
 */
class FileExtensionSecureConstraintValidator extends BaseFileConstraintValidator
{
    /**
     * {@inheritdoc}
     */
    public function validate(mixed $value, Constraint $constraint): void {
      $file = $this->assertValueIsFile($value);
      if (!$constraint instanceof FileExtensionSecureConstraint) {
        throw new UnexpectedTypeException($constraint, FileExtensionSecureConstraint::class);
      }
  
      $allowInsecureUploads = \Drupal::service('config.factory')->get('system.file')->get('allow_insecure_uploads');
      if (!$allowInsecureUploads && preg_match(FileSystemInterface::INSECURE_EXTENSION_REGEX, $file->getFilename())) {
        $this->context->addViolation($constraint->message);
      }
    }
}
