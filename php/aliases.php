<?php

/**
 * @file
 * Dumps the container's type => service id map (autowiring aliases), used by
 * reverse_di.php to see which constructor parameters are services.
 *
 * Usage: php php/aliases.php > .cache/aliases.json
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$result = ['ok' => FALSE, 'error' => NULL];
ft_guard_fatal($result);
try {
  $container = ft_bootstrap();
  $aliases = (fn () => $this->aliases ?? [])->call($container);
  $map = [];
  foreach ($aliases as $alias => $target) {
    while (isset($aliases[$target]) && $aliases[$target] !== $target) {
      $target = $aliases[$target];
    }
    if (str_contains($alias, '\\') && (interface_exists($alias) || class_exists($alias))) {
      $map[$alias] = $target;
    }
  }
  foreach ($container->getServiceIds() as $id) {
    if (str_contains($id, '\\') && !isset($map[$id]) && (interface_exists($id) || class_exists($id))) {
      $map[$id] = $id;
    }
  }
  ksort($map);
  $result = ['ok' => TRUE, 'error' => NULL, 'aliases' => $map];
}
catch (Throwable $e) {
  $result['error'] = get_class($e) . ': ' . $e->getMessage();
}
ft_finish($result);
