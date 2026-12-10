"""`ddev ft refactor FILE`: refactor one class with the exact training prompt, then check it.

Builds the same messages as training and the evals (system prompt, file, services.yml
entry, facts from php/context.php), sends them to a model, saves the answer and runs the
eval checks on it (lint, phpstan-drupal, container instantiation).

The model can be on the installer's model endpoint (--provider endpoint: DI_LLM_BASE_URL and
DI_LLM_MODEL, FreelyGive's RunPod endpoint by default), on Featherless, on Fireworks (--provider
fireworks), or on any OpenAI-compatible server (--endpoint, e.g. a local vLLM). The default is
the endpoint when the installer set one up, else Featherless. The class must be loadable by the
check site: Drupal core, the smoke module, or the di_playground module.
"""

import difflib
import json
import os
import time
from pathlib import Path

from . import cases, checks, env, extract, featherless, prompt
from .paths import ROOT, RUNS


def _resolve(path):
    file = Path(path)
    if not file.is_absolute():
        file = ROOT / file
    if not file.is_file():
        raise SystemExit(f"No such file: {path}")
    return file.resolve()


def run(args):
    file = _resolve(args.file)
    try:
        case = cases.load(file)
    except (RuntimeError, ValueError) as e:
        raise SystemExit(f"Can't build the prompt for {args.file}: {e}\n"
                         "The class must be loadable by the check site (core, smoke/ or playground/).")
    if case["expect"] == "unchanged":
        print("Note: there are no injectable \\Drupal calls here, so the right answer is no change.")
    cases.with_baselines([case])

    provider = args.provider or env.provider()
    model = args.model or env.default_model(provider)
    where = args.endpoint or (env.llm_base_url() if provider == "endpoint" else provider)
    messages = prompt.messages(case, args.variant)
    out_dir = RUNS / "refactor" / f"{time.strftime('%Y%m%d-%H%M%S')}-{file.stem}"
    out_dir.mkdir(parents=True, exist_ok=True)
    (out_dir / "prompt.json").write_text(json.dumps(messages, indent=2))

    print(f"Asking {model} ({where}) to refactor {case['class']} [{case['type']}]...", flush=True)
    if args.endpoint or provider == "endpoint":
        print("  The first answer can take up to 4 minutes if the endpoint has to start a GPU.", flush=True)
    key = os.environ.get(args.api_key_env, "") if args.api_key_env else None
    try:
        reply = featherless.chat(model, messages, provider=provider, api_base=args.endpoint,
                                 api_key=key, max_tokens=args.max_tokens)
    except featherless.FeatherlessError as e:
        raise SystemExit(str(e))
    (out_dir / "answer.md").write_text(reply["text"])
    print(f"  answered in {reply['seconds']}s ({reply.get('usage', {}).get('completion_tokens', '?')} tokens)")

    parsed = extract.answer(reply["text"])
    if parsed["php"] is not None:
        refactored = out_dir / file.name
        refactored.write_text(parsed["php"])
        diff = difflib.unified_diff(case["code"].splitlines(keepends=True), parsed["php"].splitlines(keepends=True),
                                    fromfile=f"a/{case['path']}", tofile=f"b/{case['path']}")
        print("\n" + ("".join(diff) or "(no changes)"))
    if parsed["yaml"] is not None:
        (out_dir / "services.yml").write_text(parsed["yaml"])
        print(f"services.yml entry to use:\n{parsed['yaml']}")

    result = checks.score(case, reply["text"], out_dir / "work")
    (out_dir / "result.json").write_text(json.dumps(result, indent=2))
    print("Checks: " + "  ".join(f"{'✓' if ok else '✗'} {name}" for name, ok in result["checks"].items()))
    if result["passed"]:
        print(f"✓ Passed{' (built as ' + result['built_as'] + ')' if result.get('built_as') else ''}.")
    else:
        print(f"✗ {result['failure']}")
    print(f"Saved prompt, answer and result in {out_dir.relative_to(ROOT)}/")

    if args.write and parsed["php"] is not None:
        file.write_text(parsed["php"])
        print(f"Wrote the refactored class to {file.relative_to(ROOT)}"
              + (" (apply the services.yml entry above by hand)." if parsed["yaml"] else "."))
