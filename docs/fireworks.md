---
title: Fireworks track
---

Train on [Fireworks AI](https://fireworks.ai) instead of your own GPU. Your machine builds the
data, drives the training run on Fireworks, then merges the result and pushes it to Hugging
Face. To train on your own GPU instead, see the [Local GPU track](gpu.md). To use a finished
model, see [Use it in OpenCode](index.md#use-it-in-opencode).

| Step | Where | Rough time |
|---|---|---|
| [1. Get a machine](#1-get-a-machine) | your laptop or a CPU server | — |
| [2. Get your accounts and keys](#2-get-your-accounts-and-keys) | browser | minutes |
| [3. Install](#3-install) | your machine | 15–30 min |
| [4. Build the training data](#4-build-the-training-data) | your machine | up to a few hours |
| [5. Score the base model](#5-score-the-base-model) (plain and with a skill) | your machine + Featherless | 30–120 min |
| [6. Train on Fireworks](#6-train-on-fireworks) | Fireworks, driven from your machine | about an hour or more |
| [7. Download and merge](#7-download-and-merge) | your machine | 15–30 min |
| [8. Push to Hugging Face](#8-push-to-hugging-face) | your machine | minutes |
| [9. Evaluate](#9-evaluate) | Featherless or Fireworks | 1–2 h |

The times are estimates for a 4B model. Steps 4 to 8 also run as one command: `ddev ft-run`.

## 1. Get a machine

No GPU needed. Any machine that runs Docker will do, with:

- **x86_64 Linux, macOS on Intel, or Windows with WSL2.** Fireworks publishes `firectl`, the
  tool that downloads the trained model, for x86_64 Linux only. On an Apple Silicon Mac,
  every step except the download works.
- **About 16 GB of RAM.** Merging a 4B model loads it whole; an 8B model needs about 32 GB.
- **About 30 GB of free disk** for DDEV, Drupal, the Python tools and two copies of the model.

Building the data and merging keep the machine busy for a while; a laptop is fine if you
don't mind that.

## 2. Get your accounts and keys

- **Fireworks:** an account with a payment method or credits, an
  [API key](https://app.fireworks.ai), and your **account ID** (shown in the dashboard). Use
  a key that has access to only one account.
- **Hugging Face:** an account and an
  [access token](https://huggingface.co/settings/tokens) with **write** access. Pick a repo
  name for your model, such as `your-name/drupal-di-qwen3-4b`. The push step creates it.
- **Featherless:** an account and an [API key](https://featherless.ai). The pipeline uses it
  to score the base model, and OpenCode uses it to run the finished one.

## 3. Install

```bash
bash <(curl -fsSL https://aibp.drupalstarforge.ai/install.sh) https://github.com/ivanboring/finetune-drupal-dependency-injection.git
```

It installs Docker, DDEV and git if they're missing, then asks for:

| Setting | What to enter |
|---|---|
| `FT_TRACK` | `fireworks` |
| `FT_BASE_MODEL` | `Qwen/Qwen3-4B-Instruct-2507`. Fireworks can't fine-tune Qwen3.5, the GPU track's default. `Qwen/Qwen3-4B` and `Qwen/Qwen3-8B` also work if you set them in `.ddev/.env`. |
| `HF_TOKEN` | Your Hugging Face token. |
| `FT_HF_REPO` | Your Hugging Face repo, for example `your-name/drupal-di-qwen3-4b`. |
| `FT_HF_PRIVATE` | `false` if you want Featherless to serve the model to anyone. |
| `FEATHERLESS_API_KEY` | Your Featherless key. |
| `FIREWORKS_API_KEY` | Your Fireworks key. |
| `FIREWORKS_ACCOUNT_ID` | Your Fireworks account ID. |

The answers go into `.ddev/.env`, which is never committed. Besides Drupal, PHPStan and
OpenCode, the Fireworks track installs:

- **a Python environment** in `.cache/fireworks-venv`, with Fireworks' training cookbook, and
  CPU-only PyTorch, transformers and peft for the merge;
- **`firectl`**, Fireworks' command-line tool, in `.cache/bin`.

Check the install:

```bash
ddev ft doctor
ddev ft-fw firectl whoami
```

`doctor` should show `track: fireworks` and tick every Fireworks line. If the Python
environment is missing, run `ddev ft-fw setup`.

## 4. Build the training data

This is the same as on the GPU track. The pipeline makes the data from Drupal core: it takes
classes that already use dependency injection, undoes the injection to make the input, and
uses core's original file as the answer.

```bash
ddev ft data
```

It writes `data/train.jsonl`, `data/val.jsonl`, `data/eval.jsonl` and `data/stats.json`.
Near the end, expect many lines like `dropped views/ViewsForm#... (reverse): instantiate: TypeError ...`.
These aren't errors: before an eval case is kept, the pipeline checks that the case can be
judged fairly, and drops the ones that can't. Expect roughly 70% of candidates to be kept;
it stops once it has 200.

Without a GPU machine this step is the slowest one, because it runs PHPStan on hundreds of
classes. For a quick test first, run `ddev ft data --modules 6 --eval-limit 20`.

## 5. Score the base model

```bash
ddev ft eval --base
```

This scores `FT_BASE_MODEL` on the eval cases through Featherless, with the same mechanical
checks used for the fine-tune: a complete PHP file, `php -l`, phpstan-drupal, no new PHPStan
errors, and the class must build from Drupal's container.

### Compare with the base model plus a skill

Could a better prompt do the job without fine-tuning? `skills/drupal-di/SKILL.md` is a guide to
dependency injection in Drupal, written as an agent skill: the class types, the usual mistakes
and the common `\Drupal` calls with the service to inject. Score the base model with it added
to the system prompt:

```bash
ddev ft eval --base --skill skills/drupal-di/SKILL.md
```

`ddev ft report` then shows it as a third row, `<base model> + skill drupal-di`, next to the
plain base model and the fine-tune. The skill is only added for this eval; the training data
uses the plain prompt. To try your own skill, pass its file to `--skill`.

## 6. Train on Fireworks

Start `tmux` first (`tmux new -s ft`), because **this command drives the training: if it
stops, training stops.**

```bash
ddev ft-fw train
```

It copies the training rows into `runs/<run>/data` in the format Fireworks expects. It then
runs Fireworks' supervised fine-tuning recipe with the same settings as the GPU track: LoRA
rank 16, 2 epochs, learning rate 2e-4, sequences up to 8,192 tokens. Fireworks picks the GPU
type and starts a trainer for it. You can follow the run in the
[Fireworks dashboard](https://app.fireworks.ai/dashboard/fine-tuning).

When it finishes, Fireworks saves the adapter as a model in your account,
`accounts/<account>/models/drupal-di-…`, and `runs/latest` points to the run. The model's
full name is in `runs/latest/run.json`.

**Cost:** Fireworks bills this by the GPU-hour, from $8 an hour on their
[pricing page](https://fireworks.ai/pricing). If the command dies mid-run, the trainer keeps
billing until it times out after an hour of inactivity.

## 7. Download and merge

Fireworks only lets you download the adapter (the small set of trained weights), not a full
model. Merge it into the base model on your own machine:

```bash
ddev ft-fw download
ddev ft-fw merge
```

`download` saves the adapter to `runs/<run>/lora`. `merge` downloads the base model from
Hugging Face, applies the adapter on the CPU and saves a full 16-bit model in
`runs/<run>/merged`, the format Featherless serves.

## 8. Push to Hugging Face

```bash
ddev ft-fw push
```

This uploads the merged model to `FT_HF_REPO` with a model card, as on the GPU track.

## 9. Evaluate

Without a GPU, your machine can't run the model itself, so score it where it's served.

**On Featherless**, once it's available there (see
[When a new model appears on Featherless](index.md#when-a-new-model-appears-on-featherless)):

```bash
ddev ft eval --model your-name/drupal-di-qwen3-4b
ddev ft report
```

**On Fireworks, right away,** by deploying the model for the length of the eval. A deployment
bills by the GPU-second while it's up, so delete it afterwards. Use the model name from
`runs/latest/run.json`:

```bash
# Which hardware can serve it
ddev ft-fw firectl deployment-shape-version match --model accounts/<account>/models/<model-id>
# Start it (pick a shape from the line above), and wait until it's ready
ddev ft-fw firectl deployment create accounts/<account>/models/<model-id> \
  --deployment-id drupal-di-eval --deployment-shape <shape> \
  --min-replica-count 1 --max-replica-count 1 --wait
# Score it
ddev ft eval --provider fireworks --model accounts/<account>/models/<model-id>
ddev ft report
# Stop paying for it
ddev ft-fw firectl deployment delete drupal-di-eval
```

`ddev ft-fw firectl` runs `firectl` with your key and account ID from `.ddev/.env`, so you
don't need to sign in separately.

To use the model, see [Use it in OpenCode](index.md#use-it-in-opencode).
