"""Score one model answer for one case. All checks are mechanical.

A refactor passes when:
  - the answer has a PHP file that php -l accepts and declares the same class,
  - PHPStan (phpstan-drupal) finds no \\Drupal calls left that should be injected,
  - PHPStan finds no errors that the original file did not already have,
  - Drupal can build the class (as a service, plugin or via the class resolver),
  - no method of the original class went missing.
A class that should be left alone passes only if it comes back unchanged.
"""

import re
from pathlib import Path

from . import extract, php

METHOD = re.compile(r"function\s+&?\s*(\w+)\s*\(")


def _normalize(code):
    lines = [line.rstrip() for line in code.replace("\r\n", "\n").split("\n")]
    return "\n".join(lines).strip()


def score(case, answer_text, workdir):
    """Check an answer. Writes the candidate files into workdir. Returns a result dict."""
    workdir = Path(workdir)
    workdir.mkdir(parents=True, exist_ok=True)
    result = {"passed": False, "failure": None, "checks": {}}
    checks = result["checks"]

    def fail(name, detail):
        checks[name] = False
        result["failure"] = f"{name}: {detail}"
        return result

    answer = extract.answer(answer_text)
    if answer["php"] is None:
        return fail("format", "no ```php block in the answer")
    candidate = workdir / Path(case["path"]).name
    candidate.write_text(answer["php"])
    services = None
    if answer["yaml"] is not None:
        services = workdir / Path(case["services_path"] or f"{case['module']}.services.yml").name
        services.write_text(answer["yaml"])

    ok, message = php.lint(candidate)
    checks["lint"] = ok
    if not ok:
        return fail("lint", message)

    if case["expect"] == "unchanged":
        same = _normalize(answer["php"]) == _normalize(case["code"])
        checks["unchanged"] = same
        if not same:
            return fail("unchanged", "changed a class whose \\Drupal calls must stay")
        result["passed"] = True
        return result

    if php.class_of(answer["php"]) != case["class"]:
        return fail("class", f"declares {php.class_of(answer['php'])}, expected {case['class']}")

    missing = set(METHOD.findall(case["code"])) - set(METHOD.findall(answer["php"]))
    checks["methods_kept"] = not missing
    if missing:
        return fail("methods_kept", "removed " + ", ".join(sorted(missing)))

    try:
        errors = php.phpstan([candidate]).get(str(candidate.resolve()), [])
    except RuntimeError as e:
        return fail("phpstan", str(e)[:500])
    left = [e for e in errors if e["identifier"] == php.DI_IDENTIFIER]
    checks["no_drupal_calls"] = not left
    baseline = list(case.get("baseline", []))
    new = []
    for e in errors:
        if e["identifier"] == php.DI_IDENTIFIER:
            continue
        key = [e["identifier"], e["message"]]
        if key in baseline:
            baseline.remove(key)
        else:
            new.append(e)
    checks["no_new_errors"] = not new
    if left:
        return fail("no_drupal_calls", f"{len(left)} \\Drupal call(s) still need injecting (line {left[0]['line']})")
    if new:
        e = new[0]
        return fail("no_new_errors", f"line {e['line']}: {e['message']}")

    built = php.instantiate(case["class"], candidate, services)
    checks["instantiate"] = bool(built.get("ok"))
    result["built_as"] = built.get("how")
    if not built.get("ok"):
        return fail("instantiate", (built.get("error") or "")[:500])

    result["passed"] = True
    return result
