"""Command line for the pipeline: `ddev ft <command>` runs `python3 -m pipeline <command>`."""

import argparse
import json
import os
import sys

from . import env

HELP = """Fine-tune pipeline commands (run with `ddev ft <command>`):

  setup              Install the SQLite check site and link the smoke module (OLI runs this).
  doctor             Check that everything needed is in place.
  context FILE       Show the facts the prompt builder adds for a PHP class file.
  smoke              Score base models on the smoke cases via Featherless.
                       --models A B   --variants bare context   --cases GreetingBlock   --thinking
  data               Build data/train.jsonl, val.jsonl and eval.jsonl from Drupal core.
                       --modules N (quick test on a few modules)   --eval-limit 200
  eval               Score a model on data/eval.jsonl. Without --model, --base or --run: the
                       published fine-tune on the model endpoint (DI_LLM_BASE_URL), else on Featherless.
                       --model ID   --base (the base model on DI_EVAL_BASE_URL, else FT_BASE_MODEL on Featherless)
                       --provider endpoint|featherless|fireworks (Fireworks: --model accounts/<account>/models/<id>)
                       --endpoint URL (any OpenAI-compatible server, e.g. a local vLLM; with --model NAME)
                       --skill skills/drupal-di/SKILL.md (base model + skill, for comparison)
                       --run NAME|latest (a trained run)
                       --workers 2   --limit N   --sources reverse real smoke leave_alone
  report             Table of every eval result so far.
  refactor FILE      Refactor one class with the exact training prompt and run the checks on the answer.
                       --model ID (default: the published model)   --provider endpoint|featherless|fireworks
                       --endpoint URL (any OpenAI-compatible server, e.g. a local vLLM)   --write
  opencode           Write .opencode/opencode.json so `ddev opencode` uses the models on Featherless.

GPU steps run in the trainer service: `ddev ft-gpu help`.
Everything end to end: `ddev ft-run`.
"""

HELP_GPU = """GPU commands (run with `ddev ft-gpu <command>`; needs an NVIDIA GPU + Container Toolkit):

  train              LoRA fine-tune FT_BASE_MODEL on data/train.jsonl, merge to 16-bit safetensors.
                       --model ID   --epochs N   --run NAME
  generate           Answer data/eval.jsonl with a trained run (default: latest);
                       score with `ddev ft eval --run latest`.
  push               Push a run's merged model to FT_HF_REPO on Hugging Face.
  shell              Open a shell in the trainer container.
"""


def doctor(_args):
    from .paths import BASE_DB, ROOT
    rows = [
        ("vendor/ installed", (ROOT / "vendor" / "autoload.php").is_file(), "run `ddev composer install`"),
        ("check site installed", BASE_DB.is_file(), "run `ddev ft setup`"),
        ("purpose", True, env.purpose()),
    ]
    if env.purpose() == "evaluate":
        endpoint = env.provider() == "endpoint"
        rows += [
            ("provider", True, env.llm_provider() or "featherless"),
            ("model under test", True, env.default_model(env.provider())),
        ]
        if endpoint:
            rows.append(("endpoint", bool(env.llm_base_url()), env.llm_base_url() or "set DI_LLM_BASE_URL in .ddev/.env"))
            # A local server may not need a key; every other endpoint does.
            rows.append(("endpoint key (RUNPOD_API)", bool(env.runpod_key()) or env.llm_provider() == "local",
                         "set RUNPOD_API: in .ddev/.env or .env, or on the host (Coder secret, export) and `ddev restart`"))
        base = env.eval_base_url()
        rows.append(("base model for comparison", bool(base) or bool(env.featherless_key()),
                     f"{env.eval_model()} at {base}" if base else
                     (f"{env.base_model()} on Featherless" if env.featherless_key() else
                      "set DI_EVAL_BASE_URL or FEATHERLESS_API_KEY in .ddev/.env (optional)")))
        if not endpoint:
            rows.append(("Featherless key", bool(env.featherless_key()), "set FEATHERLESS_API_KEY in .ddev/.env or .env"))
    else:
        rows += [
            ("track", True, env.track()),
            ("base model", True, env.base_model()),
            ("Featherless key", bool(env.featherless_key()), "set FEATHERLESS_API_KEY in .ddev/.env (needed for smoke/baselines)"),
            ("Hugging Face token", bool(os.environ.get("HF_TOKEN")), "set HF_TOKEN in .ddev/.env (needed to push)"),
            ("Hugging Face repo", bool(os.environ.get("FT_HF_REPO")), "set FT_HF_REPO in .ddev/.env (needed to push)"),
        ]
    if env.purpose() != "evaluate" and env.track() == "fireworks":
        rows += [
            ("Fireworks base model", env.base_model() in env.FIREWORKS_MODELS,
             "Fireworks can't fine-tune it; set FT_BASE_MODEL to " + " or ".join(env.FIREWORKS_MODELS)),
            ("Fireworks key", bool(env.fireworks_key()), "set FIREWORKS_API_KEY in .ddev/.env"),
            ("Fireworks account", bool(os.environ.get("FIREWORKS_ACCOUNT_ID")), "set FIREWORKS_ACCOUNT_ID in .ddev/.env"),
            ("Fireworks environment", (ROOT / ".cache" / "fireworks-venv" / "bin" / "python").is_file(),
             "run `ddev ft-fw setup`"),
        ]
    bad = 0
    for name, ok, hint in rows:
        info = name in ("purpose", "provider", "model under test", "track", "base model", "endpoint",
                        "base model for comparison")
        print(f"{'✓' if ok else '✗'} {name}: {hint if not ok or info else 'ok'}")
        bad += 0 if ok else 1
    if not rows[0][1] or not rows[1][1]:
        sys.exit(1)


