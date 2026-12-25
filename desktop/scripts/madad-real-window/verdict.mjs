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

/** Window test 13: somebody types in another program while the window opens. `typing` is what the typist wrote down. */
export function typing(run, typing) {
  const wrong = app(run);
  if (wrong) return wrong;
  const when = moments(run.lines);
  const inTime = when && typing.times.filter((at) => at >= when.recording && at <= when.end);
  if (!inTime?.length) return unmeasured("nothing was typed while the window opened and closed");
  const { missing, strange, inOrder } = arrived(typing.text, typing.times);
  // The app that starts may come to the front as any app does. That is before a call and not this test.
  const before = missing.filter(({ at }) => at < when.recording);
  const during = missing.filter(({ at }) => at >= when.recording && at <= when.end);
  const starting = before.length ? `; ${before.length} went astray as the app itself started, before the recording` : "";
  if (during.length) return failed(`${during.length} of ${inTime.length} numbers typed during the call are not in the other program, the first ${during[0].at - when.recording} ms after the recording started${starting}`);
  if (!inOrder || strange.length > before.length + 1) return failed(`every number is there, but not as it was typed (${strange.length} strange pieces)`);
  const lost = (typing.lostFront ?? []).filter(({ at }) => at >= when.recording && at <= when.end);
  if (lost.length) return failed(`every number arrived, but the other program was not in front ${lost.length} times, the first time ${lost[0].at - when.recording} ms after the recording started (${lost[0].to})`);
  return passed(`${inTime.length} numbers typed into another program while the window opened, closed and was killed: every one arrived${starting}`);
}

/** Window test 14: the computer's clock jumps. `jumps` are the hours it was really off, read back each time. */
export function clock(run, jumps) {
  const wrong = app(run);
  if (wrong) return wrong;
  const when = moments(run.lines);
  const seen = jumps.filter(({ at, hours }) => when && at >= when.open && at <= when.end && Math.abs(hours) > 0.9);
  if (!seen.length) return unmeasured("the clock did not jump while the call was recorded");
  return passed(`the clock was an hour off for ${Math.round((seen.at(-1).at - seen[0].at) / 1000)} s of the recording: no gap, right length, no window lost`);
}

/** The call window among the app's windows: it stays on top and is never smaller than this (`place.rs`, LEAST; the small bar is lower). */
export const callWindow = (windows) => windows.find((w) => w.onTop && w.width >= 800 && w.height >= 500) ?? null;

/**
 * A real recording, with something done to the computer in the middle (call.mjs). `summary` is what the hour-long run's own
 * script found (soak-*.mjs, .ps1), `seen` the app's windows every few seconds, `done` what was done and when it was over.
 * `expected`: what that script must say because of it, so it is no failure here.
 */
export function call({ summary, seen, done, startedAt, endedAt }, { words, expected = null, needs = [] }) {
  if (!summary) return unmeasured("the recording's own script ended without a summary");
  const missing = needs.filter((what) => !done.some((one) => one.what === what));
  if (missing.length) return unmeasured(`it was not done: ${missing.join(", ")}`);
  const wrong = summary.failures.filter((words) => !expected?.test(words));
  if (wrong.length) return failed(wrong.join(" · "));
  // The window may take its time to come. From then on it has to stand until the recording ends.
  const during = seen.filter(({ at }) => at >= startedAt + 20_000 && at <= endedAt - 5_000);
  if (!during.length) return unmeasured("nobody looked at the windows");
  const gone = during.filter(({ windows }) => !callWindow(windows));
  if (gone.length === during.length) return failed("the call window never came");
  if (gone.length) return failed(`the call window was not there ${gone.length} of ${during.length} times, the first time ${Math.round((gone[0].at - startedAt) / 1000)} s after the recording started`);
  return passed(`${words}; the window stood all ${during.length} times it was looked for`);
}
