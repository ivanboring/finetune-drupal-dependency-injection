<?php

/**
 * @file
 * Context builder: facts about a class that a model needs for the refactor.
 *
 * Usage:
 *   php php/context.php --class='Drupal\x\Y' --file=path/to/Y.php
 *
 * Prints one JSON line describing the class type, its parent constructor and
 * create(), inherited properties, and every \Drupal:: call with the service
 * it stands for. The same output feeds training data, evals and inference,
 * so prompts never drift between them.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FormatterInterface;
use Drupal\Core\Field\WidgetInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\Core\TypedData\TypedDataInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

$result = ['ok' => FALSE, 'error' => NULL];
ft_guard_fatal($result);

$opts = getopt('', ['class:', 'file:', 'batch']);

// Batch mode: JSON lines {"class", "file"} on stdin, one bootstrap for all,
// one JSON line out per item, then a final {"ok": true, "done": true}.
if (isset($opts['batch'])) {
  $items = [];
  while (($line = fgets(STDIN)) !== FALSE) {
    $item = json_decode($line, TRUE);
    if (is_array($item) && !empty($item['class']) && ($real = realpath((string) $item['file']))) {
      $items[ltrim($item['class'], '\\')] = $real;
    }
  }
  try {
    $container = ft_bootstrap($items);
    foreach ($items as $class => $file) {
      try {
        $out = ['ok' => TRUE, 'error' => NULL] + ft_context($container, $class, $file);
      }
      catch (Throwable $e) {
        $out = ['ok' => FALSE, 'error' => get_class($e) . ': ' . $e->getMessage()];
      }
      ft_emit(['class' => $class, 'file' => $file] + $out);
    }
    $result = ['ok' => TRUE, 'error' => NULL, 'done' => TRUE];
  }
  catch (Throwable $e) {
    $result['error'] = get_class($e) . ': ' . $e->getMessage();
  }
  ft_finish($result);
  exit;
}

$class = ltrim((string) ($opts['class'] ?? ''), '\\');
$file = realpath((string) ($opts['file'] ?? '')) ?: NULL;

try {
  if ($class === '' || $file === NULL) {
    throw new InvalidArgumentException('Pass --class and an existing --file.');
  }
  $container = ft_bootstrap([$class => $file]);
  $result = ['ok' => TRUE, 'error' => NULL] + ft_context($container, $class, $file);
}
catch (Throwable $e) {
  $result['error'] = get_class($e) . ': ' . $e->getMessage();
}
ft_finish($result);

/**
 * Builds the context array.
 */
function ft_context(ContainerInterface $container, string $class, string $file): array {
  $reflection = new ReflectionClass($class);
  $module = ft_module_of($class);
  $services_file = ft_module_services_file($module);
  $service_ids = ft_service_ids_for_class($services_file, $class);
  [$type, $type_note] = ft_class_type($reflection, $service_ids);
  $injection_allowed = $type !== 'not_injectable';

  $shortcuts = ft_drupal_shortcuts();
  $aliases = ft_container_aliases($container);
  $methods = ft_method_ranges($reflection, $file);

  $calls = [];
  foreach (ft_find_drupal_calls((string) file_get_contents($file)) as $call) {
    $info = ft_resolve_call($call, $shortcuts);
    $method = ft_method_at($methods, $call['line']);
    $injectable = $injection_allowed && $method !== NULL && !$method['static'];
    $reason = NULL;
    if (!$injection_allowed) {
      $reason = $type_note;
    }
    elseif ($method === NULL) {
      $reason = 'Not inside a method.';
    }
    elseif ($method['static']) {
      $reason = "Inside static method {$method['name']}(), which has no \$this.";
    }
    $calls[] = $call + $info + [
      'method' => $method['name'] ?? NULL,
      'injectable' => $injectable,
      'reason' => $reason,
    ] + ft_service_types($container, $info['service'], $aliases);
  }

  $parent = $reflection->getParentClass() ?: NULL;
  return [
    'class' => $class,
    'module' => $module,
    'type' => $type,
    'type_note' => $type_note,
    'service_ids' => $service_ids,
    'services_file' => $services_file ? ft_relative($services_file) : NULL,
    'implements' => array_values(array_map(static fn ($i) => $i, $reflection->getInterfaceNames())),
    'parent' => $parent ? ft_parent_info($parent) : NULL,
    'calls' => $calls,
  ];
}

