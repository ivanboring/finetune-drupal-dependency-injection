"""`ddev ft data`: build training, validation and eval sets from Drupal core.

Sources (split by module, so eval modules never appear in training):
  reverse      core classes that use dependency injection, with the injection
               undone by php/reverse_di.php; the answer is the original file
  leave_alone  core classes whose \\Drupal calls must stay (entities, static
               methods); the answer is the unchanged file
  real         core classes that still have injectable \\Drupal calls; eval
               only (no reference answer, the checks decide)
  smoke        the hand-written smoke cases; eval only

Writes data/train.jsonl and data/val.jsonl (chat messages for training) and
data/eval.jsonl (cases for `ddev ft eval`).
"""

import hashlib
import json
import random
import re
import subprocess
from pathlib import Path

from . import cases, checks, php, prompt
from .paths import CACHE, DATA, ROOT, WEB

CORE_MODULES = WEB / "core" / "modules"
WORK = DATA / "work"
MAX_CHARS = 24000  # ~7k tokens for prompt + answer; the trainer filters exactly.
VARIANT = "context"


def module_split(module):
    bucket = int(hashlib.md5(module.encode()).hexdigest(), 16) % 10
    return "train" if bucket < 8 else "val" if bucket == 8 else "eval"


def _info(path):
    text = path.read_text()
    get = lambda key: (re.search(rf"^{key}:\s*['\"]?([^'\"\n]+)", text, re.M) or [None, ""])[1].strip()
    return {"package": get("package"), "hidden": get("hidden"), "lifecycle": get("lifecycle") or "stable"}


def corpus_modules():
    """Stable, visible core modules (each directory with a matching .info.yml)."""
    names = []
    for info in sorted(CORE_MODULES.glob("*/*.info.yml")):
        name = info.name.removesuffix(".info.yml")
        if name != info.parent.name:
            continue
        meta = _info(info)
        if meta["package"] == "Testing" or meta["hidden"] == "true" or meta["lifecycle"] != "stable":
            continue
        names.append(name)
    return names


def install_corpus(names):
    """Install corpus modules in the check site (once) and refresh the alias map."""
    marker = CACHE / "corpus-installed.json"
    if marker.is_file() and set(json.loads(marker.read_text())["requested"]) == set(names):
        return json.loads(marker.read_text())["installed"]
    drush = [str(ROOT / "vendor" / "bin" / "drush")]
    print(f"Installing {len(names)} core modules in the check site (once)...", flush=True)
    installed, failed = [], []
    if subprocess.run(drush + ["pm:install", "-y", *names], cwd=ROOT, capture_output=True).returncode == 0:
        installed = list(names)
    else:
        for name in names:
            ok = subprocess.run(drush + ["pm:install", "-y", name], cwd=ROOT, capture_output=True).returncode == 0
            (installed if ok else failed).append(name)
    if failed:
        print(f"  could not install: {', '.join(failed)}")
    subprocess.run(drush + ["cache:rebuild"], cwd=ROOT, capture_output=True)
    aliases = php.run_helper("aliases.php", timeout=600)
    if not aliases.get("ok"):
        raise SystemExit(f"Could not dump container aliases: {aliases.get('error')}")
    (CACHE / "aliases.json").write_text(json.dumps(aliases))
    marker.write_text(json.dumps({"requested": names, "installed": installed}))
    return installed


def module_files(module):
    src = CORE_MODULES / module / "src"
    return sorted(p for p in src.rglob("*.php") if "/Tests/" not in str(p))


def reverse(items):
    """Run php/reverse_di.php over [{file, remove, seed}] in one process."""
    payload = "".join(json.dumps(i) + "\n" for i in items)
    proc = subprocess.run(["php", str(ROOT / "php" / "reverse_di.php")], input=payload,
                          capture_output=True, text=True, cwd=ROOT, timeout=3600)
    out = []
    for line in proc.stdout.splitlines():
        if line.startswith("{"):
            out.append(json.loads(line))
    return out


def contexts(pairs, batch=40):
    """Context for [(class, file)] using batched bootstraps; falls back per item."""
    results = {}
    for start in range(0, len(pairs), batch):
        chunk = pairs[start:start + batch]
        payload = "".join(json.dumps({"class": c, "file": str(f)}) + "\n" for c, f in chunk)
        proc = subprocess.run(["php", str(ROOT / "php" / "context.php"), "--batch"], input=payload,
                              capture_output=True, text=True, cwd=ROOT, timeout=1800)
        got = {}
        done = False
        for line in proc.stdout.splitlines():
            if not line.startswith("{"):
                continue
            row = json.loads(line)
            if row.get("done"):
                done = True
            elif "class" in row:
                got[(row["class"], str(Path(row["file"]).resolve()))] = row
        if not done:
            # A class in the batch broke the bootstrap: do this chunk one by one.
            got = {}
            for c, f in chunk:
                got[(c, str(Path(f).resolve()))] = php.context(c, f)
        for c, f in chunk:
            results[(c, str(Path(f).resolve()))] = got.get((c, str(Path(f).resolve())), {"ok": False, "error": "no result"})
        print(f"  context {min(start + batch, len(pairs))}/{len(pairs)}", flush=True)
    return results


