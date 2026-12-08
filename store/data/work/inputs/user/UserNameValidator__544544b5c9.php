<?php

declare(strict_types=1);

namespace Drupal\user;

use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Provides a username validator.
 *
 * This validator re-uses the UserName constraint plugin but does not require a
 * User entity.
 */
class UserNameValidator {

  /**
   * Validates a user name.
   *
   * @return \Symfony\Component\Validator\ConstraintViolationListInterface
   *   The list of constraint violations.
   */
  public function validateName(string $name): ConstraintViolationListInterface {
    $validator = \Drupal::service('validation.basic_recursive_validator_factory')->createValidator();
    $constraint = \Drupal::service('validation.constraint')->create('UserName', []);
    return $validator->validate($name, $constraint);
  }

}
