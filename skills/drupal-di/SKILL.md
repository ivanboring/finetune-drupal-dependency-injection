---
name: drupal-di
description: Refactor Drupal 10/11 classes that call \Drupal:: services into dependency injection, the way each class type (service, plugin, form, controller, entity handler, hook class) requires.
---

# Drupal dependency injection

Replace `\Drupal::` static service calls with injected services. First work out the class type,
because each type receives services differently. Then add each service once, store it on a
property, and use the property where the static call was.

## When not to inject

Leave `\Drupal::` calls as they are:

- in **static methods** (there is no instance to hold the service);
- in classes that **don't support injection**: entities (`EntityInterface`), typed data
  (`TypedDataInterface`) and stream wrappers (`StreamWrapperInterface`);
- when the class has nothing that builds it through the container.

If nothing should change, return the file unchanged.

## By class type

**Service or event subscriber** (has a `services.yml` entry): add constructor parameters and
list the services under `arguments:` in the same order. Return the updated entry.

```php
public function __construct(
  protected EntityTypeManagerInterface $entityTypeManager,
  protected TimeInterface $time,
) {}
```

```yaml
services:
  my_module.example:
    class: Drupal\my_module\Example
    arguments: ['@entity_type.manager', '@datetime.time']
```

**Plugin** (blocks, field formatters, queue workers, …): implement
`Drupal\Core\Plugin\ContainerFactoryPluginInterface` if it doesn't already. `PluginBase::create()`
autowires typed constructor parameters that follow `$configuration, $plugin_id,
$plugin_definition`. Or write `create()` yourself:

```php
class ExampleBlock extends BlockBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
    );
  }

}
```

If the parent constructor takes more arguments (field formatters and widgets do), keep passing
them: the plugin manager supplies them in `$configuration` (`field_definition`, `settings`,
`label`, `view_mode`, `third_party_settings`).

**Form, config form or controller:** `FormBase::create()` and `ControllerBase::create()` autowire
typed constructor parameters, so a constructor is enough. A config form must keep the
`ConfigFactoryInterface $config_factory` and `TypedConfigManagerInterface $typed_config_manager`
parameters and pass them to `parent::__construct()`.

**Entity handler** (list builder, access control handler, view builder, …): services come
through a static `createInstance(ContainerInterface $container, EntityTypeInterface $entity_type)`
that passes them to the constructor, after the arguments the parent constructor needs. Extend an
existing `createInstance()` rather than replacing it.

**Hook class** (methods with `#[Hook]`): Drupal registers it as an autowired service. Add typed
constructor parameters only: no `create()`, no `services.yml` entry.

**Other classes built through the class resolver:** implement
`Drupal\Core\DependencyInjection\ContainerInjectionInterface` with
`public static function create(ContainerInterface $container)`.

## Properties: the usual mistakes

- **Declare and assign every property you use.** Constructor promotion (`protected Type $name`)
  does both.
- **Don't redeclare a property the parent already declares.** `ControllerBase`, `FormBase` and
  other bases declare untyped properties such as `$entityTypeManager`, `$configFactory`,
  `$currentUser`, `$moduleHandler`, `$requestStack` and `$routeMatch`. Redeclaring one with a
  type, including through constructor promotion, is a fatal error. Take a plain parameter and
  assign it: `$this->entityTypeManager = $entity_type_manager;`.
- **Call the parent constructor with every argument it needs**, in its order.
- **Type-hint the interface**, not the class, wherever one exists.
- **Inject `EntityTypeManagerInterface`**, not an entity storage, and call `getStorage()` where
  the storage is used.
- When a service has no interface to autowire by, use
  `#[Autowire(service: 'cache.default')]` (`Symfony\Component\DependencyInjection\Attribute\Autowire`)
  on the parameter.

## Common \Drupal calls

| Call | Service ID | Inject as |
|---|---|---|
| `entityTypeManager()` | `entity_type.manager` | `Drupal\Core\Entity\EntityTypeManagerInterface` |
| `entityQuery('node')` | `entity_type.manager` | same, then `->getStorage('node')->getQuery()` |
| `config('x')`, `configFactory()` | `config.factory` | `Drupal\Core\Config\ConfigFactoryInterface`, then `->get('x')` |
| `currentUser()` | `current_user` | `Drupal\Core\Session\AccountProxyInterface` |
| `messenger()` | `messenger` | `Drupal\Core\Messenger\MessengerInterface` |
| `logger('channel')` | `logger.factory` | `Drupal\Core\Logger\LoggerChannelFactoryInterface`, then `->get('channel')` |
| `time()` | `datetime.time` | `Drupal\Component\Datetime\TimeInterface` |
| `request()` | `request_stack` | `Symfony\Component\HttpFoundation\RequestStack`, then `->getCurrentRequest()` |
| `routeMatch()` | `current_route_match` | `Drupal\Core\Routing\RouteMatchInterface` |
| `moduleHandler()` | `module_handler` | `Drupal\Core\Extension\ModuleHandlerInterface` |
| `database()` | `database` | `Drupal\Core\Database\Connection` |
| `state()` | `state` | `Drupal\Core\State\StateInterface` |
| `languageManager()` | `language_manager` | `Drupal\Core\Language\LanguageManagerInterface` |
| `token()` | `token` | `Drupal\Core\Utility\Token` |
| `cache('bin')` | `cache.bin` | `Drupal\Core\Cache\CacheBackendInterface` with `#[Autowire(service: 'cache.bin')]` |
| `keyValue('c')` | `keyvalue` | `Drupal\Core\KeyValueStore\KeyValueFactoryInterface`, then `->get('c')` |
| `queue('q')` | `queue` | `Drupal\Core\Queue\QueueFactory`, then `->get('q')` |
| `httpClient()` | `http_client` | `GuzzleHttp\ClientInterface` |
| `formBuilder()` | `form_builder` | `Drupal\Core\Form\FormBuilderInterface` |
| `service('renderer')` | `renderer` | `Drupal\Core\Render\RendererInterface` |
| `service('date.formatter')` | `date.formatter` | `Drupal\Core\Datetime\DateFormatterInterface` |
| `entityRepository()` | `entity.repository` | `Drupal\Core\Entity\EntityRepositoryInterface` |
| `lock()` | `lock` | `Drupal\Core\Lock\LockBackendInterface` |
| `destination()` | `redirect.destination` | `Drupal\Core\Routing\RedirectDestinationInterface` |
| `urlGenerator()` | `url_generator` | `Drupal\Core\Routing\UrlGeneratorInterface` |
| `pathValidator()` | `path.validator` | `Drupal\Core\Path\PathValidatorInterface` |

Add a `use` statement for every interface you type-hint, and for
`Symfony\Component\DependencyInjection\ContainerInterface` when you write `create()` or
`createInstance()`.
