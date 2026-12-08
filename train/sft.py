"""`ddev ft-gpu train`: LoRA fine-tune, then merge to 16-bit safetensors.

Trains only on the answer tokens (the prompt is masked), with thinking off,
using the same chat template the served model will use.
"""

import json
import math
import os
import platform
import time

from .common import DATA, RUNS, load, mark_latest, now, read_jsonl, render, slug, text_tokenizer


def encode(processor, messages, max_len):
    """input_ids/labels for one conversation; None if it is too long."""
    tok = text_tokenizer(processor)
    prompt_text = render(processor, messages[:-1], add_generation_prompt=True)
    full_text = render(processor, messages, add_generation_prompt=False)
    if full_text.startswith(prompt_text):
        completion = full_text[len(prompt_text):]
    else:
        completion = messages[-1]["content"] + (tok.eos_token or "")
    prompt_ids = tok(prompt_text, add_special_tokens=False)["input_ids"]
    completion_ids = tok(completion, add_special_tokens=False)["input_ids"]
    ids = prompt_ids + completion_ids
    if len(ids) > max_len:
        return None
    return {
        "input_ids": ids,
        "attention_mask": [1] * len(ids),
        "labels": [-100] * len(prompt_ids) + completion_ids,
    }


def run(args):
    model_id = args.model or os.environ.get("FT_BASE_MODEL") or "Qwen/Qwen3.5-4B"
    train_rows = read_jsonl(DATA / "train.jsonl")
    val_rows = read_jsonl(DATA / "val.jsonl") if (DATA / "val.jsonl").is_file() else []
    if not train_rows:
        raise SystemExit("data/train.jsonl is empty: run `ddev ft data` first.")
    run_dir = RUNS / (args.run or f"train-{slug(model_id.split('/')[-1])}-{now()}")
    run_dir.mkdir(parents=True, exist_ok=True)
    print(f"Base model {model_id} → {run_dir}", flush=True)

    Fast, model, processor = load(model_id, args.max_seq_length, for_training=True)
    peft = dict(r=args.rank, lora_alpha=args.alpha, lora_dropout=0, bias="none", random_state=3407)
    if Fast.__name__ == "FastVisionModel":
        model = Fast.get_peft_model(model, finetune_vision_layers=False, finetune_language_layers=True,
                                    finetune_attention_modules=True, finetune_mlp_modules=True, **peft)
    else:
        model = Fast.get_peft_model(model, target_modules=["q_proj", "k_proj", "v_proj", "o_proj", "gate_proj", "up_proj", "down_proj"],
                                    use_gradient_checkpointing="unsloth", **peft)

    from datasets import Dataset
    from transformers import DataCollatorForSeq2Seq, Trainer, TrainingArguments

    def build(rows):
        encoded = [encode(processor, r["messages"], args.max_seq_length) for r in rows]
        kept = [e for e in encoded if e is not None]
        return Dataset.from_list(kept), len(rows) - len(kept)

    train_ds, dropped_train = build(train_rows)
    val_ds, dropped_val = build(val_rows) if val_rows else (None, 0)
    print(f"Examples: {len(train_ds)} train ({dropped_train} too long), {len(val_ds) if val_ds else 0} val", flush=True)

    tok = text_tokenizer(processor)
    if tok.pad_token is None:
        tok.pad_token = tok.eos_token
    # Warm up over the first 3% of optimizer steps. An int works on every transformers
    # version; newer ones dropped `warmup_ratio`.
    total_steps = math.ceil(len(train_ds) / args.grad_accum) * args.epochs
    warmup_steps = max(1, round(0.03 * total_steps))
    training_args = TrainingArguments(
        output_dir=str(run_dir / "checkpoints"),
        per_device_train_batch_size=1,
        per_device_eval_batch_size=1,
        gradient_accumulation_steps=args.grad_accum,
        num_train_epochs=args.epochs,
        learning_rate=args.lr,
        lr_scheduler_type="cosine",
        warmup_steps=warmup_steps,
        weight_decay=0.0,
        optim="adamw_8bit",
        bf16=True,
        logging_steps=5,
        eval_strategy="epoch" if val_ds is not None and len(val_ds) else "no",
        save_strategy="no",
        remove_unused_columns=False,
        report_to="none",
        seed=3407,
    )
    trainer = Trainer(
        model=model,
        args=training_args,
        train_dataset=train_ds,
        eval_dataset=val_ds if val_ds is not None and len(val_ds) else None,
        data_collator=DataCollatorForSeq2Seq(tok, padding=True, label_pad_token_id=-100, pad_to_multiple_of=8),
    )
    start = time.time()
    result = trainer.train()
    metrics = {"train_loss": result.training_loss, "train_seconds": round(time.time() - start)}
    if trainer.eval_dataset is not None:
        metrics.update(trainer.evaluate())

    print("Saving the LoRA adapter and the merged 16-bit model...", flush=True)
    model.save_pretrained(str(run_dir / "lora"))
    processor.save_pretrained(str(run_dir / "lora"))
    model.save_pretrained_merged(str(run_dir / "merged"), processor, save_method="merged_16bit")

    base_arch = _architectures(model_id)
    merged_arch = _architectures(str(run_dir / "merged"))
    info = {
        "base_model": model_id,
        "created": now(),
        "data": json.loads((DATA / "stats.json").read_text()) if (DATA / "stats.json").is_file() else None,
        "examples": {"train": len(train_ds), "val": len(val_ds) if val_ds else 0, "too_long": dropped_train + dropped_val},
        "hyperparameters": {"rank": args.rank, "alpha": args.alpha, "lr": args.lr, "epochs": args.epochs,
                            "grad_accum": args.grad_accum, "max_seq_length": args.max_seq_length},
        "metrics": metrics,
        "architectures": {"base": base_arch, "merged": merged_arch, "match": base_arch == merged_arch},
        "versions": _versions(),
    }
    (run_dir / "run.json").write_text(json.dumps(info, indent=2))
    mark_latest(run_dir)
    if base_arch != merged_arch:
        print(f"⚠ The merged model's architecture {merged_arch} differs from the base {base_arch}; "
              "Featherless may not serve it in the base model's class.", flush=True)
    print(f"✓ Trained {run_dir.name}: train loss {metrics['train_loss']:.4f}"
          + (f", eval loss {metrics['eval_loss']:.4f}" if "eval_loss" in metrics else ""), flush=True)


def _architectures(model_ref):
    from transformers import AutoConfig
    try:
        return list(getattr(AutoConfig.from_pretrained(model_ref, token=os.environ.get("HF_TOKEN") or None), "architectures", None) or [])
    except Exception as e:  # noqa: BLE001
        return [f"unknown: {e}"]


def _versions():
    out = {"python": platform.python_version()}
    for name in ("unsloth", "transformers", "torch", "peft", "datasets"):
        try:
            out[name] = __import__(name).__version__
        except Exception:  # noqa: BLE001
            out[name] = None
    return out
