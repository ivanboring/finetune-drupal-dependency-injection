---
title: RunPod track
---

Test the published fine-tune, [`ivanboring/drupal-di-qwen3.5-4b`](https://huggingface.co/ivanboring/drupal-di-qwen3.5-4b),
without training anything. The model runs on FreelyGive's RunPod endpoint; your machine builds
the eval set, sends the cases and checks the answers. You need no GPU. To train your own model
instead, see the [Local GPU track](gpu.md) or the [Fireworks track](fireworks.md).

## 1. Get your key

You need one key: a **RunPod API key** for FreelyGive's endpoints. Ask FreelyGive for one.
It's a Restricted key with Read/Write on the fine-tune's endpoint and the base model's
endpoint, and no access to anything else. On RunPod, calling a model counts as a write, so a
Read Only key gets `403`.

The project always reads the key from one variable, `RUNPOD_API`, wherever you put it:

- at the installer's prompt, which saves it in `.ddev/.env`;
- as a Coder secret or a shell export named `RUNPOD_API`. The installer then doesn't ask for
  it, and it's copied into `.ddev/.env` each time DDEV starts, so after changing it, run
  `ddev restart`;
- in `.ddev/.env` or the project's `.env` as `RUNPOD_API=...`.

You don't need a Featherless key: the base model runs on a second FreelyGive endpoint with
the same serving settings, so the two results differ only by the fine-tune.

## 2. Install

```bash
bash <(curl -fsSL https://aibp.drupalstarforge.ai/install.sh) https://github.com/ivanboring/finetune-drupal-dependency-injection.git
```

Answer the questions like this:

| Question | Answer |
|---|---|
| What is this install for | `evaluate` |
| Where the model under test runs | `runpod-fg` |
| Endpoint URL | press Enter for FreelyGive's endpoint |
| Model name | press Enter (`drupal-di`) |
| Endpoint key | your RunPod key; not asked if `RUNPOD_API` is set on the host |
| Endpoint for the base model | press Enter for FreelyGive's Qwen3.5-4B endpoint |
| Model name the base-model endpoint serves | press Enter (`qwen3.5-4b`) |

When it's done, `ddev ft doctor` should show `provider: runpod-fg`, the endpoint URL, and ✓ for
the key and the base model. The answers are in `.ddev/.env`; `ddev ft` reads them on every run:

| Variable | What it is |
|---|---|
| `DI_LLM_BASE_URL` | The fine-tune's endpoint, ending in `/v1`. Change it to debug or to use your own endpoint. |
| `DI_LLM_MODEL` | The name the endpoint serves the fine-tune under. |
| `DI_LLM_TIMEOUT` | Seconds to wait for one answer. Not asked; the default, 300, covers a cold start. |
| `DI_EVAL_BASE_URL`, `DI_EVAL_MODEL` | The base model's endpoint and name, for `ddev ft eval --base`. Empty: Featherless. |
| `RUNPOD_API` | The key, for both endpoints. |

The installer offers other places to run the model too: `runpod-own` (your own RunPod endpoint:
give its ID), `local` (a vLLM on this machine, at `http://host.docker.internal:8000/v1`),
`openai-compatible` (any other server; its key also goes in `RUNPOD_API`) and `featherless`.

## 3. Build the eval data

```bash
ddev ft data
```

This builds the 209 eval cases from Drupal core and checks each one with PHPStan, so it takes
a while. For a quick first try, build a small set instead:

```bash
ddev ft data --modules 6 --eval-limit 20
```

## 4. Evaluate the fine-tune

```bash
ddev ft eval
```

It sends every case to the RunPod endpoint and runs the checks on each answer. Add
`--limit 10` to try a few cases first. The endpoint scales to zero when it's idle, so the first
answer can take up to 4 minutes while a GPU starts; retries and waits are printed as they
happen. Every request costs FreelyGive GPU time. If the key is rejected (`401`, `403`) or the
URL or model is wrong (`404`), the eval stops at the first answer instead of failing every case.

## 5. Evaluate the base model

```bash
ddev ft eval --base
ddev ft eval --base --skill skills/drupal-di/SKILL.md   # optional: the base model with a DI guide in its prompt
```

These run the base model, Qwen3.5-4B, on FreelyGive's second endpoint (`DI_EVAL_BASE_URL`),
with the same prompt and checks. Without `DI_EVAL_BASE_URL` they use Featherless, if
`FEATHERLESS_API_KEY` is set, and are skipped otherwise.

## 6. Read the report

```bash
ddev ft report
```

It shows every eval side by side: how many cases each model passed, by source and class type,
and which check failed first. Each run's answers and check results are in
`runs/eval-<model>-<time>/eval/`: `summary.txt`, `results.jsonl` (one line per case) and
`work/<case>/answer.md` (the full answer).

## 7. Refactor one file

```bash
ddev ft refactor playground/di_playground/src/Plugin/Block/RecentArticlesBlock.php
```

It sends one class to the model with the training prompt, prints the diff and the result of
each check, and saves the prompt, answer and result in `runs/refactor/`. Add `--write` to
overwrite the file with the refactored class. The class must be one the project's check site
can load: Drupal core, `smoke/` or [`playground/`](https://github.com/ivanboring/finetune-drupal-dependency-injection/tree/main/playground/di_playground).

`ddev ft-run` runs steps 3 to 6 in one go.
