---
title: RunPod track
---

Test the published fine-tune, [`ivanboring/drupal-di-qwen3.5-4b`](https://huggingface.co/ivanboring/drupal-di-qwen3.5-4b),
without training anything. The model runs on FreelyGive's RunPod endpoint; your machine builds
the eval set, sends the cases and checks the answers. You need no GPU. To train your own model
instead, see the [Local GPU track](gpu.md) or the [Fireworks track](fireworks.md).

## 1. Get your keys

- **RunPod API key** for FreelyGive's endpoint. Ask FreelyGive for one. The project always reads
  it from one variable, `RUNPOD_API`, wherever you put it:
  - at the installer's prompt, which saves it in `.ddev/.env`;
  - as a Coder secret or a shell export named `RUNPOD_API`. It's copied into `.ddev/.env` each
    time DDEV starts, so after changing it, run `ddev restart`;
  - in `.ddev/.env` or the project's `.env` as `RUNPOD_API=...`.
- **Featherless API key**, from [featherless.ai](https://featherless.ai). It runs the base
  model, so you can compare the fine-tune with the model it was trained from.

## 2. Install

```bash
bash <(curl -fsSL https://aibp.drupalstarforge.ai/install.sh) https://github.com/ivanboring/finetune-drupal-dependency-injection.git
```

Answer the questions like this:

| Question | Answer |
|---|---|
| What is this install for | `evaluate` |
| Where the model under test runs | `runpod` |
| RunPod endpoint | press Enter for FreelyGive's endpoint, or give your own endpoint's URL |
| RunPod API key | your RunPod key, or leave it empty if `RUNPOD_API` is already set somewhere else |
| Featherless API key | your Featherless key |

When it's done, `ddev ft doctor` should show `provider: runpod` and ✓ for the endpoint and both
keys. To point at another endpoint later, for debugging or your own deployment, change
`RUNPOD_ENDPOINT` in `.ddev/.env`; `ddev ft` reads it on every run.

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
request can wait a minute or more while it starts, and every request costs FreelyGive GPU time.

## 5. Evaluate the base model

```bash
ddev ft eval --base
ddev ft eval --base --skill skills/drupal-di/SKILL.md   # optional: the base model with a DI guide in its prompt
```

These run the base model, Qwen3.5-4B, on Featherless, with the same prompt and checks.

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
