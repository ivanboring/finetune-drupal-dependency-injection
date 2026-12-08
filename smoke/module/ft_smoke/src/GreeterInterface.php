<?php

declare(strict_types=1);

namespace Drupal\ft_smoke;

/**
 * Builds greetings.
 */
interface GreeterInterface {

  /**
   * Returns a greeting for the given name.
   */
  public function greet(string $name): string;

}
