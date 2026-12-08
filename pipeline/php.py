"""Run the PHP helpers (context, instantiate), php -l and PHPStan."""

import json
import re
import subprocess
from pathlib import Path

from .paths import ROOT

DI_IDENTIFIER = "globalDrupalDependencyInjection.useDependencyInjection"


def _last_json(text):
    for line in reversed(text.strip().splitlines()):
        line = line.strip()
        if line.startswith("{"):
            try:
                return json.loads(line)
            except json.JSONDecodeError:
                continue
    return None


def run_helper(script, *args, timeout=300):
    """Run php/<script> and return its JSON result."""
    try:
        proc = subprocess.run(
            ["php", str(ROOT / "php" / script), *args],
            capture_output=True, text=True, timeout=timeout, cwd=ROOT,
        )
    except subprocess.TimeoutExpired:
        return {"ok": False, "error": f"{script} timed out after {timeout}s"}
    result = _last_json(proc.stdout)
    if result is None:
        tail = (proc.stderr or proc.stdout).strip()[-1500:]
        return {"ok": False, "error": f"{script} gave no result (exit {proc.returncode}): {tail}"}
    return result


def context(class_name, file):
    return run_helper("context.php", f"--class={class_name}", f"--file={file}")


def instantiate(class_name, file, services=None):
    args = [f"--class={class_name}", f"--file={file}"]
    if services:
        args.append(f"--services={services}")
    return run_helper("instantiate.php", *args)


def lint(file):
    proc = subprocess.run(["php", "-l", str(file)], capture_output=True, text=True)
    message = (proc.stdout + proc.stderr).strip().splitlines()
    return proc.returncode == 0, (message[0] if message else "")


def phpstan(paths, timeout=600):
    """Analyse files; return {absolute path: [{line, identifier, message}]} or raise."""
    proc = subprocess.run(
        [str(ROOT / "vendor" / "bin" / "phpstan"), "analyse", "-c", str(ROOT / "config" / "phpstan.neon"),
         "--error-format=json", "--no-progress", "--memory-limit=-1", *map(str, paths)],
        capture_output=True, text=True, timeout=timeout, cwd=ROOT,
    )
    try:
        data = json.loads(proc.stdout)
    except json.JSONDecodeError:
        raise RuntimeError(f"PHPStan failed (exit {proc.returncode}): {(proc.stderr or proc.stdout)[-2000:]}")
    result = {str(Path(p).resolve()): [] for p in paths}
    for path, entry in data.get("files", {}).items():
        result.setdefault(str(Path(path).resolve()), []).extend(
            {"line": m.get("line"), "identifier": m.get("identifier") or "", "message": m["message"]}
            for m in entry.get("messages", [])
        )
    if data.get("errors"):
        result["_general"] = [{"line": None, "identifier": "phpstan.general", "message": e} for e in data["errors"]]
    return result


def class_of(code):
    """Fully qualified name of the first class/interface/trait/enum in PHP code."""
    ns = re.search(r"^\s*namespace\s+([^;\s]+)\s*;", code, re.M)
    cls = re.search(r"^\s*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)", code, re.M)
    if not cls:
        return None
    return f"{ns.group(1)}\\{cls.group(1)}" if ns else cls.group(1)
