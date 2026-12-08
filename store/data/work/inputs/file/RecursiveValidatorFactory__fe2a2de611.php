<?php

namespace Drupal\file\Validation;

use Drupal\Core\Validation\ExecutionContextFactory;
use Drupal\Core\TypedData\Validation\RecursiveValidator;
use Drupal\Core\Validation\ConstraintValidatorFactory;
use Drupal\Core\Validation\DrupalTranslator;

/**
 * Factory for creating a new RecursiveValidator.
 */
class RecursiveValidatorFactory {

  /**
   * Creates a new RecursiveValidator.
   *
   * @return \Drupal\Core\TypedData\Validation\RecursiveValidator
   *   The validator.
   */
  public function createValidator(): RecursiveValidator {
    return new RecursiveValidator(
      new ExecutionContextFactory(new DrupalTranslator()),
      new ConstraintValidatorFactory(\Drupal::service('class_resolver')),
      \Drupal::typedDataManager(),
    );
  }

}
