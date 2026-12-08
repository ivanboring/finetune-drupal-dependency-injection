"""`ddev ft opencode`: write .opencode/opencode.json so `ddev opencode` talks to Featherless.

The config names the key's environment variable (FEATHERLESS_API_KEY, from .ddev/.env)
and never contains the key itself. Models offered:
  drupal-di-4b   the published fine-tune (the default)
  finetune       FT_HF_REPO, your own pushed fine-tune, if set
  base           FT_BASE_MODEL, to compare against

The fine-tunes were trained with thinking off, so every request sends
chat_template_kwargs.enable_thinking = false, as `ddev ft eval` does.
"""

import json
import os

from . import env
from .featherless import API
from .paths import ROOT

PUBLISHED = "ivanboring/drupal-di-qwen3.5-4b"
CONFIG = ROOT / ".opencode" / "opencode.json"


def model_entry(model_id, name):
    return {
        "modelID": model_id,
        "name": name,
        "capabilities": {"tools": True, "input": ["text"], "output": ["text"]},
        # Training saw up to 8k tokens; OpenCode's own system prompt and tools add more.
        "limit": {"context": 32768, "output": 8192},
    }


def build():
    models = {"drupal-di-4b": model_entry(PUBLISHED, "Drupal DI (Qwen3.5-4B fine-tune)")}
    repo = os.environ.get("FT_HF_REPO", "").strip()
    if repo and repo != PUBLISHED:
        models["finetune"] = model_entry(repo, f"Your fine-tune ({repo})")
    base = env.base_model()
    models["base"] = model_entry(base, f"Base model ({base})")
    return {
        "$schema": "https://opencode.ai/config.json",
        "model": "featherless/drupal-di-4b",
        "providers": {
            "featherless": {
                "name": "Featherless",
                "env": ["FEATHERLESS_API_KEY"],
                "package": "@opencode/ai/providers/openai-compatible",
                "settings": {"baseURL": API},
                "body": {"chat_template_kwargs": {"enable_thinking": False}},
                "models": models,
            }
        },
    }


def run(_args):
    config = build()
    CONFIG.parent.mkdir(parents=True, exist_ok=True)
    CONFIG.write_text(json.dumps(config, indent=2) + "\n")
    models = ", ".join(config["providers"]["featherless"]["models"])
    print(f"✓ Wrote {CONFIG.relative_to(ROOT)} (Featherless models: {models}). Start it with `ddev opencode`.")
    if not env.featherless_key():
        print("  FEATHERLESS_API_KEY is not set in .ddev/.env, so OpenCode can't reach Featherless yet.")
