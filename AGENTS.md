# AGENTS.md

This repo fine-tunes a small model for one Drupal 11 task: refactoring `\Drupal::` static
service calls into dependency injection. The model is published to Hugging Face and served
through Featherless. See `README.md` for what a user sees; this file covers working on
the code.

## Where code runs

Nothing runs directly on the host except DDEV. The pipeline needs PHP and the Drupal site
from the containers.

| Where | What | Entry point |
|---|---|---|
| Host | OLI hooks, `ft-gpu` and `ft-run` wrappers | `scripts/gpu-host-check.sh`, `.ddev/commands/host/*` |
| Web container (PHP 8.3, Python 3.13) | Drupal, PHPStan, the PHP helpers, and all Python in `pipeline/` | `ddev ft <cmd>` → `python3 -m pipeline <cmd>` |
| Trainer container (`unsloth/unsloth:core`, GPU only) | `train/` | `ddev ft-gpu <cmd>` → `python -m train <cmd>` |
| Web container, `.cache/fireworks-venv` (Fireworks track) | `fwtrain/` | `ddev ft-fw <cmd>` → `<venv>/bin/python -m fwtrain <cmd>` |

Both containers mount the project at `/var/www/html`, so paths that cross into PHP helpers
or JSON must use that prefix.

## Layout

```
pipeline/   Python, stdlib only (the web container has no pip packages)
  prompt.py     THE prompt builder: system prompt, facts, user message, answer format
  cases.py      PHP file → case dict (code, services.yml entry, context, expect)
  checks.py     scoring: format → lint → unchanged | class → methods_kept → phpstan → instantiate
  data.py       `ft data`: corpus, module split, reverse transform, eval verification
  evaluate.py   `ft eval` and `ft report`
  smoke.py      `ft smoke` (Featherless models × prompt variants on the smoke cases)
  php.py        subprocess wrappers for php/*.php, php -l and PHPStan
  refactor.py   `ft refactor FILE`: one class, training prompt, any endpoint, eval checks
  env.py        settings: FT_PURPOSE (finetune|evaluate), DI_LLM_* (model endpoint), DI_EVAL_* (base endpoint), keys, PUBLISHED
  opencode.py   `ft opencode`: .opencode/opencode.json for `ddev opencode` (setup.sh runs it)
  featherless.py, extract.py, env.py, paths.py, setup.py
php/        Drupal-side helpers (boot Drupal and print JSON)
  bootstrap.php   ft_bootstrap(): throwaway SQLite copy, classmap override, kernel boot
  context.php     facts about a class (type, parent ctor, properties, service behind each call)
  instantiate.php build a class as service / plugin / entity handler / via class_resolver
  reverse_di.php  undo DI in a core class (produces training inputs); JSONL batch
  aliases.php     type → service id map used by reverse_di.php for autowired params
train/      GPU steps: sft.py (LoRA + merge), gen.py (eval generations), push.py (HF + card)
fwtrain/    Fireworks track: steps.py (train on Fireworks, firectl download, CPU merge, push via train/push.py).
            Uses pip packages from its venv (scripts/fireworks-setup.sh); import them inside functions.
docs/       GitHub Pages guide (index.md), GPU machine to OpenCode
playground/ di_playground module for trying models by hand (`ft refactor`); not in the evals (keep it
            out of smoke/). Setup links and enables it in the check site so context.php can load it.
skills/     drupal-di/SKILL.md, appended to the system prompt by `ft eval --skill` (evals only, never training)
smoke/      ft_smoke module with 9 hand-written cases (setup symlinks it into web/modules/custom)
.drupalaibp/config.json   OLI questions, hooks, handoff (`scripts` is a symlink to ../scripts)
ddev-gpu/   trainer compose file; copied into .ddev/ only on hosts with the NVIDIA runtime
config/phpstan.neon
```

Generated and gitignored: `vendor/`, `web/`, `recipes/`, `.cache/`, `data/`, `runs/`, `logs/`,
`.ddev/config.yaml`, and `.ddev/docker-compose.trainer.yaml`. Project DDEV settings belong in
`.ddev/config.finetune.yaml`. The trainer service belongs in `ddev-gpu/`, not in its copy in `.ddev/`.

## Rules

