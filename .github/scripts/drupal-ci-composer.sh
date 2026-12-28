#!/usr/bin/env bash
# Wrap Composer on Drupal.org CI so the expanded host can install patched
# libraries before the first dependency resolution.
set -euo pipefail

real="${AGENCY_REAL_COMPOSER:?Set AGENCY_REAL_COMPOSER to the unwrapped Composer binary}"
cmd="${1:-}"
if [[ "$cmd" == "install" || "$cmd" == "update" ]]; then
  bash "$(dirname "$0")/prepare-drupal-ci-host.sh" --from-composer-json
fi
exec "$real" "$@"
