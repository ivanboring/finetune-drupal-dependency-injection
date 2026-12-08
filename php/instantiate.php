<?php

/**
 * @file
 * Check: can Drupal build the class the way it would at runtime?
 *
 * Usage:
 *   php php/instantiate.php --class='Drupal\x\Y' --file=candidate.php [--services=candidate.services.yml]
 *
 * Loads the candidate file in place of the class, then builds it as a service
 * (if a services.yml entry uses it), through its plugin manager (plugins), or
 * through the class resolver (forms, controllers, anything else). Prints one
 * JSON line: {"ok": bool, "how": "...", "error": "..."}.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Drupal\Component\Plugin\Definition\PluginDefinitionInterface;
use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Field\FormatterInterface;
use Drupal\Core\Field\WidgetInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

$result = ['ok' => FALSE, 'how' => NULL, 'error' => NULL];
ft_guard_fatal($result);

$opts = getopt('', ['class:', 'file:', 'services:']);
$class = ltrim((string) ($opts['class'] ?? ''), '\\');
$file = realpath((string) ($opts['file'] ?? '')) ?: NULL;
$services = isset($opts['services']) ? (realpath($opts['services']) ?: NULL) : NULL;

try {
  if ($class === '' || $file === NULL) {
    throw new InvalidArgumentException('Pass --class and an existing --file.');
  }
  $container = ft_bootstrap([$class => $file], $services);
  [$object, $how] = ft_instantiate($container, $class, $services);
  $result['how'] = $how;
  $loaded_from = (new ReflectionObject($object))->getFileName();
  if (realpath((string) $loaded_from) !== $file) {
    throw new RuntimeException("The class was loaded from $loaded_from, not from the candidate file.");
  }
  $result['ok'] = TRUE;
}
catch (Throwable $e) {
  $result['error'] = get_class($e) . ': ' . $e->getMessage();
}
ft_finish($result);

/**
 * Builds the class and says how.
 *
 * @return array{0: object, 1: string}
 */
function ft_instantiate(ContainerInterface $container, string $class, ?string $services): array {
  $services_file = $services ?? ft_module_services_file(ft_module_of($class));
  foreach (ft_service_ids_for_class($services_file, $class) as $id) {
    return [$container->get($id), "service:$id"];
  }

  $reflection = new ReflectionClass($class);
  if ($reflection->implementsInterface(PluginInspectionInterface::class)) {
    [$manager_id, $plugin_id, $definition] = ft_find_plugin($container, $class);
    $configuration = ft_plugin_configuration($class, $definition);
    return [$container->get($manager_id)->createInstance($plugin_id, $configuration), "plugin:$manager_id:$plugin_id"];
  }

  if ($reflection->implementsInterface('Drupal\Core\Entity\EntityHandlerInterface') || $reflection->isSubclassOf('Drupal\Core\Entity\EntityHandlerBase') || $reflection->isSubclassOf('Drupal\Core\Entity\EntityAccessControlHandler')) {
    $manager = $container->get('entity_type.manager');
    foreach ($manager->getDefinitions() as $entity_type) {
      $handlers = [];
      $handler_classes = $entity_type->getHandlerClasses();
      array_walk_recursive($handler_classes, function ($value) use (&$handlers) {
        $handlers[] = ltrim((string) $value, '\\');
      });
      if (in_array($class, $handlers, TRUE)) {
        return [$manager->createHandlerInstance($class, $entity_type), 'entity_handler:' . $entity_type->id()];
      }
    }
    throw new RuntimeException("No entity type uses $class as a handler.");
  }

  return [$container->get('class_resolver')->getInstanceFromDefinition($class), 'class_resolver'];
}

/**
 * Finds the plugin manager and plugin id for a plugin class.
 *
 * @return array{0: string, 1: string, 2: mixed}
 */
function ft_find_plugin(ContainerInterface $container, string $class): array {
  $namespace = strtolower($class);
  $managers = array_filter($container->getServiceIds(), static fn ($id) => str_starts_with($id, 'plugin.manager.'));
  // Try managers whose id shares a word with the class namespace first,
  // e.g. plugin.manager.field.formatter for ...\Plugin\Field\FieldFormatter.
  usort($managers, static function ($a, $b) use ($namespace) {
    $score = static fn ($id) => count(array_filter(preg_split('/[._]/', substr($id, 15)), static fn ($w) => $w !== '' && str_contains($namespace, $w)));
    return $score($b) <=> $score($a);
  });
  foreach ($managers as $manager_id) {
    try {
      $manager = $container->get($manager_id);
      if (!$manager instanceof PluginManagerInterface) {
        continue;
      }
      $definitions = $manager->getDefinitions();
    }
    catch (Throwable) {
      continue;
    }
    foreach ($definitions as $plugin_id => $definition) {
      $plugin_class = is_array($definition)
        ? ($definition['class'] ?? NULL)
        : ($definition instanceof PluginDefinitionInterface ? $definition->getClass() : NULL);
      if ($plugin_class !== NULL && ltrim($plugin_class, '\\') === $class) {
        return [$manager_id, (string) $plugin_id, $definition];
      }
    }
  }
  throw new RuntimeException("No plugin manager has a definition that uses $class.");
}

/**
 * Configuration a plugin type needs before it can be created.
 */
function ft_plugin_configuration(string $class, mixed $definition): array {
  if (is_subclass_of($class, FormatterInterface::class) || is_subclass_of($class, WidgetInterface::class)) {
    $field_types = is_array($definition) ? ($definition['field_types'] ?? []) : [];
    $field_definition = BaseFieldDefinition::create($field_types[0] ?? 'string')
      ->setName('ft_field')
      ->setTargetEntityTypeId('node');
    return [
      'field_definition' => $field_definition,
      'settings' => [],
      'third_party_settings' => [],
      'label' => 'above',
      'view_mode' => 'default',
    ];
  }
  return [];
}
