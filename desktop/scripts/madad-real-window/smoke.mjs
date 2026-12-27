// Starts the app's own test of the call window (`--smoke-test --call-window`, src-tauri/src/smoke.rs) and hears what it says,
// line by line; and reads what the programs answer that do something to the computer (screen-*, computer-windows.ps1).
import { spawn } from "node:child_process";
import { performance } from "node:perf_hooks";
import { standing } from "./verdict.mjs";

/** The time of day that no change of the computer's clock can move. */
export const now = () => Math.round(performance.timeOrigin + performance.now());
export const sleep = (ms) => new Promise((done) => setTimeout(done, ms));

/** The apps that still run: a test that breaks leaves none behind for the next one ({@link endAll}). */
const running = new Set();

/**
 * `limit`: a test that keeps the window open, or the computer busy, needs longer than the app's own one. `quiet`: how the window
 * stands is heard and not printed, three hours of it are ten thousand lines.
 */
export function smoke(program, more = [], limit = 180_000, { quiet = false } = {}) {
  const child = spawn(program, ["--smoke-test", "--call-window", ...more], { stdio: ["ignore", "pipe", "pipe"] });
  running.add(child);
  const lines = [];
  const waiting = new Set();
  const hear = (stream) => {
    let rest = "";
    stream.setEncoding("utf8").on("data", (some) => {
      const parts = (rest + some).split(/\r?\n/);
      rest = parts.pop();
      for (const text of parts.filter(Boolean)) {
        lines.push({ at: now(), text });
        if (!quiet || !/\bstands \{/.test(text)) console.log(`  ${text}`);
      }
      waiting.forEach((look) => look());
    });
  };
  hear(child.stdout);
  hear(child.stderr);
  const ended = new Promise((done) => {
    const late = setTimeout(() => { lines.push({ at: now(), text: `failed: still running after ${limit / 1000} s` }); child.kill("SIGKILL"); }, limit);
    child.on("error", (error) => { clearTimeout(late); running.delete(child); lines.push({ at: now(), text: `failed: it did not start (${error.code})` }); done({ code: null, lines }); });
    child.on("close", (code) => { clearTimeout(late); running.delete(child); done({ code, lines }); });
  });
  /** When a line like `what` came; null when the app ended before it. */
  const said = (what) => Promise.race([
    new Promise((done) => {
      const look = () => { const line = lines.find(({ text }) => what.test(text)); if (line) { waiting.delete(look); done(line.at); } };
      waiting.add(look);
      look();
    }),
    ended.then(() => null)
  ]);
  return { ended, said, lines, pid: child.pid };
}

/** Ends every app that still runs, and waits until it has gone, ten seconds at most. */
export async function endAll() {
  await Promise.all([...running].map((child) => Promise.race([new Promise((done) => { child.once("close", done); child.kill("SIGKILL"); }), sleep(10_000)])));
}

/** Waits until the window was seen standing `times` times with a line in it. False when the app ended before. */
export async function stands(call, times) {
  let over = false;
  call.ended.then(() => (over = true));
  while (!over) {
    if (standing(call.lines).filter((one) => one.page?.lines).length >= times) return true;
    await sleep(100);
  }
  return false;
}

/** What a program answered: always JSON. Anything else is said as it is. */
export function answer(text) {
  try {
    return JSON.parse(text);
  } catch {
    throw new Error(`that is no answer: ${text.slice(0, 200) || "nothing"}`);
  }
}
