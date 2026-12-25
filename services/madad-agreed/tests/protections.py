#!/usr/bin/env python3
"""Takes out every protection once and checks that a test fails each time.

    python3 tests/protections.py <empty folder for the copy>

The crate is copied. In the copy each protection becomes `if out(n) { without } else { with }`, so it is compiled only once;
the tests then run once for each number, until one falls. Without a number everything must pass. The calls in mixed order
are fewer here, and nobody measures the time.
"""
import os
import re
import shutil
import subprocess
import sys

A, D, F, L, V = "answer.rs", "deals.rs", "forms.rs", "lines.rs", "value.rs"

# What it protects, the file, the code, and the code without the protection. "[[ ]]" marks the condition when more code is
# needed to find the place. Code with `out(N)` takes the place of the whole piece.
ALL = [
    # their yes
    ("every word of the answer is known", F, "is_begun |= walk.is_begun;", "is_begun |= walk.is_begun; if crate::out(N) { at[i + 1].extend(from.iter().copied()); }"),
    ("a question mark is no yes", A, "[[is_marked(&line.shown.text)]] || !(read.is_yes()", "false"),
    ("'five thousand, correct' asks", F, "Kind::Opens => [[self.is_plain]]", "true"),
    ("there is a yes in the answer", F, "any(|way| [[way.has_yes]] &&", "true"),
    ("'send me the contract' is no yes yet", F, "[[!way.has_next]] && way.is_whole(self.points)", "true"),
    ("a filler behind the yes is a doubt", F, "Kind::First => [[self.is_first]]", "true"),
    ("'yes, bhai agrees' is somebody else's", F, "Kind::ThenStop => [[said.has_pause(to)]]", "true"),
    ("'my brother agreed' is somebody else's", F, "Kind::Alone => [[said.has_pause(from) && said.has_pause(to)]]", "true"),
    ("a yes to one of several points is none", F, "self.named.is_none_or(|named| named == all)", "true"),
    ("one price of two points names neither", F, "if [[points.count_ones() == 1]]", "true"),
    ("a value for another point is no yes", F, "points == Some(0)", "false"),
    ("a value beside another point is no yes", F, "!(self.alone && self.value && self.topic)", "true"),
    ("the ears have finished with the answer", A, "[[is_open(line)]] { return Verdict::Wait; }", "false"),
    ("two ears heard the yes", A, "fact.ears.is_some_and(|ears| ears >= 2)", "true"),
    ("the line of the yes is clear", A, "end])) || [[line.state != State::Clear]]", "false"),
    ("the line of the yes has a sound", A, "!line.end_ms.is_some_and(|end| has_sound([line.start_ms, end]))", "false"),
    ("the yes has a sound", A, "fact.sound.is_some_and(has_sound)", "true"),
    ("a yes fact is there", A, "answers.is_empty()", "false"),
    ("the second ear agrees", A, "Some((false, None)) => [[false]]", "true"),
    ("the second ear heard no other words", A, "is_marked(text) || !(other.is_yes() || other.is_open())", "false"),
    # what comes right behind it
    ("something unclear behind a yes takes it back", A, "[[is_unclear]] { return true; }", "false"),
    ("the line behind a yes adds nothing", A, "!adds_nothing && (is_spoken || !read.is_begun)", "false"),
    ("a question behind a yes takes it back", A, "[[(read.has_next() || !is_marked(text))]];", "true"),
    ("half a sentence may still be harmless", A, "is_spoken || !read.is_begun", "true"),
    ("words that may still change say nothing", A, "line.shown.stable.filter(|_| !is_spoken)", "None"),
    ("what they say behind the yes counts", D, "asked.takes_back(line, yes.is_some())", "false"),
    ("a yes waits while they still speak", D, "open |= is_open(line)", "open |= is_open(line) && !crate::out(N)"),
    ("four seconds, not more", D, "line.start_ms > last.saturating_add(TAIL_MS)", "false"),
    ("later than that only three lines count", D, "count >= TAIL_LINES", "false"),
    ("within that time every line counts", D, "if [[is_later]] && (", "true"),
    ("words around a yes by hand can take it back", D, "self.tail(&asked, None, from_ms, tap_ms)", "Heard::Yes { line_id: String::new(), open: false, until_ms: tap_ms }"),
    # what comes later
    ("'I take that back' counts at any time", D, "[[takes_all_back(line)]] ||", "false"),
    ("a plain no counts for a while", D, "&& [[is_no(line)]] &&", "false"),
    ("a no long after it is about something else", D, "line.start_ms <= begin.saturating_add(NO_MS)", "true"),
    ("a no that answers our user is about his question", D, "!answers()", "true"),
    ("a yes that was taken back before the ears had finished", D, "self.lines.from(begin).any(|line| self.is_undone(&theirs, line))", "false"),
    # our tap
    ("a tap waits for the lines before it", D, "[[is_open(line)]] { return Some(Heard::Wait); }", "false"),
    ("a tap waits for a number that is an open question", D, "Numbers::Asked => return Some(Heard::Wait)", "Numbers::Asked if crate::out(N) => {} Numbers::Asked => return Some(Heard::Wait)"),
    ("a tap does not stand on another number", D, "Numbers::Other => return Some(Heard::No)", "Numbers::Other if crate::out(N) => {} Numbers::Other => return Some(Heard::No)"),
    ("nor does a yes by hand", D, "&& let Some(doubt) = self.doubts_tap(round, &asked, *ms)", "&& let Some(doubt) = self.doubts_tap(round, &asked, *ms).filter(|_| !crate::out(N))"),
    ("a value around a tap counts when it comes late", D, "!self.is_contradicted(closed, offered)", "true"),
    # our reading
    ("our next question must be about the points", A, "self.tags(&said).all(0..said.words.len())", "true"),
    ("the reading ends with the points", A, "!(last.marked || said.asks(&last.words, &known))", "true"),
    ("each value of the reading has its own words", A, "!used[*k]", "true"),
    ("no other number in the reading", A, "(0..used.len()).any(is_other)", "false"),
    ("no 'too much', no 'if' and no 'maybe' in the reading", A, "said.speaks_against(&[List::Rejected, List::Condition, List::Maybe])", "false"),
    ("no 'not' in the reading", A, "line.facts.iter().any(is_not) || has_not()", "false"),
    ("a not in doubt is no reading", A, ".filter(turns) .any(|fact| fact.state != State::Clear)", ".filter(turns) .any(|fact| fact.state != State::Clear && !crate::out(N))"),
    ("the ears have settled the reading", A, "[[line.state == State::Clear || line.facts.iter().any(|fact| fact.state == State::Clear)]]; (is_settled", "true"),
    ("words are read with their topic", A, "said.places(word).iter().any(inside)", "true"),
    ("not included is not included", A, "!not.iter().any(|n| n.start < hit.end && hit.start < n.end)", "true"),
    ("'included for a year' is more than included", V, "Known::new(&said, &[*list, List::WithYes]).all(0..said.words.len())", "true"),
    ("'about 5,000' is no reading", A, "said.is_rough(&said.words_at(at.clone()), is_day(worth))", "false"),
    ("nothing that the engine calls rough is read back", V, "!fact.soft && fact.range.is_none() && fact.two_meanings.is_empty()", "true"),
    ("a price per month is read with its month", V, "worth.per.as_ref().map_or_else(is_once, has_per)", "true"),
    ("a price every month is another one than a price once", V, "said.per.is_none() || said.per == stands.per", "true"),
    ("the file still has the price", D, "offer.is_some_and(|offer| is_equal(&offer.value, &offered.value))", "offer.is_some()"),
    ("our reading still says the values", D, "self.asked(&closed.round).reading(line).is_some()", "true"),
    # lines and facts
    ("an older record changes nothing", L, "known.rev > line.rev", "false"),
    ("a line that went never comes back", L, "self.gone.contains(&line.id)", "false"),
    ("an echo is nobody's word", L, "line.echo", "false"),
    ("one microphone for everybody is nobody's word", L, "line.side == Side::Both", "false"),
    ("a value in a line that still moves is none", L, "line.state == State::Moving", "false"),
    ("a value beside a not in doubt is none", L, ".any(|f| f.state != State::Clear)", ".any(|f| f.state != State::Clear && !crate::out(N))"),
    ("the fact still says the value", V, "[[fact.state != State::Clear]] { return false; }", "false"),
    ("the line still says the value", V, "of_fact(fact).is_some_and(|said| core_same(&said, &wanted))", "true"),
    ("the line is of the side that said it", D, "line.side == said.side", "true"),
    # files, topics, commands
    ("what the checks said for the old file is dropped", D, "[[pick != self.pick]] { return out; } for one", "false"),
    ("what the old file knew is dropped", D, "pick != self.pick || self.file_id.is_none()", "false"),
    ("another file takes everything away", D, "[[old.is_some()]] {", "false"),
    ("two topics of the file are never one", D, "is_of_call(&point.topic)", "true"),
    ("two topics of the call are never one", D, "!is_of_call(topic)", "true"),
    ("a question is no offer", D, "if [[said.asked]] { self.said.remove", "false"),
    ("without a file nothing is read back", D, "[[self.file_id.is_none()]] { return vec!", "false"),
    ("I said it counts only in a read back", D, "[[self.state == State::ReadingBack]]) {", "true"),
    ("they said yes counts only without the second ear", D, "self.open.as_ref().filter(|_| [[!self.ear2]])", "true"),
    ("what our user took out stays out", D, ".max(point.removed_ms)", ".max(point.removed_ms.filter(|_| !crate::out(N)))"),
    # the deal
    ("a frozen value is still the last one", D, "!round.frozen.iter().all(|offered| self.is_current(offered))", "false"),
    ("our reading is still there", D, "(State::WaitingThem, None) => return Some(Event::PointChanged)", "(State::WaitingThem, None) if !crate::out(N) => return Some(Event::PointChanged)"),
    ("our line has ended before their yes", D, "line.start_ms >= quiet_from", "true"),
    ("only their first answer counts", D, "Verdict::Unclear if is_answer => is_their_turn = false", "Verdict::Unclear if is_answer => is_their_turn = crate::out(N)"),
    ("while our user speaks nothing is a yes", D, "[[is_open(line)]] { return Heard::Wait; }", "false"),
    ("another answer ends the read back", D, "Verdict::No => return Heard::No", "Verdict::No if crate::out(N) => {} Verdict::No => return Heard::No"),
    ("an agreement is looked at again when a line changes", D, "!(closed.round.begin_ms..=closed.until_ms).contains(&start_ms)", "true"),
    ("a deal goes with its value", D, "offered.point == k && [[self.stands(offered)]] &&", "true"),
    ("a new value ends the agreement", D, "[[(0..self.points.len()).any(|k| self.offer(k).is_some())]] => {", "false"),
    ("another open point: not agreed yet", D, "[[is_open]] { Event::BothYesInPart }", "false"),
    ("what was said before the agreement is history", D, "after.is_none_or(|after| *at_ms > after)", "true"),
    ("the green card leaves with the agreement", D, "[[self.state != State::Agreed]] { self.take_card", "false"),
    ("the agreed value is no offer", D, "deal.is_none_or(|deal| !same(deal, &offered.value))", "true"),
    ("the same deal is not sent twice", D, "item == self.sent", "false"),
    ("only an agreement has a date", D, ".filter(|_| self.state == State::Agreed); Agreed", ".filter(|_| self.state == State::Agreed || crate::out(N)); Agreed"),
]