def make_case(*, case_id, module, module_dir, original, code, file, ctx, entry_input, source):
    rel = original.relative_to(module_dir)
    is_service = bool(ctx.get("service_ids"))
    services_file = module_dir / f"{module}.services.yml"
    services_yml = entry_input if entry_input is not None else (
        cases.entry_text(services_file, ctx["service_ids"]) if is_service and services_file.is_file() else None)
    injectable = [c for c in ctx["calls"] if c["injectable"]]
    return {
        "id": case_id, "source": source, "module": module, "class": ctx["class"],
        "file": str(file), "path": f"{module}/{rel}", "code": code,
        "services_path": f"{module}/{module}.services.yml" if is_service else None,
        "services_yml": services_yml, "context": ctx, "type": ctx["type"],
        "expect": "refactor" if injectable else "unchanged",
    }


def run(args):
    rng = random.Random(args.seed)
    for d in (DATA, WORK):
        d.mkdir(parents=True, exist_ok=True)
    wanted = corpus_modules()
    if args.modules:
        # Dev/test runs: a few modules from each split.
        by_split = {}
        for m in wanted:
            by_split.setdefault(module_split(m), []).append(m)
        per = max(1, args.modules // 3)
        wanted = sorted(m for split in by_split.values() for m in split[:per])
    modules = install_corpus(wanted)
    print(f"Corpus: {len(modules)} core modules.", flush=True)

    # 1. Reverse-transform classes that use dependency injection.
    jobs, originals = [], {}
    drupal_files = []
    for module in modules:
        split = module_split(module)
        for path in module_files(module):
            text = path.read_text(errors="replace")
            if "\\Drupal::" in text:
                drupal_files.append((module, path))
            if "function __construct(" not in text and "function create(" not in text:
                continue
            seed = int(hashlib.md5(str(path).encode()).hexdigest()[:8], 16)
            jobs.append({"file": str(path), "remove": "all", "seed": seed})
            if split == "train":
                jobs.append({"file": str(path), "remove": "subset", "seed": seed + 1})
            originals[str(path)] = module
    print(f"Reverse-transforming {len(jobs)} candidates...", flush=True)
    reversed_rows = reverse(jobs)
    ok_rows = [r for r in reversed_rows if r.get("ok") and len(r["code"]) < MAX_CHARS]
    skipped = {}
    for r in reversed_rows:
        if not r.get("ok"):
            skipped[r["reason"].split(":")[0]] = skipped.get(r["reason"].split(":")[0], 0) + 1
    print(f"  {len(ok_rows)} usable, skipped: " + ", ".join(f"{k} {v}" for k, v in sorted(skipped.items(), key=lambda x: -x[1])[:8]), flush=True)

    # Deduplicate identical inputs (subset can equal all).
    seen, inputs = set(), []
    for i, r in enumerate(ok_rows):
        key = hashlib.sha256(r["code"].encode()).hexdigest()
        if key in seen:
            continue
        seen.add(key)
        module = originals[r["file"]]
        original = Path(r["file"])
        out = WORK / "inputs" / module / f"{original.stem}__{key[:10]}.php"
        out.parent.mkdir(parents=True, exist_ok=True)
        out.write_text(r["code"])
        inputs.append((r, module, original, out))

    # 2. Context for reversed inputs and for real classes that call \Drupal.
    pairs = [(php.class_of(r["code"]), out) for r, _, _, out in inputs]
    pairs += [(php.class_of(p.read_text(errors="replace")), p) for _, p in drupal_files]
    pairs = [(c, f) for c, f in pairs if c]
    print(f"Building prompt context for {len(pairs)} classes...", flush=True)
    ctxs = contexts(pairs)

    train, val, evals = [], [], []
    for r, module, original, out in inputs:
        ctx = ctxs.get((php.class_of(r["code"]), str(out.resolve())))
        if not ctx or not ctx.get("ok"):
            continue
        case = make_case(case_id=f"{module}/{original.stem}#{out.stem.split('__')[1]}", module=module,
                         module_dir=CORE_MODULES / module, original=original, code=r["code"], file=out, ctx=ctx,
                         entry_input=r.get("entry_input"), source="reverse")
        if case["expect"] != "refactor":
            continue
        entry_changed = r.get("entry_target") and r.get("entry_input") and r["entry_target"].strip() != r["entry_input"].strip()
        case["reference"] = prompt.answer(original.read_text(), r["entry_target"] if entry_changed else None)
        case["original_file"] = str(original)
        split = module_split(module)
        (train if split == "train" else val if split == "val" else evals).append(case)

    for module, path in drupal_files:
        cls = php.class_of(path.read_text(errors="replace"))
        ctx = ctxs.get((cls, str(path.resolve())))
        if not ctx or not ctx.get("ok"):
            continue
        code = path.read_text()
        if len(code) > MAX_CHARS:
            continue
        case = make_case(case_id=f"{module}/{path.stem}", module=module, module_dir=CORE_MODULES / module,
                         original=path, code=code, file=path, ctx=ctx, entry_input=None,
                         source="leave_alone")
        split = module_split(module)
        if case["expect"] == "unchanged":
            case["reference"] = prompt.answer(code)
            (train if split == "train" else val if split == "val" else evals).append(case)
        else:
            case["source"] = "real"
            case["reference"] = None
            evals.append(case)

    # 3. Eval: keep cases the checks can verify, add baselines and smoke cases.
    evals = verify_eval(evals, limit=args.eval_limit, rng=rng)
    try:
        smoke = cases.smoke_cases()
        for c in smoke:
            c["source"] = "smoke"
            c["reference"] = None
        evals += smoke
    except Exception as e:  # noqa: BLE001 - smoke cases are optional here
        print(f"  (smoke cases not added: {e})")

    rng.shuffle(train)
    write_messages(DATA / "train.jsonl", train)
    write_messages(DATA / "val.jsonl", val)
    with (DATA / "eval.jsonl").open("w") as f:
        for case in evals:
            f.write(json.dumps(case) + "\n")
    stats = {
        "train": _count(train), "val": _count(val), "eval": _count(evals),
        "modules": {"train": sum(module_split(m) == "train" for m in modules),
                    "val": sum(module_split(m) == "val" for m in modules),
                    "eval": sum(module_split(m) == "eval" for m in modules)},
        "variant": VARIANT,
    }
    (DATA / "stats.json").write_text(json.dumps(stats, indent=2))
    print("\n" + json.dumps(stats, indent=2))


def _count(rows):
    out = {}
    for r in rows:
        out[r["source"]] = out.get(r["source"], 0) + 1
    out["total"] = len(rows)
    return out


def write_messages(path, rows):
    with path.open("w") as f:
        for case in rows:
            msgs = prompt.messages(case, VARIANT) + [{"role": "assistant", "content": case["reference"]}]
            f.write(json.dumps({"id": case["id"], "source": case["source"], "type": case["type"], "messages": msgs}) + "\n")


def verify_eval(evals, limit, rng):
    """Baselines for every eval case; reference answers must pass the checks
    and real classes must be buildable, otherwise the checks can't judge them."""
    rng.shuffle(evals)
    evals = evals[: limit * 2]
    if not evals:
        return []
    print(f"Verifying {len(evals)} eval candidates (PHPStan baselines, reference checks)...", flush=True)
    baselines = {}
    # Inputs of different cases may share a class name; analyse in chunks of distinct classes.
    pending = list(evals)
    while pending:
        chunk, names, rest = [], set(), []
        for c in pending:
            (rest if c["class"] in names else chunk).append(c)
            names.add(c["class"])
        result = php.phpstan([c["file"] for c in chunk])
        for c in chunk:
            errors = result.get(str(Path(c["file"]).resolve()), [])
            baselines[c["id"]] = sorted([e["identifier"], e["message"]] for e in errors if e["identifier"] != php.DI_IDENTIFIER)
        pending = rest
    kept = []
    for i, case in enumerate(evals):
        case["baseline"] = baselines.get(case["id"], [])
        workdir = WORK / "verify" / case["id"].replace("/", "__").replace("#", "_")
        reason = None
        if case["reference"] is not None:
            result = checks.score(case, case["reference"], workdir)
            ok, reason = result["passed"], result["failure"]
        elif case["expect"] == "refactor":
            built = php.instantiate(case["class"], case["file"])
            ok, reason = built.get("ok", False), built.get("error")
        else:
            ok = True
        if not ok:
            print(f"  dropped {case['id']} ({case['source']}): {(reason or '')[:160]}", flush=True)
        if ok:
            kept.append(case)
        if len(kept) >= limit:
            break
        if (i + 1) % 20 == 0:
            print(f"  verified {i + 1}, kept {len(kept)}", flush=True)
    return kept
