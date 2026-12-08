---
title: Local GPU track
---

Train on an NVIDIA GPU you rent or own, from an empty machine to a model on Hugging Face.
To train without a GPU, see the [Fireworks track](fireworks.md). To use a finished model, see
[Use it in OpenCode](index.md#use-it-in-opencode).

| Step | Where | Rough time |
|---|---|---|
| [1. Get a GPU machine](#1-get-a-gpu-machine) | cloud provider | minutes |
| [2. Get your accounts and keys](#2-get-your-accounts-and-keys) | browser | minutes |
| [3. Install](#3-install) | GPU machine | 10–20 min |
| [4. Build the training data](#4-build-the-training-data) | GPU machine | up to an hour |
| [5. Score the base model](#5-score-the-base-model) (plain and with a skill) | GPU machine + Featherless | 30–120 min |
| [6. Train](#6-train) | GPU machine | about 1 h (4B) |
| [7. Evaluate](#7-evaluate) | GPU machine | 1–2 h (4B) |
| [8. Push to Hugging Face](#8-push-to-hugging-face) | GPU machine | minutes |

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

If `nvidia-smi` isn't found, the image has no NVIDIA driver. Pick an image with the
provider's GPU software (on Lambda, the default Lambda Stack image), or install the driver
and reboot:

```bash
sudo apt-get update
sudo apt-get install -y nvidia-driver-580-server
sudo reboot
```

During the install, the line `EFI variables are not supported on this system` is harmless.
Compiling the kernel module can then take several quiet minutes.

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
| `FT_TRACK` | `gpu` |
| `FT_BASE_MODEL` | The model to fine-tune. Qwen3.5-4B is the default. |
| `HF_TOKEN` | Your Hugging Face token. |
| `FT_HF_REPO` | Your Hugging Face repo, for example `your-name/drupal-di-qwen3.5-4b`. |
| `FT_HF_PRIVATE` | `false` if you want Featherless to serve the model to anyone (see [When a new model appears on Featherless](index.md#when-a-new-model-appears-on-featherless)). |
| `FEATHERLESS_API_KEY` | Your Featherless key. |
| `FIREWORKS_API_KEY`, `FIREWORKS_ACCOUNT_ID` | Leave empty. |

The answers go into `.ddev/.env`, which is never committed. The installer then:

- starts DDEV with a web container holding PHP 8.3 and Python;
- installs Drupal 11.4, Drush, PHPStan and phpstan-drupal with Composer;
- installs a throwaway SQLite Drupal site, used to check the model's answers;
- installs OpenCode and points it at Featherless;
- offers to install the NVIDIA Container Toolkit if it's missing.

Check the install, and check that Docker can reach the GPU:

```bash
ddev ft doctor
docker run --rm --gpus all ubuntu nvidia-smi
```

The second command should print the same table as `nvidia-smi`. If Docker reports no NVIDIA
runtime, or that it can't load `libnvidia-ml.so.1`, install the toolkit (or the driver, see
step 1) and restart Docker:

```bash
curl -fsSL https://nvidia.github.io/libnvidia-container/gpgkey | sudo gpg --dearmor --yes -o /usr/share/keyrings/nvidia-container-toolkit-keyring.gpg
curl -fsSL https://nvidia.github.io/libnvidia-container/stable/deb/nvidia-container-toolkit.list | sed "s#deb https://#deb [signed-by=/usr/share/keyrings/nvidia-container-toolkit-keyring.gpg] https://#g" | sudo tee /etc/apt/sources.list.d/nvidia-container-toolkit.list >/dev/null
sudo apt-get update
sudo apt-get install -y nvidia-container-toolkit
sudo nvidia-ctk runtime configure --runtime=docker
sudo systemctl restart docker
ddev start
```

Run the long steps below inside `tmux` (`tmux new -s ft`; reattach with `tmux attach -t ft`),
so they keep going if your SSH connection drops.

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

## 6. Train

```bash
ddev ft-gpu train
```

The first run adds the trainer container and downloads its 11 GB image. Training uses
[Unsloth](https://unsloth.ai) to fit a LoRA adapter on the 16-bit model. The loss covers the
answer only, and thinking is off. When it finishes, the adapter is merged into a full 16-bit
model in `runs/<run>/merged`, and `runs/latest` points to the run.

The first log lines show the number of examples (about 650 for the full data set; around 50
more are skipped as too long) and the training speed, which give you a real time estimate.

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

You can now terminate the GPU machine. To run the model, see
[Use it in OpenCode](index.md#use-it-in-opencode).