/**
 * Classifies the class and says how it should get its services.
 *
 * @return array{0: string, 1: string}
 */
/**
 * Whether a class holds #[Hook] implementations (OOP hooks, Drupal 11.1+).
 */
function ft_is_hook_class(ReflectionClass $r): bool {
  if ($r->getAttributes('Drupal\Core\Hook\Attribute\Hook', ReflectionAttribute::IS_INSTANCEOF)) {
    return TRUE;
  }
  foreach ($r->getMethods() as $method) {
    if ($method->getAttributes('Drupal\Core\Hook\Attribute\Hook', ReflectionAttribute::IS_INSTANCEOF)) {
      return TRUE;
    }
  }
  return FALSE;
}

function ft_class_type(ReflectionClass $r, array $service_ids): array {
  foreach ([EntityInterface::class, TypedDataInterface::class, StreamWrapperInterface::class] as $interface) {
    if ($r->implementsInterface($interface)) {
      $short = substr(strrchr($interface, '\\'), 1);
      return ['not_injectable', "Implements $short, which does not support dependency injection: leave its \\Drupal calls as they are."];
    }
  }
  if ($service_ids) {
    $ids = implode(', ', $service_ids);
    if ($r->implementsInterface(EventSubscriberInterface::class)) {
      return ['event_subscriber', "Event subscriber registered as service $ids: add constructor arguments and list them in its services.yml entry."];
    }
    return ['service', "Registered as service $ids: add constructor arguments and list them in its services.yml entry."];
  }
  if (ft_is_hook_class($r)) {
    return ['hook', 'Hook class: Drupal registers it as an autowired service, so add constructor parameters typed with the service interfaces (no create(), no services.yml entry).'];
  }
  if ($r->implementsInterface('Drupal\Core\Entity\EntityHandlerInterface') || $r->isSubclassOf('Drupal\Core\Entity\EntityHandlerBase') || $r->isSubclassOf('Drupal\Core\Entity\EntityAccessControlHandler')) {
    $own = $r->hasMethod('createInstance') && $r->getMethod('createInstance')->getDeclaringClass()->getName() === $r->getName();
    return ['entity_handler', 'Entity handler: pass services from a static createInstance(ContainerInterface $container, EntityTypeInterface $entity_type) to the constructor'
      . ($own ? ' (extend the existing createInstance()).' : ($r->implementsInterface('Drupal\Core\Entity\EntityHandlerInterface') ? ' (override the inherited createInstance()).' : '; implement Drupal\Core\Entity\EntityHandlerInterface so the entity type manager calls it.'))];
  }
  if ($r->implementsInterface(PluginInspectionInterface::class)) {
    $note = 'Plugin: implement ' . ContainerFactoryPluginInterface::class . ' (if not already). PluginBase::create() autowires typed constructor parameters after $configuration, $plugin_id, $plugin_definition; or override create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition).';
    if ($r->implementsInterface(FormatterInterface::class) || $r->implementsInterface(WidgetInterface::class)) {
      $note .= ' The field plugin manager passes the parent constructor\'s other arguments in $configuration: field_definition, settings, label, view_mode, third_party_settings (formatters) or field_definition, settings, third_party_settings (widgets).';
    }
    return ['plugin', $note];
  }
  if ($r->isSubclassOf(ConfigFormBase::class)) {
    return ['config_form', 'Config form: FormBase::create() autowires typed constructor parameters; keep the ConfigFactoryInterface and TypedConfigManagerInterface parameters ConfigFormBase needs and pass them to parent::__construct(). Or override create().'];
  }
  if ($r->implementsInterface(FormInterface::class)) {
    return ['form', 'Form: FormBase::create() autowires typed constructor parameters; add them to the constructor, or override create(ContainerInterface $container).'];
  }
  if ($r->isSubclassOf(ControllerBase::class)) {
    return ['controller', 'Controller: ControllerBase::create() autowires typed constructor parameters; add them to the constructor, or override create(ContainerInterface $container).'];
  }
  if ($r->implementsInterface(ContainerInjectionInterface::class)) {
    return ['container_injection', 'Implements ContainerInjectionInterface: pass services from create() to the constructor.'];
  }
  return ['plain', 'Not a service, plugin, form or controller: implement ' . ContainerInjectionInterface::class . ' with a static create() if it is built through the class resolver.'];
}