- **Keep resource use low on machines without a GPU.**
  - Never start the trainer or pull `unsloth/unsloth:core` (11 GB).
  - Run steps one at a time.
  - Use subsets: `ddev ft data --modules 6 --eval-limit 20`, and `--limit` or `--cases` for
    evals. A full `ddev ft data` verifies up to 400 eval cases with PHPStan; leave it for the GPU box
    (or, on the Fireworks track, a machine the user is happy to keep busy).
- **Fireworks costs money per GPU-hour.** Never run `ddev ft-fw train` or create a Fireworks
  deployment without the user asking; delete deployments when an eval ends.
- **Spend Featherless calls carefully.** Keep `--workers` at 2 (the plan's concurrency) and
  use `--limit` while iterating.
- **FreelyGive's RunPod endpoints bill per GPU-second.** Run evals or refactors against
  `DI_LLM_BASE_URL` or `DI_EVAL_BASE_URL` only when the user asks, with `--limit` while iterating.
  The first request after idle waits for a cold start (up to about 4 minutes).
- **Secrets:**
  - `FEATHERLESS` is in `.env`; `HF_TOKEN`, `FEATHERLESS_API_KEY`, `FIREWORKS_API_KEY` and `RUNPOD_API` are in
    `.ddev/.env`. Any of them may be in `.env` instead: `env.load()` fills empty `.ddev/.env` answers from it.
  - The endpoint key is always `RUNPOD_API`, never another name, whichever server it is for, so no
    code branches on the provider for it. A host value (Coder secret, shell export) is copied into
    `.ddev/.env` by the DDEV pre-start hook `scripts/runpod-env.sh`.
  - The endpoint URLs are `DI_LLM_BASE_URL` (the fine-tune, served as `DI_LLM_MODEL`) and
    `DI_EVAL_BASE_URL` (the base model, `DI_EVAL_MODEL`). Don't hard-code FreelyGive's URLs in
    code: the installer offers them as default answers.
  - OLI can't ask two questions with the same `env`: a skipped one sets the answer to "" and the
    later one is never asked. Give each variable one question.
  - Never print, log or commit these files, or echo their values in commands.
  - `env.featherless_key()` reads either variable name.
- **Git:** commit on a branch when asked. Don't push or open pull requests; the maintainer
  handles remotes.
- **Eval checks stay mechanical:** lint, PHPStan and instantiation. Don't add LLM judges or
  fuzzy scoring.

## Invariants that are easy to break

- **One prompt everywhere.** `pipeline/prompt.py` builds the messages for training data, Featherless
  evals, `train/gen.py` and the model card. Changing `SYSTEM`, `facts()` or the answer format
  changes the training distribution. When you do:
  1. rebuild the data;
  2. retrain;
  3. expect older eval results to stop being comparable (`summary.json` records an `eval_set` hash).
- **`train/` imports `pipeline.env` and `pipeline.prompt`,** so those two must stay stdlib-only
  and run on the trainer image's Python. In `train/`, import heavy libraries (torch, unsloth,
  transformers, datasets, huggingface_hub) inside functions, so `python3 -m train --help` works
  without them.
- **Split by module.** `data.module_split()` hashes module names (80/10/10), so no eval module
  reaches training. If you change it or the corpus filter, regenerate everything.
- **Answer format.** A full PHP file in a ```php block, plus, only for services whose entry
  changed, the **entry** (not the whole file) under `services:` in a ```yaml block.
  `checks.py` loads that YAML as an extra container file, which overrides the service definition.
- **The context cache** (`.cache/context/<sha>.json`) is keyed by class, code and the contents
  of `php/context.php`. If context output starts depending on anything else, add it to the key
  in `cases._cached_context`.
- **The check harness.** `ft_bootstrap()`:
  1. copies `web/sites/default/files/.ht.sqlite`;
  2. empties its `cache*` tables, so the container is rebuilt with the candidate class;
  3. sets `FT_SQLITE` and `FT_EXTRA_SERVICES`, which the block that `pipeline/setup.py` appends
     to `settings.php` reads.

  Candidate classes are loaded with `$autoloader->addClassMap()` in place of the real file.
  Don't write candidates into `web/`.
- **PHPStan** can't analyse two files that declare the same class in one run. Batch distinct
  classes, as `data.verify_eval` does. Baselines are compared as (identifier, message) multisets,
  ignoring the `\Drupal` DI rule.
