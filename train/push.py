"""`ddev ft-gpu push`: upload a run's merged model to Hugging Face with a model card.

Featherless serves Hugging Face models that are full 16-bit safetensors with a
model card, in an architecture class it supports. Public models become
available once they pass 100 downloads; private ones need a Featherless plan
with a connected Hugging Face account.
"""

import json
import os

from .common import RUNS, prompt, resolve_run


def comparisons(run_dir, info, summary):
    """The latest base-model and base-model + skill evals on the same eval set, for the card."""
    base = info.get("base_model", "")
    if not summary or not base:
        return []
    latest = {}
    for path in sorted(RUNS.glob("*/eval/summary.json")):
        other_dir = path.parent.parent
        if other_dir.is_symlink() or other_dir.resolve() == run_dir.resolve():
            continue
        other = json.loads(path.read_text())
        if other.get("eval_set") != summary.get("eval_set") or other.get("variant") != summary.get("variant"):
            continue
        label = other.get("label", "")
        if label == base or label.startswith(base + " + skill "):
            latest[label] = other  # run names end in a timestamp, so the last one wins
    return sorted(latest.values(), key=lambda o: (o.get("skill") is not None, o.get("label", "")))


def model_card(run_dir, repo, info, summary, others=()):
    base = info.get("base_model", "")
    results = ""
    if summary:
        sources = list(summary.get("by_source", {}))
        cell = lambda s, k: (f"{s['by_source'][k]['passed']}/{s['by_source'][k]['total']}"
                             if k in s.get("by_source", {}) else "-")
        name = lambda s: (f"{base} + skill `{s['skill']}`" if s.get("skill") else f"{base} (base model)")
        rows = [f"| {name(o)} | {o['passed']}/{o['total']} | " + " | ".join(cell(o, k) for k in sources) + " |"
                for o in others]
        rows.append(f"| **This model** | **{summary['passed']}/{summary['total']}** | "
                    + " | ".join(cell(summary, k) for k in sources) + " |")
        kinds = [k for k, present in (("the base model", any(not o.get("skill") for o in others)),
                                      ("the base model with a dependency-injection skill in its system prompt",
                                       any(o.get("skill") for o in others))) if present]
        compare = (" and ".join(kinds).capitalize() + (" were" if len(kinds) > 1 else " was")
                   + " scored on the same cases for comparison." if kinds else "")
        results = (f"\n## Eval results\n\nMechanical checks (php -l, phpstan-drupal, container instantiation) on "
                   f"{summary['total']} held-out cases from Drupal core modules never used in training. "
                   f"{compare}\n\n"
                   f"| Model | Passed | " + " | ".join(sources) + " |\n"
                   f"|---|---|" + "---|" * len(sources) + "\n" + "\n".join(rows) + "\n")
    return f"""---
base_model: {base}
library_name: transformers
pipeline_tag: text-generation
tags:
  - drupal
  - php
  - refactoring
  - dependency-injection
---

# {repo.split('/')[-1]}

A LoRA fine-tune of [{base}](https://huggingface.co/{base}), merged to 16-bit, for one task:
refactoring Drupal 11 classes that call `\\Drupal::` services into dependency injection
(plugins, forms, controllers, services, event subscribers), while leaving entity classes and
static methods alone.

## Prompt format

Use thinking off and the system prompt below. The user message holds the file, the class's
`services.yml` entry if it is a service, and a "Facts from the codebase" list (class type,
parent constructor, inherited properties, and the service behind each `\\Drupal::` call).
The model answers with the complete PHP file in a ```php block, plus the updated services.yml
entry in a ```yaml block when it changed.

```text
{prompt.SYSTEM}
```
{results}
## Training

- Data: Drupal core 11.4 classes that use dependency injection, with the injection removed
  mechanically (input) and the original file as the answer; plus classes whose `\\Drupal` calls
  must stay. Split by module; eval modules were never trained on.
- Hyperparameters: `{json.dumps(info.get('hyperparameters', {}))}`
- Metrics: `{json.dumps(info.get('metrics', {}))}`
"""


def run(args):
    from huggingface_hub import HfApi

    run_dir = resolve_run(args.run)
    repo = args.repo or os.environ.get("FT_HF_REPO", "")
    if not repo:
        raise SystemExit("No Hugging Face repo: set FT_HF_REPO in .ddev/.env or pass --repo.")
    token = os.environ.get("HF_TOKEN")
    if not token:
        raise SystemExit("No HF_TOKEN: set it in .ddev/.env.")
    merged = run_dir / "merged"
    if not merged.is_dir():
        raise SystemExit(f"{merged} is missing: train first.")
    info = json.loads((run_dir / "run.json").read_text()) if (run_dir / "run.json").is_file() else {}
    if info.get("architectures", {}).get("match") is False:
        print("⚠ The merged architecture differs from the base model's; Featherless may not serve it.")
    summary_path = run_dir / "eval" / "summary.json"
    summary = json.loads(summary_path.read_text()) if summary_path.is_file() else None
    others = comparisons(run_dir, info, summary)
    (merged / "README.md").write_text(model_card(run_dir, repo, info, summary, others))
    if others:
        print("  Model card compares with: " + ", ".join(o.get("label", "?") for o in others))

    private = (args.private or os.environ.get("FT_HF_PRIVATE", "true")).lower() == "true"
    api = HfApi(token=token)
    api.create_repo(repo, private=private, exist_ok=True)
    api.upload_folder(repo_id=repo, folder_path=str(merged), commit_message=f"Upload {run_dir.name}")
    print(f"✓ Pushed {run_dir.name} to https://huggingface.co/{repo} ({'private' if private else 'public'})")
    if private:
        print("  Featherless serves private models only with a plan that has your Hugging Face account connected.")
