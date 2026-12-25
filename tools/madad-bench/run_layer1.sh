#!/bin/zsh
# Layer 1, the whole chain: sentences -> computer voices -> bad sound -> local ear -> strict score -> compare with the last run.
# Computer voices find bugs; they never prove a claim. Needs MADAD_STARTER; MADAD_BENCH_WORK holds sound, runs and logs.
set -euo pipefail
HERE="${0:A:h}"
: "${MADAD_STARTER:?set MADAD_STARTER to the folder with key_facts.py, score.py, data/ and reading/}"
export MADAD_STARTER
export MADAD_BENCH_WORK="${MADAD_BENCH_WORK:-$HOME/madad-bench}"
W="$MADAD_BENCH_WORK"
PY="${MADAD_PYTHON:-$W/.venv/bin/python}"
export PYTHONDONTWRITEBYTECODE=1
STAMP="$(date '+%Y-%m-%d_%H%M')"
RUN="$W/runs/layer1-$STAMP"
mkdir -p "$W/logs"
LOG="$W/logs/layer1-$STAMP.log"
cd "$HERE"
{
  echo "start $(date '+%Y-%m-%d %H:%M:%S')"
  "$PY" build.py
  "$PY" speak.py espeak
  if command -v "${MADAD_PIPER:-piper}" >/dev/null 2>&1; then "$PY" speak.py piper --lang en; fi
  "$PY" degrade.py
  nice -n 10 "$PY" hear.py --engine whisper-large-v3-mlx --out "$RUN" ${=LAYER1_ARGS:-}
  "$PY" bench_score.py --json "$RUN/table.json" "$RUN/rows.jsonl" > "$RUN/table.md"
  PREV="$(ls -d "$W"/runs/layer1-* 2>/dev/null | grep -v "$STAMP" | tail -1 || true)"
  if [ -n "$PREV" ] && [ -f "$PREV/table.json" ]; then "$PY" compare.py "$PREV/table.json" "$RUN/table.json" || echo "DIFFERENT FROM $PREV"; fi
  echo "end $(date '+%Y-%m-%d %H:%M:%S')"
} >> "$LOG" 2>&1