- **PHP helper protocol:**
  - The last stdout line is the JSON result. Batch modes (`reverse_di.php`, `context.php --batch`)
    read JSON lines on stdin and write one JSON line per item.
  - Report failures as `{"ok": false, "error": ...}`; `ft_guard_fatal()` turns fatals into JSON.
  - Boot Drupal once per process. A boot costs seconds.
- **reverse_di.php must skip rather than emit a broken input.** Skip with a reason string; the
  reasons are counted in the `ft data` output. It prints with php-parser's format-preserving
  printer, so the output keeps core's formatting. Clone nodes with `deepClone()` before reusing them.

## Class types (context.php `ft_class_type`, checked in this order)

1. `not_injectable`: implements EntityInterface, TypedDataInterface or StreamWrapperInterface.
   Its `\Drupal` calls stay.
2. `event_subscriber` / `service`: has a services.yml entry. Constructor arguments go in that entry.
3. `hook`: has `#[Hook]` methods. It is an autowired service, so it takes constructor
   parameters only, with no `create()` and no YAML.
4. `entity_handler`: injects through `createInstance(ContainerInterface, EntityTypeInterface)`.
   It is built through `entity_type.manager->createHandlerInstance()`.
5. `plugin`: implements `ContainerFactoryPluginInterface`; `PluginBase::create()` autowires.
6. `config_form`, `form`, `controller`: `FormBase::create()` and `ControllerBase::create()` autowire.
7. `container_injection`, `plain`.

If you add a type, update all four places together:

- `context.php` (type and note);
- `instantiate.php` (how to build it);
- `reverse_di.php` (how its injection looks);
- the rules in `prompt.SYSTEM`.

## Verifying changes

Run these inside DDEV (`ddev start` first). Each takes seconds to a few minutes.

```bash
# PHP helpers
ddev exec php -l php/context.php
ddev ft context smoke/module/ft_smoke/src/Plugin/Block/GreetingBlock.php
ddev exec "php php/instantiate.php --class='Drupal\ft_smoke\NodeStats' --file=smoke/module/ft_smoke/src/NodeStats.php"
echo '{"file": "/var/www/html/web/core/modules/ban/src/BanIpManager.php", "remove": "all", "seed": 1}' \
  | ddev exec php php/reverse_di.php | jq -r '.ok, .reason, .code' | head -40
ddev exec 'php php/aliases.php > .cache/aliases.json'   # refresh after installing modules

# Python
python3 -m py_compile pipeline/*.py train/*.py
ddev ft data --modules 6 --eval-limit 20      # small end-to-end data build
ddev ft eval --base --limit 5                 # uses Featherless
ddev ft smoke --models Qwen/Qwen3.5-4B --variants context
ddev exec python3 -m train --help             # trainer CLI parses; real runs need the GPU host
```

Good core classes for testing `reverse_di.php`, one per shape:

| Class | Shape |
|---|---|
| `ban/src/BanIpManager.php` | service with arguments |
| `image/src/Plugin/ImageEffect/AvifImageEffect.php` | `$instance = parent::create()` |
| `system/src/Plugin/Block/SystemBrandingBlock.php` | autowired plugin |
| `system/src/Form/SiteInformationForm.php` | config form passing parent services |
| `node/src/Controller/NodeController.php` | controller |
| `block/src/BlockListBuilder.php` | entity handler with `createInstance()` |
| `block/src/Hook/BlockHooks.php` | hook class |

Diff the `code` output against the original and check that the result still makes sense as
code a person might have written.

## Status

- **Tested on this machine (no GPU):** setup, context, instantiate, reverse transform, a
  `ft data` run on 6 modules, `ft eval` and `ft report` (Featherless), and `ft smoke`.
- **Run on a Lambda GPU host (Ubuntu 24.04):** an OLI install from a fresh clone, a full
  `ft data` (650 train examples, 50 more too long), and the start of `ft-gpu train`, which
  needed `warmup_ratio` replaced for transformers 5.18.
- **Written but never run:** the rest of `train/` (generate, push), `ft opencode` against a real
  OpenCode, and all of the Fireworks track (`fwtrain/`, `scripts/fireworks-setup.sh`,
  `--provider fireworks`). The cookbook's `Config` fields and the `firectl` download layout come
  from Fireworks' docs, not a run.
- **Smoke baseline with facts in the prompt:** Qwen3.5-4B 3/9, Qwen3.5-9B 3/9,
  Qwen3.8-27B 9/9. Use these to tell harness failures from model failures.
