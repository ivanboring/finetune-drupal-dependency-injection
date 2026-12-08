"""The Fireworks track's steps. Each one records what it did in runs/<run>/run.json."""

import json
import os
import re
import subprocess
import sys
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT))
from pipeline import env  # noqa: E402
from train.common import DATA, RUNS, mark_latest, read_jsonl, resolve_run, slug  # noqa: E402

env.load()

FIRECTL = ROOT / ".cache" / "bin" / "firectl"


def _need(value, message):
    if not value:
        raise SystemExit(message)
    return value


def _account():
    return _need(os.environ.get("FIREWORKS_ACCOUNT_ID", "").strip(),
                 "No FIREWORKS_ACCOUNT_ID: set it in .ddev/.env (`ddev ft-fw firectl whoami` shows it).")


def _key():
    return _need(env.fireworks_key(), "No FIREWORKS_API_KEY: set it in .ddev/.env.")


def _info(run_dir):
    path = run_dir / "run.json"
    return json.loads(path.read_text()) if path.is_file() else {}


def _save_info(run_dir, info):
    (run_dir / "run.json").write_text(json.dumps(info, indent=2))


def _model_id(text):
    """Fireworks model ids: lowercase letters, digits and hyphens."""
    return re.sub(r"[^a-z0-9-]+", "-", text.lower()).strip("-")[:63].strip("-")


def train(args):
    base = env.base_model()
    fw_base = env.FIREWORKS_MODELS.get(base)
    if not fw_base:
        raise SystemExit(f"Fireworks can't fine-tune {base}. Set FT_BASE_MODEL in .ddev/.env to one of: "
                         + ", ".join(env.FIREWORKS_MODELS) + ".")
    os.environ["FIREWORKS_API_KEY"] = _key()  # the cookbook reads it from the environment
    account = _account()

    rows = {name: read_jsonl(DATA / f"{name}.jsonl") for name in ("train", "val") if (DATA / f"{name}.jsonl").is_file()}
    if not rows.get("train"):
        raise SystemExit("data/train.jsonl is missing or empty: run `ddev ft data` first.")
    stamp = time.strftime("%Y%m%d-%H%M%S")
    run_dir = RUNS / (args.run or f"fw-{slug(base.split('/')[-1])}-{stamp}")
    run_dir.mkdir(parents=True, exist_ok=True)

    # Fireworks wants chat rows only: drop the pipeline's id/source/type fields.
    export = run_dir / "data"
    export.mkdir(exist_ok=True)
    for name, items in rows.items():
        with (export / f"{name}.jsonl").open("w") as f:
            for row in items:
                f.write(json.dumps({"messages": row["messages"]}) + "\n")

    output_model = _model_id(f"drupal-di-{base.split('/')[-1]}-{stamp}")
    hyper = {"rank": args.rank, "alpha": args.alpha, "lr": args.lr, "epochs": args.epochs,
             "batch_size": args.batch_size, "max_seq_length": args.max_seq_length}
    info = {
        "base_model": base,
        "served_by": "fireworks",
        "fireworks": {"base_model": f"accounts/fireworks/models/{fw_base}",
                      "model": f"accounts/{account}/models/{output_model}", "status": "training"},
        "created": stamp,
        "data": json.loads((DATA / "stats.json").read_text()) if (DATA / "stats.json").is_file() else None,
        "examples": {name: len(items) for name, items in rows.items()},
        "hyperparameters": hyper,
    }
    _save_info(run_dir, info)
    print(f"Fine-tuning {base} on Fireworks ({fw_base}) → accounts/{account}/models/{output_model}", flush=True)
    print("This process drives the training: keep it running (use tmux) until it finishes.", flush=True)

    from training.recipes.sft_loop import Config, main as sft_main
    config = Config(
        log_path=str(run_dir / "fireworks-logs"),
        base_model=f"accounts/fireworks/models/{fw_base}",
        tokenizer_model=base,
        dataset=str(export / "train.jsonl"),
        evaluation_dataset=str(export / "val.jsonl") if rows.get("val") else None,
        output_model_id=output_model,
        epochs=args.epochs,
        learning_rate=args.lr,
        lora_rank=args.rank,
        lora_alpha=args.alpha,
        batch_size=args.batch_size,
        max_seq_len=args.max_seq_length,
    )
    start = time.time()
    sft_main(config)

    info["fireworks"]["status"] = "trained"
    info["metrics"] = {"train_seconds": round(time.time() - start)}
    _save_info(run_dir, info)
    mark_latest(run_dir)
    print(f"✓ Trained {run_dir.name}: {info['fireworks']['model']}\n"
          "  Next: `ddev ft-fw download`, then `ddev ft-fw merge`.", flush=True)


