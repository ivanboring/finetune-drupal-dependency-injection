# Drupal DI fine-tune

**Documentation: <https://ivanboring.github.io/finetune-drupal-dependency-injection/>**. It's a
step-by-step guide from renting a GPU machine to using the model in OpenCode. Its source is
[`docs/index.md`](docs/index.md).

Fine-tune a small model for one Drupal coding task: refactoring `\Drupal::` static
service calls into dependency injection. The result is pushed to Hugging Face and served
through [Featherless](https://featherless.ai).

- **In scope:** plugins, forms, config forms, controllers, services, event subscribers,
  entity handlers and hook classes get their services injected.
- **Left alone:** entity classes and static methods keep their `\Drupal` calls.
- **Scoring:** mechanical checks only:
  1. the answer is a full PHP file;
  2. `php -l` passes;
  3. phpstan-drupal reports no `\Drupal` call left to inject;
  4. it reports no errors beyond the original file's baseline;
  5. the class builds from the real container: as its service, through its plugin manager
     or entity type, or through the class resolver.

## Install

The repository installs with the [One Line Installer](https://project.pages.drupalcode.org/one_line_installer/)
(OLI):

```bash
bash <(curl -fsSL https://aibp.drupalstarforge.ai/install.sh) https://github.com/ivanboring/finetune-drupal-dependency-injection.git
```

On a fresh Linux machine (Ubuntu 20.04+, Debian 11+, Fedora 38+ or RHEL 9+), OLI installs
Docker, DDEV and git itself; it needs `sudo` and internet access. Add `--ref <branch>` to
install a branch.

OLI reads `.drupalaibp/config.json` and asks for the settings below. The first question
decides which of the others it asks.

| Setting | What it is for |
|---|---|
| `FT_PURPOSE` | `finetune` (the default: build data, train, evaluate and push your own model) or `evaluate` (test the published model with evals and single-file refactors; no GPU, no training). |
| `DI_LLM_PROVIDER` | Evaluate only. Where the model under test runs: `runpod-fg` (FreelyGive's RunPod endpoint, the default), `runpod-own` (your RunPod endpoint), `local` (a vLLM on this machine), `openai-compatible` (any other server) or `featherless`. |
| `DI_LLM_BASE_URL` | Evaluate only. The endpoint's OpenAI-compatible base URL, ending in `/v1`. The default answer is FreelyGive's endpoint; change it at the prompt, or later in `.ddev/.env`. `runpod-own` asks for `RUNPOD_ENDPOINT_ID` and builds it; `local` uses `http://host.docker.internal:8000/v1`. |
| `DI_LLM_MODEL` | Evaluate only. The name the endpoint serves the fine-tune under: `drupal-di` on FreelyGive's endpoint. |
| `RUNPOD_API` | Evaluate only. The endpoint's key, whichever server it is (empty for a local server without auth). It always lives in `RUNPOD_API`: answer it here, or leave it empty if it's set elsewhere: in `.ddev/.env`, in the project's `.env`, or on the host as a Coder secret or shell export (then it isn't asked, and it's copied into `.ddev/.env` at every `ddev start` by `scripts/runpod-env.sh`). A RunPod key needs Read/Write on the endpoint. |
| `DI_EVAL_BASE_URL`, `DI_EVAL_MODEL` | Evaluate with `runpod-fg` only. FreelyGive's endpoint for the base model, Qwen3.5-4B, which `ddev ft eval --base` compares against. Same key. Empty: Featherless. |
| `FT_TRACK` | Fine-tune only. Where training runs: `gpu` (a local NVIDIA GPU, the default) or `fireworks` ([Fireworks AI](https://fireworks.ai), no GPU needed). See [the docs](docs/index.md#train-your-own-model). |
| `FT_BASE_MODEL` | Fine-tune only. Base model to fine-tune. Choose from Qwen3.5-4B (default), Qwen3.5-9B, Gemma 4 E4B or Qwen3-4B-Instruct-2507. `--model` overrides it per command. |
| `HF_TOKEN` | Fine-tune only. Hugging Face token. Needs write access to push the model. |
| `FT_HF_REPO` | Fine-tune only. Hugging Face repo to push to, for example `you/drupal-di-qwen3.5-4b`. |
| `FT_HF_PRIVATE` | Fine-tune only. Make the Hugging Face repo private (`true`/`false`). |
| `FEATHERLESS_API_KEY` | Optional; not asked with `runpod-fg`. Featherless key. Used to score base models when `DI_EVAL_BASE_URL` is empty, `ddev ft smoke`, your pushed model, and the model under test with `featherless`. |
| `FIREWORKS_API_KEY`, `FIREWORKS_ACCOUNT_ID` | Fine-tune, Fireworks track only. The track can fine-tune Qwen3-4B-Instruct-2507, Qwen3-4B or Qwen3-8B, not Qwen3.5. |

The answers are saved in `.ddev/.env`, which is gitignored. Questions that weren't asked are
saved empty; `ddev ft` then falls back to the same variable in the project's `.env`. Re-running
the installer asks every question again, including the keys.

OLI then starts DDEV with only the web container, which provides PHP 8.3 and Python 3. It
runs `scripts/setup.sh`, which:

- runs `composer install`, which installs Drupal 11.4, Drush, PHPStan and phpstan-drupal;
- installs a throwaway SQLite Drupal site that the checks boot.

Check the install with `ddev ft doctor`.

### GPU host

Training runs in an opt-in `trainer` service that uses the `unsloth/unsloth:core` image
(about 11 GB). The host needs:

- an NVIDIA GPU, with driver 570.26 or newer;
- Docker, with the NVIDIA Container Toolkit.

That rules out RunPod GPU pods, which can't run Docker. Use a GPU VM or bare-metal machine,
or your own box. A 3090 or larger trains the 4B model with bf16 LoRA; the 9B model needs a
GPU with 40 GB or more.

During install, `scripts/gpu-host-check.sh` checks the driver. On apt-based systems it offers
to install the container toolkit. Once the toolkit is present, it enables the trainer by copying
`ddev-gpu/docker-compose.trainer.yaml` into `.ddev/`. The first `ddev ft-gpu ...` command
does the same thing later if it wasn't done at install. Machines without a GPU never pull the
image.

## Run everything

```bash
ddev ft-run              # data → base-model eval → train → generate → eval → report → push
ddev ft-run --skip-push
```

On the Fireworks track, `ft-run` runs data → base-model eval → `ft-fw train` → download →
merge → report → push. The fine-tune is scored once it's served; see `docs/fireworks.md`.

With `FT_PURPOSE=evaluate`, `ft-run` runs data → eval of the published model on the model
endpoint → base-model and base + skill evals (on `DI_EVAL_BASE_URL`, else Featherless; skipped
without either) → report. `DI_LLM_TIMEOUT` (default 300 seconds) sets how long to wait for one answer.
To test one class instead: `ddev ft refactor FILE`.

## Commands

Run `ddev ft help` and `ddev ft-gpu --help` for every option.

**Web container (`ddev ft ...`):**

| Command | What it does |
|---|---|
| `ddev ft setup` | Install the check site and link the smoke module. Pass `--reinstall` to start over. |
| `ddev ft doctor` | Check that everything is in place. |
| `ddev ft context FILE` | Show the facts the prompt builder adds for a class. |
| `ddev ft smoke` | Score Featherless models on the 9 hand-written cases in `smoke/`. |
| `ddev ft data` | Build `data/train.jsonl`, `val.jsonl` and `eval.jsonl` from Drupal core. Pass `--modules 6` for a quick test. |
| `ddev ft eval --base` | Score the base model: on `DI_EVAL_BASE_URL` if set, else `FT_BASE_MODEL` via Featherless. |
| `ddev ft eval --base --skill skills/drupal-di/SKILL.md` | The same, with a DI skill added to the system prompt: the "just prompt it" comparison. |
| `ddev ft eval` | Score the published fine-tune on the model endpoint (`DI_LLM_BASE_URL`), or on Featherless if the installer set none up. |
| `ddev ft eval --model ID` | Score any Featherless model, including your pushed fine-tune. `--provider endpoint` for the model endpoint, `--endpoint URL --model NAME` for any OpenAI-compatible server. |
| `ddev ft eval --run latest` | Score a trained run's generations. |
| `ddev ft report` | Table of all eval results. |
| `ddev ft refactor FILE` | Refactor one class with the exact training prompt (system prompt, file, services.yml entry, facts) and run the eval checks on the answer. Uses the model endpoint by default (else Featherless); `--provider`, or `--endpoint URL` for any OpenAI-compatible server (a local vLLM); `--write` to save it. |
| `ddev ft opencode` | Write `.opencode/opencode.json` so `ddev opencode` runs the fine-tune on the model endpoint (or Featherless). Setup runs it. |

**Trainer container (`ddev ft-gpu ...`):**

| Command | What it does |
|---|---|
| `ddev ft-gpu train` | bf16 LoRA (r=16) on `data/train.jsonl`, loss on the answer only. Saves `runs/<run>/{lora,merged,run.json}` and points `runs/latest` at the run. |
| `ddev ft-gpu generate` | Answer `data/eval.jsonl` with `runs/latest/merged`. |
| `ddev ft-gpu push` | Upload the merged 16-bit model and a model card to `FT_HF_REPO`. |
| `ddev ft-gpu shell` | Open a shell in the trainer. |

**Fireworks track (`ddev ft-fw ...`, web container, its own virtualenv):**

| Command | What it does |
|---|---|
| `ddev ft-fw setup` | Install `.cache/fireworks-venv` (Fireworks cookbook, CPU torch, transformers, peft) and `firectl`. Setup runs it when `FT_TRACK=fireworks`. |
| `ddev ft-fw train` | LoRA fine-tune `FT_BASE_MODEL` on Fireworks. Drives the run: keep it running. |
| `ddev ft-fw download` | Download the trained adapter to `runs/<run>/lora`. |
| `ddev ft-fw merge` | Merge it into the base model on the CPU, into `runs/<run>/merged`. |
| `ddev ft-fw push` | Same as `ddev ft-gpu push`. |
| `ddev ft-fw firectl ...` | `firectl` with the key and account from `.ddev/.env`. |
| `ddev ft eval --provider fireworks --model accounts/<acct>/models/<id>` | Score a model deployed on Fireworks. |

## How the data is made

`ddev ft data` splits the stable core modules into train, validation and eval sets **by module**
(roughly 46/10/9 modules), so no eval module is ever seen in training. It produces four kinds of example:

| Kind | Input | Answer |
|---|---|---|
| **reverse** | A core class that uses DI, with `php/reverse_di.php` undoing the injection: constructor parameters, `create()`/`createInstance()` arguments, autowired parameters and the `services.yml` arguments become `\Drupal::` calls. Training modules also get variants with only some services removed. | The original file, plus the original `services.yml` entry when it changed. |
| **leave_alone** | A core class whose `\Drupal` calls must stay. | The unchanged file. |
| **real** (eval only) | A core class that still has injectable `\Drupal` calls. | None; the checks decide. |
| **smoke** (eval only) | One of the hand-written cases. | None; the checks decide. |

Before an eval case is kept, its reference answer must pass the checks, or for real
classes the original must build. That way the checks can judge it.

Every prompt has the same parts:

- the system prompt (`pipeline/prompt.py`);
- the file;
- the class's `services.yml` entry, if it is a service;
- "facts" from the live container: the class type and how it gets services, the parent
  constructor, inherited untyped properties, and the service ID and interface behind each
  `\Drupal::` call.

Training, generation, Featherless evals and the model card all use this prompt.

## Smoke-test baseline (Featherless, thinking off)

| Model | Bare prompt | With facts |
|---|---|---|
| Qwen3.5-4B | 1/9 | 3/9 |
| Qwen3.5-9B | 0/9 | 3/9 |
| Qwen3.8-27B | 4/9 | 9/9 |

The facts make most of the difference. The small models mostly fail by forgetting to declare
or assign properties, redeclaring parent properties, or getting plugin constructor arguments
wrong. Those are the failures the fine-tune targets.

## Layout

```
.drupalaibp/       OLI config (questions, hooks, handoff)
.ddev/             config.finetune.yaml, commands/web/ft, commands/host/ft-gpu, ft-run
ddev-gpu/          trainer service (copied into .ddev/ on GPU hosts)
scripts/           OLI hooks: setup.sh (web), gpu-host-check.sh (host)
php/               Drupal-side helpers: context, instantiate, reverse_di, aliases, bootstrap
pipeline/          Python (stdlib only) for the web container: data, prompts, checks, eval
train/             Python for the trainer: train, generate, push
fwtrain/           Python for the Fireworks track: train, download, merge (runs in its own venv)
playground/        di_playground: a module with \Drupal:: calls to refactor by hand (not part of the evals)
skills/            drupal-di/SKILL.md: a DI guide as an agent skill, for the base + skill comparison
docs/              GitHub Pages: OpenCode usage, the GPU track and the Fireworks track
smoke/             the ft_smoke module with the 9 smoke cases
config/            phpstan.neon
```
