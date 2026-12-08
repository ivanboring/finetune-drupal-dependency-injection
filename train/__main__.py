"""GPU steps: `ddev ft-gpu <command>` runs `python -m train <command>` in the trainer container."""

import argparse


def main(argv=None):
    parser = argparse.ArgumentParser(prog="ddev ft-gpu")
    sub = parser.add_subparsers(dest="command", required=True)

    p = sub.add_parser("train", help="LoRA fine-tune and merge")
    p.add_argument("--model", help="Hugging Face id (default: FT_BASE_MODEL)")
    p.add_argument("--run", help="run name (default: train-<model>-<time>)")
    p.add_argument("--epochs", type=float, default=2)
    p.add_argument("--lr", type=float, default=2e-4)
    p.add_argument("--rank", type=int, default=16)
    p.add_argument("--alpha", type=int, default=32)
    p.add_argument("--grad-accum", type=int, default=8)
    p.add_argument("--max-seq-length", type=int, default=8192)

    p = sub.add_parser("generate", help="answer the eval set with a trained run")
    p.add_argument("--run", default="latest")
    p.add_argument("--variant", default="context", choices=["bare", "context"])
    p.add_argument("--batch-size", type=int, default=4)
    p.add_argument("--max-new-tokens", type=int, default=6000)
    p.add_argument("--max-seq-length", type=int, default=16384)
    p.add_argument("--limit", type=int, default=0)
    p.add_argument("--restart", action="store_true", help="discard earlier generations")

    p = sub.add_parser("push", help="upload the merged model to Hugging Face")
    p.add_argument("--run", default="latest")
    p.add_argument("--repo", help="default: FT_HF_REPO")
    p.add_argument("--private", choices=["true", "false"], help="default: FT_HF_PRIVATE")

    args = parser.parse_args(argv)
    if args.command == "train":
        from . import sft
        sft.run(args)
    elif args.command == "generate":
        from . import gen
        gen.run(args)
    elif args.command == "push":
        from . import push
        push.run(args)


if __name__ == "__main__":
    main()
