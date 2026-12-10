"""`ddev ft opencode`: write .opencode/opencode.json so `ddev opencode` talks to the model.

With a model endpoint from the installer (DI_LLM_BASE_URL, key in RUNPOD_API) the published
fine-tune runs there and is the default. Featherless stays available as a second provider.
The config names the keys' environment variables and never contains a key. Featherless models:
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

PUBLISHED = env.PUBLISHED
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
    config = featherless_config()
    if env.provider() == "endpoint" and env.llm_base_url():
        config["providers"]["drupal-di"] = {
            "name": "Drupal DI endpoint",
            "env": ["RUNPOD_API"],
            "package": "@opencode/ai/providers/openai-compatible",
            "settings": {"baseURL": env.llm_base_url()},
            "body": {"chat_template_kwargs": {"enable_thinking": False}},
            "models": {"drupal-di": model_entry(env.llm_model(), "Drupal DI (Qwen3.5-4B fine-tune)")},
        }
        config["model"] = "drupal-di/drupal-di"
    return config


def featherless_config():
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
    print(f"✓ Wrote {CONFIG.relative_to(ROOT)} (default model: {config['model']}). Start it with `ddev opencode`.")
    if "drupal-di" in config["providers"]:
        if not env.runpod_key() and env.llm_provider() != "local":
            print("  RUNPOD_API is not set, so OpenCode can't reach the model endpoint yet.")
    elif not env.featherless_key():
        print("  FEATHERLESS_API_KEY is not set in .ddev/.env, so OpenCode can't reach Featherless yet.")
