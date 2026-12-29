// What the runs of the real call window mean. Nothing here touches a computer, so verdict.test.mjs tries every case.

/** The numbers that are typed: all of five digits, so half a one is seen. */
export const FIRST = 10_000;

/**
 * What arrived in the other program's text field, against what was typed. `times[i]` is when number FIRST + i was typed.
 * A number is missing when it isn't there whole; anything that is no typed number is `strange`.
 */
export function arrived(text, times) {
  const words = text.split(/\s+/).filter(Boolean);
  const typed = (word) => /^\d{5}$/.test(word) && Number(word) >= FIRST && Number(word) < FIRST + times.length;
  const there = new Set(words.filter(typed).map(Number));
  const missing = times.map((at, i) => ({ number: FIRST + i, at })).filter(({ number }) => !there.has(number));
  const strange = words.filter((word) => !typed(word));
  const whole = words.filter(typed).map(Number);
  return { typed: times.length, missing, strange, inOrder: whole.every((n, i) => i === 0 || n > whole[i - 1]) };
}

/** The app's own test prints how long after the start of the recording its window was open. */
export const OPEN = /call window: open (\d+) ms after the recording started/;

/** The moments of a run that count, from its lines (`{ at, text }`): null when the window never opened. */
export function moments(lines) {
  const open = lines.find((line) => OPEN.test(line.text));
  if (!open) return null;
  return { recording: open.at - Number(open.text.match(OPEN)[1]), open: open.at, end: lines.at(-1).at };
}

const ok = (lines) => lines.some((line) => /smoke test: ok/.test(line.text));
/** The app's own words about what went wrong. */
const problem = ({ code, lines }) => lines.findLast((line) => /failed/.test(line.text))?.text ?? `it ended with ${code} and said nothing`;

const passed = (words) => ({ result: "passed", words });
const failed = (words) => ({ result: "FAILED", words });
/** Red as well: a test that measured nothing must not look like one that passed. */
const unmeasured = (words) => ({ result: "not measured", words });

/** The app's own test, whatever happened around it. Null: it passed. */
export function app(run) {
  if (run.code === 0 && ok(run.lines)) return null;
  return failed(problem(run));
}

/**
 * On a Mac the app's own test presses into its window once, and a press gives a window the keyboard, as it should: what is typed
 * in that moment belongs there. The app says from when to when (smoke.rs); one longer than two seconds is no such moment.
 */
const PRESSED = /a press in the window had the keyboard from (\d+) to (\d+)$/;
/** Every moment our window had the keyboard (smoke/keyboard.rs). It says where a lost number went, and never excuses one. */
const HAD = /the call window had the keyboard at (\[.*\])$/;
const went = (run, during, before) => {
  const [spans] = run.lines.flatMap(({ text }) => { const [, all] = text.match(HAD) ?? []; return all ? [JSON.parse(all)] : []; });
  if (!spans) return "";
  const ours = during.filter(({ at }) => spans.some(([from, to]) => at >= from - 50 && before(at) <= to)).length;
  return `; our window had the keyboard at ${ours} of them`;
};

/** Window test 13: somebody types in another program while the window opens. `typing` is what the typist wrote down. */
/**
 * Somebody types for a minute while no app of ours runs. "passed": this machine loses nothing by itself, so what gets lost beside our
 * window needs another reason. Anything else says nothing about our window, and that the machine disturbs the typing test.
 */
export function alone({ text, times, lostFront = [] }) {
  if (!times.length) return unmeasured("nothing was typed");
  const { missing } = arrived(text, times);
  if (missing.length === times.length) return unmeasured(`not one of ${times.length} numbers is in the other program's file: it was not saved, or no key ever came there`);
  const found = [
    lostFront.length && `${[...new Set(lostFront.map(({ to }) => to))].join(", ")} came to the front, the first time ${lostFront[0].at - times[0]} ms after the typing began`,
    missing.length && `${missing.length} of ${times.length} numbers got lost, the first ${missing[0].at - times[0]} ms after the typing began`
  ].filter(Boolean);
  if (found.length) return unmeasured(`with no app of ours running, ${found.join(", and ")}: that is this machine's own doing`);
  return passed(`${times.length} numbers typed in ${Math.round((times.at(-1) - times[0]) / 1000)} s with no app of ours running: every one arrived, and nothing else came to the front`);
}

/** How long the window may take to be back after its page's process was ended: with a computer that is kept busy, four times that. */
const BACK_WITHIN = 2_000;

/**
 * When the window was back after its page's process was ended at `at`. The app says how it stands about once a second: `after` is the
 * first time it was seen back with every line, `notYet` the last time it was seen without. `loads`: when the app loaded it (again).
 */
export function cameBack(lines, { at, before }) {
  const rows = standing(lines).filter((one) => one.at > at);
  const isBack = (one) => one.shows === "window" && one.drawn && one.pages > before.pages && (one.page?.lines ?? 0) >= (before.page?.lines ?? 0);
  const first = rows.findIndex(isBack);
  const without = (first < 0 ? rows : rows.slice(0, first)).at(-1);
  return {
    after: first < 0 ? null : rows[first].at - at,
    notYet: without ? without.at - at : 0,
    shows: rows.at(-1)?.shows ?? null,
    // Not one word of how it stands, which it says every second: then it is the app that does not go on, and not only its window.
    silent: rows.length === 0,
    loads: lines.filter((one) => one.at >= at && /loaded again/.test(one.text)).map((one) => one.at - at)
  };
}

/**
 * How the recording's files grew before `at` and after it, in bytes a second: `kept` 1 means that it went on as before. `looks` are
 * the sizes every five seconds. None when there are too few of them to say anything.
 */
export function grown(looks, at) {
  const [before, after] = [looks.filter((one) => one.at <= at), looks.filter((one) => one.at > at)];
  const speed = (some) => (some.length < 2 ? null : ((some.at(-1).bytes - some[0].bytes) / (some.at(-1).at - some[0].at)) * 1000);
  const [was, is] = [speed(before), speed(after)];
  return was && is !== null ? { kept: Math.round((is / was) * 100) / 100, seconds: Math.round((after.at(-1).at - at) / 1000) } : null;
}

const RATE = 16_000;
/** From this long on, silence in a tone that has none is a hole. The app itself fills what is missing with silence from 5 ms on. */
const HOLE_MS = 3;

/**
 * What is missing in a steady tone between two samples. A hole is silence; a cut is a place where the tone jumps without any, which
 * is a piece shorter than the app fills. `heard`: whether there was a tone at all.
 */
export function holes(samples, from, to, tone = 440, least = 300) {
  const part = samples.subarray(Math.max(0, Math.round(from)), Math.max(0, Math.round(to)));
  const seconds = Math.round(part.length / RATE);
  const peak = part.reduce((most, one) => Math.max(most, Math.abs(one)), 0);
  const nothing = { heard: false, seconds, holes: 0, longestMs: 0, lostMs: 0, cuts: 0 };
  if (peak < least) return nothing;
  const found = gaps(part, peak);
  // A tone goes on as its last two samples say. Where it does not, it was cut.
  const goes = 2 * Math.cos((2 * Math.PI * tone) / RATE);
  let [cuts, last, next] = [0, -RATE, 0];
  for (let at = 2; at < part.length; at++) {
    if (Math.abs(part[at] - goes * part[at - 1] + part[at - 2]) < peak / 8 || at - last < RATE / 100) continue;
    last = at;
    while (next < found.length && found[next].at + found[next].long < at - 80) next += 1;
    if (!(next < found.length && at >= found[next].at - 80)) cuts += 1;
  }
  const ms = (long) => Math.round((long * 1000) / RATE);
  const lost = found.reduce((sum, one) => sum + one.long, 0);
  return { ...nothing, heard: lost < part.length / 2, holes: found.length, longestMs: ms(Math.max(0, ...found.map((one) => one.long))), lostMs: ms(lost), cuts };
}

/** The holes of a part: where each begins and how long it is, in samples. */
function gaps(part, peak) {
  const [quiet, found] = [peak / 50, []];
  for (let at = 0, run = 0; at <= part.length; at++) {
    if (at < part.length && Math.abs(part[at]) <= quiet) { run += 1; continue; }
    if (run >= (HOLE_MS * RATE) / 1000) found.push({ at: at - run, long: run });
    run = 0;
  }
  return found;
}

/**
 * How the computer's sound comes through a tap while a tone plays, from what tap-mac.swift said some times in a row: "whole",
 * "chopped", "silent", or "no tone" when the microphone does not hear it either (`heard`: whether it can hear it on this machine).
 */
export function throughTap(looks, heard = true) {
  const sum = (what) => looks.reduce((all, one) => all + one[what], 0);
  const frames = sum("frames");
  if (!frames) return "no blocks";
  if (heard && sum("micSilent") > frames / 20) return "no tone";
  const silent = sum("silent") / frames;
  return silent <= 0.05 ? "whole" : silent < 0.98 ? "chopped" : "silent";
}

/**
 * `minutes` of listening through a tap and the microphone while a tone plays (listen-mac.mjs), as TapLook's looks: what never came, for each
 * side. A room is never without any sound, so frames of nothing but zeros are missing in the microphone too. Pieces with at most a
 * second of sound between them are one hole, and what is missing in it is added up. A look takes a quarter of a second.
 */
export function listened(looks, { minutes }) {
  const lasted = looks.length ? (looks.at(-1).at - looks[0].at) / 1000 : 0;
  if (lasted < minutes * 60 * 0.95) return unmeasured(`it listened for ${Math.round(lasted)} s only`);
  const part = (some, none) => some.reduce((sum, one) => sum + one[none], 0) / Math.max(1, some.reduce((sum, one) => sum + one.frames, 0));
  if (part(looks.slice(0, 20), "silent") > 0.5) return unmeasured("the tone did not come through the tap from the start on");
  const holes = (none) => {
    const found = [];
    for (const [i, { at, frames, [none]: silent, longest, rate }] of looks.entries()) {
      // The first block after a time without any says how long that was. When none comes any more, the last look says it.
      const since = i === looks.length - 1 && !frames ? at - (looks.findLast((one) => one.frames)?.at ?? looks[0].at) : 0;
      const lost = (silent / (rate || 48_000)) * 1000 + (longest >= 100 ? longest : 0) + since;
      if (lost < 20) continue;
      const last = found.at(-1);
      if (last && at - last.to <= 1_250) Object.assign(last, { to: at, lost: last.lost + lost });
      else found.push({ from: at - 250, to: at, lost });
    }
    return found;
  };
  const seconds = (ms) => `${(ms / 1000).toFixed(1)} s`;
  const sides = [["the computer's sound", "silent"], ["the microphone", "micSilent"]].map(([name, none]) => {
    if (part(looks, none) > 0.9 && none === "micSilent") return { bad: false, words: `${name} gave no sound at all: not measured` };
    const some = holes(none);
    if (!some.length) return { bad: false, words: `${name} was never missing` };
    const most = some.reduce((max, { lost }) => Math.max(max, lost), 0);
    const each = some.slice(0, 20).map(({ from, to, lost }) => `${((from - looks[0].at + 250) / 60_000).toFixed(1)} min: ${(lost / 1000).toFixed(1)} of ${seconds(Math.max(lost, to - from))}`);
    return { bad: most > BACK_MS, words: `${name} was missing ${some.length} times, together ${seconds(some.reduce((sum, { lost }) => sum + lost, 0))}, the longest ${seconds(most)}, at ${each.join("; ")}${some.length > 20 ? " and later" : ""}` };
  });
  return (sides.some(({ bad }) => bad) ? failed : passed)(`${Math.round(lasted)} s heard: ${sides.map(({ words }) => words).join("; ")}`);
}

/** When the holes of a part stand, for a person who compares two sides: [seconds from `from`, ms], the first 60 of them. */
export function places(samples, from, to) {
  const part = samples.subarray(Math.max(0, Math.round(from)), Math.max(0, Math.round(to)));
  const peak = part.reduce((most, one) => Math.max(most, Math.abs(one)), 0);
  return gaps(part, Math.max(peak, 300)).slice(0, 60).map(({ at, long }) => [Math.round((at / RATE) * 100) / 100, Math.round((long * 1000) / RATE)]);
}

