# DI playground

A small Drupal 11 module whose classes still use `\Drupal::` calls, for trying the model (or any
model) by hand, for example in OpenCode. There's one class per class type the model handles,
plus classes where the right answer is to change nothing.

These files aren't part of the evals: the scored test cases come from Drupal core and
`smoke/`.

## Try it

Copy or symlink the module into a Drupal 11 site, at `web/modules/custom/di_playground`, and
enable it with `drush en di_playground`. Then ask for one file at a time, for example:

> Refactor `web/modules/custom/di_playground/src/Plugin/Block/RecentArticlesBlock.php` to use
> dependency injection instead of `\Drupal::` calls.

Afterwards, check the result: `php -l`, PHPStan with phpstan-drupal, and loading the page,
block or form that uses the class. Reset a file with `git checkout` to try again or to compare
models.

## The files and what a correct refactor does

| File | Type | A correct refactor | Traps |
|---|---|---|---|
| `src/ArticleStats.php` | service | Constructor parameters for `EntityTypeManagerInterface`, `TimeInterface` and `ConfigFactoryInterface`; the same three under `arguments:` in `di_playground.services.yml`. | `defaultLimit()` is static: its `\Drupal::config()` call stays. |
| `src/EventSubscriber/MaintenanceNoticeSubscriber.php` | event subscriber | Constructor parameters for `StateInterface`, `AccountProxyInterface` and `MessengerInterface`, listed in its services.yml entry. | `getSubscribedEvents()` is static and has no `\Drupal` call; leave it alone. |
| `src/Plugin/Block/RecentArticlesBlock.php` | block plugin | Implements `ContainerFactoryPluginInterface`; constructor keeps `$configuration, $plugin_id, $plugin_definition`, calls the parent, and adds `EntityTypeManagerInterface`, `DateFormatterInterface` and `ArticleStats`, through `create()` or autowiring. | `di_playground.article_stats` has no interface, so autowiring needs `#[Autowire(service: 'di_playground.article_stats')]`, or an explicit `create()`. |
| `src/Plugin/QueueWorker/StaleDraftCleaner.php` | queue worker plugin | Same plugin pattern, with `EntityTypeManagerInterface`, `TimeInterface` and `LoggerChannelFactoryInterface` (or a logger channel). | `processItem($data)` keeps its signature. |
| `src/Form/FeedbackForm.php` | form | Constructor parameters; `FormBase::create()` autowires them. `\Drupal::request()` becomes `RequestStack`, `\Drupal::configFactory()` becomes `ConfigFactoryInterface`. | `FormBase` already declares `$requestStack` and `$configFactory` (untyped): assign them, don't redeclare or promote them. |
| `src/Form/SettingsForm.php` | config form | Adds `ModuleHandlerInterface` and `CacheTagsInvalidatorInterface`, and keeps passing `ConfigFactoryInterface` and `TypedConfigManagerInterface` to `parent::__construct()`. | Dropping the parent's two arguments is the classic mistake. |
| `src/Controller/StatusController.php` | controller | Constructor parameters for the entity type manager, `Connection`, the module handler and `ArticleStats`; `ControllerBase::create()` autowires them. | `ControllerBase` declares `$entityTypeManager` and `$moduleHandler` untyped: assign, don't redeclare or promote. |
| `src/Hook/PlaygroundHooks.php` | hook class | Typed constructor parameters only, for `AccountProxyInterface`, `LoggerChannelFactoryInterface` and `UrlGeneratorInterface`. | No `create()` and no services.yml entry: Drupal autowires hook classes. |
| `src/PlaygroundHelper.php` | static helpers | **No change.** | Every method is static, so there's nothing to inject into. |

`t()` calls aren't `\Drupal::` calls. Replacing them with `$this->t()` (via
`StringTranslationTrait`) is a nice extra, but not required.
