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

A, D, L, V = "answer.rs", "deals.rs", "lines.rs", "value.rs"

# What it protects, the file, the code, and the code without the protection. "[[ ]]" marks the condition when more code is
# needed to find the place. Code with `out(N)` takes the place of the whole piece.
ALL = [
    # their yes
    ("every word of the answer is known", A, "[[known.all(all)]] && (named", "true"),
    ("a question mark is no yes", A, "[[text.contains(['?', '؟'])]] || said.asks", "false"),
    ("a question without its mark is no yes", A, "said.asks(&all, &Known::new(&said, &[List::Yes, List::Filler]))", "false"),
    ("an answer that is cut off is no yes", A, "[[ends_open]] { return false", "false"),
    ("there is a yes in the answer", A, "[[!has_yes]] ||", "false"),
    ("no reading of the answer says something else", A, "readings(&said).into_iter().any(is_other)", "false"),
    ("what only sounds like a yes is none", A, "Said::new(text, Some(lang)).sounds_like_yes()", "false"),
    ("a filler behind the yes is a doubt", A, "let mut begin = 0;", "let mut begin = 0; if crate::out(N) { known.add(fillers.clone()); }"),
    ("a yes to one of several points is none", A, "named == 0 || named == self.points.len()", "true"),
    ("the ears have finished with the answer", A, "[[is_open(line)]] { return Verdict::Wait; }", "false"),
    ("two ears heard the yes", A, "fact.ears.is_some_and(|ears| ears >= 2)", "true"),
    ("the line of the yes is clear", A, "[[line.state != State::Clear]] || (answers", "false"),
    ("a yes fact is there", A, "answers.peek().is_none()", "false"),
    ("the second ear agrees", A, "!ear.agrees || ear.text.is_some()", "false"),
    # what comes right behind it
    ("something unclear behind a yes takes it back", A, "[[is_unclear]] { return true; }", "false"),
    ("a but behind a yes takes it back", A, "again.speaks_against(&against)", "false"),
    ("a no behind a yes takes it back", A, "if [[is_no]] ||", "false"),
    ("a question behind a yes takes it back", A, "|| [[asks]] ||", "false"),
    ("what is behind a yes is read in every language", A, "for lang in [[readings(&said)]]", "vec![said.lang]"),
    ("a new number behind a yes takes it back", A, "is_new(&fact) && !self.says_again(&fact)", "false"),
    ("what they say behind the yes counts", D, "asked.takes_back(text, line, yes.is_some())", "false"),
    ("a yes waits while they still speak", D, "open |= is_open(line)", "open |= is_open(line) && !crate::out(N)"),
    ("four seconds, not more", D, "line.start_ms > last.saturating_add(TAIL_MS)", "false"),
    ("later than that only three lines count", D, "count >= TAIL_LINES", "false"),
    ("within that time every line counts", D, "if [[is_later]] && (", "true"),
    ("words around a yes by hand can take it back", D, "self.tail(&self.asked(round), None, from_ms, tap_ms)", "Heard::Yes { line_id: String::new(), open: false, until_ms: tap_ms }"),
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
    ("'yes, some 5,000' is no yes", A, "of_fact.iter().any(|at| said.is_rough(at, is_day(worth)))", "false"),
    ("nothing that the engine calls rough is read back", V, "!fact.soft && fact.range.is_none() && fact.two_meanings.is_empty()", "true"),
    ("a price per month is read with its month", V, "worth.per.as_ref().map_or(fact.per.is_none(), has_per)", "true"),
    ("our reading still says the values", D, "self.asked(&closed.round).reading(line).is_some()", "true"),
    # lines and facts
    ("an older record changes nothing", L, "known.rev > line.rev", "false"),
    ("a line that went never comes back", L, "self.gone.iter().any(|gone| gone == id)", "false"),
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
    ("a deal goes with its value", D, "offered.point == k && self.stands(offered)", "offered.point == k"),
    ("a new value ends the agreement", D, "[[(0..self.points.len()).any(|k| self.offer(k).is_some())]] => {", "false"),
    ("another open point: not agreed yet", D, "[[is_open]] { Event::BothYesInPart }", "false"),
    ("what was said before the agreement is history", D, "after.is_none_or(|after| *at_ms > after)", "true"),
    ("the green card leaves with the agreement", D, "[[self.state != State::Agreed]] { self.take_card", "false"),
    ("the agreed value is no offer", D, "deal.is_none_or(|deal| !same(deal, &offered.value))", "true"),
    ("the same deal is not sent twice", D, "whole == self.sent", "false"),
    # a relay that begins in the middle of a call
    ("a version never goes down", D, "point.version += 1;", "point.version = if crate::out(N) { 1 } else { point.version + 1 };"),
    ("only a number of ours names a point", D, "(1..=HIGHEST).contains(n)", "true"),
    ("a version that nobody can reach is none", D, "known.version <= HIGHEST", "true"),
    ("its own word that comes back changes nothing", D, "if [[is_ours]] {", "false"),
    ("the same word twice changes nothing", D, "return is_later;", "return is_later || crate::out(N);"),
    ("no more points than that", D, "self.known.len() >= MOST_KNOWN", "false"),
    ("no longer ids than that", D, "id.chars().count() > LONGEST_ID", "false"),
    ("no longer names than that", D, "names.iter().any(|name| name.chars().count() > LONGEST_NAME)", "false"),
    ("without a file there is nothing to go on from", D, "if [[self.file_id.is_none()]] { return out; } let mut is_new", "false"),
    ("a topic of the call is known by its name", D, "[[is_same_topic(&point.topic, &known.topic)]]", "point.topic.id == known.topic.id"),
    ("what was said before is history", D, ".max(point.known_ms)", ".max(point.known_ms.filter(|_| !crate::out(N)))"),
    ("a yes that was given without the relay ends its read back", D, ".is_some_and(|round| [[round.frozen.iter().any(is_known)]])", "false"),
    ("a point that is not known here is not shown", D, "[[offer.is_none() && self.is_known(k)]] { continue; }", "false"),
    ("a new yes makes the point one of ours", D, "self.known.retain(|known| known.id != point.id)", "if !crate::out(N) { self.known.retain(|known| known.id != point.id) }"),
    ("the server does not keep an older value than the app has", D, "&& !self.outdated.contains(&known.id)", ""),
    ("what was agreed here is out of date once the app has a newer one", D, "if [[!std::mem::take(&mut point.made).is_empty()]] { self.outdated", "!std::mem::take(&mut point.made).is_empty() && !crate::out(N)"),
    ("a new yes counts more than what the app had", D, "[[!point.made.is_empty()]] { point.version += 1; self.known.remove(j);", "false"),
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
            old = list(pattern(inner).finditer(piece))[-1 if code.endswith("]]") else 0].group(0)
            new = piece.replace(old, f"(if crate::out({n}) {{ {without} }} else {{ {old} }})", 1)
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
    order = ["cases", "answers", "calls", "goes_on", "story", "madad_agreed", "mixed"]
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
