// What became of the sentences of a real recording (captions.mjs): every one that was said has to stand in the call's lines
// exactly once, on its own side, also when nobody answered for two minutes in the middle. Nothing here touches a computer,
// so lines.test.mjs tries every case.

const seconds = (ms) => Math.round(ms / 1000);
const few = (list) => `${list.slice(0, 5).join(", ")}${list.length > 5 ? ", …" : ""}`;

/** The lines of the file that captions.mjs writes. One that was cut off as the machine stopped is none. */
export const read = (text) => text.split("\n").flatMap((line) => {
  try {
    return line.trim() ? [JSON.parse(line)] : [];
  } catch {
    return [];
  }
});

/**
 * `events` as captions.mjs wrote them. `away` is `{from, to}`, when nobody answered, or null. While the server was away and
 * for `settles` after it, a sentence may be missing (the call says so by itself), but never stand there twice.
 * Null: all is well. Else the words for what is not.
 */
export function wrongIn(events, { startedAt, endedAt, away = null, settles = 45_000, quiet = 60_000 }) {
  const said = new Map();
  for (const { at, side, said: number } of events) if (number) said.set(number, { at: said.get(number)?.at ?? at, side });
  if (!said.size) return "no captions: the app opened no stream, or nothing was heard on it";
  const last = events.findLast((one) => one.lines);
  if (!last) return "the app never sent the lines of the call";

  const found = new Map();
  // Twice in one line is twice as well: so it looks when two streams have heard the same end of a sentence.
  for (const line of last.lines) for (const number of line.numbers) found.set(number, [...(found.get(number) ?? []), line.side]);
  const unknown = [...found.keys()].filter((number) => !said.has(number));
  if (unknown.length) return `${unknown.length} sentences stand in the lines that nobody said (${few(unknown)})`;
  const twice = [...found].filter(([, sides]) => sides.length > 1).map(([number]) => number);
  if (twice.length) return `${twice.length} sentences stand in the lines twice (${few(twice)})`;
  const strayed = [...found].filter(([number, [side]]) => said.get(number).side !== side).map(([number]) => number);
  if (strayed.length) return `${strayed.length} sentences stand on the wrong side (${few(strayed)})`;

  const under = last.lines.flatMap((line) => line.translated.filter((number) => !line.numbers.includes(number)));
  if (under.length) return `${under.length} translations stand under another sentence (${few(under)})`;

  const excused = (at) => away !== null && at >= away.from - 10_000 && at <= away.to + settles;
  // The last seconds before the stop: the stream may close in the middle of a sentence.
  const counted = [...said].filter(([, { at }]) => at <= endedAt - 5_000 && !excused(at));
  const missing = counted.filter(([number]) => !found.has(number)).map(([number, { at }]) => `${number} at ${seconds(at - startedAt)} s`);
  if (missing.length) return `${missing.length} of ${counted.length} sentences are in no line (${few(missing)})`;

  // Both sides have to be heard all the time, or a call without captions would pass. The time without an answer counts as none.
  const [out, back] = away ? [away.from - 10_000, away.to + settles] : [Infinity, Infinity];
  const counts = (at) => (at <= out ? at : Math.max(out, at - (back - out)));
  for (const side of ["me", "them"]) {
    const times = [startedAt + 20_000, ...counted.filter(([, one]) => one.side === side).map(([, { at }]) => at), endedAt - 5_000].sort((x, y) => x - y);
    const gap = times.findIndex((at, i) => i > 0 && counts(at) - counts(times[i - 1]) > quiet);
    if (gap > 0) return `no captions of ${side} from ${seconds(times[gap - 1] - startedAt)} s to ${seconds(times[gap] - startedAt)} s`;
  }
  // Two lines of one side at the same time are the same sound twice.
  for (const side of ["me", "them"]) {
    const own = last.lines.filter((line) => line.side === side && line.to !== null).sort((a, b) => a.from - b.from);
    const double = own.findIndex((line, i) => i > 0 && own[i - 1].to - line.from > 1_000);
    if (double > 0) return `two lines of ${side} stand for the same ${seconds(own[double - 1].to - own[double].from)} s of sound, ${seconds(own[double].from)} s after the start`;
  }
  return null;
}

/** For the table: how much was counted. */
export function counts(events) {
  const lines = events.findLast((one) => one.lines)?.lines ?? [];
  const said = new Set(events.flatMap((one) => one.said ?? []));
  return { streams: events.filter((one) => one.opened).length, sentences: said.size, lines: lines.length, translated: lines.filter((line) => line.translated.length).length };
}
