#!/usr/bin/env bash
# Set up the pipeline inside the DDEV web container. Safe to re-run.
# OLI runs this as a `ddev_started` hook. By hand: `ddev exec bash scripts/setup.sh`.
set -euo pipefail
cd /var/www/html

echo "→ Installing PHP dependencies (Drupal ${FT_DRUPAL_VERSION:-11.4}, phpstan-drupal, drush)..."
composer install --no-interaction --no-progress

echo "→ Installing the SQLite check site and the smoke-test module..."
python3 -m pipeline setup

if [[ "${FT_TRACK:-gpu}" == "fireworks" ]]; then
  bash scripts/fireworks-setup.sh
fi

echo "→ Pointing OpenCode at the models on Featherless..."
python3 -m pipeline opencode
