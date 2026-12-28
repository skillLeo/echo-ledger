// The close trial (desktop-close-trial.yml, MX-96): which way ends the app in which state, and what it calls red. It runs on
// GitHub's Windows machines only; what it decides by is tested here.
import { readFileSync } from "node:fs";
import { join, resolve } from "node:path";
import { describe, expect, it } from "vitest";
// @ts-expect-error a plain Node script without types
import { LONGEST_MS, STATES, WAYS, plan, problems, ranUntilTheEnd, times, wrongLength } from "../scripts/close-trial-rules.mjs";

const root = resolve(__dirname, "../..");
const read = (path: string) => readFileSync(join(root, path), "utf8").replaceAll("\r\n", "\n");
const script = read("desktop/scripts/close-trial.mjs");
const watch = read("desktop/scripts/setup-watch-windows.ps1");
const workflow = read(".github/workflows/desktop-close-trial.yml");

type Planned = { state: string; by: string };
const all = (ways: string): Planned[] => Array.from({ length: 200 }, (_, number) => plan(number, ways));
const count = (rounds: Planned[], state: string, by: string) => rounds.filter((r) => r.state === state && r.by === by).length;

/** What the watcher writes of a setup that went well, in ms since 1970. */
const seen = { begun: 1000, asked: 1800, free: 2300, ended: 4600, held: [], questioned: false, failed: false, version: "2.3.0", before: "2.3.0", program: true };
const good = { number: 109, state: "upload waits", by: "setup", answered: "0", exit: 0, ms: 300, kept: true, hung: false, panicked: "" };

describe("which way ends the app in which state", () => {
  it("ends every state by a setup too, in the usual two hundred", () => {
    const rounds = all("mixed");
    for (const state of STATES) expect(count(rounds, state, "setup"), state).toBeGreaterThanOrEqual(5);
    expect(rounds.filter((r) => r.by === "Restart Manager").length).toBeGreaterThan(150);
    // Also on each machine of forty alone.
    for (const first of [0, 40, 80, 120, 160]) {
      expect(new Set(rounds.slice(first, first + 40).filter((r) => r.by === "setup").map((r) => r.state))).toEqual(new Set(STATES));
    }
  });

  it("ends each state fifty times when only the setup is tried", () => {
    for (const state of STATES) expect(count(all("setup"), state, "setup")).toBe(50);
  });

  it("tries the setup with a window and both uninstallers in every state, equally often", () => {
    const rounds = all("others");
    for (const state of STATES) {
      for (const by of ["setup with a window", "uninstaller", "uninstaller with a window"]) expect(count(rounds, state, by), `${state}, ${by}`).toBeGreaterThanOrEqual(16);
    }
    expect(new Set(rounds.map((r) => r.by)).size).toBe(3);
  });

  it("knows no other choice, and the workflow offers exactly these", () => {
    expect(() => plan(0, "none")).toThrow(/none/);
    const offered = workflow.match(/\n {6}by:\n[^]*?options: \[([^\]]+)\]/)![1].split(", ");
    for (const ways of offered) expect(WAYS).toContain(plan(0, ways).by);
    expect(offered).toEqual(["mixed", "setup", "others"]);
  });
});

describe("the times of an end by a setup", () => {
  it("counts the app's time from when the setup asked until the app was gone, and keeps the setup's own beside it", () => {
    expect(times(seen, 2100, 2000)).toEqual({ ms: 300, asked: 800, keptAfter: 1000, gone: 1100, free: 1300, done: 3600 });
  });

  it("counts from the start of the setup when nobody saw it ask, or saw it too late", () => {
    expect(times({ ...seen, asked: null }, 2100, null)).toMatchObject({ ms: 1100, asked: null, keptAfter: null });
    expect(times({ ...seen, asked: 2500 }, 2100, null)).toMatchObject({ ms: 1100, asked: null });
  });

  it("says nothing of an app that is still there", () => {
    expect(times(seen, null, null)).toMatchObject({ ms: null, gone: null });
  });
});

describe("what the close trial calls red", () => {
  it("nothing of a good end", () => {
    expect(problems(good)).toEqual([]);
    expect(problems({ ...good, setup: seen })).toEqual([]);
  });

  it("an app that was ended by force, by whichever way", () => {
    for (const by of WAYS) expect(problems({ ...good, by, ms: LONGEST_MS + 1 }).join(), by).toMatch(/ended by force/);
    expect(problems({ ...good, ms: null })).toHaveLength(1);
    expect(LONGEST_MS).toBe(10_000);
  });

  it("not a setup that is slow by itself while the app ended at once: that is written only", () => {
    const slow = { ...seen, asked: 16_000, free: 16_600, ended: 19_600 };
    expect(problems({ ...good, setup: slow, ...times(slow, 16_300, null) })).toEqual([]);
    // Without the moment it asked, nobody knows, and it is red.
    expect(problems({ ...good, setup: slow, ...times({ ...slow, asked: null }, 16_300, null) }).join()).toMatch(/ended by force/);
  });

  it("a panic, another exit, a quit that hung, a recording that was not kept, an answer that was no yes", () => {
    expect(problems({ ...good, panicked: "thread 'main' panicked at x" }).join()).toMatch(/panicked at x/);
    expect(problems({ ...good, exit: 1 }).join()).toMatch(/ended with 1/);
    expect(problems({ ...good, hung: true }).join()).toMatch(/hung/);
    expect(problems({ ...good, kept: false }).join()).toMatch(/not kept/);
    expect(problems({ ...good, answered: "351" }).join()).toMatch(/351/);
  });

  it("a setup or uninstaller that did not do its work, never ended, or said that something failed", () => {
    expect(problems({ ...good, setup: { ...seen, version: "0.0.1" } }).join()).toMatch(/not set up/);
    expect(problems({ ...good, setup: { ...seen, program: false } }).join()).toMatch(/not set up/);
    expect(problems({ ...good, setup: { ...seen, ended: null } }).join()).toMatch(/still ran/);
    expect(problems({ ...good, setup: { ...seen, failed: true } }).join()).toMatch(/failed/);
    const away = { ...seen, version: null, program: false };
    expect(problems({ ...good, by: "uninstaller", setup: away })).toEqual([]);
    expect(problems({ ...good, by: "uninstaller", setup: seen }).join()).toMatch(/still installed/);
  });

  it("one with a window that closed the app without asking the person", () => {
    for (const by of ["setup with a window", "uninstaller with a window"]) {
      const setup = by.startsWith("un") ? { ...seen, version: null, program: false } : seen;
      expect(problems({ ...good, by, setup }).join()).toMatch(/without a question/);
      expect(problems({ ...good, by, setup: { ...setup, questioned: true } })).toEqual([]);
    }
  });
});

