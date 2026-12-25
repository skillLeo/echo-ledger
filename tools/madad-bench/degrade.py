"""Bad sound for layer 1, the same every run (fixed seeds, choices by clip id). Input sound/clean/..., output sound/<condition>/...
Conditions: phone (300-3400 Hz, 8 kHz G.711 mu-law), whatsapp (Opus 16 kbit/s voip), street and office (DEMAND noise, CC BY 4.0,
10 dB SNR), loss2 (Opus 16 kbit/s with 2% lost packets, decoder fills the gaps), overlap (a second voice at -6 dB from 25% of the line).
    python3 degrade.py [--only phone,whatsapp,...]"""
from __future__ import annotations
import argparse, hashlib, subprocess, tempfile, wave
from pathlib import Path
import numpy as np
from common import CLEAN_ONLY, SOUND, WORK, finished

CONDITIONS = ("phone", "whatsapp", "street", "office", "loss2", "overlap")
NOISE = {"street": WORK / "noise/STRAFFIC/ch01.wav", "office": WORK / "noise/OOFFICE/ch01.wav"}
SNR_DB, OVERLAP_DB = 10.0, -6.0


def seed(*parts: str) -> int:
    return int(hashlib.sha256("|".join(parts).encode()).hexdigest()[:8], 16)


def load(p: Path) -> np.ndarray:
    with wave.open(str(p)) as w:
        assert w.getframerate() == 16000 and w.getnchannels() == 1, p
        return np.frombuffer(w.readframes(w.getnframes()), dtype=np.int16).astype(np.float64)


def save(p: Path, x: np.ndarray) -> None:
    p.parent.mkdir(parents=True, exist_ok=True)
    peak = np.max(np.abs(x)) if len(x) else 0
    if peak > 32000:
        x = x * (32000 / peak)
    with wave.open(str(p), "wb") as w:
        w.setnchannels(1); w.setsampwidth(2); w.setframerate(16000)
        w.writeframes(x.astype(np.int16).tobytes())


