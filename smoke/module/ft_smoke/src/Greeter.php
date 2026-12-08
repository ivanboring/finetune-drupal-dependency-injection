<?php

declare(strict_types=1);

namespace Drupal\ft_smoke;

/**
 * Default greeter.
 */
final class Greeter implements GreeterInterface {

  /**
   * {@inheritdoc}
   */
  public function greet(string $name): string {
    return 'Hello ' . $name;
  }

}
