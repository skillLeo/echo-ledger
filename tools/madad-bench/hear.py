"""Runs one ear (engine) over layer-1 sound and writes rows in score.py's shape plus where each clip came from.
    python3 hear.py --engine whisper-large-v3-mlx --out runs/<name> [--conditions clean,phone,...] [--lang ar,ur,en] [--limit N]
Cloud engines join here when their test keys are in el-secret (run as: el-secret --env VAR=<name> -- python3 hear.py ...)."""
from __future__ import annotations
import argparse, hashlib, json, platform, subprocess, time, wave
from datetime import datetime, timezone
from pathlib import Path
from common import CLEAN_ONLY, SOUND, WORK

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
        import numpy as np
        with wave.open(str(wav)) as w:
            sound = np.frombuffer(w.readframes(w.getnframes()), dtype=np.int16).astype(np.float32) / 32768.0
        r = mlx_whisper.transcribe(sound, path_or_hf_repo=self.path, language=lang, temperature=0.0,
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
    ap.add_argument("--minutes", type=float, default=0, help="stop after this time (0 = never); the same command goes on later. Exit code 3 = not finished yet")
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
                "sentences_sha": hashlib.sha256((SOUND / "sentences.jsonl").read_bytes()).hexdigest()[:16],
                "note": "computer voices: for finding bugs, never a claim"}
    rows_file = out / "rows.jsonl"
    have = set()
    if rows_file.exists():   # a stopped run goes on; a half last line is cut off first
        lines = rows_file.read_text(encoding="utf-8").splitlines(keepends=True)
        if lines and not lines[-1].endswith("\n"):
            lines.pop()
            rows_file.write_text("".join(lines), encoding="utf-8")
        for x in lines:
            r = json.loads(x)
            have.add((r["condition"], r["family"], r["voice"], r["clip"]))
        manifest["continued_from_clips"] = len(have)
    done = len(have)
    save = lambda: (out / "manifest.json").write_text(json.dumps(manifest, indent=1, ensure_ascii=False), encoding="utf-8")
    save()   # also a run that is stopped says what it was
    stop_at = time.monotonic() + a.minutes * 60 if a.minutes else float("inf")
    with open(rows_file, "a", encoding="utf-8", buffering=1) as f:
        for c in conds:
            for voice_dir in sorted((SOUND / c).glob("*/*")):
                family, voice = voice_dir.parent.name, voice_dir.name
                if c != "clean" and (family, voice) in CLEAN_ONLY:
                    continue
                clips = [p for p in sorted(voice_dir.glob("*.wav")) if not p.name.startswith(".") and truth[p.stem]["lang"] in langs]
                for p in clips[: a.limit or None]:
                    if (c, family, voice, p.stem) in have:
                        continue
                    if time.monotonic() > stop_at:
                        print(f"{engine.name}: {done} clips so far -> {out}")
                        raise SystemExit(3)
                    t = truth[p.stem]
                    t0 = time.perf_counter()
                    heard = engine.hear(p, t["lang"])
                    ms = round((time.perf_counter() - t0) * 1000)
                    f.write(json.dumps({"engine": engine.name, "lang": t["lang"], "clip": p.stem, "set": t["set"], "condition": c,
                                        "family": family, "voice": voice, "truth": t["text"], "truth_facts": t["facts"], "heard": heard,
                                        "marked": [], "proc_ms": ms}, ensure_ascii=False) + "\n")
                    done += 1
    manifest["finished"] = datetime.now(timezone.utc).isoformat(timespec="seconds")
    manifest["clips"] = done
    save()
    print(f"{engine.name}: {done} clips -> {out}")


if __name__ == "__main__":
    main()
