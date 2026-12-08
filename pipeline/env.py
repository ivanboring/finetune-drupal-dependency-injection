"""Settings from the environment, .ddev/.env (OLI answers) and .env."""

import os

from .paths import ROOT

DEFAULT_BASE_MODEL = "Qwen/Qwen3.5-4B"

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
    """Fill os.environ from .ddev/.env and .env without overriding real env vars."""
    for path in (ROOT / ".ddev" / ".env", ROOT / ".env"):
        for key, value in _parse(path).items():
            os.environ.setdefault(key, value)


def featherless_key():
    return os.environ.get("FEATHERLESS_API_KEY") or os.environ.get("FEATHERLESS") or ""


def fireworks_key():
    return os.environ.get("FIREWORKS_API_KEY") or ""


def track():
    """Where training runs: "gpu" (local NVIDIA GPU) or "fireworks" (Fireworks AI)."""
    return (os.environ.get("FT_TRACK") or "gpu").strip().lower()


def base_model():
    return os.environ.get("FT_BASE_MODEL") or DEFAULT_BASE_MODEL