def context_cmd(args):
    from . import cases, prompt
    case = cases.load(args.file)
    print(prompt.facts(case["context"]))
    print(f"\nexpect: {case['expect']}")
    if args.json:
        print(json.dumps(case["context"], indent=2))


def main(argv=None):
    env.load()
    parser = argparse.ArgumentParser(prog="ddev ft", add_help=False)
    sub = parser.add_subparsers(dest="command")
    sub.add_parser("help")
    sub.add_parser("help-gpu")
    p = sub.add_parser("setup")
    p.add_argument("--reinstall", action="store_true")
    sub.add_parser("doctor")
    p = sub.add_parser("context")
    p.add_argument("file")
    p.add_argument("--json", action="store_true")
    p = sub.add_parser("smoke")
    p.add_argument("--models", nargs="+")
    p.add_argument("--variants", nargs="+", choices=["bare", "context"])
    p.add_argument("--cases", nargs="+")
    p.add_argument("--thinking", action="store_true", help="let models think before answering")
    p.add_argument("--workers", type=int, default=2)
    p = sub.add_parser("data")
    p.add_argument("--modules", type=int, default=0, help="only use about this many core modules (quick test)")
    p.add_argument("--eval-limit", type=int, default=200)
    p.add_argument("--seed", type=int, default=7)
    p = sub.add_parser("eval")
    p.add_argument("--model")
    p.add_argument("--run")
    p.add_argument("--base", action="store_true",
                   help="the base model: on DI_EVAL_BASE_URL, else FT_BASE_MODEL on Featherless (skipped without either)")
    p.add_argument("--provider", choices=["endpoint", "featherless", "fireworks"],
                   help="default: endpoint (DI_LLM_BASE_URL) when the installer set one up, else featherless")
    p.add_argument("--endpoint", help="OpenAI-compatible base URL, e.g. http://host.docker.internal:8000/v1")
    p.add_argument("--api-key-env", help="environment variable holding the endpoint's key, if it needs one")
    p.add_argument("--skill", help="add a skill file to the system prompt, e.g. skills/drupal-di/SKILL.md")
    p.add_argument("--variant", default="context", choices=["bare", "context"])
    p.add_argument("--workers", type=int, default=2)
    p.add_argument("--limit", type=int, default=0)
    p.add_argument("--sources", nargs="+", choices=["reverse", "real", "smoke", "leave_alone"])
    sub.add_parser("report")
    sub.add_parser("opencode")
    p = sub.add_parser("refactor")
    p.add_argument("file")
    p.add_argument("--model", help="model ID (default: ivanboring/drupal-di-qwen3.5-4b)")
    p.add_argument("--provider", choices=["endpoint", "featherless", "fireworks"],
                   help="default: endpoint (DI_LLM_BASE_URL) when the installer set one up, else featherless")
    p.add_argument("--endpoint", help="OpenAI-compatible base URL, e.g. http://host.docker.internal:8000/v1")
    p.add_argument("--api-key-env", help="environment variable holding the endpoint's key, if it needs one")
    p.add_argument("--variant", default="context", choices=["bare", "context"])
    p.add_argument("--max-tokens", type=int, default=6000)
    p.add_argument("--write", action="store_true", help="overwrite the file with the refactored class")
    args = parser.parse_args(argv)

    if args.command in (None, "help"):
        print(HELP)
    elif args.command == "help-gpu":
        print(HELP_GPU)
    elif args.command == "setup":
        from . import setup
        setup.run(args)
    elif args.command == "doctor":
        doctor(args)
    elif args.command == "context":
        context_cmd(args)
    elif args.command == "smoke":
        from . import smoke
        smoke.run(args)
    elif args.command == "data":
        from . import data
        data.run(args)
    elif args.command == "eval":
        from . import evaluate
        evaluate.run(args)
    elif args.command == "report":
        from . import evaluate
        evaluate.report(args)
    elif args.command == "refactor":
        from . import refactor
        refactor.run(args)
    elif args.command == "opencode":
        from . import opencode
        opencode.run(args)


if __name__ == "__main__":
    main()
