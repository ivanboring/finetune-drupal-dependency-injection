"""`ddev ft eval` and `ddev ft report`: score models on data/eval.jsonl.

Two kinds of answers are scored with the same checks:
  --model ID   a model served by Featherless (a base model, or your pushed fine-tune), by
               Fireworks (--provider fireworks), by the installer's model endpoint (--provider
               endpoint: DI_LLM_BASE_URL, FreelyGive's RunPod endpoint by default), or by any
               OpenAI-compatible server (--endpoint URL, e.g. a local vLLM). Without --model:
               the published fine-tune, on the endpoint if the installer set one up.
  --base       the base model: on DI_EVAL_BASE_URL (FreelyGive's RunPod endpoint for it) when
               set, else on Featherless.
  --run NAME   a trained run's runs/<run>/generations.jsonl (from `ddev ft-gpu generate`)

--skill FILE adds a skill document (such as skills/drupal-di/SKILL.md) to the system prompt
of a --model/--base eval, so "base model + skill" can be compared with the fine-tune. Only
evals use it; training data keeps the plain prompt.

Results go to runs/<run>/eval/ (results.jsonl, summary.json, summary.txt).
"""

import hashlib
import json
import os
import time
from pathlib import Path
from concurrent.futures import ThreadPoolExecutor, as_completed

from . import checks, env, featherless, prompt
from .paths import DATA, ROOT, RUNS


# HTTP statuses that mean every request will fail: stop the eval.
FATAL = {
    401: "Key rejected: check RUNPOD_API (or the provider's key) in .ddev/.env, then `ddev restart`.",
    403: "The key is valid but has no access: a RunPod key needs Read/Write on this endpoint.",
    404: "URL or model not found: check DI_LLM_BASE_URL and DI_LLM_MODEL (or --endpoint and --model).",
}


def _slug(text):
    return "".join(c if c.isalnum() or c in "-." else "_" for c in text)


def _cases(args):
    path = DATA / "eval.jsonl"
    if not path.is_file():
        raise SystemExit("data/eval.jsonl is missing: run `ddev ft data` first.")
    rows = [json.loads(line) for line in path.open() if line.strip()]
    if args.sources:
        rows = [r for r in rows if r["source"] in args.sources]
    if args.limit:
        rows = rows[: args.limit]
    return rows


def _skill(path):
    """(name, text) of a skill file, without its YAML front matter."""
    file = Path(path)
    if not file.is_absolute():
        file = ROOT / file
    if not file.is_file():
        raise SystemExit(f"Skill file not found: {path}")
    text = file.read_text()
    if text.startswith("---"):
        end = text.find("\n---", 3)
        if end != -1:
            text = text[end + 4:]
    name = file.parent.name if file.name == "SKILL.md" else file.stem
    return name, text.strip()


def _messages(case, variant, skill_text):
    msgs = prompt.messages(case, variant)
    if skill_text:
        msgs[0] = {**msgs[0], "content": msgs[0]["content"] + "\n\n" + skill_text}
    return msgs


def _resolve_run(name):
    path = RUNS / name
    if not path.exists():
        raise SystemExit(f"Run not found: {path}")
    return path.resolve()


