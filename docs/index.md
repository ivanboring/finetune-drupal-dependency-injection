---
title: How it works
---

This project fine-tunes a small open model for one Drupal 11 job: rewriting `\Drupal::` static
service calls as dependency injection. This page walks through the whole process, from renting a
GPU machine to running the finished model in [OpenCode](https://opencode.ai) through
[Featherless](https://featherless.ai).

## Why dependency injection matters in Drupal

Drupal builds its services in a container. A class that receives its services through the
constructor declares what it depends on, can be tested with mocks, and lets sites swap a
service without changing the class. `\Drupal::service()` and its shortcuts hide those
dependencies inside method bodies. Drupal's coding standards ask for injection wherever the
class allows it, and phpstan-drupal flags the static calls.

The refactor is mechanical but fiddly. Each class type injects in its own way: plugins,
forms, controllers, services, entity handlers and hook classes all differ. Small models get
the details wrong, which is what the fine-tune is for.

## Just want to use it?

A fine-tuned model is published at
[`ivanboring/drupal-di-qwen3.5-4b`](https://huggingface.co/ivanboring/drupal-di-qwen3.5-4b).
Skip to [step 9](#9-use-it-in-opencode).

## The steps

| Step | Where | Rough time |
|---|---|---|
| [1. Get a GPU machine](#1-get-a-gpu-machine) | cloud provider | minutes |
| [2. Get your accounts and keys](#2-get-your-accounts-and-keys) | browser | minutes |
| [3. Install](#3-install) | GPU machine | 10–20 min |
| [4. Build the training data](#4-build-the-training-data) | GPU machine | about an hour |
| [5. Score the base model](#5-score-the-base-model) | GPU machine + Featherless | 15–60 min |
| [6. Train](#6-train) | GPU machine | 2–3 h (4B) |
| [7. Evaluate](#7-evaluate) | GPU machine | 1–2 h (4B) |
| [8. Push to Hugging Face](#8-push-to-hugging-face) | GPU machine | minutes |
| [9. Use it in OpenCode](#9-use-it-in-opencode) | any machine | minutes |

The times are estimates for the default 4B model. Steps 4 to 8 also run as one command:
`ddev ft-run`.

## 1. Get a GPU machine

Rent a GPU virtual machine or bare-metal server, for example on
[Lambda](https://lambda.ai). It needs:

- **An NVIDIA GPU** with driver 570.26 or newer. GPU memory decides the model size:

  | Base model | GPU memory |
  |---|---|
  | Qwen3.5-4B (default) | 24 GB, for example an A10 or RTX 3090 |
  | Qwen3.5-9B | 40 GB or more |
  | 27B models | 80 GB, for example an A100 80GB or H100 |

- **Docker with the NVIDIA Container Toolkit.** Training runs in a Docker container, so
  services that hand you a container instead of a machine, such as RunPod GPU pods, won't
  work.
- **Disk:** about 50 GB free for the 4B model: the 11 GB trainer image, the base model, the
  merged model and Drupal. Plan on 150 GB or more for a 27B model.
- **Ubuntu 20.04+, Debian 11+, Fedora 38+ or RHEL 9+,** with `sudo`.

A new cloud machine usually takes a few minutes to boot. Then connect over SSH (on Lambda,
`ssh ubuntu@<ip>`) and check the driver:

```bash
nvidia-smi
```

The machine is billed while it runs, so terminate it when you're done.

## 2. Get your accounts and keys

- **Hugging Face:** an account and an
  [access token](https://huggingface.co/settings/tokens) with **write** access. Pick a repo
  name for your model, such as `your-name/drupal-di-qwen3.5-4b`. You don't need to create
  it; the push step does.
- **Featherless:** an account and an [API key](https://featherless.ai). The pipeline uses it
  to score models, and OpenCode uses it to run them.

## 3. Install

One command installs everything with the
[One Line Installer](https://project.pages.drupalcode.org/one_line_installer/):

```bash
bash <(curl -fsSL https://aibp.drupalstarforge.ai/install.sh) https://github.com/ivanboring/finetune-drupal-dependency-injection.git
```

It installs Docker, DDEV and git if they're missing, then asks for:

| Setting | What to enter |
|---|---|
| `FT_BASE_MODEL` | The model to fine-tune. Qwen3.5-4B is the default. |
| `HF_TOKEN` | Your Hugging Face token. |
| `FT_HF_REPO` | Your Hugging Face repo, for example `your-name/drupal-di-qwen3.5-4b`. |
| `FT_HF_PRIVATE` | `false` if you want Featherless to serve the model to anyone (see [step 9](#9-use-it-in-opencode)). |
| `FEATHERLESS_API_KEY` | Your Featherless key. |

The answers go into `.ddev/.env`, which is never committed. The installer then:

- starts DDEV with a web container holding PHP 8.3 and Python;
- installs Drupal 11.4, Drush, PHPStan and phpstan-drupal with Composer;
- installs a throwaway SQLite Drupal site, used to check the model's answers;
- installs OpenCode and points it at Featherless;
- on a GPU machine, offers to install the NVIDIA Container Toolkit if it's missing.

Check the install:

```bash
ddev ft doctor
```

## 4. Build the training data

There's no dataset to download: the pipeline makes one from Drupal core. Most of core already
uses dependency injection, so the pipeline takes those classes and undoes the injection,
turning constructor arguments back into `\Drupal::` calls. The broken-down class becomes the
input and core's original file becomes the answer. Core classes whose `\Drupal` calls must
stay, such as entities and static methods, teach the model when to leave code alone.

```bash
ddev ft data
```

Modules are split 80/10/10 into training, validation and eval sets, so the model is never
scored on a module it trained on. The command writes:

- `data/train.jsonl` and `data/val.jsonl`: the chat-format examples to train on;
- `data/eval.jsonl`: the held-out cases;
- `data/stats.json`: how many examples of each kind.

Near the end, expect many lines like `dropped views/ViewsForm#... (reverse): instantiate: TypeError ...`.
These aren't errors. Before an eval case is kept, the pipeline checks that the case can be
judged fairly. It drops abstract classes, classes the SQLite check site can't build, and core
files that fail the checks themselves. Expect roughly 70% of candidates to be kept; it stops
once it has 200.

For a quick test first, run `ddev ft data --modules 6 --eval-limit 20`.

## 5. Score the base model

To see how much the fine-tune helps, score the base model on the same eval cases through
Featherless:

```bash
ddev ft eval --base
```

Every answer is checked mechanically, with no LLM judging:

1. It must be a complete PHP file.
2. `php -l` must pass.
3. phpstan-drupal must report no `\Drupal` call left that could be injected.
4. PHPStan must find no errors beyond those in the original file.
5. The class must build from Drupal's real container: as a service, through its plugin
   manager or entity type, or through the class resolver.

## 6. Train

```bash
ddev ft-gpu train
```

The first run adds the trainer container and downloads its 11 GB image. Training uses
[Unsloth](https://unsloth.ai) to fit a LoRA adapter on the 16-bit model. The loss covers the
answer only, and thinking is off. When it finishes, the adapter is merged into a full 16-bit
model in `runs/<run>/merged`, and `runs/latest` points to the run.

The first log lines show the number of examples and the training speed, which give you a
real time estimate.

## 7. Evaluate

Generate answers to the eval cases with the trained model, score them with the same checks,
and compare against the base model:

```bash
ddev ft-gpu generate --run latest
ddev ft eval --run latest
ddev ft report
```

## 8. Push to Hugging Face

```bash
ddev ft-gpu push --run latest
```

This uploads the merged model to `FT_HF_REPO`, with a model card that describes the prompt
format and includes the eval results.

You can now terminate the GPU machine.

## 9. Use it in OpenCode

### Getting the model onto Featherless

Featherless serves Hugging Face models that have a model card, full 16-bit weights in
safetensors and a supported architecture. The push step produces all three.

- **Public models** become available automatically once they reach 100 downloads. Before
  that, you can request one in the `#model-suggestions` channel on the
  [Featherless Discord](https://discord.gg/featherlessai).
- **Private models** need a Featherless pay-as-you-go plan with your Hugging Face account
  connected.

Featherless's [Hugging Face docs](https://featherless.ai/docs/hugging-face) have the
current rules.

### In this project

The installer already set OpenCode up. Start it inside DDEV:

```bash
ddev opencode
```

It's configured with three Featherless models; switch between them with `/models`:

| Model | What it is |
|---|---|
| `featherless/drupal-di-4b` (default) | The published `ivanboring/drupal-di-qwen3.5-4b`. |
| `featherless/finetune` | Your own `FT_HF_REPO`, if you set one. |
| `featherless/base` | Your `FT_BASE_MODEL`, to compare against. |

After changing `FT_HF_REPO` or `FT_BASE_MODEL` in `.ddev/.env`, run `ddev ft opencode` to
rewrite the config.

### On any other machine

Put this in `~/.config/opencode/opencode.json`, or in `opencode.json` in your project:

```json
{
  "$schema": "https://opencode.ai/config.json",
  "model": "featherless/drupal-di-4b",
  "providers": {
    "featherless": {
      "name": "Featherless",
      "env": ["FEATHERLESS_API_KEY"],
      "package": "@opencode/ai/providers/openai-compatible",
      "settings": { "baseURL": "https://api.featherless.ai/v1" },
      "body": { "chat_template_kwargs": { "enable_thinking": false } },
      "models": {
        "drupal-di-4b": {
          "modelID": "ivanboring/drupal-di-qwen3.5-4b",
          "name": "Drupal DI (Qwen3.5-4B fine-tune)",
          "capabilities": { "tools": true, "input": ["text"], "output": ["text"] },
          "limit": { "context": 32768, "output": 8192 }
        },
        "qwen3.5-4b": {
          "modelID": "Qwen/Qwen3.5-4B",
          "name": "Qwen3.5-4B (base model, for comparison)",
          "capabilities": { "tools": true, "input": ["text"], "output": ["text"] },
          "limit": { "context": 32768, "output": 8192 }
        }
      }
    }
  }
}
```

Then set your key and start OpenCode:

```bash
export FEATHERLESS_API_KEY=...   # your Featherless key
opencode
```

The fine-tune is the default. To compare, run `/models` and switch to
`featherless/qwen3.5-4b`, the base model it was trained from, then give it the same request.

### Getting good results

The model was trained on one kind of request: a single class, its `services.yml` entry if it
has one, and a list of facts about the class. OpenCode sends its own, much longer system
prompt instead, so:

- **Ask about one class at a time,** for example: *"Refactor
  `web/modules/custom/my_module/src/Plugin/Block/MyBlock.php` to use dependency injection
  instead of `\Drupal::` calls."*
- **Give it the facts.** In this project, `ddev ft context <file>` prints the facts the model
  was trained with, for any class the check site can load: the class type, how it receives services, the parent constructor, and
  the service behind each `\Drupal::` call. Paste them into your message.
- **Keep thinking off.** The config above already does.
- **Check the result** with `php -l` and PHPStan. For a measured score rather than an
  impression, `ddev ft eval --model <hf-repo>` runs the full eval set against any model on
  Featherless.