/**
 * Maps \Drupal shortcut methods to service ids, read from core's Drupal.php.
 *
 * @return array<string, array{service: string, tail: string, params: string[]}>
 */
function ft_drupal_shortcuts(): array {
  $drupal = new ReflectionClass(\Drupal::class);
  $lines = file($drupal->getFileName());
  $map = [];
  foreach ($drupal->getMethods(ReflectionMethod::IS_STATIC) as $method) {
    $body = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
    if (!preg_match("/getContainer\(\)->get\('([a-z0-9_.]+)'(?:\s*\.\s*\\\$(\w+))?\)((?:->\w+\([^;]*?\))*)\s*;/", $body, $m)) {
      continue;
    }
    $map[$method->getName()] = [
      'service' => $m[1],
      'suffix_param' => $m[2] ?? '',
      'tail' => $m[3] ?? '',
      'params' => array_map(static fn ($p) => $p->getName(), $method->getParameters()),
      'defaults' => array_map(static fn ($p) => $p->isDefaultValueAvailable() ? var_export($p->getDefaultValue(), TRUE) : NULL, $method->getParameters()),
    ];
  }
  return $map;
}

/**
 * Finds \Drupal::method(...) calls with a tokenizer.
 *
 * @return array<int, array{line: int, shortcut: string, args: string, code: string}>
 */
function ft_find_drupal_calls(string $code): array {
  $tokens = PhpToken::tokenize($code);
  $count = count($tokens);
  $calls = [];
  $next = static function (int $i) use ($tokens, $count): int {
    for ($i++; $i < $count && $tokens[$i]->isIgnorable(); $i++);
    return $i;
  };
  for ($i = 0; $i < $count; $i++) {
    if (!$tokens[$i]->is(T_NAME_FULLY_QUALIFIED) || $tokens[$i]->text !== '\\Drupal') {
      continue;
    }
    $j = $next($i);
    if ($j >= $count || !$tokens[$j]->is(T_DOUBLE_COLON)) {
      continue;
    }
    $k = $next($j);
    if ($k >= $count || !$tokens[$k]->is(T_STRING)) {
      continue;
    }
    $p = $next($k);
    if ($p >= $count || $tokens[$p]->text !== '(') {
      continue;
    }
    $depth = 0;
    $args = '';
    for ($q = $p; $q < $count; $q++) {
      $text = $tokens[$q]->text;
      if ($text === '(') {
        $depth++;
        if ($depth === 1) {
          continue;
        }
      }
      elseif ($text === ')') {
        $depth--;
        if ($depth === 0) {
          break;
        }
      }
      $args .= $text;
    }
    $args = trim(preg_replace('/\s+/', ' ', $args));
    $calls[] = [
      'line' => $tokens[$i]->line,
      'shortcut' => $tokens[$k]->text,
      'args' => $args,
      'code' => '\\Drupal::' . $tokens[$k]->text . '(' . $args . ')',
    ];
  }
  return $calls;
}

/**
 * Says which service a call stands for and what it does with it.
 *
 * @return array{service: ?string, then: ?string}
 */
