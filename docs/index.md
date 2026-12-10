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

## Results

The published model is Qwen3.5-4B, fine-tuned with LoRA on 650 examples from Drupal 11.4 core.
It was scored on 209 held-out cases from core modules it never saw in training. Every answer is
checked mechanically: `php -l`, phpstan-drupal, and building the class from Drupal's real
container. No LLM judges the answers.

| Model | Passed | Real `\Drupal` calls | Injection removed | Leave alone | Hand-written |
|---|---|---|---|---|---|
| Qwen3.5-4B | 43/209 (21%) | 31/155 | 3/35 | 6/10 | 3/9 |
| Qwen3.5-4B + DI skill in the prompt | 40/209 (19%) | 30/155 | 5/35 | 2/10 | 3/9 |
| **Fine-tuned** | **110/209 (53%)** | **70/155** | **24/35** | **10/10** | **6/9** |

- **Real `\Drupal` calls:** core classes that still use static calls today, so there's no
  reference answer to imitate.
- **Injection removed:** core classes that use dependency injection, with the injection
  stripped out; the model has to put it back.
- **Leave alone:** classes whose `\Drupal` calls must stay, such as entities and static
  methods. The right answer is no change.
- **Hand-written:** nine small test cases, one or two per class type.

The fine-tune passes about two and a half times as many cases as the base model. Adding
[a dependency-injection guide](https://github.com/ivanboring/finetune-drupal-dependency-injection/blob/main/skills/drupal-di/SKILL.md)
to the base model's prompt didn't help: it scored slightly lower overall, and it changed
classes it should have left alone more often. The fine-tune left every one of those alone.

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

### Something to try it on

[`playground/di_playground`](https://github.com/ivanboring/finetune-drupal-dependency-injection/tree/main/playground/di_playground)
is a small Drupal 11 module whose classes still use `\Drupal::` calls: a service, an event
subscriber, two plugins, a form, a config form, a controller, a hook class, and a class that
should be left alone. Its README says what a correct refactor of each file looks like and which
traps to watch for.

### Run it yourself with vLLM

Until Featherless serves the model, you can run it on your own NVIDIA GPU; 24 GB is plenty for
the 4B model. [vLLM](https://docs.vllm.ai) serves an OpenAI-compatible API. The first start
downloads about 9 GB:

```bash
docker run --rm --gpus all --ipc=host -p 8000:8000 \
  -v ~/.cache/huggingface:/root/.cache/huggingface \
  vllm/vllm-openai:latest \
  --model ivanboring/drupal-di-qwen3.5-4b --served-model-name drupal-di \
  --max-model-len 32768 --gpu-memory-utilization 0.85 \
  --default-chat-template-kwargs '{"enable_thinking": false}' \
  --enable-auto-tool-choice --tool-call-parser qwen3_coder
```

It's ready when it prints `Application startup complete`. Point OpenCode at
`http://localhost:8000/v1`, or at `http://host.docker.internal:8000/v1` if OpenCode runs
inside DDEV, where `localhost` is the container. Keep `enable_thinking` off: the model was
trained without thinking, and with it on, its answers fall apart.
Use the `qwen3_coder` tool-call parser: Qwen3.5 writes tool calls in Qwen3-Coder's XML format,
and with any other parser OpenCode never sees them, so the model talks about editing files
instead of editing them.

### Try it with the exact training prompt

OpenCode sends a long agent prompt and tool definitions that the model never saw in
training, so it does much worse there than in the evals. To see what the model really does,
this project's `ddev ft refactor` sends one class with exactly the training prompt: the system
prompt, the file, its `services.yml` entry and the facts about the class. It then runs the eval
checks on the answer:

```bash
ddev ft refactor playground/di_playground/src/Plugin/Block/RecentArticlesBlock.php \
  --endpoint http://host.docker.internal:8000/v1 --model drupal-di
```

It prints the diff and each check's result, and saves the prompt, answer and result in
`runs/refactor/`. Without `--endpoint`, it uses the published model on the provider you chose
at install (`DI_LLM_PROVIDER`: the endpoint in `DI_LLM_BASE_URL`, or Featherless); add
`--write` to overwrite the file. It works on any class the project's check site can load:
Drupal core, `smoke/` and `playground/`. Setup enables the playground module there; on an
older install, run `ddev ft setup` once.

### Install only to test the model

The installer's first question is what the install is for. Answer `evaluate` to skip
everything about training: no GPU check, no Hugging Face questions. It then asks where the
model under test runs:

- **`runpod-fg`** (the default): FreelyGive's RunPod endpoint, with a RunPod API key in
  `RUNPOD_API`. The base model for the comparisons runs on a second FreelyGive endpoint with
  the same key, so no Featherless key is needed. See the [RunPod track](runpod.md).
- **`runpod-own`:** your own RunPod endpoint; give its ID.
- **`local`:** a vLLM on this machine, at `http://host.docker.internal:8000/v1`.
- **`openai-compatible`:** any other OpenAI-compatible server; its key also goes in `RUNPOD_API`.
- **`featherless`:** the published model on Featherless, with your Featherless key.

The endpoint's URL and model name end up in `DI_LLM_BASE_URL` and `DI_LLM_MODEL` in
`.ddev/.env`. After install, `ddev ft refactor FILE` refactors one class with that model, and
`ddev ft-run` builds the eval set, scores the model on it, adds the base-model comparisons (on
`DI_EVAL_BASE_URL`, else on Featherless if you gave a Featherless key) and prints the report. Building the eval set checks every case
with PHPStan and takes a while; for a quicker look, run `ddev ft data --modules 6 --eval-limit 20`
and `ddev ft eval --limit 10` instead. The RunPod endpoint scales to zero when idle, so the
first answer can take up to 4 minutes while a GPU starts.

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
- **[RunPod track](runpod.md):** no training. Test the published model on FreelyGive's RunPod
  endpoint: evals against the base model, and refactoring single files.
