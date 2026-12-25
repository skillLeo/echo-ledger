#!/usr/bin/env bash
# Installs packages on a Linux runner: bash .github/scripts/apt-install.sh ffmpeg qpdf
# The packages' mirror hangs at times (once for 20 minutes, with nothing to stop it). So each try may load for 150 seconds
# only, and what it has loaded stays: the next one goes on from there. After three tries it gives up with a clear line.
set -euo pipefail

for try in 1 2 3; do
  if sudo timeout 150 sh -c 'apt-get update && apt-get install -y --download-only --no-install-recommends "$@"' apt "$@"; then
    sudo apt-get install -y --no-install-recommends "$@"
    exit 0
  fi
  echo "::warning::Try $try of 3: $* did not load in 150 seconds."
done
echo "::error::$* could not be loaded from the packages' mirror in three tries: run this job again."
exit 1
