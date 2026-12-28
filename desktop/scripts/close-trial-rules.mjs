// What the close trial (close-trial.mjs) decides by: which way ends the app in which state, and what is red. Pure, so that
// it is tested on any computer (src/closeTrial.test.ts).

export const STATES = ["just ended", "upload waits", "no internet", "called off"];
/** The setup alone is silent (/S); with a window its marked buttons are pressed, as a person does it. */
export const WAYS = ["Restart Manager", "setup", "setup with a window", "uninstaller", "uninstaller with a window"];
/** Longer than this, and the app did not end by itself: Restart Manager ends an app by force after 30 s, and it exits with 0 then too. */
export const LONGEST_MS = 10_000;

/**
 * The state and the way of one round. `ways`: "mixed" (every ninth by the setup, the others by Restart Manager alone; nine and
 * four states share no divisor, so each state has its turn), "setup" (only that) or "others" (the other three in turn).
 */
export function plan(number, ways) {
  const state = STATES[number % STATES.length];
  if (ways === "mixed") return { state, by: number % 9 === 8 ? "setup" : "Restart Manager" };
  if (ways === "setup") return { state, by: "setup" };
  if (ways === "others") return { state, by: WAYS[2 + (Math.floor(number / STATES.length) % 3)] };
  throw new Error(`There is no way "${ways}": mixed, setup or others.`);
}

/**
 * The times of an end by a setup or an uninstaller, in ms. `ms` is the app's own: from the last look at which the setup had not
 * asked it to end yet, until it was gone. When nobody saw the setup ask, or the app was gone before, it counts from the start
 * of the setup. The others are since that start: when it asked, when the recording was kept, when the app was gone, when nobody
 * but the setup held its file, and when the setup was done.
 */
export function times(seen, goneAt, keptAt) {
  const since = (at) => (at === null ? null : at - seen.begun);
  const asked = seen.asked !== null && goneAt !== null && seen.asked <= goneAt ? seen.asked : null;
  return {
    ms: goneAt === null ? null : goneAt - (asked ?? seen.begun),
    asked: since(asked), keptAfter: since(keptAt), gone: since(goneAt), free: since(seen.free), done: since(seen.ended),
  };
}

/** What a recording may be shorter or longer than the time it ran: the key's way to the app and back. */
export const SLACK_MS = 2500;

/**
 * What is wrong with the length of a recording's file. `ran`: how long it had run when somebody began to stop it, or when
 * the end was begun; `until`: how long it ran at most. One that the end stops runs on until the setup has asked and the app is gone: a
 * setup with a window waits for a person.
 */
export function wrongLength(fileMs, ran, until = ran) {
  if (fileMs >= ran - SLACK_MS && fileMs <= until + SLACK_MS) return null;
  return `ran for ${until === ran ? ran : `${ran} to ${until}`} ms and is ${fileMs} ms long.`;
}

/**
 * How long a recording ran that the end stopped, from `at`, when it began: at least until the setup asked, when somebody saw
 * that, else until the setup was begun; at the most until the app was gone.
 */
export function ranUntilTheEnd(at, seen, goneAt) {
  const { asked } = times(seen, goneAt, null);
  return { ran: seen.begun + (asked ?? 0) - at, until: goneAt - at };
}

/** What is wrong with one end; nothing when it went well. `setup`: what the watcher of the setup saw (setup-watch-windows.ps1). */
export function problems(row) {
  const found = [];
  if (row.panicked) found.push(`the app panicked: ${row.panicked}`);
  if (row.exit !== 0) found.push(`the app ended with ${row.exit}, not by itself.`);
  if (row.answered !== "0") found.push(`${row.by} answered ${row.answered}.`);
  if (row.ms === null || !(row.ms <= LONGEST_MS)) found.push(`the end took ${row.ms} ms, so the app was ended by force.`);
  if (row.hung) found.push("the quit hung, and the app ended without it.");
  // One that was just stopped too: an end in the middle of finishing its files can leave some that no start can read.
  if (!row.kept) found.push("the recording was not kept before the app ended.");
  const { setup } = row;
  if (!setup) return found;
  if (setup.ended === null) found.push(`the ${row.by} still ran after three minutes.`);
  if (setup.failed) found.push(`the ${row.by} said that something failed.`);
  if (row.by.startsWith("uninstaller")) {
    if (setup.program || setup.version !== null) found.push("EchoLedger is still installed.");
  } else if (!setup.program || setup.version !== setup.before) found.push("EchoLedger was not set up again.");
  if (row.by.endsWith("with a window") && !setup.questioned) found.push("the app was closed without a question.");
  return found;
}