/**
 * A real recording of a steady tone, first with the computer free and then with every processor full (`load`, 0 to 1). `mic`,
 * `system` and `reference` each have what `holes` found, `free` and `full`; the reference is another recorder that goes first.
 */
export function full({ mic, system, reference, load, each = 2, ranks = { app: "normal", load: "normal" }, wanted = "normal", late = null, log = [] }) {
  const say = ({ holes: many, longestMs, lostMs, cuts, seconds }) => `${many ? `${many} holes, the longest ${longestMs} ms, ${lostMs} ms lost` : "no hole"}${cuts ? ` and ${cuts} cuts of a few ms` : ""} in ${seconds} s`;
  const both = (when) => `microphone ${say(mic[when])}, the computer's sound ${say(system[when])}`;
  const beside = reference ? `the recorder beside it ${say(reference.full)}` : "no recorder stood beside it";
  const besideFree = reference?.free ? `, the recorder beside it ${say(reference.free)}` : "";
  const how = (one) => (one ? `${one.late} ms (at most ${one.latest}), the longest wait for more ${one.wait} ms` : "not measured");
  const lateness = late ? `. The microphone's sound is in the file after: free ${how(late.free)}; full ${how(late.full)}` : "";
  const words = `every processor full (${Math.round(load * 100)}%, ${each} busy programs each, priority ${ranks?.load}, the app's ${ranks?.app}${ranks?.percent === undefined ? "" : `, which got ${ranks.percent}% of the processor`}): ${both("full")}; ${beside}. Computer free: ${both("free")}${besideFree}${lateness}. The app's log about priority and room: ${log.length ? log.join(" / ") : "no line"}${ranks?.threads ? `. Its threads by priority: ${ranks.threads}` : ""}`;
  if (!(load >= 0.95)) return unmeasured(`the computer was not full: ${words}`);
  // A load that goes before the app is no load of a person's computer.
  if (ranks?.load !== "normal") return unmeasured(`the busy programs were no normal ones: ${words}`);
  if (ranks?.app !== wanted) return unmeasured(`the app's priority was to be ${wanted}: ${words}`);
  if (!mic.free.heard || !system.free.heard) return unmeasured(`there was no tone to record: ${words}`);
  if (!mic.full.heard || !system.full.heard) return failed(`a side was silent: ${words}`);
  const lost = [mic, system].some((side) => side.full.holes || side.free.holes);
  if (lost && reference?.full.holes) return unmeasured(`the sound itself may have had holes: ${words}`);
  return lost ? failed(words) : passed(words);
}

/** The other side is there again this soon after the stop, whose end the microphone shows. While somebody is heard the app needs about a second to find out
 *  that it is broken: a second tap has to open and to hear what the recording does not (src-tauri/src/audio/sound_stops.rs). */
const BACK_MS = 2_000;
/** The app closes the sound and opens it again after a stop: nothing is recorded meanwhile. */
const OPENS_MS = 400;
/** A moment by the clock and its place in a growing file differ by less than this. */
const PLACE_MS = 500;
/** What two files miss together stands this near, when they have one clock. */
const SAME_MS = 60;
/** The microphone may lose what a stop took, and this: a block at each end of it. */
const STOP_ENDS_MS = 60;

/**
 * A real recording of a steady tone in which the Mac's sound service stood still some times. `stops`: `at` where one began in the
 * files, in samples, `ms` until it was over, `stood` for how long the service really stood in it, `times` how often. Both sides
 * lose the stop itself. Then the other side has to be whole soon after the microphone has come through it (BACK_MS), and stay it, and the microphone
 * may miss no more than the stop and one opening. `failures`: what the recording's own script found, its length above all. `log`: the
 * app's new taps. `beside`: another recorder's sound, where its first sample stands in the app's files (`begins`), and whether it
 * hears `both` sides or the microphone's card only. A hole before any stop is the machine's own when that recorder has it too. One of
 * the other side long after a stop is the machine's own when that recorder and the microphone have it, as long and at the same moment.
 * `listener`: how the app's second tap was held up on purpose. "slow": it needs five seconds, and the other side has so much more to
 * be back. "hangs": it never answers. Then the recording has to be left alone, and the other side may stay away.
 */
