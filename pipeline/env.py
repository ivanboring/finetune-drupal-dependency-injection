"""Settings from the environment, .ddev/.env (OLI answers) and .env."""

import os

from .paths import ROOT

DEFAULT_BASE_MODEL = "Qwen/Qwen3.5-4B"
# The fine-tune this project publishes; the default model for `ft eval` and `ft refactor`.
PUBLISHED = "ivanboring/drupal-di-qwen3.5-4b"

# Base models Fireworks can fine-tune (Hugging Face id -> Fireworks id). Qwen3.5 isn't one.
FIREWORKS_MODELS = {
    "Qwen/Qwen3-4B-Instruct-2507": "qwen3-4b-instruct-2507",
    "Qwen/Qwen3-4B": "qwen3-4b",
    "Qwen/Qwen3-8B": "qwen3-8b",
}


def _parse(path):
    values = {}
    if not path.is_file():
        return values
    for line in path.read_text().splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, value = line.split("=", 1)
        key = key.removeprefix("export ").strip()
        value = value.strip()
        if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
            value = value[1:-1]
        values[key] = value
    return values


def load():
    """Fill os.environ from .ddev/.env and .env without overriding values that are set.

    An empty value counts as unset, so a question left blank in the installer (written
    as KEY="" to .ddev/.env, which DDEV also exports) can be filled from .env.
    """
    for path in (ROOT / ".ddev" / ".env", ROOT / ".env"):
        for key, value in _parse(path).items():
            if value and not os.environ.get(key):
                os.environ[key] = value
            else:
                os.environ.setdefault(key, value)


def featherless_key():
    return os.environ.get("FEATHERLESS_API_KEY") or os.environ.get("FEATHERLESS") or ""


def fireworks_key():
    return os.environ.get("FIREWORKS_API_KEY") or ""


def runpod_key():
    """The RunPod API key. Always RUNPOD_API: from the installer, .ddev/.env, .env, or the host
    environment (a Coder secret or a shell export, copied in by scripts/runpod-env.sh)."""
    return os.environ.get("RUNPOD_API") or ""


def runpod_endpoint():
    """The RunPod endpoint's OpenAI-compatible base URL (RUNPOD_ENDPOINT). The installer offers
    FreelyGive's endpoint as the default answer; there is no fallback in code."""
    return (os.environ.get("RUNPOD_ENDPOINT") or "").strip()


def purpose():
    """What this install is for: "finetune" (the default) or "evaluate" (test an existing model)."""
    return (os.environ.get("FT_PURPOSE") or "finetune").strip().lower()


def provider():
    """Where `ft eval` and `ft refactor` send requests by default: "featherless" or "runpod"."""
    return (os.environ.get("FT_PROVIDER") or "featherless").strip().lower()


def default_model(provider_name):
    """The model to test when none is given: the published fine-tune, under the provider's name for it."""
    if provider_name == "runpod":
        return os.environ.get("FT_RUNPOD_MODEL") or PUBLISHED
    return PUBLISHED


def track():
    """Where training runs: "gpu" (local NVIDIA GPU) or "fireworks" (Fireworks AI)."""
    return (os.environ.get("FT_TRACK") or "gpu").strip().lower()


def base_model():
    return os.environ.get("FT_BASE_MODEL") or DEFAULT_BASE_MODEL