describe("the length of a recording", () => {
  it("is as long as it ran, and never shorter", () => {
    expect(wrongLength(8370, 8000)).toBeNull();
    expect(wrongLength(5400, 8000)).toMatch(/ran for 8000 ms and is 5400 ms long/);
    expect(wrongLength(10_600, 8000)).toMatch(/10600 ms long/);
    expect(wrongLength(undefined, 8000)).toMatch(/undefined/);
  });

  it("may go on until the app was gone when the end stopped it, and still loses nothing", () => {
    expect(wrongLength(10_883, 8000, 11_000)).toBeNull();
    expect(wrongLength(13_600, 8000, 11_000)).toMatch(/8000 to 11000 ms/);
    expect(wrongLength(5400, 8000, 11_000)).toMatch(/5400 ms long/);
  });
});

describe("a recording that the setup ends", () => {
  // As on Windows 11 on Arm: the person said OK 3.1 s after the setup was started, and the app was gone after 4.7 s.
  const slow = { ...seen, begun: 100_000, asked: 103_100, free: 106_000, ended: 113_000 };

  it("has to be there until the setup asked, not only until it was started", () => {
    const { ran, until } = ranUntilTheEnd(92_000, slow, 104_700);
    expect({ ran, until }).toEqual({ ran: 11_100, until: 12_700 });
    expect(wrongLength(11_400, ran, until)).toBeNull();
    expect(wrongLength(5600, ran, until)).toMatch(/5600 ms long/);
    expect(wrongLength(8400, ran, until)).toMatch(/8400 ms long/);
  });

  it("counts from the start of the setup when nobody saw it ask", () => {
    expect(ranUntilTheEnd(92_000, { ...slow, asked: null }, 104_700)).toEqual({ ran: 8000, until: 12_700 });
  });
});

describe("the script and its watcher", () => {
  it("wait for the copy that an uninstaller starts, and judge it when its work is done or it gave up", () => {
    expect(watch).toMatch(/if \(\$null -eq \$empty -and \(Did-It\)\) \{ \$empty = \$now \}/);
    expect(watch).toMatch(/\$looked - \$empty -gt 500\) \{ \$ended = \$empty; break \}/);
    expect(watch).toMatch(/\$now - \$quiet -gt 15000\) \{ \$ended = \$quiet;/);
    // Seen on Windows 11 on Arm: a setup or an uninstaller that just started was taken for another program for good, and nobody
    // pressed its button. So only what was there before is left out, by number and name, and never the setup itself.
    expect(watch).toMatch(/function Known\(\$One\) \{ "\$\(\$One\.Id\) \$\(\$One\.ProcessName\)" \}/);
    expect(watch).not.toMatch(/\$strangers\.(?:Add\(|Contains\(\$one\.Id\))/);
    expect(watch).toMatch(/if \(\$one\.Id -eq \$Started\.Id -and -not \$Started\.HasExited\) \{ \$one; continue \}/);
  });

  it("run on GitHub's machines only", () => {
    expect(watch.indexOf("runs on GitHub's runners only.")).toBeGreaterThan(-1);
    expect(watch.indexOf("runs on GitHub's runners only.")).toBeLessThan(watch.indexOf("Start-Process"));
    expect(script.indexOf("runs on a GitHub Windows runner only")).toBeLessThan(script.indexOf("mkdirSync(dir"));
  });

  it("see the end of the app while the setup still runs: the setup over a running app never blocks the trial", () => {
    const round = script.slice(script.indexOf("async function round("), script.indexOf("// ---- All of them"));
    // The app is gone before this one starts: it puts the program back after an uninstaller.
    expect(round.match(/\bsetup\(\)/g)).toHaveLength(1);
    expect(round).toMatch(/if \(by\.startsWith\("uninstaller"\)\) setup\(\);/);
    expect(round.indexOf("setup();")).toBeGreaterThan(round.indexOf("app.code === null"));
  });

  it("count how long a recording ran until the keys that stop it were pressed", () => {
    expect(script).toMatch(/recording\.ran = Date\.now\(\) - recording\.at;\n +await ask\("shortcut"\);\n +recording\.until = Date\.now\(\) - recording\.at;/);
    // Only a start and stop() press them.
    expect(script.match(/ask\("shortcut"\)/g)).toHaveLength(2);
  });

  it("prove on every run that an app which does not end is red", () => {
    expect(workflow).toMatch(/--never-ends true/);
    expect(script).toMatch(/if \(neverEnds\)/);
  });
});
