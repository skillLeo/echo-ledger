"""Writes sound/sentences.jsonl and checks the starter reader against every hand-written truth.
A reader that misreads the truth would hide facts from the count, so every mismatch is listed."""
from common import SOUND, sentences, facts_of, LANGS
import json, collections

SOUND.mkdir(parents=True, exist_ok=True)
rows = sentences()
with open(SOUND / "sentences.jsonl", "w", encoding="utf-8") as f:
    for r in rows:
        f.write(json.dumps(r, ensure_ascii=False) + "\n")
count = collections.Counter()
bad = []
for r in rows:
    count[(r["lang"], r["set"], "sentences")] += 1
    count[(r["lang"], r["set"], "facts")] += len(r["facts"])
    got = facts_of(r["text"], r["lang"])
    if got != r["facts"]:
        bad.append((r["id"], r["text"], r["facts"], got))
for lang in LANGS:
    for s in ("reading", "pairs"):
        print(f"{lang} {s:8} sentences {count[(lang, s, 'sentences')]:4}  key facts {count[(lang, s, 'facts')]:4}")
print(f"reader differs from the hand truth in {len(bad)} sentences")
for b in bad:
    print("  ", b[0], b[1], "| hand:", b[2], "| reader:", b[3])
