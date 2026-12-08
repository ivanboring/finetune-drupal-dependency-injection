<?php

/**
 * @file
 * Shared helpers: boot a throwaway copy of the SQLite check site.
 *
 * Every script works on its own copy of the base database, with all caches
 * emptied, so each run compiles a fresh container. That lets a candidate
 * class (loaded through a classmap override) and a candidate services.yml
 * (loaded through $settings['container_yamls']) take effect.
 */

declare(strict_types=1);

use Drupal\Core\DrupalKernel;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Yaml\Yaml;

const FT_ROOT = __DIR__ . '/..';

/**
 * Boots Drupal and returns the container.
 *
 * @param array<string, string> $classmap
 *   Class name => file to load instead of the class's own file.
 * @param string|null $extra_services
 *   A services.yml file loaded after all module service files.
 */
function ft_bootstrap(array $classmap = [], ?string $extra_services = NULL): ContainerInterface {
  $root = realpath(FT_ROOT);
  $base_db = $root . '/web/sites/default/files/.ht.sqlite';
  if (!is_file($base_db)) {
    throw new RuntimeException('The check site is not installed. Run `ddev ft setup` first.');
  }
  $db = tempnam(sys_get_temp_dir(), 'ftdb');
  copy($base_db, $db);
  register_shutdown_function(static fn () => @unlink($db));
  ft_clear_caches($db);
  putenv('FT_SQLITE=' . $db);
  if ($extra_services !== NULL) {
    putenv('FT_EXTRA_SERVICES=' . realpath($extra_services));
  }

  chdir($root . '/web');
  $autoloader = require $root . '/vendor/autoload.php';
  if ($classmap) {
    // The classmap is consulted before PSR-4, so these files win over the
    // module's own copies of the same classes.
    $autoloader->addClassMap($classmap);
  }
  $request = Request::create('http://localhost/', 'GET', [], [], [], [
    'SCRIPT_NAME' => '/index.php',
    'SCRIPT_FILENAME' => $root . '/web/index.php',
    'REMOTE_ADDR' => '127.0.0.1',
  ]);
  $kernel = DrupalKernel::createFromRequest($request, $autoloader, 'prod');
  $kernel->boot();
  $kernel->preHandle($request);
  return $kernel->getContainer();
}

/**
 * Empties every cache table so the container and discovery are rebuilt.
 */
function ft_clear_caches(string $db): void {
  $pdo = new PDO('sqlite:' . $db);
  $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'cache%'")->fetchAll(PDO::FETCH_COLUMN);
  foreach ($tables as $table) {
    $pdo->exec('DELETE FROM "' . $table . '"');
  }
}

/**
 * Returns the module machine name for a Drupal\<module>\... class.
 */
function ft_module_of(string $class): ?string {
  $parts = explode('\\', ltrim($class, '\\'));
  return ($parts[0] ?? '') === 'Drupal' && isset($parts[1]) ? $parts[1] : NULL;
}

/**
 * Returns the path of a module's services.yml, if it has one.
 */
function ft_module_services_file(?string $module): ?string {
  if ($module === NULL || !\Drupal::moduleHandler()->moduleExists($module)) {
    return NULL;
  }
  $path = DRUPAL_ROOT . '/' . \Drupal::service('extension.list.module')->getPath($module) . "/$module.services.yml";
  return is_file($path) ? $path : NULL;
}

/**
 * Returns the ids of services in a services.yml file that use a class.
 *
 * @return string[]
 */
function ft_service_ids_for_class(?string $file, string $class): array {
  if ($file === NULL || !is_file($file)) {
    return [];
  }
  $data = Yaml::parseFile($file) ?? [];
  $ids = [];
  foreach (($data['services'] ?? []) as $id => $definition) {
    if (str_starts_with((string) $id, '_') || (!is_array($definition) && $definition !== NULL)) {
      continue;
    }
    $service_class = ltrim((string) (is_array($definition) && isset($definition['class']) ? $definition['class'] : $id), '\\');
    if ($service_class === ltrim($class, '\\')) {
      $ids[] = (string) $id;
    }
  }
  return $ids;
}

/**
 * Prints a JSON result as the last line of output.
 */
function ft_emit(array $result): void {
  echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
}

/**
 * Makes fatal errors (e.g. a class that cannot be declared) end as JSON.
 */
function ft_guard_fatal(array &$result): void {
  ini_set('display_errors', '0');
  error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
  $GLOBALS['ft_done'] = FALSE;
  register_shutdown_function(static function () use (&$result): void {
    if ($GLOBALS['ft_done']) {
      return;
    }
    $error = error_get_last();
    $result['ok'] = FALSE;
    $result['error'] = $error
      ? sprintf('PHP fatal error: %s (%s:%d)', $error['message'], basename($error['file']), $error['line'])
      : 'The script ended without a result.';
    ft_emit($result);
  });
}

/**
 * Marks the script as finished and prints the result.
 */
function ft_finish(array $result): void {
  $GLOBALS['ft_done'] = TRUE;
  ft_emit($result);
}
