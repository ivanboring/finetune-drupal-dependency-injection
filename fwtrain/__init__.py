"""Fireworks track: fine-tune on Fireworks AI instead of a local GPU.

Runs in its own virtualenv (.cache/fireworks-venv, made by scripts/fireworks-setup.sh)
inside the web container, through `ddev ft-fw`. Unlike pipeline/, it uses pip packages:
the Fireworks training cookbook, and CPU-only torch, transformers and peft for merging.
Import those inside functions, so `ddev ft-fw help` works before the venv exists.
"""
