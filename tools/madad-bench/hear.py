"""Runs one ear (engine) over layer-1 sound and writes rows in score.py's shape plus where each clip came from.
    python3 hear.py --engine whisper-large-v3-mlx --out runs/<name> [--conditions clean,phone,...] [--lang ar,ur,en] [--limit N]
Cloud engines join here when their test keys are in el-secret (run as: el-secret --env VAR=<name> -- python3 hear.py ...)."""
from __future__ import annotations
import argparse, json, os, platform, subprocess, time
from datetime import datetime, timezone
from pathlib import Path
from common import SOUND, WORK

MLX_REPO = "mlx-community/whisper-large-v3-mlx"


def tool_version(*cmd: str) -> str:
    try:
        return subprocess.run(cmd, capture_output=True, text=True, timeout=20).stdout.strip().splitlines()[0][:120]
    except Exception as e:  # noqa: BLE001
        return f"unknown ({type(e).__name__})"


class WhisperMlx:
    name = "whisper-large-v3-mlx"

    def __init__(self) -> None:
        import mlx_whisper  # noqa: F401
        from huggingface_hub import snapshot_download
        self.path = snapshot_download(MLX_REPO)
        self.settings = {"model": MLX_REPO, "revision": Path(self.path).name, "temperature": 0.0, "decoding": "greedy",
                         "condition_on_previous_text": False, "language": "set per clip", "fp16": True}

    def hear(self, wav: Path, lang: str) -> str:
        import mlx_whisper
        r = mlx_whisper.transcribe(str(wav), path_or_hf_repo=self.path, language=lang, temperature=0.0,
                                   condition_on_previous_text=False, fp16=True, verbose=None)
        return r["text"].strip()


ENGINES = {"whisper-large-v3-mlx": WhisperMlx}


def main() -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument("--engine", required=True, choices=sorted(ENGINES))
    ap.add_argument("--out", required=True)
    ap.add_argument("--conditions", default="clean,phone,whatsapp,street,office,loss2,overlap")
    ap.add_argument("--lang", default="ar,ur,en")
    ap.add_argument("--limit", type=int, default=0, help="at most this many clips per condition/voice (0 = all)")
    a = ap.parse_args()
    out = Path(a.out) if Path(a.out).is_absolute() else WORK / a.out
    out.mkdir(parents=True, exist_ok=True)
    truth = {}
    for line in open(SOUND / "sentences.jsonl", encoding="utf-8"):
        r = json.loads(line); truth[r["id"]] = r
    engine = ENGINES[a.engine]()
    langs, conds = a.lang.split(","), a.conditions.split(",")
    manifest = {"started": datetime.now(timezone.utc).isoformat(timespec="seconds"), "engine": engine.name, "settings": engine.settings,
                "conditions": conds, "langs": langs, "money_usd": 0.0, "machine": f"{platform.machine()} {platform.mac_ver()[0]}",
                "tools": {"ffmpeg": tool_version("ffmpeg", "-version"), "opusenc": tool_version("opusenc", "--version"),
                          "espeak-ng": tool_version("espeak-ng", "--version")},
                "sentences_sha": __import__("hashlib").sha256((SOUND / "sentences.jsonl").read_bytes()).hexdigest()[:16],
                "note": "computer voices: for finding bugs, never a claim"}
    done = 0
    with open(out / "rows.jsonl", "w", encoding="utf-8") as f:
        for c in conds:
            for voice_dir in sorted((SOUND / c).glob("*/*")):
                clips = [p for p in sorted(voice_dir.glob("*.wav")) if truth[p.stem]["lang"] in langs]
                for p in clips[: a.limit or None]:
                    t = truth[p.stem]
                    t0 = time.perf_counter()
                    heard = engine.hear(p, t["lang"])
                    ms = round((time.perf_counter() - t0) * 1000)
                    f.write(json.dumps({"engine": engine.name, "lang": t["lang"], "clip": p.stem, "set": t["set"], "condition": c,
                                        "family": voice_dir.parent.name, "voice": voice_dir.name, "truth": t["text"],
                                        "truth_facts": t["facts"], "heard": heard, "marked": [], "proc_ms": ms}, ensure_ascii=False) + "\n")
                    done += 1
    manifest["finished"] = datetime.now(timezone.utc).isoformat(timespec="seconds")
    manifest["clips"] = done
    (out / "manifest.json").write_text(json.dumps(manifest, indent=1, ensure_ascii=False), encoding="utf-8")
    print(f"{engine.name}: {done} clips -> {out}")


if __name__ == "__main__":
    main()
