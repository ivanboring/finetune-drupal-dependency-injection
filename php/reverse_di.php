<?php

/**
 * @file
 * Reverse transform: turn a class that uses dependency injection back into
 * one that calls \Drupal:: — the input side of a training pair whose output
 * is the original file.
 *
 * Reads JSON lines on stdin: {"file": "...", "remove": "all"|"subset", "seed": 1}
 * Writes one JSON line per item:
 *   {"file", "ok", "reason", "code", "removed": [...],
 *    "service_id", "entry_input", "entry_target"}
 *
 * Handles injection through create() (`new static(...)` or
 * `$instance->prop = $container->get(...)`) and through services.yml
 * arguments. Anything unusual is skipped with a reason rather than guessed.
 * Printing is format-preserving, so everything else in the file is unchanged.
 */

declare(strict_types=1);

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use Symfony\Component\Yaml\Yaml;

require __DIR__ . '/../vendor/autoload.php';

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

$shortcuts = rd_shortcuts(__DIR__ . '/../web/core/lib/Drupal.php');
$aliases_file = getenv('FT_ALIASES') ?: __DIR__ . '/../.cache/aliases.json';
$aliases = is_file($aliases_file) ? (json_decode(file_get_contents($aliases_file), TRUE)['aliases'] ?? []) : [];
while (($line = fgets(STDIN)) !== FALSE) {
  $item = json_decode($line, TRUE);
  if (!is_array($item) || empty($item['file'])) {
    continue;
  }
  try {
    $out = (new ReverseDi($item, $shortcuts, $aliases))->run();
  }
  catch (Throwable $e) {
    $out = ['ok' => FALSE, 'reason' => 'error: ' . $e->getMessage()];
  }
  echo json_encode(['file' => $item['file']] + $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
}

/**
 * Service id => \Drupal method that returns exactly that service.
 */
function rd_shortcuts(string $drupal_php): array {
  $code = file_get_contents($drupal_php);
  preg_match_all('/public static function (\w+)\(([^)]*)\)\s*(?::\s*[^{]+)?\{\s*return static::getContainer\(\)->get\(\'([a-z0-9_.]+)\'\);\s*\}/', $code, $m, PREG_SET_ORDER);
  $map = [];
  foreach ($m as [, $method, $params, $service]) {
    if (trim($params) === '' && !isset($map[$service])) {
      $map[$service] = $method;
    }
  }
  return $map;
}

final class ReverseDi {

  private array $item;
  private array $shortcuts;
  private string $code;
  private array $old;
  private array $tokens;
  private array $new;
  private Stmt\Class_ $class;
  private NodeFinder $finder;
  private int $seed;

  private array $aliases;
  private bool $removedAutowireAttribute = FALSE;
  private string $factory = 'create';

  public function __construct(array $item, array $shortcuts, array $aliases) {
    $this->item = $item;
    $this->shortcuts = $shortcuts;
    $this->aliases = $aliases;
    $this->finder = new NodeFinder();
    $this->seed = (int) ($item['seed'] ?? crc32($item['file']));
  }

  public function run(): array {
    $this->code = file_get_contents($this->item['file']);
    $parser = (new ParserFactory())->createForNewestSupportedVersion();
    $this->old = $parser->parse($this->code);
    $this->tokens = $parser->getTokens();
    $traverser = new NodeTraverser(new CloningVisitor(), new NameResolver(NULL, ['replaceNodes' => FALSE]));
    $this->new = $traverser->traverse($this->old);

    $class = $this->finder->findFirstInstanceOf($this->new, Stmt\Class_::class);
    if (!$class instanceof Stmt\Class_ || $class->name === NULL) {
      return $this->skip('no class');
    }
    if ($class->isAbstract()) {
      return $this->skip('abstract class');
    }
    $this->class = $class;
    $ctor = $class->getMethod('__construct');
    if ($ctor !== NULL && $this->finder->findFirst($ctor->params, fn ($n) => $n instanceof Node\Param && $n->variadic)) {
      return $this->skip('variadic constructor');
    }

    // Which constructor parameters / properties come from the container?
    $create = $class->getMethod('create');
    $this->factory = 'create';
    $instance_factory = $class->getMethod('createInstance');
    if (($create === NULL || !$create->isStatic()) && $instance_factory !== NULL && $instance_factory->isStatic()
      && isset($instance_factory->params[0]) && $instance_factory->params[0]->type instanceof Name
      && str_ends_with(($instance_factory->params[0]->type->getAttribute('resolvedName') ?? $instance_factory->params[0]->type)->toString(), 'ContainerInterface')) {
      // Entity handlers: createInstance(ContainerInterface $container, EntityTypeInterface $entity_type).
      $create = $instance_factory;
      $this->factory = 'createInstance';
    }
    $service_entry = NULL;
    if ($create !== NULL && $create->isStatic()) {
      $sources = $this->sourcesFromCreate($create, $ctor);
      if (is_string($sources)) {
        return $this->skip($sources);
      }
    }
    elseif ($ctor === NULL) {
      return $this->skip('no create() and no constructor');
    }
    else {
      $service_entry = $this->serviceEntry($class);
      if (is_string($service_entry)) {
        return $this->skip($service_entry);
      }
      if ($service_entry !== NULL && !empty($service_entry['definition']['arguments'])) {
        $sources = $this->sourcesFromServiceEntry($service_entry, $ctor);
      }
      else {
        // Autowired: a non-service class built by createInstanceAutowired(),
        // or a service with `autowire: true`.
        $sources = $this->sourcesFromAutowire($ctor);
      }
      if (is_string($sources)) {
        return $this->skip($sources);
      }
    }
    [$param_sources, $property_sources] = $sources;

    // Map parameters to the properties they fill.
    $replacements = [];
    $removable_params = [];
    foreach ($param_sources as $index => $source) {
      $param = $ctor->params[$index];
      $name = $param->var->name;
      $plan = $this->planParam($ctor, $param, $source);
      if ($plan !== NULL) {
        $removable_params[$index] = ['name' => $name, 'source' => $source] + $plan;
      }
    }
    $removable = [];
    foreach ($removable_params as $index => $plan) {
      $removable[] = ['kind' => 'param', 'index' => $index] + $plan;
    }
    foreach ($property_sources as $property => $source) {
      $removable[] = ['kind' => 'instance', 'property' => $property, 'source' => $source, 'properties' => [$property => $source['expr']]];
    }
    if (!$removable) {
      return $this->skip('nothing removable');
    }
    $chosen = $this->choose($removable);

    // Properties that must not be assigned anywhere else.
    $properties = [];
    foreach ($chosen as $plan) {
      foreach ($plan['properties'] as $property => $expr) {
        $properties[$property] = $expr;
      }
    }
    if ($this->propertyAssignedOutside(array_keys($properties), $chosen)) {
      return $this->skip('property assigned outside the constructor');
    }

    // Apply: constructor, create(), properties, uses of $this->prop.
    $removed_types = [];
    $removed_param_names = [];
    $removed_indexes = [];
    foreach ($chosen as $plan) {
      if ($plan['kind'] === 'param') {
        $param = $ctor->params[$plan['index']];
        $removed_param_names[] = $plan['name'];
        $removed_indexes[] = $plan['index'];
        if ($param->type !== NULL) {
          $removed_types[] = $param->type;
        }
        if ($param->attrGroups) {
          $this->removedAutowireAttribute = TRUE;
        }
        foreach ($plan['statements'] as $stmt) {
          $ctor->stmts = array_values(array_filter($ctor->stmts, fn ($s) => $s !== $stmt));
        }
      }
    }
    if ($ctor !== NULL) {
      $ctor->params = array_values(array_filter($ctor->params, fn ($p, $i) => !in_array($i, $removed_indexes, TRUE), ARRAY_FILTER_USE_BOTH));
    }
    if ($ctor !== NULL && $removed_param_names && ($doc = $ctor->getDocComment())) {
      $ctor->setDocComment(rd_remove_param_docs($doc, $removed_param_names));
    }
    $removed_types = array_merge($removed_types, $this->removePropertyDeclarations(array_keys($properties)));
    $this->replaceFetches($properties);

    $ctor_removed = $ctor !== NULL && $this->ctorIsRedundant($ctor);
    if ($ctor_removed) {
      $this->removeMember($ctor);
    }
    $create_removed = FALSE;
    if ($create !== NULL && $create->isStatic()) {
      $create_removed = $this->updateCreate($create, $removed_indexes, $chosen, $ctor_removed);
      if (is_string($create_removed)) {
        return $this->skip($create_removed);
      }
    }
    $this->removeUnusedImports($removed_types, $create_removed);

    $printer = new Standard();
    $new_code = $printer->printFormatPreserving($this->new, $this->old, $this->tokens);
    preg_match('/\s*$/', $this->code, $tail);
    $new_code = rtrim($new_code) . $tail[0];
    if ($new_code === $this->code) {
      return $this->skip('no change');
    }
    $result = [
      'ok' => TRUE,
      'reason' => NULL,
      'code' => $new_code,
      'removed' => array_map(fn ($p) => [
        'kind' => $p['kind'],
        'name' => $p['name'] ?? $p['property'],
        'service' => $p['source']['id'],
        'properties' => array_keys($p['properties']),
      ], $chosen),
      'removed_all' => count($chosen) === count($removable),
      'ctor_removed' => $ctor_removed,
      'create_removed' => $create_removed === TRUE,
    ];
    if ($service_entry !== NULL) {
      $result += $this->entryTexts($service_entry, $removed_indexes, $removed_param_names, $ctor_removed);
    }
    return $result;
  }

  private function skip(string $reason): array {
    return ['ok' => FALSE, 'reason' => $reason];
  }

  /**
   * Parses create(): returns [param index => source, property => source].
   */
  private function sourcesFromCreate(Stmt\ClassMethod $create, ?Stmt\ClassMethod $ctor): array|string {
    $stmts = $create->stmts ?? [];
    $param_sources = [];
    $property_sources = [];
    $new = NULL;
    if (count($stmts) === 1 && $stmts[0] instanceof Stmt\Return_ && $this->isNewStatic($stmts[0]->expr)) {
      $new = $stmts[0]->expr;
    }
    else {
      // $instance = parent::create(...) | new static(...); $instance->x = ...; return $instance;
      $first = $stmts[0] ?? NULL;
      $last = end($stmts);
      if (!$first instanceof Stmt\Expression || !$first->expr instanceof Expr\Assign || !$first->expr->var instanceof Expr\Variable
        || !$last instanceof Stmt\Return_ || !$last->expr instanceof Expr\Variable || $last->expr->name !== $first->expr->var->name) {
        return 'create() is not a simple factory';
      }
      $var = $first->expr->var->name;
      $made = $first->expr->expr;
      if ($this->isNewStatic($made)) {
        $new = $made;
      }
      elseif (!($made instanceof Expr\StaticCall && $made->class instanceof Name && $made->class->toLowerString() === 'parent' && $made->name instanceof Node\Identifier && $made->name->toLowerString() === strtolower($this->factory))) {
        return 'create() builds the instance in an unusual way';
      }
      foreach (array_slice($stmts, 1, -1) as $stmt) {
        if (!$stmt instanceof Stmt\Expression || !$stmt->expr instanceof Expr\Assign) {
          return 'create() has other statements';
        }
        $target = $stmt->expr->var;
        if (!$target instanceof Expr\PropertyFetch || !$target->var instanceof Expr\Variable || $target->var->name !== $var || !$target->name instanceof Node\Identifier) {
          return 'create() assigns something unusual';
        }
        $source = $this->containerSource($stmt->expr->expr);
        if ($source === NULL) {
          return 'create() assigns a non-service value';
        }
        $property_sources[$target->name->toString()] = $source + ['statement' => $stmt];
      }
    }
    if ($new !== NULL) {
      foreach ($new->args as $index => $arg) {
        if (!$arg instanceof Node\Arg || $arg->unpack || $arg->name !== NULL) {
          return 'create() uses named or unpacked arguments';
        }
        $source = $this->containerSource($arg->value);
        if ($source !== NULL) {
          if ($ctor === NULL || !isset($ctor->params[$index])) {
            return 'create() passes more arguments than the constructor takes';
          }
          $param_sources[$index] = $source;
        }
      }
    }
    return [$param_sources, $property_sources];
  }

  private function isNewStatic(?Node $expr): bool {
    return $expr instanceof Expr\New_ && $expr->class instanceof Name && in_array($expr->class->toLowerString(), ['static', 'self'], TRUE);
  }

  /**
   * If $expr is built from exactly one $container->get(...), returns the
   * service id and the expression rewritten with a \Drupal call.
   */
  private function containerSource(Expr $expr): ?array {
    $gets = $this->finder->find($expr, fn ($n) => $n instanceof Expr\MethodCall
      && $n->var instanceof Expr\Variable && $n->var->name === 'container'
      && $n->name instanceof Node\Identifier && $n->name->toString() === 'get');
    if (count($gets) !== 1 || count($gets[0]->args) !== 1) {
      return NULL;
    }
    $variables = $this->finder->findInstanceOf($expr, Expr\Variable::class);
    if (count($variables) !== 1) {
      return NULL;
    }
    $get = $gets[0];
    $id_arg = $get->args[0]->value;
    if ($id_arg instanceof Node\Scalar\String_) {
      $id = $id_arg->value;
    }
    elseif ($id_arg instanceof Expr\ClassConstFetch && $id_arg->class instanceof Name && $id_arg->name instanceof Node\Identifier && $id_arg->name->toString() === 'class') {
      $id = ($id_arg->class->getAttribute('resolvedName') ?? $id_arg->class)->toString();
    }
    else {
      return NULL;
    }
    $drupal = $this->drupalCall($id, $id_arg);
    $rewritten = $this->replaceNode($expr, $get, $drupal);
    return ['id' => $id, 'expr' => $rewritten];
  }

  /**
   * \Drupal::shortcut() or \Drupal::service('id'), varied per file.
   */
  private function drupalCall(string $id, Expr $id_arg): Expr {
    $roll = $this->roll('call:' . $id);
    if (isset($this->shortcuts[$id]) && $roll < 0.8) {
      return new Expr\StaticCall(new Name\FullyQualified('Drupal'), $this->shortcuts[$id]);
    }
    if (str_starts_with($id, 'cache.') && $roll < 0.8) {
      return new Expr\StaticCall(new Name\FullyQualified('Drupal'), 'cache', [new Node\Arg(new Node\Scalar\String_(substr($id, 6)))]);
    }
    $arg = $id_arg instanceof Node\Scalar\String_ ? new Node\Scalar\String_($id) : clone $id_arg;
    return new Expr\StaticCall(new Name\FullyQualified('Drupal'), 'service', [new Node\Arg($arg)]);
  }

  private function roll(string $salt): float {
    return (crc32($this->seed . ':' . $salt) % 1000) / 1000;
  }

  /**
   * Returns a deep copy of $root with $target replaced by $replacement.
   */
  private function replaceNode(Expr $root, Node $target, Node $replacement): Expr {
    if ($root === $target) {
      return $replacement;
    }
    $copy = $this->deepClone($root, $target);
    $traverser = new NodeTraverser(new class($target, $replacement) extends NodeVisitorAbstract {

      public function __construct(private Node $target, private Node $replacement) {}

      public function leaveNode(Node $node) {
        return $node === $this->target ? $this->replacement : NULL;
      }

    });
    [$result] = $traverser->traverse([$copy['root']]);
    return $result;
  }

  /**
   * Clones a subtree, keeping track of the clone of $target.
   */
  private function deepClone(Node $root, Node &$target): array {
    $map = new SplObjectStorage();
    $traverser = new NodeTraverser(new class($map) extends NodeVisitorAbstract {

      public function __construct(private SplObjectStorage $map) {}

      public function enterNode(Node $node) {
        $clone = clone $node;
        foreach (['origNode', 'startTokenPos', 'endTokenPos', 'startFilePos', 'endFilePos', 'startLine', 'endLine', 'comments'] as $attribute) {
          $clone->setAttribute($attribute, NULL);
        }
        $this->map[$node] = $clone;
        return $clone;
      }

    });
    [$copy] = $traverser->traverse([$root]);
    if (isset($map[$target])) {
      $target = $map[$target];
    }
    return ['root' => $copy];
  }

  /**
   * How a constructor parameter is used; NULL if it cannot be removed.
   */
  private function planParam(Stmt\ClassMethod $ctor, Node\Param $param, array $source): ?array {
    $name = $param->var->name;
    $properties = [];
    $statements = [];
    if ($param->flags !== 0) {
      $properties[$name] = $source['expr'];
    }
    foreach ($ctor->stmts ?? [] as $stmt) {
      $uses = $this->finder->find([$stmt], fn ($n) => $n instanceof Expr\Variable && $n->name === $name);
      if (!$uses) {
        continue;
      }
      if (count($uses) !== 1 || !$stmt instanceof Stmt\Expression || !$stmt->expr instanceof Expr\Assign) {
        return NULL;
      }
      $target = $stmt->expr->var;
      if (!$target instanceof Expr\PropertyFetch || !$target->var instanceof Expr\Variable || $target->var->name !== 'this' || !$target->name instanceof Node\Identifier) {
        return NULL;
      }
      $value = $stmt->expr->expr;
      if (count($this->finder->findInstanceOf([$value], Expr\Variable::class)) !== 1) {
        return NULL;
      }
      $properties[$target->name->toString()] = $this->replaceNode($value, $uses[0], $source['expr']);
      $statements[] = $stmt;
    }
    if (!$properties) {
      return NULL;
    }
    return ['properties' => $properties, 'statements' => $statements];
  }

  private function choose(array $removable): array {
    if (($this->item['remove'] ?? 'all') !== 'subset' || count($removable) < 2) {
      return $removable;
    }
    $count = 1 + (int) floor($this->roll('subset-size') * (count($removable) - 1));
    usort($removable, fn ($a, $b) => $this->roll('pick:' . json_encode($a['source']['id'])) <=> $this->roll('pick:' . json_encode($b['source']['id'])));
    return array_slice($removable, 0, $count);
  }

  private function propertyAssignedOutside(array $properties, array $chosen): bool {
    $allowed = new SplObjectStorage();
    foreach ($chosen as $plan) {
      foreach ($plan['statements'] ?? [] as $stmt) {
        $allowed->attach($stmt);
      }
    }
    foreach ($this->class->getMethods() as $method) {
      foreach ($method->stmts ?? [] as $stmt) {
        if ($allowed->contains($stmt)) {
          continue;
        }
        $hit = $this->finder->findFirst([$stmt], fn ($n) => ($n instanceof Expr\Assign || $n instanceof Expr\AssignRef || $n instanceof Expr\AssignOp)
          && $n->var instanceof Expr\PropertyFetch && $n->var->var instanceof Expr\Variable && $n->var->var->name === 'this'
          && $n->var->name instanceof Node\Identifier && in_array($n->var->name->toString(), $properties, TRUE));
        if ($hit) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Removes `protected Foo $bar;` declarations; returns their types.
   */
  private function removePropertyDeclarations(array $names): array {
    $types = [];
    foreach ($this->class->stmts as $i => $stmt) {
      if (!$stmt instanceof Stmt\Property) {
        continue;
      }
      $keep = array_values(array_filter($stmt->props, fn ($p) => !in_array($p->name->toString(), $names, TRUE)));
      if (count($keep) === count($stmt->props)) {
        continue;
      }
      if ($stmt->type !== NULL) {
        $types[] = $stmt->type;
      }
      if ($doc = $stmt->getDocComment()) {
        preg_match_all('/@var\s+([\\\\\w|]+)/', $doc->getText(), $m);
        foreach ($m[1] as $hint) {
          foreach (explode('|', $hint) as $part) {
            $types[] = new Name(ltrim($part, '\\'));
          }
        }
      }
      if ($keep) {
        $stmt->props = $keep;
      }
      else {
        unset($this->class->stmts[$i]);
      }
    }
    $this->class->stmts = array_values($this->class->stmts);
    return $types;
  }

  /**
   * Replaces $this->prop with the \Drupal expression, simplifying
   * config/logger/request chains now and then, as real code does.
   */
  private function replaceFetches(array $properties): void {
    $self = $this;
    $visitor = new class($properties, $self) extends NodeVisitorAbstract {

      public function __construct(private array $properties, private ReverseDi $owner) {}

      public function leaveNode(Node $node) {
        if ($node instanceof Expr\MethodCall && $node->var instanceof Expr\PropertyFetch && ($short = $this->owner->shorthand($node, $this->properties)) !== NULL) {
          return $short;
        }
        if ($node instanceof Expr\PropertyFetch && $node->var instanceof Expr\Variable && $node->var->name === 'this'
          && $node->name instanceof Node\Identifier && isset($this->properties[$node->name->toString()])) {
          return $this->owner->copy($this->properties[$node->name->toString()]);
        }
        return NULL;
      }

    };
    foreach ($this->class->getMethods() as $method) {
      if ($method->isStatic() || $method->stmts === NULL) {
        continue;
      }
      $method->stmts = (new NodeTraverser($visitor))->traverse($method->stmts);
    }
  }

  public function copy(Expr $expr): Expr {
    $dummy = $expr;
    return $this->deepClone($expr, $dummy)['root'];
  }

  /**
   * $this->configFactory->get('x') => \Drupal::config('x'), etc.
   */
  public function shorthand(Expr\MethodCall $call, array $properties): ?Expr {
    $fetch = $call->var;
    if (!$fetch->var instanceof Expr\Variable || $fetch->var->name !== 'this' || !$fetch->name instanceof Node\Identifier) {
      return NULL;
    }
    $expr = $properties[$fetch->name->toString()] ?? NULL;
    if (!$expr instanceof Expr\StaticCall || !$call->name instanceof Node\Identifier || $this->roll('short:' . $fetch->name) >= 0.7) {
      return NULL;
    }
    $method = $expr->name instanceof Node\Identifier ? $expr->name->toString() : '';
    $called = $call->name->toString();
    $map = [
      'configFactory' => ['get', 'config', 1],
      'requestStack' => ['getCurrentRequest', 'request', 0],
    ];
    if ($method === 'service' && isset($expr->args[0]) && $expr->args[0]->value instanceof Node\Scalar\String_ && $expr->args[0]->value->value === 'logger.factory') {
      $method = 'loggerFactory';
    }
    $map['loggerFactory'] = ['get', 'logger', 1];
    if (!isset($map[$method]) || $map[$method][0] !== $called || count($call->args) !== $map[$method][2]) {
      return NULL;
    }
    return new Expr\StaticCall(new Name\FullyQualified('Drupal'), $map[$method][1], array_map(fn ($a) => clone $a, $call->args));
  }

  private function ctorIsRedundant(Stmt\ClassMethod $ctor): bool {
    $stmts = array_values($ctor->stmts ?? []);
    if (!$stmts) {
      return !$ctor->params;
    }
    if (count($stmts) !== 1 || !$stmts[0] instanceof Stmt\Expression) {
      return FALSE;
    }
    $call = $stmts[0]->expr;
    if (!$call instanceof Expr\StaticCall || !$call->class instanceof Name || $call->class->toLowerString() !== 'parent'
      || !$call->name instanceof Node\Identifier || $call->name->toLowerString() !== '__construct') {
      return FALSE;
    }
    if (count($call->args) !== count($ctor->params)) {
      return FALSE;
    }
    foreach ($ctor->params as $i => $param) {
      $arg = $call->args[$i] ?? NULL;
      if ($param->flags !== 0 || !$arg instanceof Node\Arg || !$arg->value instanceof Expr\Variable || $arg->value->name !== $param->var->name) {
        return FALSE;
      }
    }
    return TRUE;
  }

  private function removeMember(Stmt\ClassMethod $method): void {
    $this->class->stmts = array_values(array_filter($this->class->stmts, fn ($s) => $s !== $method));
  }

  /**
   * Drops create() arguments / statements; removes create() when it only
   * repeats what the parent would do. Returns TRUE if create() was removed.
   */
  private function updateCreate(Stmt\ClassMethod $create, array $removed_indexes, array $chosen, bool $ctor_removed): bool|string {
    $instance_statements = [];
    foreach ($chosen as $plan) {
      if ($plan['kind'] === 'instance') {
        $instance_statements[] = $plan['source']['statement'];
      }
    }
    $create->stmts = array_values(array_filter($create->stmts, fn ($s) => !in_array($s, $instance_statements, TRUE)));
    $new = $this->finder->findFirst($create->stmts, fn ($n) => $this->isNewStatic($n));
    if ($new instanceof Expr\New_) {
      $new->args = array_values(array_filter($new->args, fn ($a, $i) => !in_array($i, $removed_indexes, TRUE), ARRAY_FILTER_USE_BOTH));
    }

    if ($this->factory === 'createInstance') {
      // Entity handlers keep createInstance(): the entity type manager calls
      // it, and the parent's may pass different arguments.
      return FALSE;
    }
    $stmts = $create->stmts;
    $removable = FALSE;
    if (count($stmts) === 2 && $stmts[0] instanceof Stmt\Expression && $stmts[0]->expr instanceof Expr\Assign
      && $stmts[0]->expr->expr instanceof Expr\StaticCall && $stmts[1] instanceof Stmt\Return_) {
      // $instance = parent::create(...); return $instance;
      $removable = TRUE;
    }
    elseif ($ctor_removed && $new instanceof Expr\New_) {
      // new static($configuration, $plugin_id, $plugin_definition) or new static().
      $forwarded = array_map(fn ($p) => $p->var->name, array_slice($create->params, 1));
      $args = array_map(fn ($a) => $a->value instanceof Expr\Variable ? $a->value->name : NULL, $new->args);
      $parent_services = array_filter($new->args, fn ($a) => $this->containerSource($a->value) !== NULL);
      $removable = $args === [] || $args === $forwarded || count($parent_services) === count($new->args);
      if (!$removable) {
        return 'create() still passes values the removed constructor took';
      }
    }
    if (!$removable) {
      return FALSE;
    }
    $this->removeMember($create);
    $this->class->implements = array_values(array_filter($this->class->implements, function (Name $name) {
      $resolved = ($name->getAttribute('resolvedName') ?? $name)->toString();
      return !in_array($resolved, [
        'Drupal\Core\Plugin\ContainerFactoryPluginInterface',
        'Drupal\Core\DependencyInjection\ContainerInjectionInterface',
      ], TRUE);
    }));
    return TRUE;
  }

  /**
   * Removes `use` imports that the removed code was the only user of.
   */
  private function removeUnusedImports(array $removed_types, bool $create_removed): void {
    $candidates = [];
    foreach ($removed_types as $type) {
      foreach ($this->finder->findInstanceOf([$type], Name::class) as $name) {
        $candidates[] = strtolower($name->getLast());
      }
      if ($type instanceof Node\Identifier || $type instanceof Name) {
        $candidates[] = strtolower($type instanceof Name ? $type->getLast() : $type->toString());
      }
    }
    if ($create_removed) {
      array_push($candidates, 'containerinterface', 'containerfactoryplugininterface', 'containerinjectioninterface');
    }
    if ($this->removedAutowireAttribute) {
      $candidates[] = 'autowire';
    }
    $candidates = array_unique($candidates);
    if (!$candidates) {
      return;
    }
    // Names still used in code (outside use statements) or docblocks.
    $code_stmts = [];
    foreach ($this->new as $top) {
      foreach ($top instanceof Stmt\Namespace_ ? $top->stmts : [$top] as $stmt) {
        if (!$stmt instanceof Stmt\Use_ && !$stmt instanceof Stmt\GroupUse) {
          $code_stmts[] = $stmt;
        }
      }
    }
    $used = [];
    foreach ($this->finder->findInstanceOf($code_stmts, Name::class) as $name) {
      $used[strtolower($name->getFirst())] = TRUE;
    }
    $docs = '';
    foreach ($this->finder->find($this->new, fn ($n) => $n->getDocComment() !== NULL) as $node) {
      $docs .= $node->getDocComment()->getText() . "\n";
    }
    foreach ($this->new as $top) {
      $stmts = $top instanceof Stmt\Namespace_ ? $top->stmts : [$top];
      foreach ($stmts as $stmt) {
        if (!$stmt instanceof Stmt\Use_ || $stmt->type !== Stmt\Use_::TYPE_NORMAL) {
          continue;
        }
        $stmt->uses = array_values(array_filter($stmt->uses, function (Node\UseItem $use) use ($candidates, $used, $docs) {
          $alias = $use->getAlias()->toString();
          $lower = strtolower($alias);
          if (!in_array($lower, $candidates, TRUE) || isset($used[$lower])) {
            return TRUE;
          }
          return (bool) preg_match('/\b' . preg_quote($alias, '/') . '\b/', $docs);
        }));
      }
      if ($top instanceof Stmt\Namespace_) {
        $top->stmts = array_values(array_filter($top->stmts, fn ($s) => !($s instanceof Stmt\Use_ && !$s->uses)));
      }
    }
    $this->new = array_values(array_filter($this->new, fn ($s) => !($s instanceof Stmt\Use_ && !$s->uses)));
  }

  /**
   * Finds the services.yml entry that uses this class.
   */
  private function serviceEntry(Stmt\Class_ $class): array|string|null {
    $fqcn = ($class->namespacedName ?? new Name($class->name->toString()))->toString();
    $dir = dirname($this->item['file']);
    while ($dir !== '/' && !glob($dir . '/*.info.yml')) {
      $dir = dirname($dir);
    }
    $info = glob($dir . '/*.info.yml');
    if (!$info) {
      return NULL;
    }
    $module = basename($info[0], '.info.yml');
    $file = "$dir/$module.services.yml";
    if (!is_file($file)) {
      return NULL;
    }
    $data = Yaml::parseFile($file) ?? [];
    foreach (($data['services'] ?? []) as $id => $definition) {
      if (!is_array($definition) && $definition !== NULL) {
        continue;
      }
      $service_class = ltrim((string) ($definition['class'] ?? $id), '\\');
      if ($service_class === $fqcn) {
        foreach (['factory', 'parent', 'calls', 'decorates'] as $key) {
          if (isset($definition[$key])) {
            return "service uses $key";
          }
        }
        return ['id' => (string) $id, 'definition' => $definition ?? [], 'file' => $file];
      }
    }
    return NULL;
  }

  /**
   * Constructor parameters filled by autowiring: by #[Autowire] or by type.
   */
  private function sourcesFromAutowire(Stmt\ClassMethod $ctor): array|string {
    $sources = [];
    foreach ($ctor->params as $index => $param) {
      $name = $param->var->name;
      if ($index < 3 && in_array($name, ['configuration', 'plugin_id', 'plugin_definition'], TRUE)) {
        continue;
      }
      $id = NULL;
      foreach ($param->attrGroups as $group) {
        foreach ($group->attrs as $attr) {
          $attr_name = ($attr->name->getAttribute('resolvedName') ?? $attr->name)->toString();
          if (!str_starts_with($attr_name, 'Symfony\\Component\\DependencyInjection\\Attribute\\')) {
            continue;
          }
          if ($attr_name !== 'Symfony\\Component\\DependencyInjection\\Attribute\\Autowire') {
            continue 3;
          }
          foreach ($attr->args as $arg) {
            $value = $arg->value instanceof Node\Scalar\String_ ? $arg->value->value : NULL;
            if ($arg->name?->toString() === 'service' && $value !== NULL) {
              $id = $value;
            }
            elseif ($arg->name === NULL && $value !== NULL && str_starts_with($value, '@') && !str_starts_with($value, '@?')) {
              $id = substr($value, 1);
            }
          }
          if ($id === NULL) {
            continue 3;
          }
        }
      }
      if ($id === NULL) {
        if ($param->default !== NULL) {
          continue;
        }
        $type = $param->type instanceof Node\NullableType ? $param->type->type : $param->type;
        if (!$type instanceof Name) {
          continue;
        }
        $id = $this->aliases[($type->getAttribute('resolvedName') ?? $type)->toString()] ?? NULL;
        if ($id === NULL) {
          continue;
        }
      }
      $id_arg = str_contains($id, '\\')
        ? new Expr\ClassConstFetch(new Name\FullyQualified($id), 'class')
        : new Node\Scalar\String_($id);
      $sources[$index] = ['id' => $id, 'expr' => $this->drupalCall($id, $id_arg)];
    }
    if (!$sources) {
      return 'no autowired services';
    }
    return [$sources, []];
  }

  private function sourcesFromServiceEntry(array $entry, Stmt\ClassMethod $ctor): array|string {
    $arguments = $entry['definition']['arguments'] ?? [];
    if (!is_array($arguments) || !$arguments) {
      return 'service has no arguments';
    }
    $sources = [];
    foreach (array_values($arguments) as $index => $argument) {
      if (!is_int(array_keys($arguments)[$index])) {
        return 'named service arguments';
      }
      if (!is_string($argument) || !str_starts_with($argument, '@') || str_starts_with($argument, '@?') || str_starts_with($argument, '@@')) {
        continue;
      }
      if (!isset($ctor->params[$index])) {
        return 'more service arguments than constructor parameters';
      }
      $id = substr($argument, 1);
      $sources[$index] = ['id' => $id, 'expr' => $this->drupalCall($id, new Node\Scalar\String_($id))];
    }
    return [$sources, []];
  }

  /**
   * The services.yml entry before (input) and after (target) the refactor.
   */
  private function entryTexts(array $entry, array $removed_indexes, array $removed_names, bool $ctor_removed): array {
    $target = rd_entry_text($entry['file'], $entry['id']);
    $definition = $entry['definition'];
    $arguments = array_values($definition['arguments'] ?? []);
    $arguments = array_values(array_filter($arguments, fn ($a, $i) => !in_array($i, $removed_indexes, TRUE), ARRAY_FILTER_USE_BOTH));
    if ($arguments && !$ctor_removed) {
      $definition['arguments'] = $arguments;
    }
    else {
      unset($definition['arguments']);
    }
    $input = Yaml::dump(['services' => [$entry['id'] => $definition]], 4, 2);
    return ['service_id' => $entry['id'], 'entry_input' => $input, 'entry_target' => $target];
  }

}

/**
 * The original text of one services.yml entry, wrapped in `services:`.
 */
function rd_entry_text(string $file, string $id): string {
  $lines = file($file);
  $out = [];
  $inside = FALSE;
  foreach ($lines as $line) {
    if (preg_match('/^  (\S[^:]*):/', $line, $m)) {
      $key = trim($m[1], " '\"");
      $inside = $key === $id;
    }
    elseif (preg_match('/^\S/', $line)) {
      $inside = FALSE;
    }
    if ($inside) {
      $out[] = $line;
    }
  }
  while ($out && trim(end($out)) === '') {
    array_pop($out);
  }
  return "services:\n" . implode('', $out);
}

/**
 * Removes @param lines (and their continuation lines) for given parameters.
 */
function rd_remove_param_docs(Doc $doc, array $names): Doc {
  $lines = explode("\n", $doc->getText());
  $out = [];
  $skipping = FALSE;
  foreach ($lines as $line) {
    if (preg_match('/^\s*\*\s*@param\s+(?:[^$\s]+\s+)?(?:\.\.\.)?\$(\w+)/', $line, $m)) {
      $skipping = in_array($m[1], $names, TRUE);
      if ($skipping) {
        continue;
      }
    }
    elseif ($skipping && preg_match('/^\s*\*\s{2,}\S/', $line)) {
      continue;
    }
    else {
      $skipping = FALSE;
    }
    $out[] = $line;
  }
  // Collapse blank comment lines left next to each other or before */.
  $clean = [];
  foreach ($out as $line) {
    $blank = (bool) preg_match('/^\s*\*\s*$/', $line);
    $end = (bool) preg_match('/^\s*\*\/\s*$/', $line);
    $prev_blank = $clean && preg_match('/^\s*\*\s*$/', end($clean));
    if (($blank && $prev_blank) || ($end && $prev_blank)) {
      if ($end) {
        array_pop($clean);
        $clean[] = $line;
      }
      continue;
    }
    $clean[] = $line;
  }
  return new Doc(implode("\n", $clean));
}
