<?php

namespace Drupal\file\Validation;

use Drupal\file\FileInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Provides a class for file validation.
 */
class FileValidator implements FileValidatorInterface {

  /**
   * {@inheritdoc}
   */
  public function validate(FileInterface $file, array $validators): ConstraintViolationListInterface {
    $constraints = [];
    foreach ($validators as $validator => $options) {
      // Create the constraint.
      // Options are an associative array of constraint properties and values.
      $constraints[] = \Drupal::service('validation.constraint')->create($validator, $options);
    }

    // Get the typed data.
    $fileTypedData = $file->getTypedData();

    $violations = \Drupal::service('file.recursive_validator')->validate($fileTypedData, $constraints);

    \Drupal::service('event_dispatcher')->dispatch(new FileValidationEvent($file, $violations));

    // Always check the insecure upload constraint.
    if (count($violations) === 0) {
      $insecureUploadConstraint = \Drupal::service('validation.constraint')->create('FileExtensionSecure', []);
      $violations = \Drupal::service('file.recursive_validator')->validate($fileTypedData, $insecureUploadConstraint);
    }

    return $violations;
  }

}
