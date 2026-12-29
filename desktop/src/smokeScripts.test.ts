// The smoke-test scripts of the CI workflows, run against stand-in apps: passing, failing, hanging and crashing. The Mac
// script needs PlistBuddy, so this runs on a Mac only; the workflows run the real app with it on every runner.
import { execFileSync, spawnSync } from "node:child_process";
import { chmodSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";
import { afterEach, describe, expect, it } from "vitest";

const script = resolve(__dirname, "../scripts/smoke-mac.sh");
let dirs: string[] = [];

/** A folder that looks like EchoLedger.app, whose binary is this shell script. */
function fakeApp(body: string): { app: string; home: string } {
  const root = mkdtempSync(join(tmpdir(), "smoke-script-"));
  dirs.push(root);
  const app = join(root, "EchoLedger.app");
  mkdirSync(join(app, "Contents/MacOS"), { recursive: true });
  const plist = join(app, "Contents/Info.plist");
  execFileSync("/usr/libexec/PlistBuddy", ["-c", "Add :CFBundleExecutable string fake", plist]);
  const binary = join(app, "Contents/MacOS/fake");
  writeFileSync(binary, `#!/bin/sh\n${body}\n`);
  chmodSync(binary, 0o755);
  const home = join(root, "home");
  mkdirSync(home);
  return { app, home };
}

/** As CI runs it (GITHUB_ACTIONS=true: CI checks the signature in its own step, and branch builds are ad hoc). */
function run(app: string, home: string, limit: string, ci = true, more?: string) {
  const env: NodeJS.ProcessEnv = { ...process.env, HOME: home };
  if (ci) env.GITHUB_ACTIONS = "true";
  else delete env.GITHUB_ACTIONS;
  return spawnSync("sh", [script, app, limit, ...(more ? [more] : [])], { env, encoding: "utf8" });
}

afterEach(() => {
  dirs.forEach((d) => rmSync(d, { recursive: true, force: true }));
  dirs = [];
});

describe.runIf(process.platform === "darwin")("smoke-mac.sh", () => {
  it("passes an app that says its windows were ready and exits 0, and asks for the smoke test", () => {
    const { app, home } = fakeApp(`[ "$1" = "--smoke-test" ] || exit 9\necho "[echoledger] smoke test: ok: 5 windows" >&2`);
    const result = run(app, home, "20");
    expect(result.stdout).toContain("Smoke test passed");
    expect(result.status).toBe(0);
  }, 30_000);

  // D-168: 2.0.3 was installed unsigned (ad hoc): macOS gave it silent microphone buffers, since its permissions belong
  // to the pinned certificate. Before an install (outside CI) the smoke test refuses such an app, without starting it.
  it("outside CI refuses an app that isn't signed with the pinned certificate, before starting it", () => {
    const { app, home } = fakeApp(`echo started > "$HOME/started"\necho "[echoledger] smoke test: ok: 5 windows" >&2`);
    const result = run(app, home, "20", false);
    expect(result.stdout).toContain("not signed with the pinned EchoLedger certificate");
    expect(result.stdout).toContain("microphone");
    expect(result.status).toBe(1);
    expect(existsSync(join(home, "started"))).toBe(false);
  }, 30_000);

  it("hands the app each word of what is asked besides", () => {
    const { app, home } = fakeApp(`[ "$#" = 6 ] && [ "$2 $3 $4 $5 $6" = "--call-window --stands 60 --words 1" ] || exit 9\necho "[echoledger] smoke test: ok" >&2`);
    expect(run(app, home, "20", true, "--call-window --stands 60 --words 1").status).toBe(0);
    expect(run(app, home, "20").status).toBe(1);
  }, 30_000);

  it("fails a non-zero exit", () => {
    const { app, home } = fakeApp(`echo "[echoledger] smoke test: failed" >&2\nexit 3`);
    const result = run(app, home, "20");
    expect(result.stdout).toContain("exited with 3");
    expect(result.status).toBe(1);
  }, 30_000);

  it("fails an exit 0 that never said ok (another instance took it, say)", () => {
    const { app, home } = fakeApp("exit 0");
    const result = run(app, home, "20");
    expect(result.stdout).toContain("without saying");
    expect(result.status).toBe(1);
  }, 30_000);

  it("kills a hang at the limit and fails", () => {
    const { app, home } = fakeApp("exec sleep 300");
    const result = run(app, home, "2");
    expect(result.stdout).toContain("still running after 2 s");
    expect(result.status).toBe(1);
  }, 30_000);

  it("fails on a new EchoLedger crash report and ignores another app's", () => {
    const crash = fakeApp(`mkdir -p "$HOME/Library/Logs/DiagnosticReports"\necho report > "$HOME/Library/Logs/DiagnosticReports/echoledger-desktop-2026.ips"\necho "smoke test: ok" >&2`);
    const crashed = run(crash.app, crash.home, "20");
    expect(crashed.stdout).toContain("new crash reports");
    expect(crashed.status).toBe(1);
    const other = fakeApp(`mkdir -p "$HOME/Library/Logs/DiagnosticReports"\necho report > "$HOME/Library/Logs/DiagnosticReports/Safari-2026.ips"\necho "smoke test: ok" >&2`);
    expect(run(other.app, other.home, "20").status).toBe(0);
  }, 60_000);
});

const MAC_DMGS: [string, string][] = [["EchoLedger-mac-apple-silicon/EchoLedger_1.5.0_aarch64.dmg", "dmg"], ["EchoLedger-mac-intel/EchoLedger_1.5.0_x64.dmg", "dmg"]];
/** What the Windows build's artifact holds when its release job downloads it by name (straight into `downloaded`). */
const WINDOWS_FILES: [string, string][] = [["EchoLedger_1.5.0_x64-setup.exe", "installer"], ["EchoLedger_1.5.0_x64-setup.exe.sig", "sig"]];

/** What GitHub has for a tag: nothing, a hidden page (a draft; of a beta as a pre-release), or a page that is public. */
type ReleasePage = "none" | "hidden" | "public";

/** A release job's script, run with a stand-in for `gh` that logs its arguments and lists this page of the tag. */
function runReleaseStep(tag: string, page: ReleasePage, file = "desktop-mac.yml", files = MAC_DMGS) {
  const workflow = readFileSync(resolve(__dirname, `../../.github/workflows/${file}`), "utf8");
  const step = workflow.slice(workflow.indexOf("- name: Attach to the release of this tag"));
  const body = step.slice(step.indexOf("run: |") + "run: |".length).split("\n").map((line) => line.replace(/^ {10}/, "")).join("\n");
  const root = mkdtempSync(join(tmpdir(), "release-step-"));
  dirs.push(root);
  for (const [path, text] of files) {
    mkdirSync(join(root, "downloaded", path, ".."), { recursive: true });
    writeFileSync(join(root, "downloaded", path), text);
  }
  mkdirSync(join(root, "bin"));
  const log = join(root, "gh.log");
  const list = join(root, "pages");
  writeFileSync(list, page === "none" ? "" : `${[tag, page === "hidden", tag.includes("-")].join("\t")}\n`);
  const gh = join(root, "bin", "gh");
  writeFileSync(gh, `#!/bin/sh\necho "$*" >> "${log}"\n[ "$1" != api ] || cat "${list}"\n`);
  chmodSync(gh, 0o755);
  const result = spawnSync("sh", ["-e", "-c", body], {
    cwd: root,
    encoding: "utf8",
    env: { ...process.env, PATH: `${join(root, "bin")}:${process.env.PATH}`, TAG: tag, GH_REPO: "someone/app", GITHUB_STEP_SUMMARY: join(root, "summary") },
  });
  const calls = existsSync(log) ? readFileSync(log, "utf8").trim().split("\n") : [];
  return { status: result.status, stdout: result.stdout, stderr: result.stderr, calls };
}

describe.runIf(process.platform !== "win32")("the release job", () => {
  /** The question for the pages, always the first thing that is asked (ciWorkflows.test.ts holds it word for word). */
  const LIST = /^api -X GET --paginate repos\/someone\/app\/releases\?per_page=100 /;

  it("attaches both DMGs to the hidden page of the tag, a beta's too, and makes no page itself", () => {
    const { status, stderr, calls } = runReleaseStep("v1.5.0-beta.1", "hidden");
    expect(status, stderr).toBe(0);
    expect(calls).toHaveLength(2);
    expect(calls[0]).toMatch(LIST);
    expect(calls[1]).toMatch(/^release upload v1\.5\.0-beta\.1 --clobber /);
    expect(calls[1]).toContain("EchoLedger_1.5.0_aarch64.dmg");
    expect(calls[1]).toContain("EchoLedger_1.5.0_x64.dmg");
  });

  it("a final version's page is not a pre-release, and gets its files the same way", () => {
    const { status, stderr, calls } = runReleaseStep("v1.5.0", "hidden");
    expect(status, stderr).toBe(0);
    expect(calls.join("\n")).not.toContain("--prerelease");
    expect(calls).toHaveLength(2);
    expect(calls[1]).toMatch(/^release upload v1\.5\.0 --clobber (?=.*EchoLedger_1\.5\.0_aarch64\.dmg)(?=.*EchoLedger_1\.5\.0_x64\.dmg)/);
  });

  it("adds nothing to a page that is public already, and says so", () => {
    for (const [file, files] of [["desktop-mac.yml", MAC_DMGS], ["desktop-windows.yml", WINDOWS_FILES]] as const) {
      const { status, stdout, calls } = runReleaseStep("v1.5.0", "public", file, files);
      expect(status, file).toBe(1);
      expect(stdout, file).toContain("::error::v1.5.0: its page is already public");
      expect(calls, file).toHaveLength(1);
      expect(calls[0], file).toMatch(LIST);
    }
  });

  it("Windows attaches its installer only (never the updater's .sig), to the hidden page of the tag", () => {
    const { status, stderr, calls } = runReleaseStep("v1.5.0-beta.1", "hidden", "desktop-windows.yml", WINDOWS_FILES);
    expect(status, stderr).toBe(0);
    expect(calls[0]).toMatch(LIST);
    expect(calls[1]).toMatch(/^release upload v1\.5\.0-beta\.1 --clobber \S*EchoLedger_1\.5\.0_x64-setup\.exe$/);
    expect(calls).toHaveLength(2);
    const final = runReleaseStep("v1.5.0", "hidden", "desktop-windows.yml", WINDOWS_FILES).calls;
    expect(final).toHaveLength(2);
    expect(final[1]).toMatch(/^release upload v1\.5\.0 --clobber \S*EchoLedger_1\.5\.0_x64-setup\.exe$/);
  });

  it("whichever workflow comes first, neither makes a page when the tag has none: both stop and say what to do", () => {
    for (const [file, files] of [["desktop-mac.yml", MAC_DMGS], ["desktop-windows.yml", WINDOWS_FILES]] as const) {
      const { status, stdout, calls } = runReleaseStep("v1.5.0", "none", file, files);
      expect(status, file).toBe(1);
      expect(stdout, file).toContain("::error::v1.5.0: it has no page. Make the hidden one as desktop/RELEASE.md says");
      expect(calls, file).toHaveLength(1);
      expect(calls[0], file).toMatch(LIST);
    }
  });

  it("a Windows artifact with no installer fails the job rather than attaching nothing", () => {
    const { status, stdout, calls } = runReleaseStep("v1.5.0", "hidden", "desktop-windows.yml", [["EchoLedger_1.5.0_x64-setup.exe.sig", "sig"]]);
    expect(status).not.toBe(0);
    expect(stdout).toContain("::error::No installer in the artifact");
    expect(calls.some((call) => call.startsWith("release upload"))).toBe(false);
  });
});

/** A Mac or Windows job's matrix legs for a run: its `include` expression evaluated as GitHub would (its `&&`, `||` and
 * `==` on strings behave as JavaScript's), with `fromJSON`, `format` and `startsWith`, and a run by hand's `inputs`. */
function macMatrix(
  mac: string,
  job: "build" | "smoke",
  github: { event_name: string; ref: string },
  inputs: { intel?: boolean } = {},
): Record<string, string>[] {
  const jobText = mac.slice(mac.indexOf(`\n  ${job}:\n`));
  const block = jobText.slice(jobText.indexOf("include: >-\n") + "include: >-\n".length);
  const folded = block.slice(0, block.indexOf("}}") + 2).split("\n").map((line) => line.trim()).join(" ");
  const expression = folded.slice(folded.indexOf("${{") + 3, folded.lastIndexOf("}}"));
  const format = (text: string, ...args: string[]) => text.replace(/\{(\d)\}/g, (_, at: string) => args[Number(at)]);
  const startsWith = (text: string, start: string) => text.startsWith(start);
  return new Function("github", "inputs", "fromJSON", "format", "startsWith", `return ${expression};`)(github, inputs, JSON.parse, format, startsWith);
}

describe("the workflows run the smoke test", () => {
  const workflow = (name: string) => readFileSync(resolve(__dirname, `../../.github/workflows/${name}`), "utf8");

  it("on both Mac chips, on real runners, with the release job only on tags", () => {
    const mac = workflow("desktop-mac.yml");
    const all = { event_name: "push", ref: "refs/heads/v1.1" };
    expect(macMatrix(mac, "build", all).map((leg) => leg.runner)).toEqual(["macos-15", "macos-15-intel"]);
    expect(macMatrix(mac, "smoke", all).map((leg) => leg.runner)).toEqual(["macos-26", "macos-26-intel"]);
    expect(mac).not.toContain("checks: false");
    expect(mac).toContain("smoke-mac.sh");
    const release = mac.slice(mac.indexOf("  release:"));
    expect(release).toContain("if: startsWith(github.ref, 'refs/tags/v')");
    expect(release).toContain("contents: write");
    // Only the release job may write.
    expect(mac.slice(0, mac.indexOf("jobs:"))).toContain("contents: read");
    expect(mac.match(/contents: write/g)).toHaveLength(1);
  });

  it("combined builds and pull requests build and smoke-test Apple Silicon only; main, v1.1, v* tags and a run with intel Intel too", () => {
    // The merge gate waits for Apple Silicon; Intel on every combined build would double the queue for the macOS runners.
    const mac = workflow("desktop-mac.yml");
    const chips = (event_name: string, ref: string, inputs: { intel?: boolean } = {}) =>
      (["build", "smoke"] as const).map((job) => macMatrix(mac, job, { event_name, ref }, inputs).map((leg) => leg.artifact));
    const both = ["EchoLedger-mac-apple-silicon", "EchoLedger-mac-intel"];
    expect(chips("push", "refs/heads/fix-native/some-fix")).toEqual([["EchoLedger-mac-apple-silicon"], ["EchoLedger-mac-apple-silicon"]]);
    expect(chips("push", "refs/heads/v1.10")).toEqual([["EchoLedger-mac-apple-silicon"], ["EchoLedger-mac-apple-silicon"]]);
    for (const ref of ["refs/heads/v1.1", "refs/heads/main", "refs/tags/v2.3.0"]) expect(chips("push", ref), ref).toEqual([both, both]);
    const silicon = ["EchoLedger-mac-apple-silicon"];
    expect(chips("workflow_dispatch", "refs/heads/ci/train-7")).toEqual([silicon, silicon]);
    expect(chips("workflow_dispatch", "refs/heads/ci/train-7", { intel: true })).toEqual([both, both]);
    // A run by hand follows "intel" on v1.1 and main too (an Apple Silicon check of v1.1 waited about 70 min for Intel);
    // a v* tag is a release and always builds both, by hand too.
    for (const ref of ["refs/heads/v1.1", "refs/heads/main"]) {
      expect(chips("workflow_dispatch", ref), ref).toEqual([silicon, silicon]);
      expect(chips("workflow_dispatch", ref, { intel: false }), ref).toEqual([silicon, silicon]);
      expect(chips("workflow_dispatch", ref, { intel: true }), ref).toEqual([both, both]);
    }
    expect(chips("workflow_dispatch", "refs/tags/v2.3.0")).toEqual([both, both]);
    expect(chips("pull_request", "refs/pull/12/merge")).toEqual([silicon, silicon]);
    // Each smoke leg tests an app its build leg made, on the same chip.
    const build = macMatrix(mac, "build", { event_name: "push", ref: "refs/heads/v1.1" });
    expect(build.map((leg) => [leg.target, leg.label])).toEqual([["aarch64-apple-darwin", "Apple Silicon"], ["x86_64-apple-darwin", "Intel"]]);
  });

  it("a newer push cancels a branch's run, never v1.1's or main's, so each of their pushes is checked whole", () => {
    // Every v1.1 Mac run was cancelled by the next merge's push, so v1.1 never had a whole Mac check.
    for (const name of ["desktop-mac.yml", "desktop-windows.yml"]) {
      const head = workflow(name).slice(0, workflow(name).indexOf("jobs:"));
      const concurrency = head.slice(head.indexOf("concurrency:"));
      expect(concurrency, name).toContain(`group: ${name.replace(".yml", "")}-\${{ github.ref }}\n`);
      expect(concurrency, name).toContain("cancel-in-progress: ${{ github.ref != 'refs/heads/v1.1' && github.ref != 'refs/heads/main' }}\n");
      expect(concurrency, name).not.toContain("cancel-in-progress: true");
    }
  });

  it("on every Windows runner there is", () => {
    const windows = workflow("desktop-windows.yml");
    const branch = macMatrix(windows, "smoke", { event_name: "push", ref: "refs/heads/fix-native/some-fix" });
    expect(branch.map((leg) => leg.runner)).toEqual(["windows-2022", "windows-2025", "windows-11-arm"]);
    expect(branch.every((leg) => leg.artifact === "EchoLedger-windows-x64")).toBe(true);
    expect(windows).toContain("smoke-windows.ps1");
    // The shipped package: the installer is installed silently, the installed app is tested (never the bare exe the
    // build makes), and it is uninstalled again.
    const smoke = windows.slice(windows.indexOf("\n  smoke:"), windows.indexOf("\n  release:"));
    expect(smoke).toContain("name: ${{ matrix.artifact }}\n          path: installer\n");
    expect(windows).not.toContain("EchoLedger-windows-x64-app");
    expect(windows).not.toMatch(/Resolve-Path app\//);
    const install = smoke.split("\n      - ").find((step) => step.startsWith("name: Install it as a person would")) ?? "";
    for (const line of ["-ArgumentList '/S'", "WaitForExit(300000)", "uninstall.exe", "The silent install started the app.", '"INSTALLED_EXE=$($exe.FullName)" >> $env:GITHUB_ENV']) {
      expect(install, line).toContain(line);
    }
    for (const step of smoke.split("\n      - ").filter((s) => /smoke-windows\.ps1|share-check-windows\.ps1/.test(s))) {
      expect(step, step.split("\n")[0]).toContain("-Exe $env:INSTALLED_EXE");
    }
    const names = smoke.split("\n      - ").map((step) => step.split("\n")[0]);
    const order = ["name: Install it as a person would", "name: Run the smoke test", "name: Uninstall it, and the app is gone"].map((n) => names.indexOf(n));
    expect(order.every((at, i) => at > -1 && (i === 0 || at > order[i - 1])), names.join(" | ")).toBe(true);
    // The Share Check must measure on every runner, Arm too: no step of this file may fail without failing the run. Its
    // script frees the place that another window covers and tries again, and is red when nothing was measured.
    const steps = windows.slice(windows.indexOf("\n  smoke:")).split("\n      - ");
    const shareCheck = steps.find((step) => step.startsWith("name: Share Check"));
    expect(shareCheck).toContain("run: ./desktop/scripts/share-check-windows.ps1 -Exe $env:INSTALLED_EXE");
    expect(windows).not.toMatch(/continue-on-error|allow_failure/);
    // Twice as it is, and in between, on the call window's own branches, twice more with that window: what it bears, and, in the
    // app that has a made-up call, how long a word needs (its Mac steps the same).
    const smokes = steps.filter((step) => step.includes("smoke-windows.ps1"));
    const callWindow = "name: The call window, opened, closed and its page killed while a call is recorded";
    const wordsNeed = "name: How long a word needs to the screen, in a new call and after three hours";
    expect(smokes.map((step) => step.split("\n")[0])).toEqual(["name: Run the smoke test", callWindow, wordsNeed, "name: Run it again as a person would on their own PC, without the runner's folder"]);
    const onMac = (name: string) => workflow("desktop-mac.yml").split("\n      - ").find((s) => s.startsWith(name))!;
    for (const step of [smokes[1], onMac(callWindow)]) {
      expect(step).toContain("\n        if: contains(github.ref_name, 'madad')\n");
      expect(step).toMatch(/--call-window'?\n/);
    }
    for (const step of [smokes[2], onMac(wordsNeed)]) {
      expect(step).toContain("\n        if: startsWith(github.ref, 'refs/heads/ci/madad-')\n");
      expect(step).toContain('"--call-window --stands 60 --words $lines"');
      expect(step).toMatch(/lines in 1,? 3000/);
    }
    expect(smokes.filter((step) => step.includes("--call-window"))).toHaveLength(2);
  });

  it("the Share Check is green only when something was measured, and a window seen in a capture is never tried again", () => {
    const script = readFileSync(resolve(__dirname, "../scripts/share-check-windows.ps1"), "utf8");
    const cases = script.slice(script.indexOf("switch ($code) {"));
    const of = (code: string) => cases.slice(cases.indexOf(`\n    ${code} {`)).split(/\n    (?:\d+|default) \{/)[1];
    expect(of("0")).toContain("'Share Check passed: no magenta pixel, the green control present.'");
    expect(of("4")).toMatch(/^\s*throw 'Share Check failed: the protected test window was in a screen capture\.'/);
    // No capture session and a covered window both measured nothing: tried again, then red. Nowhere a "skipped" that is green.
    for (const code of ["5", "6"]) expect(of(code), code).toContain("$nothing = ");
    expect(script).toMatch(/\nthrow "Share Check failed: nothing was measured in \$Tries tries\. \$nothing"\s*$/);
    expect(script).not.toMatch(/Share Check skipped|'SKIPPED:/);
    // It only takes other windows away on a machine of GitHub, never on a person's PC.
    const free = script.slice(script.indexOf("function Free-Place"), script.indexOf("\n}\n", script.indexOf("function Free-Place")));
    expect(free.indexOf("if ($env:GITHUB_ACTIONS -ne 'true') { return }")).toBeGreaterThan(-1);
    expect(free.indexOf("if ($env:GITHUB_ACTIONS -ne 'true') { return }")).toBeLessThan(free.indexOf("Stop-Process"));
    // The first sign-in screen of Windows 11 on Arm is two windows, the page and explorer's frame behind it. With only the page
    // taken away the frame still covered every place, in all four tries. Any other window stays; explorer is never ended.
    expect(free).toMatch(/\$signIn = 'Windows\.UI\.Core\.CoreWindow', 'UserOOBEWindowClass'\r?\n/);
    expect(free).toContain("if ($class -notin $signIn) { return }");
    expect(free).toContain("Get-Process -Name WWAHost -ErrorAction SilentlyContinue | Stop-Process -Force");
    expect(free.match(/Stop-Process/g)).toHaveLength(2);
    expect(free).toMatch(/\$owner\.ProcessName -notin 'explorer', 'dwm'\) \{ \$owner \| Stop-Process/);
  });

  it("a branch push builds Windows x64 only; main, v1.1, v* tags and runs by hand build native Arm64 too, tested on Arm", () => {
    const windows = workflow("desktop-windows.yml");
    const legs = (event_name: string, ref: string) =>
      (["build", "smoke"] as const).map((job) => macMatrix(windows, job, { event_name, ref }).map((leg) => leg.artifact));
    const x64 = "EchoLedger-windows-x64";
    const arm64 = "EchoLedger-windows-arm64";
    expect(legs("push", "refs/heads/fix-native/some-fix")).toEqual([[x64], [x64, x64, x64]]);
    expect(legs("push", "refs/heads/v1.10")).toEqual([[x64], [x64, x64, x64]]);
    for (const ref of ["refs/heads/v1.1", "refs/heads/main"]) expect(legs("push", ref), ref).toEqual([[x64, arm64], [x64, x64, x64, arm64]]);
    expect(legs("workflow_dispatch", "refs/heads/fix-native/some-fix")).toEqual([[x64, arm64], [x64, x64, x64, arm64]]);
    // Never on a tag, pushed or run by hand: the release needs every build and smoke leg, and Arm64 is not released,
    // so a failing Arm64 leg can never hold up the x64 installer.
    for (const event of ["push", "workflow_dispatch"]) expect(legs(event, "refs/tags/v2.3.0"), event).toEqual([[x64], [x64, x64, x64]]);
    expect(windows.slice(windows.indexOf("\n  release:"))).toContain("needs: [front, build, smoke]");
    // Each leg is built natively on its own chip (its toolchain, its cache), and the app's PE header is checked.
    const build = macMatrix(windows, "build", { event_name: "push", ref: "refs/heads/v1.1" });
    expect(build.map((leg) => [leg.target, leg.runner, leg.arch])).toEqual([
      ["x86_64-pc-windows-msvc", "windows-latest", "x64"],
      ["aarch64-pc-windows-msvc", "windows-11-arm", "arm64"],
    ]);
    const arm = macMatrix(windows, "smoke", { event_name: "push", ref: "refs/heads/v1.1" }).find((leg) => leg.artifact === arm64)!;
    expect(arm.runner).toBe("windows-11-arm");
    // The pinned version (CI-RUST, ciWorkflows.test.ts), the chip's own build of it.
    expect(windows).toMatch(/toolchain: \d+\.\d+\.\d+-\$\{\{ matrix\.target \}\}\n/);
    expect(windows).toContain("key: ${{ matrix.target }}\n");
    const chip = windows.split("\n      - ").find((step) => step.startsWith("name: Check the app is built for this chip")) ?? "";
    for (const line of ["src-tauri/target/release/echoledger-desktop.exe", "x64 = 0x8664; arm64 = 0xAA64", "throw"]) expect(chip, line).toContain(line);
    const runner = windows.split("\n      - ").find((step) => step.startsWith("name: What this runner is")) ?? "";
    expect(runner).toContain('throw "Rust here is not built for $env:TARGET."');
    expect(runner).toContain("$llvm >> $env:GITHUB_PATH");
    // Each leg tests in UTC, whatever the image's own zone (the Arm image's is behind it): set first in both jobs that test.
    const utc = 'tzutil /s "UTC"\n          if ($LASTEXITCODE -ne 0) { exit 1 }';
    expect(runner).toContain(utc);
    expect(windows.indexOf("name: What this runner is")).toBeLessThan(windows.indexOf("name: Rust tests and clippy (Windows code)"));
    const front = windows.slice(windows.indexOf("\n  front:"), windows.indexOf("\n  build:"));
    expect(front).toContain(utc);
    expect(front.indexOf(utc)).toBeLessThan(front.indexOf("name: Front end tests and types"));
    // Kept as an artifact, not released yet: the server has no windows-aarch64 package (desktop/RELEASE.md).
    const release = windows.slice(windows.indexOf("\n  release:"));
    expect(release).not.toContain("arm64");
    const notes = readFileSync(resolve(__dirname, "../RELEASE.md"), "utf8");
    expect(notes).toContain("## Windows on Arm");
    expect(notes).toContain("A tag never\nbuilds it");
  });

  it("the Windows script also works outside a runner, and the workflow proves it", () => {
    const script = readFileSync(resolve(__dirname, "../scripts/smoke-windows.ps1"), "utf8");
    expect(script).toContain("[System.IO.Path]::GetTempPath()");
    expect(script).not.toMatch(/Join-Path \$env:RUNNER_TEMP/);
    expect(workflow("desktop-windows.yml")).toContain("Remove-Item Env:RUNNER_TEMP");
  });

  it("a Windows step fails when any of its commands fails, not only its last (PowerShell, the default there, goes on)", () => {
    const windows = workflow("desktop-windows.yml");
    const step = (name: string) => windows.split("\n      - ").find((s) => s.startsWith(`name: ${name}`)) ?? "";
    // The tests and their types, the Rust tests and clippy: each command's exit code is checked, all of them run, and
    // the step fails if any failed (a failing vitest is never hidden by a passing tsc, nor cargo test by clippy).
    for (const [name, commands] of [
      ["Front end tests and types", ["npx vitest run", "npx tsc --noEmit"]],
      ["Rust tests and clippy (Windows code)", ["cargo test --no-fail-fast", "cargo clippy --all-targets -- -D warnings"]],
    ] as const) {
      const body = step(name);
      expect(body, name).toContain("shell: pwsh");
      const lines = body.split("\n").map((l) => l.trim());
      for (const command of commands) {
        const at = lines.findIndex((l) => l.startsWith(command));
        expect(at, `${name}: ${command}`).toBeGreaterThan(-1);
        expect(lines[at + 1], `${name}: ${command}'s exit code`).toBe("if ($LASTEXITCODE -ne 0) { $failed = $true }");
      }
      expect(body, name).toContain("if ($failed) { exit 1 }");
    }
    // Every other step of the front end's tests and the build that runs more than one native command checks each, or runs in bash
    // (which stops at the first failure): none relies on PowerShell's default.
    const build = windows.slice(windows.indexOf("\n  front:"), windows.indexOf("\n  smoke:"));
    for (const s of build.split("\n      - ").filter((s) => /\n\s+run: \|/.test(s))) {
      const lines = s.slice(s.indexOf("run: |")).split("\n").slice(1).map((l) => l.trim()).filter(Boolean);
      const native = lines.filter((l) => /^(npx|npm|cargo|node) /.test(l));
      if (native.length > 1) expect(s, s.split("\n")[0]).toMatch(/shell: bash|\$LASTEXITCODE/);
    }
  });

  it("the Windows build keeps its PDB as an artifact only: never in the installer or a release, no runner path in the exe", () => {
    const windows = workflow("desktop-windows.yml");
    expect(windows).toContain("CARGO_PROFILE_RELEASE_DEBUG: line-tables-only");
    expect(windows).toContain('CARGO_TARGET_X86_64_PC_WINDOWS_MSVC_RUSTFLAGS: "-C link-arg=/PDBALTPATH:%_PDB%"');
    expect(windows).toContain('CARGO_TARGET_AARCH64_PC_WINDOWS_MSVC_RUSTFLAGS: "-C link-arg=/PDBALTPATH:%_PDB%"');
    const pdb = windows.split("\n      - ").find((step) => step.includes("name: ${{ matrix.artifact }}-pdb")) ?? "";
    expect(pdb).toContain("retention-days: ${{ startsWith(github.ref, 'refs/tags/') && 90 || 7 }}");
    expect(windows).toContain("name: Check the installer carries no PDB");
    expect(windows).toMatch(/permissions:\n  contents: read\n/);
    // Only the release job may write, on a v* tag, and it attaches the installer alone.
    const release = windows.slice(windows.indexOf("\n  release:"));
    expect(windows.slice(0, windows.indexOf("\n  release:"))).not.toMatch(/contents: write|gh release|action-gh-release|tagName|releaseId/);
    expect(windows.match(/contents: write/g)).toHaveLength(1);
    expect(release).toContain("if: startsWith(github.ref, 'refs/tags/v')");
    expect(release).toContain("needs: [front, build, smoke]");
    expect(release).toContain("contents: write");
    expect(release).toContain("name: EchoLedger-windows-x64\n");
    expect(release).not.toMatch(/pdb|EchoLedger-windows-x64-|\.sig/);
    expect(release).not.toContain("actions/checkout");
  });

  it("the manual Windows check waits for the windowed app before it reads the exit code", () => {
    const qa = readFileSync(resolve(__dirname, "../../docs/MANUAL_QA.md"), "utf8");
    const row = qa.split("\n").find((line) => line.startsWith("| WIN-6 |")) ?? "";
    expect(row).toContain("start /wait");
    expect(row).toContain("%ERRORLEVEL%");
  });

  it("the first-launch text no longer says right-click", () => {
    expect(workflow("desktop-mac.yml")).not.toMatch(/right-click/i);
    expect(workflow("desktop-mac.yml")).toContain("Open Anyway");
  });
});