def _firectl(cmd, **kwargs):
    if not FIRECTL.is_file():
        raise SystemExit(f"{FIRECTL.relative_to(ROOT)} is missing: run `ddev ft-fw setup`.")
    # The key goes on the command line, never to the output.
    return subprocess.run([str(FIRECTL), "--api-key", _key(), "-a", _account(), *cmd], **kwargs)


def firectl_passthrough(rest):
    raise SystemExit(_firectl(rest).returncode)


def download(args):
    run_dir = resolve_run(args.run)
    info = _info(run_dir)
    model = _need(info.get("fireworks", {}).get("model"), f"{run_dir.name} isn't a Fireworks run.")
    target = run_dir / "lora"
    print(f"Downloading {model} → {target.relative_to(ROOT)}", flush=True)
    if _firectl(["model", "download", model.split("/")[-1], str(target), "--quiet"]).returncode:
        raise SystemExit("firectl couldn't download the model (see above).")
    configs = sorted(target.rglob("adapter_config.json"))
    if not configs:
        listing = "\n  ".join(str(p.relative_to(target)) for p in sorted(target.rglob("*")) if p.is_file())
        raise SystemExit(f"No adapter_config.json in the download. Files:\n  {listing or '(none)'}")
    info["fireworks"]["adapter"] = str(configs[0].parent.relative_to(run_dir))
    info["fireworks"]["status"] = "downloaded"
    _save_info(run_dir, info)
    print(f"✓ Adapter in {configs[0].parent.relative_to(ROOT)}. Next: `ddev ft-fw merge`.", flush=True)


def merge(args):
    run_dir = resolve_run(args.run)
    info = _info(run_dir)
    adapter = info.get("fireworks", {}).get("adapter")
    if not adapter:
        raise SystemExit(f"No downloaded adapter for {run_dir.name}: run `ddev ft-fw download` first.")
    base = info["base_model"]
    token = os.environ.get("HF_TOKEN") or None

    import torch
    from peft import PeftModel
    from transformers import AutoConfig, AutoModelForCausalLM, AutoTokenizer

    print(f"Merging {run_dir / adapter} into {base} on the CPU (bf16; needs RAM for the full model)...", flush=True)
    model = AutoModelForCausalLM.from_pretrained(base, dtype=torch.bfloat16, token=token)
    model = PeftModel.from_pretrained(model, str(run_dir / adapter)).merge_and_unload()
    merged = run_dir / "merged"
    model.save_pretrained(str(merged))
    AutoTokenizer.from_pretrained(base, token=token).save_pretrained(str(merged))

    base_arch = list(AutoConfig.from_pretrained(base, token=token).architectures or [])
    merged_arch = list(AutoConfig.from_pretrained(str(merged)).architectures or [])
    info["architectures"] = {"base": base_arch, "merged": merged_arch, "match": base_arch == merged_arch}
    info["fireworks"]["status"] = "merged"
    _save_info(run_dir, info)
    print(f"✓ Merged 16-bit model in {merged.relative_to(ROOT)}. Next: `ddev ft-fw push`.", flush=True)


def push(args):
    from train import push as hf_push
    hf_push.run(args)
