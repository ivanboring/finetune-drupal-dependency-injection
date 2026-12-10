#!/usr/bin/env bash
# Host check for GPU training, run by OLI before DDEV starts. Never fails the
# install: without a GPU everything except `ddev ft-gpu` still works.
# On Debian/Ubuntu it offers to install the NVIDIA Container Toolkit.
set -uo pipefail

say()  { printf '%s\n' "$*"; }
warn() { printf '⚠ %s\n' "$*"; }

# Host hooks don't get the installer's answers as variables; read them from .ddev/.env.
answer() { { grep -E "^$1=" .ddev/.env 2>/dev/null || true; } | tail -1 | cut -d= -f2- | tr -d "\"' "; }
if [[ "$(answer FT_PURPOSE)" == "evaluate" ]]; then
  say "Evaluate install: the model runs on $(answer DI_LLM_PROVIDER), so this machine needs no GPU training setup."
  exit 0
fi
track="$(answer FT_TRACK)"
if [[ "$track" == "fireworks" ]]; then
  say "Fireworks track: training runs on Fireworks AI, so this machine needs no GPU."
  exit 0
fi

if ! command -v nvidia-smi >/dev/null 2>&1; then
  warn "No NVIDIA GPU driver found (nvidia-smi missing). Data generation and evals"
  warn "will work, but training (ddev ft-gpu) needs a machine with an NVIDIA GPU."
  exit 0
fi

driver="$(nvidia-smi --query-gpu=driver_version --format=csv,noheader 2>/dev/null | head -1)"
gpus="$(nvidia-smi --query-gpu=name,memory.total --format=csv,noheader 2>/dev/null | paste -sd ';' -)"
say "GPU(s): ${gpus:-unknown}; driver ${driver:-unknown}"
if [[ -n "$driver" ]] && [[ "$(printf '%s\n570.26\n' "$driver" | sort -V | head -1)" != "570.26" ]]; then
  warn "The trainer image needs NVIDIA driver 570.26 or newer; this host has ${driver}."
fi

install_trainer() {
  if [[ -f ddev-gpu/docker-compose.trainer.yaml && ! -f .ddev/docker-compose.trainer.yaml ]]; then
    mkdir -p .ddev && cp ddev-gpu/docker-compose.trainer.yaml .ddev/docker-compose.trainer.yaml
    say "✓ Added the GPU trainer service (.ddev/docker-compose.trainer.yaml); DDEV pulls its image on start."
  fi
}

if docker info --format '{{json .Runtimes}}' 2>/dev/null | grep -q nvidia; then
  say "✓ Docker has the NVIDIA runtime; GPU training is available."
  install_trainer
  exit 0
fi

warn "Docker cannot use the GPU yet: the NVIDIA Container Toolkit is missing."
install_cmds='curl -fsSL https://nvidia.github.io/libnvidia-container/gpgkey | sudo gpg --dearmor --yes -o /usr/share/keyrings/nvidia-container-toolkit-keyring.gpg
curl -fsSL https://nvidia.github.io/libnvidia-container/stable/deb/nvidia-container-toolkit.list | sed "s#deb https://#deb [signed-by=/usr/share/keyrings/nvidia-container-toolkit-keyring.gpg] https://#g" | sudo tee /etc/apt/sources.list.d/nvidia-container-toolkit.list >/dev/null
sudo apt-get update
sudo apt-get install -y nvidia-container-toolkit
sudo nvidia-ctk runtime configure --runtime=docker
sudo systemctl restart docker'

if ! command -v apt-get >/dev/null 2>&1; then
  warn "Install it with your package manager, then run 'sudo nvidia-ctk runtime configure --runtime=docker' and restart Docker:"
  warn "https://docs.nvidia.com/datacenter/cloud-native/container-toolkit/latest/install-guide.html"
  exit 0
fi

answer="n"
if { : </dev/tty; } 2>/dev/null; then
  say "These commands install it (sudo required; Docker restarts, which also restarts running containers):"
  say "$install_cmds"
  printf 'Install the NVIDIA Container Toolkit now? [y/N] '
  read -r answer </dev/tty || answer="n"
fi
if [[ "$answer" =~ ^[Yy]$ ]]; then
  if bash -euo pipefail -c "$install_cmds"; then
    say "✓ NVIDIA Container Toolkit installed."
    install_trainer
  else
    warn "Installing the toolkit failed; run the commands above by hand."
  fi
else
  say "Skipped. To enable GPU training later, run:"
  say "$install_cmds"
fi
exit 0
