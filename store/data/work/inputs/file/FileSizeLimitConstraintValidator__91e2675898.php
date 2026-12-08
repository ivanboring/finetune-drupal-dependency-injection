<?php

namespace Drupal\file\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates the FileSizeLimitConstraint.
 */
class FileSizeLimitConstraintValidator extends BaseFileConstraintValidator
{
    /**
     * {@inheritdoc}
     */
    public function validate(mixed $value, Constraint $constraint): void {
      $file = $this->assertValueIsFile($value);
      if (!$constraint instanceof FileSizeLimitConstraint) {
        throw new UnexpectedTypeException($constraint, FileSizeLimitConstraint::class);
      }
  
      $fileLimit = $constraint->fileLimit;
  
      if ($file->isNew() && $fileLimit && $file->getSize() > $fileLimit) {
        $this->context->addViolation($constraint->maxFileSizeMessage, [
          '%filesize' => ByteSizeMarkup::create($file->getSize()),
          '%maxsize' => ByteSizeMarkup::create($fileLimit),
        ]);
      }
  
      $userLimit = $constraint->userLimit;
  
      // Save a query by only calling spaceUsed() when a limit is provided.
      if ($userLimit) {
        /** @var \Drupal\file\FileStorageInterface $fileStorage */
        $fileStorage = \Drupal::entityTypeManager()->getStorage('file');
        $spaceUsed = $fileStorage->spaceUsed(\Drupal::currentUser()->id()) + $file->getSize();
        if ($spaceUsed > $userLimit) {
          $this->context->addViolation($constraint->diskQuotaMessage, [
            '%filesize' => ByteSizeMarkup::create($file->getSize()),
            '%quota' => ByteSizeMarkup::create($userLimit),
          ]);
        }
      }
    }
}
