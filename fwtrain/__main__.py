"""`ddev ft-fw <command>`: the Fireworks track (train on Fireworks, merge locally, push)."""

import argparse


def main(argv=None):
    parser = argparse.ArgumentParser(
        prog="ddev ft-fw",
        description="Fine-tune on Fireworks AI, then download, merge and push the model. "
                    "Run the steps in order: train, download, merge, push.")
    sub = parser.add_subparsers(dest="command", required=True)

    sub.add_parser("setup", help="install the Fireworks environment (setup runs this on the Fireworks track)")

    p = sub.add_parser("train", help="LoRA fine-tune FT_BASE_MODEL on Fireworks (keep this running until it ends)")
    p.add_argument("--run", help="run name (default: fw-<model>-<time>)")
    p.add_argument("--epochs", type=int, default=2)
    p.add_argument("--lr", type=float, default=2e-4)
    p.add_argument("--rank", type=int, default=16)
    p.add_argument("--alpha", type=int, default=32)
    p.add_argument("--batch-size", type=int, default=8)
    p.add_argument("--max-seq-length", type=int, default=8192)

    p = sub.add_parser("download", help="download a run's LoRA adapter from Fireworks")
    p.add_argument("--run", default="latest")

    p = sub.add_parser("merge", help="merge the adapter into the base model on the CPU (~16 GB RAM for 4B)")
    p.add_argument("--run", default="latest")

    p = sub.add_parser("push", help="upload the merged model to FT_HF_REPO (same as `ddev ft-gpu push`)")
    p.add_argument("--run", default="latest")
    p.add_argument("--repo")
    p.add_argument("--private", choices=["true", "false"])

    sub.add_parser("firectl", help="run firectl with your key and account, e.g. `ddev ft-fw firectl deployment list`",
                   add_help=False)

    args, rest = parser.parse_known_args(argv)
    if args.command == "firectl":
        from . import steps
        steps.firectl_passthrough(rest)
        return
    if rest:
        parser.error(f"unrecognized arguments: {' '.join(rest)}")
    if args.command == "setup":
        raise SystemExit("Run `ddev ft-fw setup`; the ddev command installs the environment.")
    from . import steps
    getattr(steps, args.command)(args)


if __name__ == "__main__":
    main()
