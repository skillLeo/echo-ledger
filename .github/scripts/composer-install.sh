#!/usr/bin/env bash
# Installs the web's Composer packages on a Linux runner, from the folder that holds composer.json.
# GitHub refuses a download at times when many machines ask at once (HTTP 429), and one refused package stops the whole
# install. What has been loaded stays in Composer's cache: the next try asks only for the rest.
set -euo pipefail

for try in 1 2 3; do
  if timeout 240 composer install --no-interaction --no-progress --prefer-dist; then
    exit 0
  fi
  echo "::warning::Try $try of 3: the Composer packages were not installed."
  if [ "$try" -lt 3 ]; then sleep $((try * 30)); fi
done
echo "::error::The Composer packages could not be installed in three tries: the reason is above."
exit 1