def active_power(x: np.ndarray) -> float:
    frames = x[: len(x) // 160 * 160].reshape(-1, 160)
    e = (frames ** 2).mean(axis=1)
    keep = e[e > 0.05 * e.max()] if len(e) and e.max() > 0 else e
    return float(keep.mean()) if len(keep) else 1.0


def ff(*args: str) -> None:
    subprocess.run(["ffmpeg", "-y", "-v", "error", *args], check=True, stdin=subprocess.DEVNULL)


def phone(src: Path, dst: Path) -> None:
    with tempfile.TemporaryDirectory() as d:
        mid = Path(d) / "mulaw.wav"
        ff("-i", str(src), "-af", "highpass=f=300,lowpass=f=3400", "-ar", "8000", "-c:a", "pcm_mulaw", str(mid))
        dst.parent.mkdir(parents=True, exist_ok=True)
        ff("-i", str(mid), "-ar", "16000", "-c:a", "pcm_s16le", str(dst))


def whatsapp(src: Path, dst: Path) -> None:
    with tempfile.TemporaryDirectory() as d:
        mid = Path(d) / "voice.ogg"
        ff("-i", str(src), "-c:a", "libopus", "-b:a", "16k", "-application", "voip", "-ar", "16000", "-ac", "1", str(mid))
        dst.parent.mkdir(parents=True, exist_ok=True)
        ff("-i", str(mid), "-ar", "16000", "-ac", "1", "-c:a", "pcm_s16le", str(dst))


def loss2(src: Path, dst: Path) -> None:
    with tempfile.TemporaryDirectory() as d:
        mid, out = Path(d) / "voice.opus", Path(d) / "out.wav"
        subprocess.run(["opusenc", "--quiet", "--bitrate", "16", "--framesize", "20", str(src), str(mid)], check=True)
        subprocess.run(["opusdec", "--quiet", "--packet-loss", "2", "--rate", "16000", str(mid), str(out)], check=True)
        dst.parent.mkdir(parents=True, exist_ok=True)
        ff("-i", str(out), "-ar", "16000", "-ac", "1", "-c:a", "pcm_s16le", str(dst))


_noise_cache: dict[str, np.ndarray] = {}


def noisy(kind: str, src: Path, dst: Path, clip: str) -> None:
    if kind not in _noise_cache:
        _noise_cache[kind] = load(NOISE[kind])
    x, n = load(src), _noise_cache[kind]
    start = seed(kind, clip) % max(1, len(n) - len(x))
    seg = n[start: start + len(x)]
    gain = np.sqrt(active_power(x) / (10 ** (SNR_DB / 10)) / max(1e-9, float((seg ** 2).mean())))
    save(dst, x + gain * seg)


def overlap(src: Path, dst: Path, other: Path) -> None:
    x, y = load(src), load(other)
    at = len(x) // 4
    y = y[: max(0, len(x) - at)] if len(y) > len(x) - at else y
    gain = np.sqrt(active_power(x) / max(1e-9, active_power(y)) * 10 ** (OVERLAP_DB / 10))
    out = x.copy()
    out[at: at + len(y)] += gain * y
    save(dst, out)


def one(task: tuple) -> int:
    c, p, dst, other = task
    if dst.exists():
        return 0
    with finished(dst) as tmp:
        if c == "phone": phone(p, tmp)
        elif c == "whatsapp": whatsapp(p, tmp)
        elif c == "loss2": loss2(p, tmp)
        elif c in NOISE: noisy(c, p, tmp, p.stem)
        elif c == "overlap": overlap(p, tmp, other)
    return 1


def main() -> None:
    import json
    from concurrent.futures import ProcessPoolExecutor
    ap = argparse.ArgumentParser()
    ap.add_argument("--only", default=",".join(CONDITIONS))
    ap.add_argument("--workers", type=int, default=8)
    a = ap.parse_args()
    conds = a.only.split(",")
    clean = sorted(p for p in (SOUND / "clean").glob("*/*/*.wav") if not p.name.startswith("."))
    lang_of = {}
    for line in open(SOUND / "sentences.jsonl", encoding="utf-8"):
        r = json.loads(line); lang_of[r["id"]] = r["lang"]
    ids_by_lang: dict[str, list[str]] = {}
    for sid, lang in sorted(lang_of.items()):
        ids_by_lang.setdefault(lang, []).append(sid)
    voices_of = {}  # (family, lang) -> sorted voices
    for p in clean:
        voices_of.setdefault((p.parent.parent.name, lang_of[p.stem]), set()).add(p.parent.name)

    def interferer(family: str, voice: str, clip: str) -> Path:
        """Same family and language, another sentence, another voice when the family has one. Fixed by the sentence list,
        so new voice families never change an existing clip's second voice."""
        ids = ids_by_lang[lang_of[clip]]
        k = seed("overlap", clip, voice) % len(ids)
        other_id = ids[k] if ids[k] != clip else ids[(k + 1) % len(ids)]
        vs = sorted(voices_of[(family, lang_of[clip])])
        other_voice = next((v for v in vs if v != voice), voice)
        return SOUND / "clean" / family / other_voice / f"{other_id}.wav"
    tasks = []
    for p in clean:
        family, voice, clip = p.parent.parent.name, p.parent.name, p.stem
        for c in conds if (family, voice) not in CLEAN_ONLY else ():
            dst = SOUND / c / family / voice / f"{clip}.wav"
            other = None
            if c == "overlap":
                other = interferer(family, voice, clip)
                if not other.exists():        # this voice is still being made: its second speaker comes with the next call
                    continue
            if not dst.exists():
                tasks.append((c, p, dst, other))
    with ProcessPoolExecutor(max_workers=a.workers) as ex:
        made = sum(ex.map(one, tasks, chunksize=16))
    print(f"degrade: {made} new clips")


if __name__ == "__main__":
    main()
