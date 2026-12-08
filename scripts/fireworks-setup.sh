#!/usr/bin/env bash
# Install the Fireworks track's tools in the web container. Safe to re-run.
# setup.sh runs this when FT_TRACK=fireworks. By hand: `ddev ft-fw setup`.
#  - a virtualenv in .cache/fireworks-venv with the Fireworks training cookbook, and CPU-only
#    torch, transformers and peft for merging the adapter (pipeline/ stays stdlib-only);
#  - firectl in .cache/bin, for downloading the trained adapter.
set -euo pipefail
cd /var/www/html
VENV=.cache/fireworks-venv

echo "→ Creating the Fireworks Python environment in $VENV..."
python3 -m venv "$VENV"
"$VENV/bin/pip" install --quiet --upgrade pip
# CPU-only torch first, so nothing pulls the much larger CUDA build.
"$VENV/bin/pip" install --quiet torch --index-url https://download.pytorch.org/whl/cpu
"$VENV/bin/pip" install --quiet \
  "fireworks-ai[training]==1.2.31" "fireworks-training-cookbook==2026.11.5.1" \
  transformers peft accelerate huggingface_hub

if [[ "$(uname -m)" == "x86_64" ]]; then
  echo "→ Installing firectl in .cache/bin..."
  mkdir -p .cache/bin
  curl -fsSL https://storage.googleapis.com/fireworks-public/firectl/stable/linux-amd64.gz | gunzip > .cache/bin/firectl
  chmod +x .cache/bin/firectl
else
  echo "⚠ firectl is only published for x86_64; \`ddev ft-fw download\` won't work on $(uname -m)."
fi
echo "✓ Fireworks environment ready. Train with \`ddev ft-fw train\`."