# Another check holds it too, so no test falls when only this one is out: every "not included" of the table has a "not".
HELD_TWICE = {"not included is not included"}

OUT = """
/// The protection that is taken out in this run.
pub(crate) fn out(n: usize) -> bool {
    static OUT: std::sync::OnceLock<usize> = std::sync::OnceLock::new();
    *OUT.get_or_init(|| std::env::var("OUT").ok().and_then(|n| n.parse().ok()).unwrap_or(0)) == n
}
"""


def pattern(code):
    """The code with any white space between its words, as the formatter leaves it."""
    parts = re.findall(r"\w+|[^\w\s]", code)
    return re.compile(r"[\s,]*".join(re.escape(part) for part in parts))


def patch(folder):
    for n, (name, file, code, without) in enumerate(ALL, 1):
        path = os.path.join(folder, "src", file)
        text = open(path, encoding="utf-8").read()
        inner = code[code.index("[[") + 2 : code.index("]]")] if "[[" in code else code
        found = list(pattern(code.replace("[[", "").replace("]]", "")).finditer(text))
        if len(found) != 1:
            sys.exit(f"{name}: stands {len(found)} times in {file}")
        piece = found[0].group(0)
        if "out(N)" in without:
            new = without.replace("out(N)", f"out({n})")
        else:
            old = list(pattern(inner).finditer(piece))[-1 if code.endswith("]]") else 0]
            new = f"{piece[: old.start()]}(if crate::out({n}) {{ {without} }} else {{ {old.group(0)} }}){piece[old.end() :]}"
        text = text[: found[0].start()] + new + text[found[0].end() :]
        open(path, "w", encoding="utf-8").write(text)
    with open(os.path.join(folder, "src", "lib.rs"), "a", encoding="utf-8") as lib:
        lib.write(OUT)