export function afterStops({ mic, system, stops, beside = null, log = [], failures = [], listener = null }) {
  if (!stops.length) return unmeasured("the sound service was never stopped");
  const samples = (ms) => (ms * RATE) / 1000;
  const ms = (long) => Math.round((long * 1000) / RATE);
  const part = (side, from, to) => side.subarray(Math.max(0, Math.round(from)), Math.max(0, Math.round(to)));
  const first = [stops[0].at - samples(20_000), stops[0].at - samples(PLACE_MS)];
  const before = [mic, system].map((side) => holes(side, ...first));
  if (before.some(({ heard }) => !heard)) return unmeasured("there was no tone to record before the first stop");
  const peaks = [mic, system].map((side) => part(side, ...first).reduce((most, one) => Math.max(most, Math.abs(one)), 0));
  const near = (some, { at, long }, within = PLACE_MS) => some.filter((one) => one.at < at + long + samples(within) && one.at + one.long > at - samples(within)).reduce((sum, one) => sum + one.long, 0);
  const has = (some, one, ours, within) => near(some, one, within) > 0 && near(ours, one, within) <= near(some, one, within) + samples(STOP_ENDS_MS);
  // The holes of the recorder beside it, with their places as `part` of our own files counts them. One that did not hear the tone says nothing.
  const besides = (start, end) => {
    const [from, to] = [start - samples(PLACE_MS), end + samples(PLACE_MS)].map((at) => at - beside.begins);
    const heard = part(beside.sound, from, to);
    if (!holes(beside.sound, from, to).heard) return [];
    return gaps(heard, heard.reduce((most, one) => Math.max(most, Math.abs(one)), 0)).map((one) => ({ ...one, at: one.at + Math.max(0, from) + beside.begins - Math.max(0, start) }));
  };
  const early = [mic, system].map((side, which) => {
    const ours = gaps(part(side, ...first), peaks[which]);
    if (!ours.length || !beside || (which && !beside.both)) return { all: ours.length, own: ours.length };
    const theirs = besides(...first);
    return { all: ours.length, own: ours.filter((one) => !has(theirs, one, ours)).length };
  });
  const limit = BACK_MS + (listener === "slow" ? 5_000 : 0);
  const seen = stops.map(({ at, ms: took, stood, times = 1 }, i) => {
    const from = at - samples(PLACE_MS);
    const to = i + 1 < stops.length ? stops[i + 1].at - samples(PLACE_MS) : Math.min(mic.length, system.length);
    const [ours, all] = [mic, system].map((side, which) => gaps(part(side, from, to), peaks[which]));
    const end = (some) => (some.length ? some.at(-1).at + some.at(-1).long : 0);
    // The microphone's holes of the stop itself. A later one is the app's opening, and to count from that would hide a late one.
    const stop = ours.filter((one) => one.at < samples(2 * PLACE_MS + took));
    // The recorder beside it missed the same stop: that says exactly how its clock and ours stand to each other.
    const recorder = beside?.both ? besides(from, to) : [];
    const apart = end(stop) - end(recorder.filter((one) => one.at < end(stop) + samples(PLACE_MS)));
    const besideIt = stop.length && Math.abs(apart) <= samples(PLACE_MS) ? recorder.map((one) => ({ ...one, at: one.at + apart })) : [];
    // Long after the stop the microphone has the same hole: the machine's own if that recorder has it too, else the app lost it on both sides.
    const shared = all.filter((one) => one.at >= samples(2 * PLACE_MS + took) && has(ours, one, all, SAME_MS));
    const machines = shared.filter((one) => has(besideIt, one, all, SAME_MS));
    const both = shared.filter((one) => !machines.includes(one) && one.at + one.long - end(stop) > samples(limit));
    const theirs = all.filter((one) => !machines.includes(one) && !both.includes(one));
    return {
      stood: Math.round(stood),
      lost: ms(ours.reduce((sum, { long }) => sum + long, 0)),
      may: stood + times * STOP_ENDS_MS + (listener === "hangs" ? 0 : OPENS_MS),
      back: Math.max(0, ms(end(theirs) - end(stop))),
      never: theirs.length > 0 && end(theirs) >= to - from - samples(50),
      machines: machines.length,
      both: both.length,
      bothMs: ms(both.reduce((sum, { long }) => sum + long, 0)),
      reached: ours.some(({ long }) => long >= samples(20))
    };
  });
  const words = `${seen.map((one) => `${one.stood} ms: the other side ${one.never ? "never came back" : `back ${one.back} ms after the stop`}, the microphone lost ${one.lost} ms${one.machines ? `, and ${one.machines} later holes the microphone and the recorder beside it have too` : ""}${one.both ? `, and later the app lost ${one.bothMs} ms on both sides at once, in ${one.both} holes, which no recorder beside it has` : ""}`).join("; ")}. Before the stops: ${early.map(({ all, own }, which) => `${which ? "the other side" : "microphone"} ${all} holes${all && all > own ? `, ${all - own} of them the recorder beside it has too` : ""}`).join(", ")}${beside ? "" : " (no recorder stood beside it)"}. The app's log: ${log.length ? log.join(" / ") : "no line about a new tap"}${failures.length ? `. The recording: ${failures.join(" · ")}` : ""}`;
  if (listener && !log.some((line) => line.includes(`its test asks: ${listener}`))) return unmeasured(`the app's second tap was not held up: ${words}`);
  if (listener === "hangs") {
    if (seen.some(({ lost, may }) => lost > may) || log.some((line) => /opened anew|opening the stream again/.test(line)) || early.some(({ own }) => own)) return failed(`the recording was touched without an answer: ${words}`);
    if (!seen.some(({ never }) => never)) return unmeasured(`no stop broke the other side: ${words}`);
    // That the other side is silent then is what this test is about; the length and all else count.
    const others = failures.filter((one) => !/^The computer's-sound side was silent in minute /.test(one));
    if (others.length) return failed(words);
    // The app tells the person after 30 s; it looks every few seconds.
    const silent = ms(gaps(part(system, stops[0].at, system.length), peaks[1]).reduce((most, { long }) => Math.max(most, long), 0));
    if (silent >= 40_000 && !log.some((line) => line.includes("the person is told"))) return failed(`the other side was silent for ${Math.round(silent / 1000)} s, and the person was not told: ${words}`);
    return seen.every(({ reached }) => reached) ? passed(words) : unmeasured(`not every stop reached the recording: ${words}`);
  }
  if (seen.some(({ never, back, lost, may, both }) => never || both || back > limit || lost > may) || early.some(({ own }) => own) || failures.length) return failed(words);
  // A stop that is in no file proves nothing about the app.
  return seen.every(({ reached }) => reached) ? passed(words) : unmeasured(`not every stop reached the recording: ${words}`);
}

/** The tone goes on, by the clock: the app has it again this soon. A listener that is open already hears it at once. */
const SPEAKS_MS = 1_500;

/**
 * The same with a person on the other side who says nothing when the sound service stands still, and speaks some seconds later; the
 * microphone has a tone of its own all the time. `rounds`: where the other tone went away (`quiet`), the stop (`at`, `stood`), where
 * the tone came back (`again`) and the end (`until`), in samples. Nothing may be cut while nobody speaks, and then the first
 * words have to be there soon, all of them after those, for one opening of the microphone at most.
 */
export function afterQuiet({ mic, system, rounds, log = [], failures: all = [] }) {
  const failures = withoutFaint(all);
  if (!rounds.length) return unmeasured("the sound service was never stopped while the other side was quiet");
  const samples = (ms) => (ms * RATE) / 1000;
  const ms = (long) => Math.round((long * 1000) / RATE);
  const part = (side, from, to) => side.subarray(Math.max(0, Math.round(from)), Math.max(0, Math.round(to)));
  const free = [rounds[0].quiet - samples(10_000), rounds[0].quiet - samples(PLACE_MS)];
  if (!holes(system, ...free).heard || !holes(mic, ...free, 660, SEEN).heard) return unmeasured("there was no tone to record before the first stop");
  const [ourPeak, theirPeak] = [mic, system].map((side) => part(side, ...free).reduce((most, one) => Math.max(most, Math.abs(one)), 0));
  const lost = (from, to) => ms(gaps(part(mic, from, to), ourPeak).reduce((sum, { long }) => sum + long, 0));
  const seen = rounds.map(({ quiet, at, stood, again, until }) => {
    const still = part(system, quiet + samples(PLACE_MS), again - samples(PLACE_MS));
    const after = part(system, again - samples(PLACE_MS), until - samples(PLACE_MS));
    const [none, ...later] = gaps(after, theirPeak);
    const first = none?.at === 0 ? none.long : 0;
    return {
      stood: Math.round(stood),
      silent: still.every((one) => Math.abs(one) <= theirPeak / 50),
      cut: lost(quiet + samples(PLACE_MS), again - samples(PLACE_MS)),
      back: first >= after.length ? null : ms(first) - PLACE_MS,
      later: ms((first ? later : [none, ...later].filter(Boolean)).reduce((sum, { long }) => sum + long, 0)),
      opened: lost(again - samples(PLACE_MS), until - samples(PLACE_MS)),
      reached: gaps(part(mic, at - samples(PLACE_MS), at + samples(stood + 2 * PLACE_MS)), ourPeak).some(({ long }) => long >= samples(20))
    };
  });
  const words = `${seen.map((one) => `${one.stood} ms while the other side said nothing: the microphone lost ${one.cut} ms until they spoke, and ${one.opened} ms after it; their words were ${one.back === null ? "NEVER in the recording" : `in the recording ${one.back} ms after the tone went on, with ${one.later} ms missing later`}`).join("; ")}. The app's log: ${log.length ? log.join(" / ") : "no line about a new tap"}${failures.length ? `. The recording: ${failures.join(" · ")}` : ""}`;
  if (seen.some(({ silent }) => !silent)) return unmeasured(`the other side was not quiet: ${words}`);
  if (seen.some(({ stood, cut, back, later, opened }) => cut > stood + STOP_ENDS_MS || back === null || back > SPEAKS_MS || later || opened > OPENS_MS) || failures.length) return failed(words);
  return seen.every(({ reached }) => reached) ? passed(words) : unmeasured(`not every stop reached the recording: ${words}`);
}

/** How late the sound comes into a file that grows, from looks at it ([time, bytes]) and the time it was made: usually, at most, and the
 *  longest wait between two pieces. The file begins a little before its first sound, so it is right to a few tenths of a second and only
 *  good to compare two builds of the app. */
export function arrival(looks, born) {
  const pieces = looks.filter(([, bytes], i) => i > 0 && bytes > looks[i - 1][1]);
  if (pieces.length < 3 || !born) return null;
  const late = looks.map(([at, bytes]) => at - born - (bytes - 44) / 32).sort((a, b) => a - b);
  const times = [looks[0], ...pieces, looks.at(-1)].map(([at]) => at);
  return { late: Math.round(late[late.length >> 1]), latest: Math.round(late.at(-1)), wait: Math.max(...times.slice(1).map((at, i) => at - times[i])) };
}

/** The app did something to its own windows (src-tauri/src/smoke/stands.rs, `--again` and `--browser`). */
export const DONE = /"Open again" is pressed now|the browser process under the windows was ended now/;
/** The window or its small bar is there again within this. */
const THERE_WITHIN = 60_000;
/** Longer than the app gives the building of a window (overlay/call/limit.rs) it never says nothing. */
const SILENT = 30_000;

/**
 * How the app stood after it did something to its own windows at `at`, from what it says about every second until `end`. In ms after
 * `at`: `there` when the window or the small bar was there and stayed (null: neither, at the end), `window` when the window itself was,
 * `silent` the longest time without a word. `bare`: how often a window stood on the screen that waited for its page: on Windows there
 * is something to see in one.
 */
export function stoodAfter(lines, { at, end }) {
  const rows = standing(lines).filter((one) => one.at > at);
  const window = (one) => one.shows === "window" && one.drawn && one.visible !== false;
  const without = rows.findLastIndex((one) => !window(one) && !one.bar);
  const times = [at, ...rows.map((one) => one.at), Math.max(end, at)];
  return {
    there: without + 1 < rows.length ? rows[without + 1].at - at : null,
    window: rows.filter(window)[0]?.at - at || null,
    silent: Math.max(...times.slice(1).map((time, i) => time - times[i])),
    bare: rows.filter((one) => one.shows === "window" && !one.drawn && one.visible).length,
    built: lines.filter((one) => one.at >= at && /built anew/.test(one.text)).length,
    late: lines.filter((one) => one.at >= at && /took longer than it may to be built/.test(one.text)).length
  };
}

/**
 * All the rounds: the app never stands still, the window or the small bar is there within a minute and stays, and the recording is
 * whole. `kept`: the window's page can be loaded again, so nothing may be built and nothing seen of it without its page (Windows).
 */
export function itself(tries, { kept = false } = {}) {
  const measured = tries.filter((one) => "there" in one);
  if (measured.length < tries.length || !tries.length) return unmeasured(tries.filter((one) => !("there" in one)).map((one) => `${one.how} ${one.round}: ${one.words}`).join(" · ") || "nothing was done to a window");
  const s = (ms) => `${(ms / 1000).toFixed(1)} s`;
  const wrong = (one) => [
    one.silent > SILENT && `THE APP SAID NOTHING for ${s(one.silent)}`,
    one.there === null ? "neither the window nor the small bar is there" : one.there > THERE_WITHIN && `neither the window nor the small bar for ${s(one.there)}`,
    !/ok: the recording ran through/.test(one.recording ?? "") && `the recording is not whole (${one.recording ?? "no word of it"})`,
    kept && one.built > 0 && "a window was built, though its page can be loaded",
    kept && one.bare > 0 && `the window stood there ${one.bare} times without its page`
  ].filter(Boolean);
  const say = (one) => {
    const what = `${one.there === null ? "nothing there" : `there after ${s(one.there)}`}, the window ${one.window === null ? "not" : `after ${s(one.window)}`}, the longest silence ${s(one.silent)}${one.late ? `, ${one.late} times a window was not built in time` : ""}`;
    return `${one.how} ${one.round}: ${[...wrong(one), what].join(", ")}`;
  };
  const words = measured.map(say).join(" · ");
  const bad = measured.filter((one) => wrong(one).length).length;
  return bad ? failed(`${bad} of ${measured.length} rounds: ${words}`) : passed(`all ${measured.length} rounds: ${words}`);
}

/** What became of all the endings. The limits are the ones of the app's own test, and one time over them is a failure. */
export function back(tries) {
  const measured = tries.filter((one) => "after" in one);
  if (!measured.length) return unmeasured("no page's process was ended");
  const s = (ms) => `${(ms / 1000).toFixed(1)} s`;
  const file = (sound) => (sound ? `; the recording's files grew at ${Math.round(sound.kept * 100)}% of their speed for ${sound.seconds} s after it` : "");
  const quiet = ({ again, recording, sound }) => `THE APP ITSELF SAID NOTHING while it was watched, ${again == null ? "and nothing in the minute after the computer was free" : `and went on ${s(again)} after the computer was free`}${recording ? ` (${recording.replace(/^.*?(ok|failed): /, "$1: ")})` : ""}${file(sound)}`;
  const say = (one) => {
    const { how, round, nth, after, notYet, shows, loads, silent } = one;
    const what = after !== null ? `back between ${s(notYet)} and ${s(after)}` : silent ? quiet(one) : `NOT back in ${s(notYet)}, ${shows === "window" ? "an empty window" : `it shows ${shows}`}`;
    return `${how} ${round}.${nth}: ${what}, loaded after ${loads.map(s).join(", ") || "no time"}`;
  };
  const words = measured.map(say).join(" · ");
  const never = measured.filter((one) => one.after === null).length;
  // Late for certain: at the last look without it the limit was over already.
  const late = measured.filter((one) => one.after !== null && one.notYet > BACK_WITHIN * (one.how === "busy" ? 4 : 1)).length;
  if (never || late) return failed(`of ${measured.length} times ${never} it did not come back while it was watched, and ${late} it was over the limit: ${words}`);
  return passed(`back in time all ${measured.length} times: ${words}`);
}

/** What belongs to our app, as Windows names its processes and a Mac its programs: the page of a window has a process of its own. */
const OURS = /echoledger|msedgewebview2|webkit/i;
export function typing(run, typing) {
  const wrong = app(run);
  // The app's own test ends when another program is in front than before. The one who types saw which: when it is none of ours,
  // nobody can say any more where the keys went, and that is no pass and no failure of the window.
  const others = (typing.lostFront ?? []).filter(({ to }) => !OURS.test(to));
  if (wrong && /another app is in front now/.test(wrong.words) && others.length && others.length === typing.lostFront.length) {
    const from = moments(run.lines)?.open ?? run.lines[0].at;
    return unmeasured(`${[...new Set(others.map(({ to }) => to))].join(", ")} came to the front ${others[0].at - from} ms after the window opened: a program that is not ours. What brought it there is not known`);
  }
  if (wrong) return wrong;
  const when = moments(run.lines);
  const inTime = when && typing.times.filter((at) => at >= when.recording && at <= when.end);
  if (!inTime?.length) return unmeasured("nothing was typed while the window opened and closed");
  const { missing, strange, inOrder } = arrived(typing.text, typing.times);
  if (missing.length === typing.times.length) return unmeasured(`not one of ${typing.times.length} numbers is in the other program's file: it was not saved, or no key ever came there${went(run, missing, (at) => at)}`);
  // The app that starts may come to the front as any app does. That is before a call and not this test.
  const before = missing.filter(({ at }) => at < when.recording);
  const lostNow = missing.filter(({ at }) => at >= when.recording && at <= when.end);
  const presses = run.lines.flatMap(({ text }) => { const [, from, to] = text.match(PRESSED) ?? []; return to && to - from <= 2_000 ? [[Number(from), Number(to)]] : []; });
  // A number is typed between the one before it and its own time, and its space a moment later.
  const oneBefore = (at) => typing.times.findLast((one) => one < at) ?? at;
  const pressed = lostNow.filter(({ at }) => presses.some(([from, to]) => at >= from - 50 && oneBefore(at) <= to));
  const during = lostNow.filter((one) => !pressed.includes(one));
  const starting = before.length ? `; ${before.length} went astray as the app itself started, before the recording` : "";
  if (during.length) return failed(`${during.length} of ${inTime.length} numbers typed during the call are not in the other program, the first ${during[0].at - when.recording} ms after the recording started${went(run, during, oneBefore)}${starting}`);
  if (!inOrder || strange.length > before.length + pressed.length + 1) return failed(`every number is there, but not as it was typed (${strange.length} strange pieces)`);
  const lost = (typing.lostFront ?? []).filter(({ at }) => at >= when.recording && at <= when.end);
  if (lost.length) return failed(`every number arrived, but the other program was not in front ${lost.length} times, the first time ${lost[0].at - when.recording} ms after the recording started (${lost[0].to})`);
  return passed(`${inTime.length} numbers typed into another program while the window opened, closed and was killed: every one arrived${pressed.length ? `, but ${pressed.length} in the moment the test itself pressed into our window` : ""}${starting}`);
}

/**
 * Window test 14: the computer's clock jumps. `jumps` are the hours it was really off, read back each time. The app's own test has
 * no line in its window, so a second run has them (`withLines`, `{ run, jumps }`): without it only the recording was measured, and
 * that is no pass.
 */
export function clock(run, jumps, withLines) {
  const off = (run, jumps) => {
    const when = moments(run.lines);
    const seen = jumps.filter(({ at, hours }) => when && at >= when.open && at <= when.end && Math.abs(hours) > 0.9);
    const seconds = seen.length ? Math.round((seen.at(-1).at - seen[0].at) / 1000) : 0;
    // One look at a clock that was put right at once is no hour on.
    return seconds >= 5 ? seconds : null;
  };
  const wrong = app(run);
  if (wrong) return wrong;
  const seconds = off(run, jumps);
  if (seconds === null) return unmeasured("the clock did not jump while the call was recorded");
  const recorded = `the clock was an hour off for ${seconds} s of the recording: no gap, right length, no window lost`;
  if (!withLines) return unmeasured(`only the recording was (${recorded}), no line stood in the window`);
  const lines = linesHeld(withLines.run);
  if (lines.result !== "passed") return { ...lines, words: `with lines in the window: ${lines.words} (without them: ${recorded})` };
  const jumped = off(withLines.run, withLines.jumps);
  if (jumped === null) return unmeasured(`only the recording was (${recorded}), the clock did not jump while lines came`);
  const times = timesHeld(withLines.run);
  if (times.result !== "passed") return { ...times, words: `with lines in the window: ${times.words} (without them: ${recorded})` };
  return passed(`${recorded}; and for ${jumped} s while lines came: ${lines.words}, ${times.words}`);
}

/** Made-up line n begins 2 n seconds into the recording and ends 1.2 s later (LINE_EVERY and SPOKEN in stands.rs). */
const [LINE_EVERY_MS, SPOKEN_MS] = [2_000, 1_200];
/**
 * Whether the lines the page was told of have the places they were given, one after the other, and the call its own age, whatever
 * the clock says. What the window writes as a time, and a proof, are not looked at here.
 */
export function timesHeld(run) {
  const { wrong, seen } = stood(run);
  if (wrong) return wrong;
  const looks = seen.filter((one) => one.page?.times?.length);
  if (!looks.length) return unmeasured("this build does not say where its lines stand in the recording");
  const isRight = ({ page: { told, times } }) => times.every(([start, end], i) => start === (told - times.length + i) * LINE_EVERY_MS && (end === null || end === start + SPOKEN_MS));
  // The call is older than its window: by so much as at the first look, all the time. The newest message is at most a line old.
  const before = ({ second, page: { at } }) => (at === null ? NaN : at / 1_000 - second);
  const mistakes = [
    ["a line stood at a wrong place of the recording", looks.filter((one) => !isRight(one)).length],
    ["the call had a wrong age", looks.filter((one) => !(Math.abs(before(one) - before(looks[0])) < 5)).length]
  ].filter(([, times]) => times);
  if (mistakes.length) return failed(`${mistakes.map(([words, times]) => `${words} (${times} of ${looks.length} times)`).join(" · ")}, at last ${JSON.stringify(looks.at(-1).page.times.slice(-4))}`);
  return passed(`all ${looks.at(-1).page.told} came with the place they were given, and the call's age went on as before (what the window writes as a time, and a proof, are not looked at)`);
}

/** What the window says of itself once a second while `--stands` keeps it open (src-tauri/src/smoke/stands.rs). */
export const standing = (lines) => lines.flatMap(({ at, text }) => {
  try {
    return [{ at, ...JSON.parse(text.match(/\bstands (\{.*\})\s*$/)[1]) }];
  } catch {
    return [];
  }
});
/** What every test with an open window needs first. */
function stood(run) {
  const wrong = app(run);
  if (wrong) return { wrong };
  const seen = standing(run.lines);
  return seen.length ? { seen } : { wrong: unmeasured("this build does not keep its window open (--stands)") };
}

/**
 * Window test 2 with lines: the page's process is ended at `at` (0: none was). The window says how it stands once a second, so
 * "back in 2 s" is seen within 3. `who`: which process that was, for the one who reads why nothing was measured.
 */
/** `all`: with thousands of lines a window draws only the newest, so the new page also has to have been told of every one and miss none. */
export function killed(run, at, who = "", { all = false } = {}) {
  const { wrong, seen } = stood(run);
  if (wrong) return wrong;
  const tried = who && ` (${who})`;
  if (!at && seen.some((one) => one.page?.lines)) return unmeasured(`no process was ended${tried}`);
  const before = seen.findLast((one) => one.at < at);
  if (!before?.page?.lines) return unmeasured(`no line stood in the window before its process was ended${tried}`);
  if (at > seen.at(-1).at) return unmeasured(`its process was ended only after the window had stood its time${tried}`);
  if (!seen.some((one) => one.pages > before.pages)) return unmeasured(`its process was not ended: it is still the same page${tried}`);
  const again = seen.filter((one) => one.at > at && one.pages > before.pages && (one.page?.lines ?? 0) >= before.page.lines);
  const [back] = again.filter(({ page }) => !all || (page.told >= before.page.told && page.missing?.length === 0));
  if (!back && again.length) return failed(`the new page was never told of all ${before.page.told} lines: ${again.at(-1).page.told} at the end${again.at(-1).page.missing?.length ? `, ${again.at(-1).page.missing.length} of them not drawn` : ""}`);
  if (!back) return failed(`the ${before.page.lines} lines never came back${seen.at(-1).shows === "bar" ? ", and only the small bar was left" : ""}`);
  const took = back.at - at;
  if (took > 3_000) return failed(`all lines are back, but only after ${took} ms`);
  return passed(`the page's process was ended with ${before.page.lines} lines in the window: ${back.page.lines} lines stood in it ${took} ms later${all ? `, and it was told of all ${before.page.told} lines` : ""}`);
}

/** A run up to the moment `at`, with the words it ended with. */
export const upTo = (run, at) => ({ ...run, lines: run.lines.filter((one) => one.at < at || !/\bstands \{/.test(one.text)) });
/** Where the other side has to be silent, the microphone's tone is so faint that the recording's own script calls that side silent (call.mjs, FAINT). */
const SEEN = 20;
const withoutFaint = (failures) => failures.filter((one) => !/^The microphone side was silent in minute \d+ \(-[56]\d/.test(one));
/**
 * A recording that is whole, and a second tap that the app opens beside it again and again: the microphone changed (`rounds`: from
 * `change` on to a silent one, at `back` to the one with a tone), the other side says nothing, and then short single words (`words`, `[place,
 * ms]`). The app must not open its stream anew for them, no word may be missing, and the microphone may have no hole after the change. A hole
 * that the microphone's own card had (`jumps`) is not the app's; but a card that stands still more often then is stopped by the second tap.
 * `taps`: whether the app opens second taps on this macOS (only on 26, sound_stops.rs, breaks_taps). Then its log has to say of each round that
 * one opened and closed, and at least 20 times that it heard the same; else it must not say it once, and the rest is judged.
 */
export function healthy({ mic, system, rounds, words: spoken, lines, jumps, failures: all, taps = true }) {
  const failures = withoutFaint(all);
  if (!rounds.length) return unmeasured("the microphone was never changed");
  const samples = (ms) => (ms * RATE) / 1000;
  const ms = (long) => Math.round((long * 1000) / RATE);
  const calm = mic.subarray(Math.max(0, Math.round(rounds[0].change - samples(15_000))), Math.max(0, Math.round(rounds[0].change - samples(PLACE_MS))));
  const peak = calm.reduce((most, one) => Math.max(most, Math.abs(one)), 0);
  if (peak < SEEN) return unmeasured("the microphone heard no tone before the first change");
  const seen = rounds.map(({ back, until }) => {
    const part = mic.subarray(Math.round(back), Math.round(until - samples(PLACE_MS)));
    const [first, ...later] = gaps(part, peak);
    if (!first || first.at > samples(PLACE_MS) || first.long > part.length * 0.9) return null;
    const from = back + first.at + first.long;
    const own = later.map(({ at, long }) => ({ at: back + at, long }));
    const shared = jumps.filter(([at]) => at >= from && at < until);
    return { from, until, holes: own.filter(({ at, long }) => !shared.some(([jump]) => jump > at - samples(300) && jump < at + long + samples(300))), shared: shared.length };
  });
  const good = seen.filter(Boolean);
  const steps = lines.map(([, line]) => line.match(/hears the other side too, (\d+) ms of it, and the listener (\d+) ms/)).filter(Boolean).map(([, ours, theirs]) => Math.abs(ours - theirs));
  const anew = lines.filter(([, line]) => line.includes("opened anew")).length;
  // It takes no word of the other side for this.
  const saysOf = (what) => lines.flatMap(([at, line]) => (line.match(new RegExp(`^listener (\\d+): ${what}`)) ? [[at, line.match(/\d+/)[0]]] : []));
  const [open, closed] = [saysOf("a second tap listens beside the recording"), saysOf("closed after ")];
  const tapped = rounds.filter(({ back, until }) => open.some(([at, number]) => at >= back && at < until && closed.some(([after, one]) => one === number && after >= at))).length;
  // A word is there when most of it is: its place by the clock is a little off.
  const missing = spoken.filter(([at, long]) => {
    const part = system.subarray(Math.max(0, Math.round(at - samples(PLACE_MS))), Math.round(at + samples(long + PLACE_MS)));
    let loud = 0;
    for (let from = 0; from + 160 <= part.length; from += 160) if (part.subarray(from, from + 160).some((one) => Math.abs(one) >= 1_000)) loud += 10;
    return loud < long * 0.7;
  });
  const lost = good.flatMap(({ holes: some }) => some);
  const inside = good.reduce((sum, { from, until }) => sum + (until - from) / RATE, 0);
  const shared = good.reduce((sum, one) => sum + one.shared, 0);
  const [begins, ends] = [rounds[0].change - samples(15_000), rounds.at(-1).until];
  const elsewhere = [jumps.filter(([at]) => at >= begins && at < ends).length - shared, (ends - begins) / RATE - inside];
  const words = `${good.length} of ${rounds.length} times the microphone came back, ${taps ? `in ${tapped} of these rounds a second tap opened and closed, and it heard ${steps.length} times the same as the recording, out of step by ${steps.length ? `${Math.max(...steps)} ms at most (${steps.join(", ")})` : "nothing that was said"}` : `${open.length ? `${open.length} second taps` : "no second tap"} on this macOS`}; ${spoken.length} short words, ${missing.length} of them missing; the stream was opened anew ${anew} times; the microphone had ${lost.length} holes after its return${lost.length ? ` (${lost.slice(0, 12).map(({ long }) => `${ms(long)} ms`).join(", ")})` : ""}; its card itself stood still ${shared} times in these ${Math.round(inside)} s, and ${elsewhere[0]} times in the other ${Math.round(elsewhere[1])} s${failures.length ? `. The recording: ${failures.join(" · ")}` : ""}`;
  if (anew || lost.length || missing.length || steps.some((one) => one >= 200) || failures.length || (!taps && open.length)) return failed(words);
  if (shared >= 3 && shared / inside > (2 * Math.max(1, elsewhere[0])) / elsewhere[1]) return failed(`the card stands still when a second tap opens: ${words}`);
  // Where the app opens second taps, nothing is shown without one in each round.
  return (!taps || (tapped === rounds.length && steps.length >= 20)) && spoken.length >= 60 ? passed(words) : unmeasured(words);
}

/** Stop was pressed `at` ms after the first of two stops of the sound service had begun, the second one 4 s long. What the recording's own script says counts. */
export function pressedInside({ summary, stops, at, log }) {
  if (!stops.length) return unmeasured("the sound service was never stopped");
  if (!summary) return unmeasured("the recording's own script ended without a summary");
  const words = `Stop was pressed ${(at / 1000).toFixed(1)} s after the first of the two stops began, and they were over after ${(stops[0].ms / 1000).toFixed(1)} s; the recording was sent ${summary.uploadedAfterSeconds ?? "never"} s after it, ${summary.declaredSeconds ?? "?"} s long of ${summary.recordedSeconds ?? "?"} s. The app's log: ${log.length ? log.join(" / ") : "no line about a new tap"}`;
  if (summary.failures.length) return failed(`${summary.failures.join(" · ")}: ${words}`);
  return at > 400 && at < stops[0].ms ? passed(words) : unmeasured(`Stop was not pressed while the sound stood still: ${words}`);
}

/** As loud as somebody who speaks (src-tauri/src/audio/health.rs, HEARD_LEVEL), and how many more zeros make a side one in pieces. */
const HEARD = 0.002 * 32_768;
const PIECES = 0.25;
const hasVoice = (one, other) => one.loud && one.zeros < other.zeros + PIECES;
const letter = (mic, system) => { const [ours, theirs] = [hasVoice(mic, system), hasVoice(system, mic)]; return ours && theirs ? "a" : ours ? "m" : theirs ? "s" : "."; };
/**
 * Both sides of a recording that hear the same voice, a letter for each tenth of a second: "a" both have it, "m" only the microphone,
 * "s" only the computer's sound, "." nobody speaks. A side in pieces, as a broken tap gives it, does not have it.
 */
export function bothSides(mic, system) {
  const long = RATE / 10;
  const letters = [];
  for (let at = 0; at + long <= Math.min(mic.length, system.length); at += long) {
    letters.push(letter(...[mic, system].map((side) => {
      let [sum, zeros] = [0, 0];
      for (let i = at; i < at + long; i++) { sum += side[i] ** 2; if (Math.abs(side[i]) <= 1) zeros += 1; }
      return { loud: Math.sqrt(sum / long) >= HEARD, zeros: zeros / long };
    })));
  }
  return letters.join("");
}
/** The same from a quarter of a second of TapLook (tap-mac.swift), which counts the silent frames of both. */
export const besideSays = ({ frames, silent, micSilent }) => letter(...[micSilent, silent].map((none) => ({ loud: none < frames * 0.9, zeros: none / frames })));

/** The times in which only `who` has the voice, for three tenths of a second or more: `{ at, long }` in seconds. */
function alongside(letters, who) {
  return [...letters.matchAll(new RegExp(`${who}[${who}.]*${who}`, "g"))].filter(([one]) => one.replaceAll(".", "").length >= 3).map((one) => ({ at: one.index / 10, long: one[0].length / 10 }));
}
/** So much may be missing because the two sides are a little out of step, and what is left over then has to be a second. In six recordings
 *  of three hours healthy sound never had more than 0.6 s left; a side of which a fifth to a third was missing for 25 and 45 s had 1.9 and 5.9. */
const OUT_OF_STEP = 0.05;
const LEFT_OVER = 1;
/**
 * The times in which `who` has the voice clearly more often than the other one, although both have it: `{ at, long, lost, of }` in seconds,
 * what is lost and how much was spoken. The holes of `alongside` are no part of it.
 */
function onlyAPart(letters, who) {
  const other = who === "m" ? "s" : "m";
  const rest = alongside(letters, who).reduce((some, { at, long }) => some.fill(".", Math.round(at * 10), Math.round((at + long) * 10)), [...letters]);
  const worth = { [who]: 1 - OUT_OF_STEP, a: -OUT_OF_STEP, [other]: -1, ".": 0 };
  const found = [];
  let now = { from: 0, sum: 0, to: 0, most: 0 };
  const isOver = () => {
    if (now.most < LEFT_OVER * 10) return;
    const times = (one) => rest.slice(now.from, now.to).filter((letter) => letter === one).length;
    found.push({ at: now.from / 10, long: (now.to - now.from) / 10, lost: (times(who) - times(other)) / 10, of: (times(who) + times("a")) / 10 });
  };
  rest.forEach((letter, i) => {
    // All that was missing up to here is made up for.
    if (now.sum <= 0) { isOver(); now = { from: i, sum: 0, to: i, most: 0 }; }
    now.sum += worth[letter];
    if (now.sum > now.most) Object.assign(now, { most: now.sum, to: i + 1 });
  });
  isOver();
  return found;
}
/** The same of the program beside the app, which says a letter four times a second: half a second or more, for a word may end in one. It can
 *  have holes of its own, at other moments than the app: only so one sees whether it is the app or the Mac. */
export function missedBeside(heard) {
  const found = [...heard.map(([, one]) => one).join("").matchAll(/m[m.]*m/g)].map((one) => ({ at: heard[one.index][0], long: one[0].length / 4 }));
  if (!found.length) return "the program beside it never missed the other side itself";
  const seconds = (some) => some.toFixed(1);
  return `the program beside it missed the other side ${found.length} times itself, together ${seconds(found.reduce((sum, { long }) => sum + long, 0))} s, the longest ${seconds(Math.max(...found.map(({ long }) => long)))} s, at ${found.slice(0, 20).map(({ at, long }) => `${seconds(at / 60)} min: ${seconds(long)} s`).join("; ")}${found.length > 20 ? " and later" : ""}`;
}
/** The app's own lines about a stop, its second tap and what of the other side never came. */
export const SOUND = /stood still|last opening|opened anew|opening the stream again|listener|the person is told|warning about the other side|missing for/;
/** It tells a hole when it is over, some seconds later at most, and a mark may be so much longer than the hole: they paused before it. */
const TELLS_WITHIN = 10;
const MARK_IS_LONGER = 3;
/** Where a side of which only a part comes is whole again is not known more exactly, in seconds. */
const ABOUT = 3;
/**
 * Whether the person was told: each hole of over two seconds (`BACK_MS`) has a line of the app over nearly all of it, and each line has
 * a hole. `lines`: `[second, line]`. `isPart`: only a part came there (`onlyAPart`).
 */
function toldOf(holes, lines) {
  const marks = lines.flatMap(([second, line]) => { const [, ms] = /the other side (?:was|may have been) missing for (\d+) ms/.exec(line) ?? []; return ms ? [{ at: second, long: ms / 1000 }] : []; });
  // Of a line only its length is known, and that it comes after the end.
  const isOf = (mark) => (hole) => mark.at >= hole.at && mark.at <= hole.at + hole.long + TELLS_WITHIN;
  const untold = holes.filter((hole) => hole.long * 1000 > BACK_MS && !marks.some((mark) => isOf(mark)(hole) && mark.at >= hole.at + hole.long - (hole.isPart ? ABOUT : 0.5) && mark.long >= hole.long - (hole.isPart ? ABOUT : 1)));
  const wrong = marks.filter((mark) => !holes.some((hole) => isOf(mark)(hole) && mark.long <= hole.long + MARK_IS_LONGER + 1));
  const place = ({ at, long }) => `${(at / 60).toFixed(1)} min (${long.toFixed(1)} s)`;
  const all = holes.filter(({ long }) => long * 1000 > BACK_MS).length;
  return {
    bad: untold.length + wrong.length > 0,
    words: `; the app ${untold.length ? `NEVER TOLD ${untold.length} of the ${all} holes of over 2 s: ${untold.map(place).join(", ")}` : `told all of the ${all} holes of over 2 s`}; it told ${wrong.length} where nothing was missing${wrong.length ? `: ${wrong.map(place).join(", ")}` : ""}`
  };
}

/**
 * A recording of `minutes` in which both sides hear the same voice (`letters`, from `bothSides`): what one of them has not. A side that
 * is away for longer than the app may need to bring it back is a failure, and so is one that lost as much of its words bit by bit. `beside`: what a second program with a tap of its own had, as
 * `{ jumps: [[second, ms]], heard: [[second, letter]] }`: was there a stop of the sound, and would a second tap have heard the voice?
 * `load`: how busy the whole computer was, as [[second, percent]].
 */
export function oneSided(letters, { minutes, beside = null, load = [], lines = null }) {
  const seconds = letters.length / 10;
  const most = (some) => Math.round(some.reduce((max, [, percent]) => Math.max(max, percent), 0));
  if (seconds < minutes * 60 * 0.95) return unmeasured(`only ${Math.round(seconds)} s of both files were compared`);
  if (letters.replace(/[^a]/g, "").length < letters.length / 10) return unmeasured("both sides hardly ever had the same voice");
  const how = ({ at, long: lasts }) => {
    const then = load.filter(([second]) => second > at - 2 && second < at + lasts);
    const place = `${(at / 60).toFixed(1)} min: ${lasts.toFixed(1)} s${then.length ? ` (the computer at most ${most(then)}% busy)` : ""}`;
    if (!beside) return place;
    const stop = beside.jumps.filter(([second]) => second > at - 3 && second < at + 1).at(-1);
    const heard = beside.heard.filter(([second, one]) => second > at + 0.5 && second < at + lasts && one !== ".");
    const tap = heard.length ? `a second tap had the voice ${heard.filter(([, one]) => one === "a" || one === "s").length} of ${heard.length} times` : "nobody listened beside it then";
    return `${place} (${stop ? `the sound had jumped by ${stop[1]} ms` : "WITHOUT a stop of the sound"}; ${tap})`;
  };
  const sides = [["the other side", "m"], ["the microphone", "s"]].map(([name, who]) => ({ name, holes: alongside(letters, who), parts: onlyAPart(letters, who) }));
  const parts = sides.filter(({ parts: some }) => some.length).map(({ name, parts: some }) => `; of ${name} only a part came ${some.length} times, at ${some.slice(0, 20).map(({ at, long, lost, of }) => `${(at / 60).toFixed(1)} min: ${lost.toFixed(1)} s of ${of.toFixed(1)} s missing within ${long.toFixed(1)} s`).join("; ")}`).join("");
  const words = `${Math.round(seconds)} s of both files compared: ${sides.map(({ name, holes: some }) => (some.length
    ? `${name} was missing ${some.length} times, together ${some.reduce((sum, one) => sum + one.long, 0).toFixed(1)} s, at ${some.slice(0, 20).map(how).join("; ")}${some.length > 20 ? " and later" : ""}`
    : `${name} was never missing`)).join("; ")}${parts}${beside ? `; beside it the sound jumped ${beside.jumps.length} times` : ""}${load.length ? `; the computer was ${Math.round(load.reduce((sum, [, percent]) => sum + percent, 0) / load.length)}% busy, at most ${most(load)}%` : ""}`;
  const isLong = (seconds) => seconds * 1000 > BACK_MS;
  const told = lines ? toldOf([...sides[0].holes, ...sides[0].parts.filter(({ lost }) => isLong(lost)).map((part) => ({ ...part, isPart: true }))].sort((a, b) => a.at - b.at), lines) : { bad: false, words: "" };
  return told.bad || sides.some(({ holes: some, parts: more }) => some.some(({ long }) => isLong(long)) || more.some(({ lost }) => isLong(lost))) ? failed(words + told.words) : passed(words + told.words);
}

/** Two results of one run: the worse one counts, and both say theirs. */
export function worse(...all) {
  const result = ["FAILED", "not measured", "passed"].find((what) => all.some((one) => one.result === what));
  return { result, words: all.map(({ words }) => words).join(" · ") };
}

/** Whether a window stands wholly on its display. */
const isWhole = ({ place: [x, y], size: [width, height], display: [left, top, wide, high] }) => x >= left - 1 && y >= top - 1 && x + width <= left + wide + 1 && y + height <= top + high + 1;

/** Window test 4: the screen gets smaller at `at` while the window stands in its far corner. It has 5 s to move. */
export function smaller(run, at) {
  const { wrong, seen } = stood(run);
  if (wrong) return wrong;
  const before = seen.findLast((one) => one.at < at);
  const after = seen.filter((one) => one.at >= at + 5_000);
  if (!before?.place || !after.length) return unmeasured("nobody saw the window before or after the screen changed");
  const now = after[0];
  if (now.display[2] >= before.display[2] && now.display[3] >= before.display[3]) return unmeasured("the screen did not get smaller");
  if (isWhole({ ...before, display: now.display })) return unmeasured("the window would have stood on the smaller screen without moving");
  const lost = after.filter((one) => one.shows !== "window" || !one.visible || !isWhole(one));
  const screen = `from ${before.display[2]}×${before.display[3]} to ${now.display[2]}×${now.display[3]}`;
  if (lost.length) return failed(`the screen went ${screen}, and ${Math.round((lost[0].at - at) / 1000)} s later the window ${lost[0].visible ? "still stood partly outside" : "was gone"} (${lost.length} of ${after.length} times)`);
  return passed(`the screen went ${screen} with the window in its far corner: it stood wholly on it all ${after.length} times after 5 s`);
}

/**
 * The looks in which the newest line had no end in the window. One that came since the look before is still on its way: the next
 * look, a second later, has to have it. A page that did not answer says nothing, neither good nor bad: its looks are counted apart.
 */
const withoutNewest = (seen) => seen.filter((one, i) => one.page && one.page.newest !== true && !(i > 0 && (one.page.told ?? one.page.lines) > (seen[i - 1].page?.told ?? seen[i - 1].page?.lines ?? 0) && (seen[i + 1]?.page?.newest ?? true) === true));

/**
 * The lines that were said and are not on the screen (PAGE in stands.rs), in the looks the page answered. A line has until the next
 * look, a second later: `lost` are the looks at which one was missing for the second time. `untold` are those at which the page had
 * not even heard of a line from the look before. `isGone`: something was missing still when the window closed.
 */
function onScreen(looks) {
  const answered = looks.filter((one) => one.page);
  if (!answered.length || answered.some(({ page }) => !Array.isArray(page.missing))) return null;
  const lost = answered.filter(({ page }, i) => i > 0 && page.missing.some((start) => answered[i - 1].page.missing.includes(start)));
  const untold = answered.filter(({ page }, i) => i > 0 && page.told < answered[i - 1].said);
  const last = answered.at(-1);
  return { answered, lost, untold, twice: answered.filter(({ page }) => page.twice !== 0), isGone: lost.includes(last) || untold.includes(last) };
}
const NOT_SAID = "this build does not say which of its lines are drawn";

/**
 * What became of the lines while something was done to the computer: every look at the window finds it there, on the same page,
 * with every line that was said, each once, and the newest one in sight. `mayBeLate`: a computer that is kept busy may show a line
 * late, or not answer at once. That is only told; at the end every one has to stand there all the same.
 */
export function linesHeld(run, { mayBeLate = false } = {}) {
  const { wrong, seen } = stood(run);
  if (wrong) return wrong;
  const looks = seen.slice(Math.max(0, seen.findIndex((one) => one.page?.lines)));
  const said = looks.at(-1).said ?? 0;
  if (said < 5) return unmeasured(`only ${said} lines were said`);
  const screen = onScreen(looks);
  if (!screen) return unmeasured(looks.some((one) => one.page) ? NOT_SAID : "the page never answered");
  const { answered, lost, untold, twice, isGone } = screen;
  const silent = looks.length - answered.length;
  const least = mayBeLate ? 0.5 : 0.8;
  if (answered.length < looks.length * least || !looks.slice(-3).some((one) => one.page)) return unmeasured(`the page answered only ${answered.length} of ${looks.length} times, or not at the end`);
  const late = new Set([...withoutNewest(looks), ...lost, ...untold]).size;
  const mistakes = [
    ["the window was gone", looks.filter((one) => one.shows !== "window" || !one.visible).length],
    ["its page was loaded again", looks.at(-1).pages - looks[0].pages],
    ["a line was drawn twice", twice.length],
    ["a line that was said was not on the screen", mayBeLate ? 0 : new Set([...lost, ...untold]).size],
    ["the newest line was not in the window", mayBeLate ? 0 : withoutNewest(looks).length],
    ["a line was still missing at the end", isGone || !answered.slice(-3).some((one) => one.page.newest) ? 1 : 0]
  ].filter(([, times]) => times);
  if (mistakes.length) return failed(`${mistakes.map(([words, times]) => `${words} (${times} times)`).join(" · ")}, looked at ${looks.length} times`);
  return passed(`${answered.at(-1).page.told} lines said and each on the screen once${late ? `, some later than a second (${late} of ${looks.length} looks)` : ""}${silent ? `, the page did not answer at once ${silent} of ${looks.length} times` : ""}`);
}

/**
 * Window test 9: a screen 1024 wide and letters twice as large. The page has to be drawn that large (it then counts half as many
 * points as the window has), and from 3 s on nothing of it may stand outside: no line, no page to scroll sideways, and the end of
 * the newest line is always there. How it looks is judged by a person, from `picture`.
 */
export function narrow(run, { letters, picture, lang = "en" }) {
  const { wrong, seen } = stood(run);
  if (wrong) return wrong;
  const settled = seen.filter((one) => one.page?.lines && one.at >= seen[0].at + 3_000);
  if (!settled.length) return unmeasured("no line stood in the window");
  const width = ({ size: [wide], scale = 1 }) => wide / scale;
  const [screen] = settled.map(({ display: [, , wide], scale = 1 }) => wide / scale);
  if (screen > 1100) return unmeasured(`the screen was ${screen} wide, not 1024`);
  // A build from before the window's own words could be chosen does not say in which language they are: it was English then.
  const spoke = settled.find((one) => (one.page.lang || "en") !== lang);
  if (spoke) return unmeasured(`the window's own words were not in "${lang}" (${spoke.page.lang || "it does not say"})`);
  const small = settled.find((one) => one.page.wide * letters / 100 > width(one) * 1.05);
  if (small) return unmeasured(`the letters were not ${letters}%: the page counts ${small.page.wide} points in a window ${width(small)} wide`);
  const behind = withoutNewest(seen).filter((one) => settled.includes(one));
  const mistakes = [
    ["the window stood partly outside the screen", (one) => one.shows !== "window" || !one.visible || !isWhole(one)],
    ["the page could be moved sideways", (one) => one.page.beyond],
    ["a line was cut off at the side", (one) => one.page.cut !== 0],
    ["the end of the newest line was not in the window", (one) => behind.includes(one)]
  ].map(([words, is]) => [words, settled.filter(is).length]).filter(([, times]) => times);
  const look = picture ? `; to look at: ${picture}` : "; no picture of it";
  if (mistakes.length) return failed(`${mistakes.map(([words, times]) => `${words} (${times} of ${settled.length} times)`).join(" · ")}${look}`);
  return passed(`letters at ${letters}% on a screen ${screen} wide: the window whole, no line cut off and the newest one there all ${settled.length} times${look}`);
}

/** What the app says of each step of `--changes` (src-tauri/src/smoke/changes.rs). */
const CHANGED = { person: /ok: another person in the call: (.+)$/, second: /ok: a second call during the first: (.+)$/, killed: /ok: page process ended with (\d+ lines: every line was back once after \d+ ms.*)$/ };

/** Window tests 8, 7 (our half) and 2 with every line, in one call: the app does them itself and says each one. */
export function changes(run) {
  const wrong = app(run);
  if (wrong) return wrong;
  const said = Object.entries(CHANGED).map(([step, words]) => [step, run.lines.map(({ text }) => text.match(words)?.[1]).find(Boolean)]);
  const missing = said.filter(([, words]) => !words).map(([step]) => step);
  if (missing.length) return unmeasured(`this build does not say what became of: ${missing.join(", ")} (--changes)`);
  return passed(said.map(([, words]) => words).join(" · "));
}

/** Window test 12: every processor is kept busy. The app's own test runs with limits that are `slow` times as long. */
export function busy(run, { workers, slow }, withLines) {
  const wrong = app(run);
  if (wrong) return wrong;
  if (!run.lines.some(({ text }) => text.includes(`every limit is ${slow} times as long`))) return unmeasured("this build does not know a busy computer (--slow)");
  const window = `${workers} programs kept every processor busy: opened, closed and ended as in the app's own test, no gap, within ${slow} times its limits`;
  // The app's own test has no line in its window: whether the captions stay calm needs a run that has them.
  if (!withLines) return unmeasured(`only the window was (${window}), no line stood in it`);
  const lines = linesHeld(withLines, { mayBeLate: true });
  if (lines.result !== "passed") return { ...lines, words: `with lines in the window: ${lines.words} (without them: ${window})` };
  return passed(`${window}; with lines in the window: ${lines.words}`);
}

/**
 * Window test 11: the whole screen is shared. `pictures` holds counts only, one entry for each of the system's ways to take one:
 * `control` the share of a window of ours, that anybody may see, in its own colour; `around` the share of the paper behind
 * everything; `paper` how much of the paper shows where the call window stands, and `one` the share of its most common colour.
 * The app says that its window is left out (`left_out`). That has to be true, and a picture in which nothing can be told is none.
 */
export function shared(run, pictures) {
  const { wrong, seen } = stood(run);
  if (wrong) return wrong;
  const good = pictures.filter((one) => !one.why && one.control > 0.9 && one.around > 0.9);
  if (!good.length) return unmeasured(`no picture of the screen that shows other windows (${pictures.map((one) => `${one.way}: ${one.why ?? `control ${one.control}, paper ${one.around}`}`).join("; ")})`);
  const promise = seen.map((one) => one.left_out).find((read) => read) ?? "nothing";
  const isIn = ({ paper, one }) => paper < 0.98 && one < 0.98;
  const inside = good.filter(isIn);
  const ways = (all) => all.map(({ way }) => way).join(", ");
  if (promise === "Shown") return inside.length ? passed(`the window says that others see it, and they do (${ways(inside)})`) : failed(`the window says that others see it, and nobody does (${ways(good)})`);
  if (inside.length) return failed(`the window says it is left out (${promise}), and it stands in the picture taken with ${ways(inside)}`);
  return passed(`the window says it is left out (${promise}), and it is in none of the pictures (${ways(good)})`);
}

/** "No freeze over 0.05 s" (40-QUALITY.md, section 5, test 10). */
const FREEZE_MS = 50;
/** So many seconds at the beginning and the end of hours may pass before the watch stands. They are told. */
const UNWATCHED_S = 5;
/** What the app and its page may grow from minute 10 to the end: the bounds of the hour-long run (soak-mac.mjs, soak-windows.ps1). */
const GROWS_MB = { app: 48, page: 96 };

/** The page looks at its clock every 10 ms, on Windows every 16: so much of the time between two looks may be no freeze (freezes.rs). */
const TIMER_MS = 16;
/** The clocks of the page and of the app are read one after the other: a place may be so many ms off. */
const APART_MS = 30;

/**
 * How much of a pause of the page (`[when it began, ms]`) is its own: what the machine stood still at the same time is not.
 * `apart`: so far beside it the machine's may stand and still be the same moment.
 */
export function ownPart([at, ms], machine, apart = 0) {
  const [begin, end] = [at - apart, at + ms + apart];
  const held = machine.map(([from, late]) => [Math.max(from, begin), Math.min(from + late, end)]).filter(([from, to]) => to > from).sort((a, b) => a[0] - b[0]);
  let [own, last] = [ms, begin];
  for (const [from, to] of held) {
    if (to <= last) continue;
    own -= to - Math.max(from, last);
    last = to;
  }
  return Math.max(0, own);
}

/**
 * Window test 10: the window stands for `minutes` with a line every two seconds. `memory` is one row a minute, `{ minute, app, page }`
 * in MB. Flat: from minute 10 on (a third of a shorter run) neither grows by more than the hour-long run allows. A second in
 * which nobody watched the page is never a calm one.
 */
export function long(run, memory, { minutes }) {
  const { wrong, seen } = stood(run);
  if (wrong) return wrong;
  const watched = seen.filter((one) => Array.isArray(one.late) && Array.isArray(one.machine));
  // The first look of a page only begins the watch, and each answer has everything since the one before it: a look without an answer
  // is no hole when one with an answer comes after it on the same page (smoke/freezes.rs). What is before the first and behind the
  // last answer nobody watched.
  const begun = seen[seen.indexOf(watched[0]) - 1] ?? watched[0];
  const seconds = watched.length ? Math.round((watched.at(-1).at - begun.at) / 1_000) : 0;
  if (seconds < minutes * 60 - UNWATCHED_S) return unmeasured(`the page was watched in ${seconds} of ${minutes * 60} seconds`);
  const screen = onScreen(seen);
  if (!screen) return unmeasured(NOT_SAID);
  if (screen.answered.length < seen.length * 0.9) return unmeasured(`the page answered only ${screen.answered.length} of ${seen.length} times`);
  const said = seen.at(-1).said ?? 0;
  if (said < minutes * 30 * 0.98) return unmeasured(`only ${said} lines were said in ${minutes} minutes`);
  const start = Math.min(10, Math.floor(minutes / 3));
  const settled = memory.filter(({ minute, app, page }) => minute >= start && app > 0 && page > 0);
  if (settled.length < (minutes - start) * 0.9) return unmeasured(`the memory was read in ${settled.length} of ${minutes - start} minutes`);
  const mistakes = [];
  const gone = seen.filter((one) => one.shows !== "window" || !one.visible);
  if (gone.length) mistakes.push(`the window was gone ${gone.length} of ${seen.length} times`);
  if (seen.at(-1).pages !== seen[0].pages) mistakes.push(`its page was loaded ${seen.at(-1).pages - seen[0].pages} times more`);
  const behind = withoutNewest(seen).filter((one) => seen.indexOf(one) >= 3);
  if (behind.length) mistakes.push(`the newest line was not in the window ${behind.length} of ${seen.length - 3} times`);
  const onItsWay = seen.filter((one, i) => i >= 3 && one.page && one.page.newest !== true && !behind.includes(one)).length;
  if (screen.twice.length) mistakes.push(`a line was drawn twice ${screen.twice.length} times`);
  const missed = new Set([...screen.lost, ...screen.untold]);
  if (missed.size) mistakes.push(`a line that was said was not on the screen ${missed.size} of ${seen.length} times`);
  const machine = seen.flatMap((one) => one.machine ?? []);
  const late = watched.flatMap((one) => one.late);
  // A freeze that was surely the page's own and surely too long is a failure. What may have been one is told with its length.
  const parts = late.map((one) => ({ at: one[0], ms: ownPart(one, machine), sure: ownPart(one, machine, APART_MS) - TIMER_MS })).filter(({ ms }) => ms > FREEZE_MS);
  const own = parts.filter(({ sure }) => sure > FREEZE_MS).map(({ at, ms }) => [at, ms]).sort((a, b) => b[1] - a[1]);
  const maybe = parts.filter(({ sure }) => sure <= FREEZE_MS).map(({ ms }) => ms);
  if (own.length) mistakes.push(`${own.length} freezes over ${FREEZE_MS} ms: ${own.slice(0, 5).map(([at, ms]) => `${ms} ms at ${Math.floor(at / 60_000)}:${String(Math.floor(at / 1000) % 60).padStart(2, "0")}`).join(", ")}`);
  const [first, last] = [settled[0], settled.at(-1)];
  const grew = Object.entries(GROWS_MB).map(([what, most]) => ({ what, most, by: last[what] - first[what] }));
  for (const { what, most, by } of grew) if (by >= most) mistakes.push(`the ${what} grew by ${by.toFixed(1)} MB from minute ${first.minute} to ${last.minute}, ${most} are allowed`);
  const held = late.length - parts.length;
  const numbers = `${minutes} minutes, watched for ${seconds} s, ${said} lines; ${grew.map(({ what }) => `${what} ${first[what].toFixed(1)} MB in minute ${first.minute}, ${last[what].toFixed(1)} MB in minute ${last.minute}`).join("; ")}; ${own.length} freezes of the page's own over ${FREEZE_MS} ms${maybe.length ? `, ${maybe.length} that may have been over it (at most ${Math.max(...maybe)} ms)` : ""}${held ? `, ${held} more while the machine itself stood still` : ""}${onItsWay ? `; ${onItsWay} times the line that had just come was not wholly there yet, and at the next look it was` : ""}`;
  return mistakes.length ? failed(`${mistakes.join(" · ")} (${numbers})`) : passed(numbers);
}

/**
 * The window for hours with nobody looking into its page (--unwatched): only what the app itself knows of it, and pictures from
 * outside. `pictures` are pairs, some seconds apart: `same` when nothing had changed, though a line comes every two seconds (null: no
 * picture). At `at` the process of its page was ended, with all lines in it; `after` is the pair of pictures of the new page.
 */
export function unwatched(run, memory, { minutes, at, who = "", pictures, after }) {
  const { wrong, seen } = stood(run);
  if (wrong) return wrong;
  if (!at) return unmeasured(`no process was ended${who && ` (${who})`}`);
  const [before, later] = [seen.filter((one) => one.at < at), seen.filter((one) => one.at >= at)];
  const long = Math.round((before.at(-1)?.at - before[0]?.at) / 60_000);
  const said = before.at(-1)?.said ?? 0;
  if (!(long >= minutes / 2) || said < long * 30 * 0.98) return unmeasured(`only ${said} lines were said in ${long || 0} minutes`);
  const taken = pictures.filter(({ same }) => same !== null);
  if (!taken.length || !after || after.same === null) return unmeasured("no pictures of the window could be compared");
  const mistakes = [];
  const loads = run.lines.filter((one) => one.at < at && /loaded again|built anew|failed \d+ times/.test(one.text));
  if (loads.length) mistakes.push(`the app loaded the page again ${loads.length} times, the first time in minute ${Math.floor((loads[0].at - before[0].at) / 60_000)}`);
  const gone = before.filter((one) => one.shows !== "window" || !one.visible || !one.drawn);
  if (gone.length) mistakes.push(`the window was gone ${gone.length} of ${before.length} times`);
  for (const { minute } of taken.filter(({ same }) => same)) mistakes.push(`the window showed the same picture for some seconds in minute ${minute}`);
  const settled = memory.filter(({ minute, app, page }) => minute >= Math.min(10, minutes / 3) && minute < long && app > 0 && page > 0);
  if (!settled.length) return unmeasured("the memory was not read");
  const [first, last] = [settled[0], settled.at(-1)];
  for (const [what, most] of Object.entries(GROWS_MB)) if (last[what] - first[what] >= most) mistakes.push(`the ${what} grew by ${(last[what] - first[what]).toFixed(1)} MB from minute ${first.minute} to ${last.minute}, ${most} are allowed`);
  const back = later.find((one) => one.shows === "window" && one.drawn && one.pages > before.at(-1).pages);
  const took = back && back.at - at;
  if (!back) mistakes.push(`the page never came back after its process was ended with ${said} lines said${later.at(-1)?.shows === "bar" ? ", and only the small bar was left" : ""}`);
  else if (took > 3_000) mistakes.push(`the page came back only after ${took} ms, with ${said} lines said`);
  if (back && after.same) mistakes.push("the new page showed the same picture for some seconds");
  const numbers = `${long} minutes in which nobody looked into the page, ${said} lines; ${Object.keys(GROWS_MB).map((what) => `${what} ${first[what].toFixed(1)} MB in minute ${first.minute}, ${last[what].toFixed(1)} MB in minute ${last.minute}`).join("; ")}; in all ${taken.length} pairs of pictures it had drawn; its process was ended with ${said} lines said: a new page had drawn ${took} ms later, and it draws`;
  return mistakes.length ? failed(mistakes.join(" · ")) : passed(numbers);
}

/** The call windows among the app's windows: they stay on top and are never smaller than this (`place.rs`, LEAST; the small bar is lower). */
const callWindows = (windows) => windows.filter((w) => w.onTop && w.width >= 800 && w.height >= 500);
export const callWindow = (windows) => callWindows(windows)[0] ?? null;

/**
 * What a recording's own script has to say when everything stood still from second 70 to 130: nothing was recorded in that
 * minute. It touches the second minute and the third, and no other: the fourth has to be there again, both sides, with sound.
 * The recording may leave that minute out or count it; more than that minute may not be missing.
 */
export function heldStill(words) {
  if (/^(mic|system)\.wav grew .* in minute [23]\.$/.test(words) || /side was silent in minute [23] \(/.test(words)) return true;
  const [, says, took] = words.match(/^(?:The recording says it is|The Ogg file plays) ([\d.]+) s\b.*; it recorded for ([\d.]+) s\.$/) ?? [];
  return took - says > 0 && took - says <= 70;
}

/** A tenth of a second at least this loud (of 32,767) holds sound: the voices of the test play at about -20 dB, a silence is nothing. */
const SOUNDS = 100;
/** So many seconds at both ends of a held minute are left out: what the app or the device still had is written there. */
const EDGE_S = 1.5;

/** How many seconds between two samples hold sound. */
function soundIn(samples, from, to) {
  let tenths = 0;
  for (let at = Math.max(0, Math.round(from)); at + RATE / 10 <= Math.min(samples.length, to); at += RATE / 10) {
    if (Math.sqrt(samples.subarray(at, at + RATE / 10).reduce((sum, one) => sum + one * one, 0) / (RATE / 10)) >= SOUNDS) tenths += 1;
  }
  return Math.round(tenths / 10);
}

/**
 * The app fills what is missing with silence, so the right length says nothing of the sound (timeline.rs). What the file has of the
 * time in which the app stood still, from sample `from` on for `seconds`, beside as long a time before it; and what the app says.
 */
export function heldSound(sides, { from, seconds }, log) {
  const long = seconds - 2 * EDGE_S;
  const of = (begin) => [sides.mic, sides.system].map((side) => soundIn(side, begin, begin + long * RATE));
  const [before, held] = [of(from - (EDGE_S + long) * RATE), of(from + EDGE_S * RATE)];
  const silent = before.findIndex((one) => one < long / 10);
  if (silent >= 0) return `whether the sound of that minute is in the file was not measured: before it the ${["microphone", "computer"][silent]}'s side has only ${before[silent]} s of sound`;
  const numbers = `of the ${Math.round(long)} s in the middle of it the file has ${held[0]} s of the microphone's sound and ${held[1]} s of the computer's (as long before: ${before[0]} s and ${before[1]} s)`;
  if (held.every((one, side) => one >= before[side] * 0.8)) return `${numbers}: it is all there`;
  const lost = held.every((one, side) => one <= before[side] * 0.05) ? "that minute is lost" : "a part of it is lost";
  return `${numbers}: ${lost}, silence stands in its place, and the app's log says${log.length ? `: ${log.join(" · ")}` : " nothing of it"}`;
}

/**
 * How often the opening of the computer's sound did not come back (two-taps.mjs). `lines`: what TapLook --opens said; `times`: how
 * many openings were asked for. One that hangs for good ends them, so the count says after how many.
 */
export function openings(lines, times) {
  const [good, hung, back] = ["ms", "hangs", "back"].map((what) => lines.filter((one) => one[what] !== undefined && one.back !== false && (what !== "ms" || one.try > 0)));
  const error = lines.find((one) => one.error)?.error;
  const tries = new Set(lines.filter((one) => one.try > 0).map((one) => one.try)).size;
  const firsts = good.flatMap(({ ms }) => ms).map(({ block }) => block).filter((ms) => ms !== undefined).sort((a, b) => a - b);
  const mute = good.filter(({ ms }) => ms.some(({ block }) => block === undefined)).length;
  const numbers = `${firsts.length ? `the first sound usually came after ${firsts[Math.floor(firsts.length / 2)]} ms, at the latest after ${firsts.at(-1)}` : "no sound ever came"}${mute ? `; ${mute} opened and brought nothing in 5 s` : ""}${error ? `; it ended with "${error}"` : ""}`;
  if (hung.length) {
    const steps = [...new Set(hung.flatMap(({ hangs }) => hangs).filter((step) => step !== "open"))].join(", ");
    return failed(`${hung.length} of ${Math.max(tries, 1)} openings did not come back in 10 s (it stood in: ${steps}), ${back.length ? `${back.length} of them did after ${back.map(({ after }) => `${Math.round(after / 100) / 10} s`).join(", ")}` : "and never did in three minutes"}; ${numbers}`);
  }
  if (error || tries < times || mute || !lines.some((one) => one.over)) return unmeasured(`${tries} of ${times} openings; ${numbers}`);
  return passed(`${times} openings, each came back; ${numbers}`);
}

/**
 * A real recording, with something done to the computer in the middle (call.mjs). `summary` is what the hour-long run's own
 * script found (soak-*.mjs, .ps1), `seen` the app's windows every few seconds, `done` what was done and when it was over.
 * `expected`: whether that script had to say so because of it, so it is no failure here.
 */
export function call({ summary, seen, done, startedAt, endedAt }, { words, expected = null, needs = [], window = true }) {
  if (!summary) return unmeasured("the recording's own script ended without a summary");
  // Nothing can be done to a recording that never began, and that is the finding.
  const never = summary.failures.find((words) => words.startsWith("No recording started"));
  if (never) return failed(never);
  const missing = new Set(needs.filter((what) => !done.some((one) => one.what === what)));
  if (missing.size) return unmeasured(`it was not done: ${[...missing].join(", ")}`);
  const wrong = summary.failures.filter((words) => !expected?.(words));
  if (wrong.length) return failed(wrong.join(" · "));
  // The app that people have today has no such window.
  if (!window) return passed(`${words}; this app has no call window`);
  // The window may take its time to come. From then on it has to stand until the recording ends.
  const during = seen.filter(({ at }) => at >= startedAt + 20_000 && at <= endedAt - 5_000);
  if (!during.length) return unmeasured("nobody looked at the windows");
  const gone = during.filter(({ windows }) => !callWindow(windows));
  if (gone.length === during.length) return failed("the call window never came");
  if (gone.length) return failed(`the call window was not there ${gone.length} of ${during.length} times, the first time ${Math.round((gone[0].at - startedAt) / 1000)} s after the recording started`);
  return passed(`${words}; the window stood all ${during.length} times it was looked for`);
}

/** So long the app may take to say that nothing is recorded: one opening with the computer's sound and one without, 5 s each, and a look at them. */
const TOLD_IN = 15_000;
/** After the yes the recording begins by itself. macOS needs a moment for it, and the second opening too. */
const BEGINS_IN = 12_000;
/** To list a program's windows takes a script about a second on a full machine. Whoever stands still does not answer at all. */
const ANSWERS_IN = 6_000;
const inSeconds = (ms) => `${(ms / 1000).toFixed(1)} s`;

/** From the yes for the microphone to the beginning of the recording. macOS asks for the microphone first and then for the computer's sound, and
 *  the first yes is enough to record. Null: it began before anybody said yes, so not because of it. */
export const afterYes = (began, yesAt) => (yesAt.length && began >= yesAt[0] ? Math.round(began - yesAt[0]) : null);
/** From the last yes, the one for the computer's sound, to the app's line that it is open. Null: there is no such line. */
export function soundAfter(lines, yesAt) {
  const open = lines.split("\n").find((line) => line.endsWith("capture: the computer has opened its sound"));
  return open && yesAt.length ? Math.max(0, Number(open.split(" ")[0]) - yesAt.at(-1)) : null;
}
/** Whether a sound file grew too little between two looks: more than ten seconds are missing. The looks are not a minute apart: what else is
 *  looked at takes up to half a minute, and not the same each time. */
export const tooLittle = (grew, between) => grew < between - 10;

/**
 * The first recording while a question of macOS stands on the screen (soak-mac.mjs, `startBehind`): `own` is about the app, `other` about another
 * program. That the recording itself was whole is `call`'s to say.
 */
export function question(found) {
  if (!found) return unmeasured("the recording's own script never came to the question");
  const { kind, stands, looks, silent, slowest, told, began, yes, after, sound, hears } = found;
  if (!stands) return unmeasured("macOS asked nothing");
  if (!looks) return unmeasured("nobody looked whether the app went on");
  if (silent) return failed(`the app stood still behind the question: it did not answer ${silent} of ${looks} times`);
  if (slowest > ANSWERS_IN) return failed(`the app stood still behind the question for up to ${inSeconds(slowest)}`);
  const unanswered = yes.find((one) => one !== "pressed yes");
  if (!yes.length || unanswered !== undefined) return unmeasured(`the question could not be answered: ${unanswered || "no yes was pressed"}`);
  const went = `the app went on behind macOS's question (${looks} looks, the slowest ${inSeconds(slowest)})`;
  if (kind === "own") {
    if (told.length) return failed(`the app gave up while its own question stood: ${told[0].words}`);
    if (after === null) return failed("no recording began by itself after the yes");
    if (after > BEGINS_IN) return failed(`the recording began only ${inSeconds(after)} after the yes for the microphone`);
    if (sound === null) return failed("the computer's sound never came after the yes for it");
    if (sound > BEGINS_IN) return failed(`the computer's sound came only ${inSeconds(sound)} after the yes for it`);
    return passed(`${went}, the recording began by itself ${inSeconds(after)} after the yes for the microphone, and the computer's sound came ${inSeconds(sound)} after its own`);
  }
  if (began !== null) return began > TOLD_IN ? failed(`the recording began only ${inSeconds(began)} after the press`) : passed(`${went}, and it recorded what it could ${inSeconds(began)} after the press`);
  if (told.length < 2) return failed(`${told.length} of 2 presses were told that nothing is recorded, within half a minute each`);
  const late = told.find((one) => one.after > TOLD_IN);
  if (late) return failed(`that nothing is recorded was told only ${inSeconds(late.after)} after the press`);
  // Its second question may stand, and then no program gets the computer's sound.
  if (!hears) return unmeasured("the other program heard nothing after its answers: its question may not be over");
  return passed(`${went}; both presses were told after ${told.map((one) => inSeconds(one.after)).join(" and ")}: ${told[0].words}`);
}

/** In each of many calls the window has this long to come. From then on it stands until the call is nearly over. */
const COMES_IN = 10_000;
const NEARLY_OVER = 5_000;

/**
 * Many calls in one run of the app (call.mjs, `fifty`): `calls` says when each started and ended, the long one at the end too, `seen`
 * the app's windows about every second. That each started, ended and was sent, that the app lived and what it holds is the
 * recording's own script's to say.
 */
export function manyCalls({ summary, calls, seen }, asked) {
  if (!summary) return unmeasured("the recording's own script ended without a summary");
  const made = summary.calls ?? 0;
  if (summary.failures.length) return failed(`${summary.failures.join(" · ")} (${made} of ${asked} calls were made and sent)`);
  if (made < asked || calls.length < asked) return failed(`only ${Math.min(made, calls.length)} of ${asked} calls were made`);
  const during = calls.map(({ startedAt, endedAt }) => seen.filter(({ at }) => at >= startedAt && at <= endedAt).map(({ at, windows }) =>
    ({ after: at - startedAt, before: endedAt - at, all: callWindows(windows).length })));
  const numbers = (is) => during.flatMap((looks, i) => (is(looks) ? [i + 1] : []));
  // Three looks at least while it has to stand: with fewer it could be gone in between.
  const unseen = numbers((looks) => looks.filter(({ after, before }) => after >= COMES_IN && before >= NEARLY_OVER).length < 3);
  if (unseen.length) return unmeasured(`the windows were looked at too seldom in ${unseen.length} of ${asked} calls: ${unseen.join(", ")}`);
  const twice = numbers((looks) => looks.some(({ all }) => all > 1));
  if (twice.length) return failed(`two call windows at once in call ${twice.join(", ")}`);
  const came = during.map((looks) => looks.find(({ all }) => all)?.after ?? null);
  const missing = numbers((looks) => !looks.some(({ all }) => all));
  if (missing.length) return failed(`the call window never came in ${missing.length} of ${asked} calls: ${missing.join(", ")}`);
  const late = came.flatMap((after, i) => (after > COMES_IN ? [`${i + 1} (${Math.round(after / 1000)} s)`] : []));
  if (late.length) return failed(`the call window came later than ${COMES_IN / 1000} s in ${late.length} of ${asked} calls: ${late.join(", ")}`);
  const gone = during.flatMap((looks, i) => {
    const first = looks.find(({ after, before, all }) => after > came[i] && before >= NEARLY_OVER && !all);
    return first ? [`${i + 1} (after ${Math.round(first.after / 1000)} s)`] : [];
  });
  if (gone.length) return failed(`the call window went away before the end of ${gone.length} of ${asked} calls: ${gone.join(", ")}`);
  const between = calls.slice(1).map(({ startedAt }, i) => seen.filter(({ at }) => at > calls[i].endedAt && at < startedAt));
  const went = between.filter((looks) => looks.some(({ windows }) => !callWindow(windows))).length;
  return passed(`${asked} calls in one run of the app: each was sent, the call window came in every one of them within ${Math.ceil(Math.max(...came) / 1000)} s (${COMES_IN / 1000} are allowed) and stood until its end, never two at once; it was gone again after ${went} of ${between.length}`);
}

/** A minute of soak.csv, by the names in its first line. The Windows script puts every value in quotes. */
export function minutes(csv) {
  const [names, ...rows] = csv.trim().split(/\r?\n/).map((line) => line.split(",").map((cell) => cell.replace(/^"|"$/g, "")));
  return rows.map((row) => Object.fromEntries(names.map((name, i) => [name, row[i]])));
}

const middle = (numbers) => {
  const sorted = [...numbers].sort((a, b) => a - b);
  const half = Math.floor(sorted.length / 2);
  return sorted.length % 2 ? sorted[half] : (sorted[half - 1] + sorted[half]) / 2;
};

/** The promise: at most a tenth more. Under one point of one core nobody can tell the two apart. */
const MORE = 1.1;
const POINT = 1;

/**
 * The recording's own bar stands on top in every recording of both apps: at most 420 wide and 84 high. The captions of today's app are
 * 460 wide and at least 118 high (caption_overlay_size_for in overlay/geometry.rs).
 */
const captionsWindow = { today: (windows) => windows.some((w) => w.onTop && w.width >= 440 && w.height >= 100), new: (windows) => Boolean(callWindow(windows)) };

/**
 * How much of the processor a recording with captions takes, against the app that people have today, both on this machine and in turn:
 * `runs` is `{ app: "today" | "new", summary, minutes, seen, startedAt, endedAt }`. 100 is one core, the app and its page together.
 */
export function processor(runs) {
  const measured = [];
  for (const [i, { app, summary, minutes: rows, seen, startedAt, endedAt }] of runs.entries()) {
    const name = `run ${i + 1} (${app} app)`;
    if (!summary) return unmeasured(`${name}: the recording's own script ended without a summary`);
    // What goes wrong in today's app is not the new one's fault.
    if (summary.failures.length) return (app === "new" ? failed : unmeasured)(`${name}: ${summary.failures.join(" · ")}`);
    // Without its window there are no captions on the screen, and the number says nothing.
    const during = seen.filter(({ at }) => at >= startedAt + 20_000 && at <= endedAt - 5_000);
    const empty = during.filter(({ windows }) => !captionsWindow[app](windows));
    if (!during.length || empty.length) return unmeasured(`${name}: its captions window was not there ${empty.length} of the ${during.length} times it was looked for`);
    // The first minute has the start of the recording in it.
    const cores = rows.filter((row) => row.phase === "recording" && Number(row.minute) >= 2 && row.app_cpu_pct !== "" && row.webview_cpu_pct !== "")
      .map((row) => Number(row.app_cpu_pct) + Number(row.webview_cpu_pct));
    if (cores.length < 3 || cores.some((n) => !(n > 0))) return unmeasured(`${name}: only ${cores.length} minutes were measured, or one of them is 0`);
    measured.push({ app, took: middle(cores) });
  }
  const of = (app) => measured.filter((run) => run.app === app).map((run) => run.took);
  const [today, now] = [of("today"), of("new")];
  if (today.length < 2 || now.length < 2) return unmeasured("each app has to be measured twice");
  const mean = (list) => list.reduce((sum, n) => sum + n, 0) / list.length;
  const say = (list) => list.map((n) => n.toFixed(1)).join(" and ");
  const words = `of one core, the app and its page together: today's app ${say(today)} %, the new one ${say(now)} % (${mean(now) >= mean(today) ? "+" : ""}${Math.round((mean(now) / mean(today) - 1) * 100)} %, at most +10 % is allowed)`;
  const more = (a, b) => a > b * MORE && a - b > POINT;
  // The machine is shared with others: when the two runs of one app are further apart than the two apps may be, nobody knows.
  const restless = [today, now].some((list) => more(Math.max(...list), Math.min(...list)));
  if (restless) return unmeasured(`two runs of the same app are too far apart to tell: ${words}`);
  return more(mean(now), mean(today)) ? failed(words) : passed(words);
}
