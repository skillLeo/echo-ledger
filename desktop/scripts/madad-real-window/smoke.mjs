// Starts the app's own test of the call window (`--smoke-test --call-window`, src-tauri/src/smoke.rs) and hears what it says, line by line.
import { spawn } from "node:child_process";
import { performance } from "node:perf_hooks";

/** The time of day that no change of the computer's clock can move. */
export const now = () => Math.round(performance.timeOrigin + performance.now());
export const sleep = (ms) => new Promise((done) => setTimeout(done, ms));

/** `limit`: a test that keeps the window open, or the computer busy, needs longer than the app's own one. */
export function smoke(program, more = [], limit = 180_000) {
  const child = spawn(program, ["--smoke-test", "--call-window", ...more], { stdio: ["ignore", "pipe", "pipe"] });
  const lines = [];
  const waiting = new Set();
  const hear = (stream) => {
    let rest = "";
    stream.setEncoding("utf8").on("data", (some) => {
      const parts = (rest + some).split(/\r?\n/);
      rest = parts.pop();
      for (const text of parts.filter(Boolean)) {
        lines.push({ at: now(), text });
        console.log(`  ${text}`);
      }
      waiting.forEach((look) => look());
    });
  };
  hear(child.stdout);
  hear(child.stderr);
  const ended = new Promise((done) => {
    const late = setTimeout(() => { lines.push({ at: now(), text: `failed: still running after ${limit / 1000} s` }); child.kill("SIGKILL"); }, limit);
    child.on("error", (error) => { clearTimeout(late); lines.push({ at: now(), text: `failed: it did not start (${error.code})` }); done({ code: null, lines }); });
    child.on("close", (code) => { clearTimeout(late); done({ code, lines }); });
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
  return { ended, said, pid: child.pid };
}
