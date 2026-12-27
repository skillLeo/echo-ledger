"""How many words and numbers of a call stand there as they were said: counted by tools/madad-bench/counting.py, as in every table of the bench.

    python3 words.py < rows.jsonl      one JSON object a line (facts may be null: then the reader finds them): {"lang", "truth", "facts": [[kind, value, unit, words]], "heard", "marked": [[from, to]]}
                                       one a line back: {"words", "wrong_words", "facts": [[kind, verdict]]}

MADAD_STARTER is the folder with key_facts.py, as for the bench."""
import json
import sys
from pathlib import Path

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "madad-bench"))
from bench_score import place_of, said_facts  # noqa: E402
from common import key_facts  # noqa: E402
from counting import count  # noqa: E402

for line in sys.stdin:
    row = json.loads(line)
    truth, lang = row["truth"], row["lang"]
    facts = row["facts"] if row["facts"] is not None else [[fact.kind, fact.value, fact.unit, None] for fact in key_facts.read(truth, lang)]
    # The reader finds most of what was said. Where a script says the words itself, they are the place, and the same words again stand behind it.
    said = said_facts({"truth": truth, "lang": lang, "truth_facts": [fact[:3] for fact in facts if not fact[3]]})
    behind = {}
    for kind, value, unit, words in facts:
        if words:
            at = place_of(words, truth, behind.get(words, 0))
            behind[words] = at + len(words)
            said.append(key_facts.Fact(kind, value, unit, words, at, at + len(words)))
    done = count(truth, row["heard"], [fact for fact in sorted(said, key=lambda fact: fact.start) if not fact.soft], [tuple(place) for place in row["marked"]], lang, names=True)
    # A name that stands there and that nobody said has no fact behind it.
    kind = lambda f: f.said.kind if f.said else f.shown.kind if f.shown else "name"  # noqa: E731
    print(json.dumps({"words": done.words, "wrong_words": done.wrong_words, "facts": [[kind(f), f.verdict] for f in done.facts]}))
