#!/usr/bin/env bash
# DDEV pre-start hook, on the host (see .ddev/config.finetune.yaml).
#
# The web container only gets .ddev/.env, not the host's environment. If RUNPOD_API is set
# on the host (a Coder secret, or `export RUNPOD_API=...` before `ddev start`/`ddev restart`),
# copy it into .ddev/.env, so the key always ends up in the one variable, RUNPOD_API, that
# `ddev ft` reads. Without it on the host, this does nothing: the installer's answer or a value
# in .ddev/.env or .env is used as it is.
#
# Never prints the key.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 0

value="${RUNPOD_API:-}"
[[ -n "$value" ]] || exit 0

file=.ddev/.env
current="$( { grep -E '^RUNPOD_API=' "$file" 2>/dev/null || true; } | tail -1 | cut -d= -f2- | tr -d "\"'")"
[[ "$current" == "$value" ]] && exit 0

touch "$file" && chmod 600 "$file"
tmp="$(mktemp)"
{ grep -vE '^RUNPOD_API=' "$file" || true; } > "$tmp"
printf 'RUNPOD_API="%s"\n' "$value" >> "$tmp"
cat "$tmp" > "$file" && rm -f "$tmp"
echo "RUNPOD_API: copied the host's value into .ddev/.env."
