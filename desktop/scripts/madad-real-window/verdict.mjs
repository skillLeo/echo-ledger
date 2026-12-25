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

/** Window test 2 with lines: the page's process is ended at `at`. The window says how it stands once a second, so "back in 2 s" is seen within 3. */
export function killed(run, at) {
  const { wrong, seen } = stood(run);
  if (wrong) return wrong;
  const before = seen.findLast((one) => one.at < at);
  if (!before?.page?.lines) return unmeasured("no line stood in the window before its process was ended");
  if (!seen.some((one) => one.pages > before.pages)) return unmeasured("its process was not ended: it is still the same page");
  const back = seen.find((one) => one.at > at && one.pages > before.pages && (one.page?.lines ?? 0) >= before.page.lines);
  if (!back) return failed(`the ${before.page.lines} lines never came back`);
  const took = back.at - at;
  if (took > 3_000) return failed(`all lines are back, but only after ${took} ms`);
  return passed(`the page's process was ended with ${before.page.lines} lines in the window: ${back.page.lines} lines stood in it ${took} ms later`);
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
 * Window test 9: a screen 1024 wide and letters twice as large. The page has to be drawn that large (it then counts half as many
 * points as the window has), and from 3 s on nothing of it may stand outside: no line, no page to scroll sideways, and the end of
 * the newest line is always there. How it looks is judged by a person, from `picture`.
 */
export function narrow(run, { letters, picture }) {
  const { wrong, seen } = stood(run);
  if (wrong) return wrong;
  const settled = seen.filter((one) => one.page?.lines && one.at >= seen[0].at + 3_000);
  if (!settled.length) return unmeasured("no line stood in the window");
  const width = ({ size: [wide], scale = 1 }) => wide / scale;
  const [screen] = settled.map(({ display: [, , wide], scale = 1 }) => wide / scale);
  if (screen > 1100) return unmeasured(`the screen was ${screen} wide, not 1024`);
  const small = settled.find((one) => one.page.wide * letters / 100 > width(one) * 1.05);
  if (small) return unmeasured(`the letters were not ${letters}%: the page counts ${small.page.wide} points in a window ${width(small)} wide`);
  const mistakes = [
    ["the window stood partly outside the screen", (one) => one.shows !== "window" || !one.visible || !isWhole(one)],
    ["the page could be moved sideways", (one) => one.page.beyond],
    ["a line was cut off at the side", (one) => one.page.cut !== 0],
    ["the end of the newest line was not in the window", (one) => one.page.newest !== true]
  ].map(([words, is]) => [words, settled.filter(is).length]).filter(([, times]) => times);
  const look = picture ? `; to look at: ${picture}` : "; no picture of it";
  if (mistakes.length) return failed(`${mistakes.map(([words, times]) => `${words} (${times} of ${settled.length} times)`).join(" · ")}${look}`);
  return passed(`letters at ${letters}% on a screen ${screen} wide: the window whole, no line cut off and the newest one there all ${settled.length} times${look}`);
}

/** Window test 12: every processor is kept busy. The app's own test runs with limits that are `slow` times as long. */
export function busy(run, { workers, slow }) {
  const wrong = app(run);
  if (wrong) return wrong;
  if (!run.lines.some(({ text }) => text.includes(`every limit is ${slow} times as long`))) return unmeasured("this build does not know a busy computer (--slow)");
  return passed(`${workers} programs kept every processor busy: opened, closed and ended as in the app's own test, no gap, within ${slow} times its limits`);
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

/**
 * A real recording, with something done to the computer in the middle (call.mjs). `summary` is what the hour-long run's own
 * script found (soak-*.mjs, .ps1), `seen` the app's windows every few seconds, `done` what was done and when it was over.
 * `expected`: whether that script had to say so because of it, so it is no failure here.
 */
export function call({ summary, seen, done, startedAt, endedAt }, { words, expected = null, needs = [] }) {
  if (!summary) return unmeasured("the recording's own script ended without a summary");
  const missing = needs.filter((what) => !done.some((one) => one.what === what));
  if (missing.length) return unmeasured(`it was not done: ${missing.join(", ")}`);
  const wrong = summary.failures.filter((words) => !expected?.(words));
  if (wrong.length) return failed(wrong.join(" · "));
  // The window may take its time to come. From then on it has to stand until the recording ends.
  const during = seen.filter(({ at }) => at >= startedAt + 20_000 && at <= endedAt - 5_000);
  if (!during.length) return unmeasured("nobody looked at the windows");
  const gone = during.filter(({ windows }) => !callWindow(windows));
  if (gone.length === during.length) return failed("the call window never came");
  if (gone.length) return failed(`the call window was not there ${gone.length} of ${during.length} times, the first time ${Math.round((gone[0].at - startedAt) / 1000)} s after the recording started`);
  return passed(`${words}; the window stood all ${during.length} times it was looked for`);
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
