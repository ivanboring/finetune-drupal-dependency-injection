"""`ddev ft-gpu generate`: answer the eval set with a trained run's merged model.

Writes runs/<run>/generations.jsonl; `ddev ft eval --run <run>` then scores it
in the web container, with the same checks used for Featherless models.
"""

import json
import time

from .common import DATA, load, prompt, read_jsonl, render, resolve_run, text_tokenizer


def run(args):
    run_dir = resolve_run(args.run)
    cases = read_jsonl(DATA / "eval.jsonl")
    if args.limit:
        cases = cases[: args.limit]
    out_path = run_dir / "generations.jsonl"
    done = {json.loads(line)["id"] for line in out_path.open()} if out_path.is_file() and not args.restart else set()
    todo = [c for c in cases if c["id"] not in done]
    print(f"{len(todo)} eval cases to answer with {run_dir.name} ({len(done)} already done)", flush=True)
    if not todo:
        return

    _, model, processor = load(str(run_dir / "merged"), args.max_seq_length, for_training=False)
    tok = text_tokenizer(processor)
    tok.padding_side = "left"
    if tok.pad_token is None:
        tok.pad_token = tok.eos_token

    with out_path.open("a") as out:
        for start in range(0, len(todo), args.batch_size):
            batch = todo[start:start + args.batch_size]
            texts = [render(processor, prompt.messages(c, args.variant), add_generation_prompt=True) for c in batch]
            inputs = tok(texts, return_tensors="pt", padding=True, add_special_tokens=False).to(model.device)
            began = time.time()
            output = model.generate(**inputs, max_new_tokens=args.max_new_tokens, do_sample=False,
                                    pad_token_id=tok.pad_token_id)
            seconds = round((time.time() - began) / len(batch), 1)
            for case, row in zip(batch, output):
                answer = tok.decode(row[inputs["input_ids"].shape[1]:], skip_special_tokens=True)
                out.write(json.dumps({"id": case["id"], "text": answer, "seconds": seconds}) + "\n")
            out.flush()
            print(f"  {min(start + args.batch_size, len(todo))}/{len(todo)}", flush=True)
    print(f"✓ Wrote {out_path}. Score it with: ddev ft eval --run {run_dir.name}", flush=True)
