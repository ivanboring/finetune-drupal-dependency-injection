"""Turn PHP class files into cases: code, prompt facts, expected outcome, baseline errors."""

import hashlib
import json
from pathlib import Path

from . import php
from .paths import CACHE, ROOT


def _module_root(file):
    """The directory holding <module>.info.yml above a file, and the module name."""
    for parent in Path(file).resolve().parents:
        infos = list(parent.glob("*.info.yml"))
        if infos:
            return parent, infos[0].name.removesuffix(".info.yml")
    raise ValueError(f"{file} is not inside a Drupal module")


def entry_text(services_file, ids):
    """The original text of a class's services.yml entries, under `services:`."""
    out, inside = [], False
    for line in Path(services_file).read_text().splitlines(keepends=True):
        if line.startswith("  ") and not line.startswith("   ") and ":" in line and line.strip()[0] not in "-#":
            inside = line.strip().split(":", 1)[0].strip("'\"") in ids
        elif line[:1] not in ("", " ", "\n", "#"):
            inside = False
        if inside:
            out.append(line)
    while out and not out[-1].strip():
        out.pop()
    return "services:\n" + "".join(out)


def _cached_context(class_name, file, code):
    helper = (Path(__file__).resolve().parent.parent / "php" / "context.php").read_bytes()
    key = hashlib.sha256(f"{class_name}\n{code}".encode() + helper).hexdigest()[:24]
    path = CACHE / "context" / f"{key}.json"
    if path.is_file():
        return json.loads(path.read_text())
    ctx = php.context(class_name, file)
    if ctx.get("ok"):
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(json.dumps(ctx))
    return ctx


def load(file):
    """Build a case dict for one class file."""
    file = Path(file).resolve()
    code = file.read_text()
    class_name = php.class_of(code)
    if not class_name:
        raise ValueError(f"No class found in {file}")
    module_dir, module = _module_root(file)
    ctx = _cached_context(class_name, file, code)
    if not ctx.get("ok"):
        raise RuntimeError(f"Context failed for {class_name}: {ctx.get('error')}")
    services_file = module_dir / f"{module}.services.yml"
    is_service = bool(ctx.get("service_ids"))
    injectable = [c for c in ctx["calls"] if c["injectable"]]
    return {
        "id": f"{module}/{file.stem}",
        "class": class_name,
        "module": module,
        "file": str(file),
        "path": f"{module}/{file.relative_to(module_dir)}",
        "code": code,
        "services_path": f"{module}/{services_file.name}" if is_service else None,
        "services_yml": entry_text(services_file, ctx["service_ids"]) if is_service and services_file.is_file() else None,
        "context": ctx,
        "type": ctx["type"],
        "expect": "refactor" if injectable else "unchanged",
    }


def with_baselines(cases):
    """Add each case's PHPStan errors (minus the \\Drupal ones) as its baseline."""
    results = php.phpstan([c["file"] for c in cases])
    for case in cases:
        errors = results.get(str(Path(case["file"]).resolve()), [])
        case["baseline"] = sorted(
            [e["identifier"], e["message"]] for e in errors if e["identifier"] != php.DI_IDENTIFIER
        )
    return cases


def smoke_cases():
    """Every class in the smoke module that calls \\Drupal::."""
    module = ROOT / "smoke" / "module" / "ft_smoke"
    files = sorted(p for p in module.rglob("*.php") if "\\Drupal::" in p.read_text())
    return with_baselines([load(f) for f in files])