function ft_resolve_call(array $call, array $shortcuts): array {
  $args = ft_split_args($call['args']);
  if ($call['shortcut'] === 'service' && isset($args[0]) && preg_match("/^['\"]([^'\"]+)['\"]$/", $args[0], $m)) {
    return ['service' => $m[1], 'then' => NULL];
  }
  $shortcut = $shortcuts[$call['shortcut']] ?? NULL;
  if ($shortcut === NULL) {
    return ['service' => NULL, 'then' => NULL];
  }
  $values = [];
  foreach ($shortcut['params'] as $index => $name) {
    $values[$name] = $args[$index] ?? $shortcut['defaults'][$index] ?? 'NULL';
  }
  $service = $shortcut['service'];
  if ($shortcut['suffix_param'] !== '') {
    $suffix = trim($values[$shortcut['suffix_param']] ?? '', "'\"");
    $service .= $suffix;
  }
  $then = $shortcut['tail'] === '' ? NULL : preg_replace_callback('/\$(\w+)/', static fn ($m) => $values[$m[1]] ?? $m[0], $shortcut['tail']);
  return ['service' => $service, 'then' => $then];
}

/**
 * Splits a call's argument list on top-level commas.
 *
 * @return string[]
 */
function ft_split_args(string $args): array {
  if (trim($args) === '') {
    return [];
  }
  $out = [];
  $depth = 0;
  $current = '';
  foreach (PhpToken::tokenize('<?php ' . $args . ';') as $index => $token) {
    if ($index === 0) {
      continue;
    }
    $text = $token->text;
    if (in_array($text, ['(', '[', '{'], TRUE)) {
      $depth++;
    }
    elseif (in_array($text, [')', ']', '}'], TRUE)) {
      $depth--;
    }
    if (($text === ',' && $depth === 0) || ($text === ';' && $depth === 0)) {
      $out[] = trim($current);
      $current = '';
      continue;
    }
    $current .= $text;
  }
  return array_values(array_filter($out, static fn ($a) => $a !== ''));
}

/**
 * Container aliases: alias => service id.
 */
function ft_container_aliases(ContainerInterface $container): array {
  try {
    return (fn () => $this->aliases ?? [])->call($container);
  }
  catch (Throwable) {
    return [];
  }
}

/**
 * The class of a service and the type to inject it as.
 */
function ft_service_types(ContainerInterface $container, ?string $id, array $aliases): array {
  $info = ['service_exists' => FALSE, 'service_class' => NULL, 'inject_as' => NULL, 'autowire_alias' => NULL];
  if ($id === NULL || !$container->has($id)) {
    return $info;
  }
  $info['service_exists'] = TRUE;
  try {
    $class = get_class($container->get($id));
  }
  catch (Throwable) {
    return $info;
  }
  $info['service_class'] = $class;
  $alias_names = array_keys(array_filter($aliases, static fn ($target) => $target === $id));
  $interfaces = array_values(array_filter($alias_names, 'interface_exists'));
  $class_aliases = array_values(array_filter($alias_names, 'class_exists'));
  if ($interfaces) {
    usort($interfaces, static fn ($a, $b) => strlen($a) <=> strlen($b));
    $info['inject_as'] = $info['autowire_alias'] = $interfaces[0];
    return $info;
  }
  if ($class_aliases) {
    $info['inject_as'] = $info['autowire_alias'] = $class_aliases[0];
    return $info;
  }
  $short = substr(strrchr('\\' . $class, '\\'), 1);
  $implemented = class_implements($class) ?: [];
  foreach ($implemented as $interface) {
    if (str_ends_with($interface, '\\' . $short . 'Interface')) {
      $info['inject_as'] = $interface;
      return $info;
    }
  }
  $namespace = implode('\\', array_slice(explode('\\', $class), 0, 2));
  foreach ($implemented as $interface) {
    if (str_starts_with($interface, $namespace . '\\')) {
      $info['inject_as'] = $interface;
      return $info;
    }
  }
  $info['inject_as'] = $class;
  return $info;
}

/**
 * Line ranges of the methods declared in the file.
 */
