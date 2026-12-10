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
    """The key for the model endpoint. Always RUNPOD_API, whichever server it is for: from the
    installer, .ddev/.env, .env, or the host (a Coder secret or a shell export, copied in by
    scripts/runpod-env.sh). Empty for a local server without auth."""
    return os.environ.get("RUNPOD_API") or ""


def purpose():
    """What this install is for: "finetune" (the default) or "evaluate" (test an existing model)."""
    return (os.environ.get("FT_PURPOSE") or "finetune").strip().lower()


def llm_provider():
    """DI_LLM_PROVIDER from the installer: runpod-fg, runpod-own, local, openai-compatible or
    featherless. Only the installer's defaults and llm_base_url() depend on it."""
    return (os.environ.get("DI_LLM_PROVIDER") or "").strip().lower()


def llm_base_url():
    """The model endpoint's OpenAI-compatible base URL (DI_LLM_BASE_URL, ending in /v1).

    The installer offers FreelyGive's endpoint as the default answer; there is no fallback
    to it in code. For runpod-own the URL is built from RUNPOD_ENDPOINT_ID, and local falls
    back to a vLLM on the host.
    """
    url = (os.environ.get("DI_LLM_BASE_URL") or "").strip().rstrip("/")
    if url:
        return url
    endpoint_id = (os.environ.get("RUNPOD_ENDPOINT_ID") or "").strip()
    if llm_provider() == "runpod-own" and endpoint_id:
        return f"https://api.runpod.ai/v2/{endpoint_id}/openai/v1"
    if llm_provider() == "local":
        return "http://host.docker.internal:8000/v1"
    return ""


def llm_model():
    """The name the endpoint serves the fine-tune under (DI_LLM_MODEL)."""
    return (os.environ.get("DI_LLM_MODEL") or "").strip() or "drupal-di"


def llm_timeout():
    """Seconds to wait for one answer from the endpoint (DI_LLM_TIMEOUT). A cold start takes up
    to about 4 minutes."""
    try:
        return int(os.environ.get("DI_LLM_TIMEOUT") or 300)
    except ValueError:
        return 300


def provider():
    """Where `ft eval` and `ft refactor` send requests by default: "endpoint" (DI_LLM_BASE_URL)
    when the installer chose one, else "featherless"."""
    return "featherless" if llm_provider() in ("", "featherless") else "endpoint"


def default_model(provider_name):
    """The model to test when none is given: the published fine-tune, under the provider's name for it."""
    if provider_name == "endpoint":
        return llm_model()
    return PUBLISHED


def eval_base_url():
    """An OpenAI-compatible endpoint serving the base model for `ft eval --base` (DI_EVAL_BASE_URL,
    FreelyGive's by default). Empty: the base model runs on Featherless."""
    return (os.environ.get("DI_EVAL_BASE_URL") or "").strip().rstrip("/")


def eval_model():
    """The name DI_EVAL_BASE_URL serves the base model under (DI_EVAL_MODEL)."""
    return (os.environ.get("DI_EVAL_MODEL") or "").strip() or base_model()


def track():
    """Where training runs: "gpu" (local NVIDIA GPU) or "fireworks" (Fireworks AI)."""
    return (os.environ.get("FT_TRACK") or "gpu").strip().lower()


def base_model():
    return os.environ.get("FT_BASE_MODEL") or DEFAULT_BASE_MODEL