def main():
    here = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
    copy = sys.argv[1]
    for crate in ("madad-agreed", "madad-core", "madad-record"):
        shutil.copytree(os.path.join(os.path.dirname(here), crate), os.path.join(copy, crate), ignore=shutil.ignore_patterns("target"))
    folder = os.path.join(copy, "madad-agreed")
    patch(folder)
    mixed = os.path.join(folder, "tests", "mixed.rs")
    text = open(mixed, encoding="utf-8").read()
    if "CALLS: u64 = 10_000" not in text:
        sys.exit("tests/mixed.rs has another number of calls")
    open(mixed, "w", encoding="utf-8").write(text.replace("CALLS: u64 = 10_000", "CALLS: u64 = 2_000"))
    built = subprocess.run(["cargo", "test", "--offline", "--tests", "--no-run", "-j", "2"], cwd=folder, capture_output=True, text=True)
    if built.returncode:
        sys.exit(built.stderr)
    tests = re.findall(r"\((\S+/deps/\S+)\)", built.stderr)
    # The short tests first: most protections fall there.
    order = ["cases", "answers", "calls", "story", "madad_agreed", "mixed"]
    tests.sort(key=lambda path: next(k for k, name in enumerate(order) if name in os.path.basename(path)))
    stays = []
    for n in range(0, len(ALL) + 1):
        failed = ""
        for test in tests:
            run = subprocess.run([test, "--skip", "one_step"], cwd=folder, capture_output=True, text=True, env={**os.environ, "OUT": str(n)})
            if run.returncode:
                failed = ", ".join(re.findall(r"^test (\S+) \.\.\. FAILED", run.stdout, re.M)) or "it stopped"
                break
        name = ALL[n - 1][0] if n else "nothing taken out"
        print(f"{n:3} {name}: {failed or 'every test passes'}", flush=True)
        if n == 0 and failed:
            sys.exit("The tests fail with every protection in place, so this run would prove nothing.")
        if n and not failed and name not in HELD_TWICE:
            stays.append(name)
    print(f"{len(ALL)} protections, {len(stays)} without a test, {len(HELD_TWICE)} held twice")
    sys.exit(1 if stays else 0)


if __name__ == "__main__":
    main()
