"""Shared helpers for the GPU steps (run inside the trainer container)."""

import json
import os
import sys
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
RUNS = ROOT / "runs"
DATA = ROOT / "data"

# The pipeline package is plain Python; reuse its prompt builder and settings.
sys.path.insert(0, str(ROOT))
from pipeline import env, prompt  # noqa: E402

env.load()


def slug(text):
    return "".join(c if c.isalnum() or c in "-." else "_" for c in text)


def resolve_run(name):
    """A run directory from a name, 'latest', or a path."""
    if name in (None, "", "latest"):
        latest = RUNS / "latest"
        if not latest.exists():
            raise SystemExit("No trained run yet: run `ddev ft-gpu train` first.")
        return latest.resolve()
    path = Path(name)
    if not path.is_absolute():
        path = RUNS / name
    if not path.is_dir():
        raise SystemExit(f"Run not found: {path}")
    return path


def mark_latest(run_dir):
    latest = RUNS / "latest"
    if latest.is_symlink() or latest.exists():
        latest.unlink()
    latest.symlink_to(run_dir.name)


def read_jsonl(path):
    with open(path) as f:
        return [json.loads(line) for line in f if line.strip()]


def is_vision_model(model_id):
    """Qwen3.5 / Gemma 4 checkpoints carry a vision tower; load them with
    FastVisionModel so the saved model keeps the base architecture (that is
    what Featherless matches on)."""
    from transformers import AutoConfig
    config = AutoConfig.from_pretrained(model_id, token=os.environ.get("HF_TOKEN") or None)
    return getattr(config, "vision_config", None) is not None


def load(model_id, max_seq_length, for_training):
    """Load a model + tokenizer/processor with Unsloth in 16-bit."""
    if is_vision_model(model_id):
        from unsloth import FastVisionModel as Fast
    else:
        from unsloth import FastLanguageModel as Fast
    model, processor = Fast.from_pretrained(
        model_name=model_id,
        max_seq_length=max_seq_length,
        load_in_4bit=False,  # Unsloth advises against QLoRA for Qwen3.5.
        load_in_16bit=True,
        full_finetuning=False,
        token=os.environ.get("HF_TOKEN") or None,
    )
    if not for_training:
        Fast.for_inference(model)
    return Fast, model, processor


def text_tokenizer(processor):
    return getattr(processor, "tokenizer", processor)


def render(processor, messages, add_generation_prompt):
    """Apply the model's chat template, thinking off, to text-only messages."""
    tok = text_tokenizer(processor)
    kwargs = {"tokenize": False, "add_generation_prompt": add_generation_prompt, "enable_thinking": False}
    if getattr(tok, "chat_template", None):
        return tok.apply_chat_template(messages, **kwargs)
    as_parts = [{"role": m["role"], "content": [{"type": "text", "text": m["content"]}]} for m in messages]
    return processor.apply_chat_template(as_parts, **kwargs)


def now():
    return time.strftime("%Y%m%d-%H%M%S")
