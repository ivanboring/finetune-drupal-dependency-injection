---
title: Drupal DI fine-tune
---

A small open model, fine-tuned for one Drupal 11 job: rewriting `\Drupal::` static service
calls as dependency injection. This page shows how to use it in [OpenCode](https://opencode.ai)
through [Featherless](https://featherless.ai). To train your own, see
[Train your own model](#train-your-own-model).

## Why dependency injection matters in Drupal

Drupal builds its services in a container. A class that receives its services through the
constructor declares what it depends on, can be tested with mocks, and lets sites swap a
service without changing the class. `\Drupal::service()` and its shortcuts hide those
dependencies inside method bodies. Drupal's coding standards ask for injection wherever the
class allows it, and phpstan-drupal flags the static calls.

The refactor is mechanical but fiddly. Each class type injects in its own way: plugins,
forms, controllers, services, entity handlers and hook classes all differ. Small models get
the details wrong, which is what the fine-tune is for.

## Use it in OpenCode

A fine-tuned model is published at
[`ivanboring/drupal-di-qwen3.5-4b`](https://huggingface.co/ivanboring/drupal-di-qwen3.5-4b).
You need a [Featherless](https://featherless.ai) account and API key.

### Set up OpenCode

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

To use your own fine-tune, add it under `models` with its Hugging Face repo as `modelID`.

### Getting good results

The model was trained on one kind of request: a single class, its `services.yml` entry if it
has one, and a list of facts about the class. OpenCode sends its own, much longer system
prompt instead, so:

- **Ask about one class at a time,** for example: *"Refactor
  `web/modules/custom/my_module/src/Plugin/Block/MyBlock.php` to use dependency injection
  instead of `\Drupal::` calls."*
- **Give it the facts.** In this project, `ddev ft context <file>` prints the facts the model
  was trained with, for any class the check site can load: the class type, how it receives
  services, the parent constructor, and the service behind each `\Drupal::` call. Paste them
  into your message.
- **Keep thinking off.** The config above already does.
- **Check the result** with `php -l` and PHPStan. For a measured score rather than an
  impression, `ddev ft eval --model <hf-repo>` in this project runs the full eval set against
  any model on Featherless.

### In this project

If you installed this project, OpenCode is already set up. Start it inside DDEV:

```bash
ddev opencode
```

It has three Featherless models; switch between them with `/models`:

| Model | What it is |
|---|---|
| `featherless/drupal-di-4b` (default) | The published `ivanboring/drupal-di-qwen3.5-4b`. |
| `featherless/finetune` | Your own `FT_HF_REPO`, if you set one. |
| `featherless/base` | Your `FT_BASE_MODEL`, to compare against. |

After changing `FT_HF_REPO` or `FT_BASE_MODEL` in `.ddev/.env`, run `ddev ft opencode` to
rewrite the config.

### When a new model appears on Featherless

Featherless serves Hugging Face models that have a model card, full 16-bit weights in
safetensors and a supported architecture. This project's push step produces all three.

- **Public models** become available automatically once they reach 100 downloads. Before
  that, you can request one in the `#model-suggestions` channel on the
  [Featherless Discord](https://discord.gg/featherlessai).
- **Private models** need a Featherless pay-as-you-go plan with your Hugging Face account
  connected.

Featherless's [Hugging Face docs](https://featherless.ai/docs/hugging-face) have the
current rules.

## Train your own model

The project builds its training data from Drupal core, fine-tunes a base model, scores it
with mechanical checks and pushes it to Hugging Face. Pick a track when you install:

| | [Local GPU track](gpu.md) | [Fireworks track](fireworks.md) |
|---|---|---|
| Training runs on | your own or a rented NVIDIA GPU | [Fireworks AI](https://fireworks.ai) |
| Machine you need | GPU machine with Docker (24 GB GPU for 4B) | any x86_64 machine with about 16 GB of RAM |
| Base models | Qwen3.5-4B (default), Qwen3.5-9B, Gemma 4 E4B, Qwen3-4B-Instruct-2507 | Qwen3-4B-Instruct-2507, Qwen3-4B, Qwen3-8B |
| You pay for | the GPU machine by the hour | Fireworks training by the GPU-hour |
| Scored before pushing | yes, on the GPU | after it's served, on Featherless or Fireworks |

Both tracks use the same data, prompt, checks and installer: the installer's first question
picks the track.

- **[Local GPU track](gpu.md):** from renting a GPU machine to a model on Hugging Face.
- **[Fireworks track](fireworks.md):** the same, with the training on Fireworks.
