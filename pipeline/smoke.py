"""`ddev ft smoke`: score models on the hand-written smoke cases via Featherless."""

import json
import time
from concurrent.futures import ThreadPoolExecutor, as_completed
from pathlib import Path

from . import cases, checks, env, featherless, prompt
from .paths import RUNS


def _slug(text):
    return "".join(c if c.isalnum() or c in "-." else "_" for c in text)


def run(args):
    models = args.models or [env.base_model(), "Qwen/Qwen3.5-9B"]
    variants = args.variants or list(prompt.VARIANTS)
    print("Loading smoke cases (context + PHPStan baselines)...", flush=True)
    case_list = cases.smoke_cases()
    if args.cases:
        case_list = [c for c in case_list if any(sel in c["id"] for sel in args.cases)]
    run_dir = RUNS / f"smoke-{time.strftime('%Y%m%d-%H%M%S')}"
    run_dir.mkdir(parents=True)
    (run_dir / "cases.json").write_text(json.dumps(
        [{k: c[k] for k in ("id", "class", "type", "expect")} for c in case_list], indent=2))
    print(f"{len(case_list)} cases × {len(models)} models × {len(variants)} prompt variants → {run_dir}\n", flush=True)

    jobs = [(m, v, c) for m in models for v in variants for c in case_list]
    results = []

    def ask(job):
        model, variant, case = job
        return featherless.chat(model, prompt.messages(case, variant), thinking=args.thinking)

    with ThreadPoolExecutor(max_workers=args.workers) as pool, (run_dir / "results.jsonl").open("w") as out:
        futures = {pool.submit(ask, job): job for job in jobs}
        for future in as_completed(futures):
            model, variant, case = futures[future]
            workdir = run_dir / _slug(model) / variant / case["id"].replace("/", "__")
            workdir.mkdir(parents=True, exist_ok=True)
            try:
                reply = future.result()
            except featherless.FeatherlessError as e:
                result = {"passed": False, "failure": f"api: {e}", "checks": {}}
                reply = {"text": "", "seconds": 0, "usage": {}}
            else:
                (workdir / "answer.md").write_text(reply["text"])
                if reply.get("reasoning"):
                    (workdir / "reasoning.md").write_text(reply["reasoning"])
                result = checks.score(case, reply["text"], workdir)
            row = {"model": model, "variant": variant, "case": case["id"], "expect": case["expect"],
                   "seconds": reply.get("seconds"), "tokens": reply.get("usage", {}).get("completion_tokens"),
                   "finish": reply.get("finish_reason"), **result}
            out.write(json.dumps(row) + "\n")
            out.flush()
            results.append(row)
            mark = "✓" if row["passed"] else "✗"
            print(f"{mark} {model:<28} {variant:<8} {case['id']:<34} {row['failure'] or ''}"[:200], flush=True)

    print()
    print(summary(results, models, variants, case_list))
    (run_dir / "summary.txt").write_text(summary(results, models, variants, case_list))


def summary(results, models, variants, case_list):
    lines = ["Pass rate by model and prompt variant:"]
    for m in models:
        for v in variants:
            rows = [r for r in results if r["model"] == m and r["variant"] == v]
            passed = sum(r["passed"] for r in rows)
            lines.append(f"  {m:<30} {v:<8} {passed}/{len(rows)}")
    lines.append("\nPer case (✓ pass, ✗ fail: first failing check):")
    cols = [(m, v) for m in models for v in variants]
    header = "  " + f"{'case':<34}" + "".join(f"{m.split('/')[-1][:14] + '/' + v[:3]:<20}" for m, v in cols)
    lines.append(header)
    for case in case_list:
        cells = []
        for m, v in cols:
            row = next((r for r in results if r["model"] == m and r["variant"] == v and r["case"] == case["id"]), None)
            if row is None:
                cells.append("-")
            elif row["passed"]:
                cells.append("✓")
            else:
                cells.append("✗ " + (row["failure"] or "").split(":")[0])
        lines.append("  " + f"{case['id']:<34}" + "".join(f"{c:<20}" for c in cells))
    return "\n".join(lines)