def run(args):
    if args.base:
        if env.eval_base_url():
            args.endpoint, args.api_key_env = env.eval_base_url(), "RUNPOD_API"
            args.model = env.eval_model()
        elif env.featherless_key():
            args.provider = "featherless"
            args.model = env.base_model()
        else:
            print("No base-model endpoint (DI_EVAL_BASE_URL) and no Featherless key: skipping the base-model eval.")
            return
    args.provider = args.provider or env.provider()
    if args.model and args.run:
        raise SystemExit("Pass either --model ID, --base, or --run NAME (trained run), not several.")
    if not args.model and not args.run:
        if args.endpoint:
            raise SystemExit("--endpoint needs --model NAME: the name the server serves the model under.")
        args.model = env.default_model(args.provider)
    if args.model and not args.endpoint:
        name, get_api, get_key, key_name, key_required = featherless.PROVIDERS[args.provider]
        if not get_api():
            raise SystemExit(f"No {name}: set DI_LLM_BASE_URL in .ddev/.env.")
        if key_required and not get_key():
            raise SystemExit(f"No {name} key: set {key_name} in .ddev/.env or .env.")
    if args.skill and args.run:
        raise SystemExit("--skill works with --model or --base: a trained run's answers are already generated.")
    skill_name, skill_text = _skill(args.skill) if args.skill else (None, None)
    case_list = _cases(args)
    if args.run:
        run_dir = _resolve_run(args.run)
        gen_path = run_dir / "generations.jsonl"
        if not gen_path.is_file():
            raise SystemExit(f"{gen_path} is missing: run `ddev ft-gpu generate --run {run_dir.name}` first.")
        generations = {}
        for line in gen_path.open():
            if line.strip():
                row = json.loads(line)
                generations[row["id"]] = row
        label = json.loads((run_dir / "run.json").read_text()).get("base_model", "") + " + LoRA" \
            if (run_dir / "run.json").is_file() else run_dir.name
    else:
        suffix = f"-skill-{_slug(skill_name)}" if skill_name else ""
        run_dir = RUNS / f"eval-{_slug(args.model.split('/')[-1])}{suffix}-{time.strftime('%Y%m%d-%H%M%S')}"
        run_dir.mkdir(parents=True)
        (run_dir / "run.json").write_text(json.dumps({"model": args.model, "served_by": args.endpoint or args.provider,
                                                     "variant": args.variant, "skill": args.skill}, indent=2))
        label = f"{args.model} + skill {skill_name}" if skill_name else args.model
    out_dir = run_dir / "eval"
    out_dir.mkdir(parents=True, exist_ok=True)
    print(f"Scoring {label} on {len(case_list)} eval cases → {out_dir}", flush=True)
    if not args.run and (args.endpoint or args.provider == "endpoint"):
        print("  The first answer can take up to 4 minutes if the endpoint has to start a GPU.", flush=True)

    def answers():
        """Yield (case, reply) as answers become available."""
        if args.run:
            for case in case_list:
                gen = generations.get(case["id"])
                yield case, ({"text": gen["text"], "seconds": gen.get("seconds")} if gen else None)
            return
        key = os.environ.get(args.api_key_env, "") if args.api_key_env else None
        with ThreadPoolExecutor(max_workers=args.workers) as pool:
            futures = {pool.submit(featherless.chat, args.model, _messages(c, args.variant, skill_text),
                                   provider=args.provider, api_base=args.endpoint, api_key=key): c
                       for c in case_list}
            for future in as_completed(futures):
                case = futures[future]
                try:
                    yield case, future.result()
                except featherless.FeatherlessError as e:
                    if e.status in FATAL:
                        # Every other case would fail the same way: stop instead of scoring 0/N.
                        pool.shutdown(wait=False, cancel_futures=True)
                        raise SystemExit(f"{e}\n{FATAL[e.status]}\nEval stopped; {run_dir} has no summary and can be deleted.")
                    yield case, {"error": str(e)}

    results = []
    with (out_dir / "results.jsonl").open("w") as out:
        for case, reply in answers():
            workdir = out_dir / "work" / case["id"].replace("/", "__").replace("#", "_")
            if reply is None:
                result = {"passed": False, "failure": "missing: no generation for this case", "checks": {}}
            elif "error" in reply:
                result = {"passed": False, "failure": f"api: {reply['error']}", "checks": {}}
            else:
                workdir.mkdir(parents=True, exist_ok=True)
                (workdir / "answer.md").write_text(reply["text"])
                result = checks.score(case, reply["text"], workdir)
            row = {"case": case["id"], "source": case["source"], "type": case["type"], "expect": case["expect"],
                   "seconds": (reply or {}).get("seconds"), **result}
            out.write(json.dumps(row) + "\n")
            out.flush()
            results.append(row)
            mark = "✓" if row["passed"] else "✗"
            print(f"{mark} {case['id']:<50} {row['failure'] or ''}"[:200], flush=True)

    summary = summarize(results, label)
    summary["eval_set"] = hashlib.sha256((DATA / "eval.jsonl").read_bytes()).hexdigest()[:12]
    summary["variant"] = args.variant
    summary["skill"] = skill_name
    (out_dir / "summary.json").write_text(json.dumps(summary, indent=2))
    (out_dir / "summary.txt").write_text(render(summary))
    print("\n" + render(summary))


def summarize(results, label):
    def group(key):
        out = {}
        for r in results:
            g = out.setdefault(r[key], {"passed": 0, "total": 0})
            g["total"] += 1
            g["passed"] += int(r["passed"])
        return dict(sorted(out.items()))

    failures = {}
    for r in results:
        if not r["passed"]:
            name = (r["failure"] or "unknown").split(":")[0]
            failures[name] = failures.get(name, 0) + 1
    return {
        "label": label,
        "created": time.strftime("%Y-%m-%d %H:%M:%S"),
        "total": len(results),
        "passed": sum(r["passed"] for r in results),
        "by_source": group("source"),
        "by_type": group("type"),
        "failures": dict(sorted(failures.items(), key=lambda kv: -kv[1])),
    }


def render(summary):
    pct = lambda g: f"{g['passed']}/{g['total']} ({100 * g['passed'] / g['total']:.0f}%)" if g["total"] else "0/0"
    lines = [f"{summary['label']}: {pct(summary)}"]
    lines.append("  by source: " + ", ".join(f"{k} {pct(v)}" for k, v in summary["by_source"].items()))
    lines.append("  by type:   " + ", ".join(f"{k} {pct(v)}" for k, v in summary["by_type"].items()))
    if summary["failures"]:
        lines.append("  first failing check: " + ", ".join(f"{k} {v}" for k, v in summary["failures"].items()))
    return "\n".join(lines)


def report(_args):
    """All eval summaries, newest last."""
    rows = []
    for path in sorted(RUNS.glob("*/eval/summary.json")):
        if path.parent.parent.is_symlink():
            continue
        summary = json.loads(path.read_text())
        rows.append((summary.get("created", ""), path.parent.parent.name, summary))
    if not rows:
        print("No eval results yet: run `ddev ft eval --model ID` or `ddev ft eval --run latest`.")
        return
    sets = {summary.get("eval_set") for _, _, summary in rows}
    if len(sets) > 1:
        print("Note: these results come from different eval sets (see eval_set in summary.json); "
              "compare runs on the same set.\n")
    sources = sorted({s for _, _, summary in rows for s in summary["by_source"]})
    header = f"{'run':<44} {'model':<36} {'all':>9} " + " ".join(f"{s:>12}" for s in sources)
    print(header)
    print("-" * len(header))
    for _, name, summary in sorted(rows):
        cells = []
        for s in sources:
            g = summary["by_source"].get(s)
            cells.append(f"{g['passed']}/{g['total']}" if g else "-")
        print(f"{name[:44]:<44} {summary['label'][:36]:<36} {summary['passed']:>4}/{summary['total']:<4} "
              + " ".join(f"{c:>12}" for c in cells))
    print("\nDetails: runs/<run>/eval/summary.txt and results.jsonl.")