function ft_method_ranges(ReflectionClass $r, string $file): array {
  $ranges = [];
  foreach ($r->getMethods() as $method) {
    if (realpath((string) $method->getFileName()) !== $file) {
      continue;
    }
    $ranges[] = [
      'name' => $method->getName(),
      'static' => $method->isStatic(),
      'start' => $method->getStartLine(),
      'end' => $method->getEndLine(),
    ];
  }
  return $ranges;
}

/**
 * The method that contains a line, if any.
 */
function ft_method_at(array $ranges, int $line): ?array {
  foreach ($ranges as $range) {
    if ($line >= $range['start'] && $line <= $range['end']) {
      return $range;
    }
  }
  return NULL;
}

/**
 * What the class inherits: constructor, create(), properties.
 */
function ft_parent_info(ReflectionClass $parent): array {
  $constructor = $parent->getConstructor();
  $create = $parent->hasMethod('create') ? $parent->getMethod('create') : NULL;
  $properties = [];
  foreach ($parent->getProperties() as $property) {
    // Skip private, static and internal ($_serviceIds etc.) properties.
    if ($property->isPrivate() || $property->isStatic() || str_starts_with($property->getName(), '_')) {
      continue;
    }
    $properties[] = [
      'name' => $property->getName(),
      'type' => $property->hasType() ? (string) $property->getType() : NULL,
      'declared_in' => $property->getDeclaringClass()->getName(),
    ];
  }
  return [
    'class' => $parent->getName(),
    'constructor' => $constructor ? [
      'declared_in' => $constructor->getDeclaringClass()->getName(),
      'signature' => ft_signature($constructor),
    ] : NULL,
    'create' => $create && $create->isStatic() ? [
      'declared_in' => $create->getDeclaringClass()->getName(),
      'source' => ft_method_source($create, 30),
    ] : NULL,
    'properties' => $properties,
  ];
}

/**
 * A method signature with fully qualified types.
 */
function ft_signature(ReflectionMethod $method): string {
  $params = [];
  foreach ($method->getParameters() as $param) {
    $text = '';
    if ($param->hasType()) {
      $text .= ft_type_string($param->getType()) . ' ';
    }
    if ($param->isVariadic()) {
      $text .= '...';
    }
    $text .= '$' . $param->getName();
    if ($param->isDefaultValueAvailable()) {
      $text .= ' = ' . ($param->isDefaultValueConstant() ? $param->getDefaultValueConstantName() : str_replace("\n", '', var_export($param->getDefaultValue(), TRUE)));
    }
    $params[] = $text;
  }
  return $method->getName() . '(' . implode(', ', $params) . ')';
}

/**
 * Renders a type with a leading backslash on class names.
 */
function ft_type_string(ReflectionType $type): string {
  if ($type instanceof ReflectionNamedType) {
    $name = $type->isBuiltin() ? $type->getName() : '\\' . $type->getName();
    return ($type->allowsNull() && $type->getName() !== 'mixed' && $type->getName() !== 'null' ? '?' : '') . $name;
  }
  $glue = $type instanceof ReflectionIntersectionType ? '&' : '|';
  return implode($glue, array_map('ft_type_string', $type->getTypes()));
}

/**
 * The source of a method, if it is short enough.
 */
function ft_method_source(ReflectionMethod $method, int $max_lines): ?string {
  $file = $method->getFileName();
  if (!$file) {
    return NULL;
  }
  $length = $method->getEndLine() - $method->getStartLine() + 1;
  if ($length > $max_lines) {
    return NULL;
  }
  $lines = array_slice(file($file), $method->getStartLine() - 1, $length);
  $indent = strlen($lines[0]) - strlen(ltrim($lines[0]));
  return rtrim(implode('', array_map(static fn ($l) => substr($l, min($indent, strlen($l) - strlen(ltrim($l)))), $lines)));
}

/**
 * Path relative to the project root.
 */
function ft_relative(string $path): string {
  $root = realpath(FT_ROOT) . '/';
  $real = realpath($path) ?: $path;
  return str_starts_with($real, $root) ? substr($real, strlen($root)) : $path;
}
