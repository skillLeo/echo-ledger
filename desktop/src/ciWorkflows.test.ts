// The workflows' supply chain and signing, from the pre-launch audit: every action runs from a full commit with its
// version beside it, and Dependabot moves the pins (CI-PIN); the repository's own checks run on every push and before
// one (CI-SCAN); and only main, v1.1 and v* tags are ever handed a signing secret (SIGN-REF).
import { chmodSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, realpathSync, rmSync, statSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";
import { spawnSync, type SpawnSyncOptionsWithStringEncoding } from "node:child_process";
import { afterEach, describe, expect, it } from "vitest";

const root = resolve(__dirname, "../..");
const github = join(root, ".github");
const read = (path: string) => readFileSync(join(github, path), "utf8");
const workflows = readdirSync(join(github, "workflows")).filter((name) => /\.ya?ml$/.test(name));

const dirs: string[] = [];
afterEach(() => {
  for (const dir of dirs.splice(0)) rmSync(dir, { recursive: true, force: true });
});
const scratch = (prefix: string) => {
  const dir = mkdtempSync(join(tmpdir(), prefix));
  dirs.push(dir);
  return dir;
};
/**
 * bash as every test here starts it. Node hands a program its input through a socket, which bash takes for somebody who
 * signed in over the network: it then reads the machine's own ~/.bashrc first, unless it is told not to. On GitHub's Intel
 * Macs that file puts the real `gh` before the test's own (29 December 2026).
 */
const bash = (args: string[], options: SpawnSyncOptionsWithStringEncoding) => spawnSync("bash", ["--norc", ...args], options);

/** A workflow's steps, every job's, each with its name or action and its own `if:`. */
function steps(workflow: string) {
  const blocks = [...workflow.matchAll(/\n {4}steps:\n([\s\S]*?)(?=\n {2}[\w-]+:\n|$)/g)].map((block) => `\n${block[1]}`);
  return blocks.flatMap((block) => block.split("\n      - ").slice(1)).map((text) => ({
    text,
    name: text.match(/^(?:name: (.+)|uses: (\S+))/)?.slice(1).find(Boolean) ?? "",
    guard: text.match(/^ {8}if: (.+)$/m)?.[1] ?? "true",
  }));
}

/**
 * Whether a step's `if:` lets it run with these `env` values. The guards here compare env values, joined by && and ||,
 * with always(); any other kind fails the test, so a new one is read by a person rather than guessed.
 */
function runs(guard: string, env: Record<string, string>): boolean {
  return guard.split("||").some((any) =>
    any.split("&&").every((part) => {
      const atom = part.trim();
      if (atom === "true" || atom === "always()") return true;
      const comparison = atom.match(/^env\.(\w+) (==|!=) '([^']*)'$/);
      if (!comparison) throw new Error(`a guard this test can't read: ${atom}`);
      const [, name, op, value] = comparison;
      return ((env[name] ?? "") === value) === (op === "==");
    }),
  );
}

describe("every action a workflow runs is pinned to a full commit (CI-PIN)", () => {
  it("each `uses:` names a 40-character commit, its version in a comment beside it", () => {
    expect(workflows).toEqual(expect.arrayContaining(["desktop-mac.yml", "desktop-windows.yml", "web.yml", "repo-checks.yml"]));
    for (const name of workflows) {
      const uses = [...read(`workflows/${name}`).matchAll(/^\s*(?:-\s+)?uses:\s*(\S+)(.*)$/gm)];
      // The CI alert runs only the gh CLI the runner has, so it pins nothing.
      if (name !== "ci-alert.yml") expect(uses.length, name).toBeGreaterThan(0);
      for (const [, action, comment] of uses) {
        expect(action, `${name}: ${action}`).toMatch(/^[\w.-]+\/[\w./-]+@[0-9a-f]{40}$/);
        expect(comment, `${name}: ${action}`).toMatch(/^ # \S+$/);
      }
    }
  });

  it("Dependabot moves the pins: GitHub Actions, once a week, in one grouped pull request against v1.1", () => {
    const dependabot = read("dependabot.yml");
    expect(dependabot).toMatch(/^version: 2$/m);
    for (const line of ["- package-ecosystem: github-actions", "directory: /", "target-branch: v1.1", "interval: weekly", "groups:", "- '*'"]) {
      expect(dependabot).toContain(line);
    }
  });
});

describe("every Rust build uses one pinned toolchain, never whatever stable is that day (CI-RUST)", () => {
  it("each workflow that installs Rust names the same version, the chip's own build of it on Windows", () => {
    const pinned = workflows.flatMap((name) => steps(read(`workflows/${name}`)).filter((step) => step.name.startsWith("dtolnay/rust-toolchain@"))
      .map((step) => ({ name, toolchain: step.text.match(/\n\s+toolchain: ([^\n]+)/)?.[1].trim() ?? "" })));
    expect(pinned.map((step) => step.name).sort()).toEqual(["desktop-mac.yml", "desktop-tests.yml", "desktop-update-dryrun.yml", "desktop-windows-parts.yml", "desktop-windows-parts.yml", "desktop-windows-parts.yml", "desktop-windows.yml", "madad-crates.yml", "madad-golden.yml", "madad-golden.yml", "madad-night.yml", "madad-whole-call.yml", "madad-whole-call.yml", "relay.yml"]);
    const versions = pinned.map((step) => step.toolchain.replace(/-\$\{\{ matrix\.target \}\}$/, ""));
    for (const version of versions) expect(version).toMatch(/^\d+\.\d+\.\d+$/);
    expect(new Set(versions).size, "one version in all of them").toBe(1);
    for (const step of pinned.filter((one) => one.name.startsWith("desktop-windows"))) expect(step.toolchain, step.name).toMatch(/-\$\{\{ matrix\.target \}\}$/);
  });

  it("the Linux run is as strict in the core's form as the Mac and Windows builds, which stop on it only after all their tests", () => {
    for (const name of ["desktop-mac.yml", "desktop-windows.yml", "desktop-tests.yml"]) {
      expect(read(`workflows/${name}`), name).toMatch(/cargo clippy [^\n]*--all-targets[^\n]* -- -D warnings/);
    }
  });
});

describe("no checkout leaves the job token on disk (SN-05)", () => {
  it("every actions/checkout step in every workflow sets persist-credentials: false", () => {
    let checkouts = 0;
    for (const name of workflows) {
      for (const step of steps(read(`workflows/${name}`)).filter((s) => s.name.startsWith("actions/checkout@"))) {
        checkouts += 1;
        expect(step.text, `${name}: a checkout keeps the token in .git/config`).toMatch(/\n {10}persist-credentials: false(\n|$)/);
      }
    }
    expect(checkouts, "the checkouts are still found").toBeGreaterThanOrEqual(9);
  });
});

describe("a runner installs only builds of this repository's own runs, never a fork pull request's (CI-OWN-RUNS)", () => {
  it("each download of another run's artifact takes a run found among this repository's pushes and runs by hand", () => {
    const own = 'select(.head_repository.full_name == env.GH_REPO and (.event == "push" or .event == "workflow_dispatch"))';
    const fromOtherRuns = workflows.filter((name) =>
      steps(read(`workflows/${name}`)).some((step) => step.name.startsWith("actions/download-artifact@") && /\n\s+run-id: /.test(step.text)));
    expect(fromOtherRuns, "the workflows that install another run's build are still found").toContain("desktop-wintitle-shots.yml");
    for (const name of fromOtherRuns) {
      const text = read(`workflows/${name}`);
      expect(text, `${name}: the run is not checked to be this repository's push or run by hand`).toContain(own);
      // `gh run list --branch` lists pull requests' runs too, a fork's among them under the same branch name.
      expect(text, name).not.toMatch(/gh run list[^\n]*--branch/);
    }
  });
});

describe("the repository's own checks run on every push and before one (CI-SCAN)", () => {
  const checks = read("workflows/repo-checks.yml");
  const hook = read("hooks/pre-push");
  const command = 'node --test --test-skip-pattern="colours: desktop and (web|phone) match" "tools/*.test.mjs"';

  it("on every branch's push, whatever it changed, reading every branch's history, with no write access", () => {
    expect(checks).toMatch(/\non:\n {2}push:\n {4}branches: \['\*\*'\]\n {2}workflow_dispatch:\n/);
    expect(checks).not.toMatch(/^\s+paths:/m);
    for (const line of ["fetch-depth: 0", "filter: blob:none", "persist-credentials: false"]) expect(checks).toContain(line);
    expect(checks).toMatch(/\npermissions:\n {2}contents: read\n/);
    expect(checks).not.toMatch(/contents: write|secrets\./);
  });

  it("the hook runs what the workflow runs; only the colours the apps don't share yet run apart, without stopping the run", () => {
    expect(checks).toContain(command);
    expect(hook).toMatch(new RegExp(`\\nexec ${command.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")}\\n$`));
    const colours = steps(checks).find((step) => step.name.startsWith("The design tokens' colours"));
    expect(colours?.text).toContain("continue-on-error: true");
    expect(colours?.text).toContain('node --test --test-name-pattern="colours: desktop and (web|phone) match" tools/design-tokens.test.mjs');
    expect(checks.match(/continue-on-error/g)).toHaveLength(1);
  });

  it.runIf(process.platform !== "win32")("the hook stops the push when a check fails, and runs from the repository's top folder", () => {
    expect(statSync(join(github, "hooks/pre-push")).mode & 0o111, "executable").not.toBe(0);
    const bin = scratch("pre-push-");
    // A stand-in for node: says where it ran and with what, and fails when FAIL says so.
    writeFileSync(join(bin, "node"), `#!/bin/sh\npwd -P > "${bin}/where"\nprintf '%s\\n' "$@" > "${bin}/args"\nexit "\${FAIL:-0}"\n`);
    chmodSync(join(bin, "node"), 0o755);
    const push = (fail: string) =>
      spawnSync("sh", [join(github, "hooks/pre-push"), "origin", "https://example.test/repo.git"], {
        cwd: __dirname,
        encoding: "utf8",
        input: "",
        env: { ...process.env, PATH: `${bin}:${process.env.PATH}`, FAIL: fail },
      });
    expect(push("1").status, "a failing check stops the push").toBe(1);
    expect(push("0").status).toBe(0);
    expect(readFileSync(join(bin, "where"), "utf8").trim()).toBe(realpathSync(root));
    expect(readFileSync(join(bin, "args"), "utf8").trim().split("\n")).toEqual(["--test", "--test-skip-pattern=colours: desktop and (web|phone) match", "tools/*.test.mjs"]);
  });
});

describe("a change to either side's Urdu runs the desktop's tests that read the web's words (CI-WORDS)", () => {
  const checks = read("workflows/repo-checks.yml");
  const job = checks.slice(checks.indexOf("\n  words:\n"));
  const all = steps(job);
  const diff = all.find((step) => step.name === "Did either side's words change")!;
  /** How the desktop's tests find the web's file: the path they join (spelt in two parts here, so this file isn't one). */
  const joined = ['"web"', '"lang"'].join(", ");

  it("checks out every branch's history without credentials, and runs the rest only when the comparison says so", () => {
    for (const line of ["fetch-depth: 0", "filter: blob:none", "persist-credentials: false", "timeout-minutes: 10"]) expect(job).toContain(line);
    expect(diff.text).toContain("id: diff");
    const after = all.slice(all.indexOf(diff) + 1);
    expect(after.map((step) => step.name.split("@")[0])).toEqual(["actions/setup-node", "Install the desktop's packages", "The desktop's tests that read the web's words"]);
    for (const step of after) expect(step.text, step.name).toMatch(/^ {8}if: steps\.diff\.outputs\.run == 'true'$/m);
    expect(after[0].text).toContain("cache-dependency-path: desktop/package-lock.json");
    expect(after[1].text).toContain("run: npm ci --ignore-scripts --no-audit --no-fund");
    expect(after[2].text).toContain("FILES: ${{ steps.diff.outputs.files }}");
    expect(after[2].text).toContain('npx vitest run --maxWorkers=2 --testTimeout=30000 "${files[@]}"');
    expect(job).not.toMatch(/secrets\.|contents: write/);
  });

  it.runIf(process.platform !== "win32")("runs when either side's words, a test that reads them or this workflow changed; on v1.1 and main since the push before", () => {
    const script = diff.text.slice(diff.text.indexOf("        run: |\n") + "        run: |\n".length).split("\n").map((line) => line.replace(/^ {10}/, "")).join("\n");
    const repo = scratch("ci-words-");
    const git = (...args: string[]) => {
      const done = spawnSync("git", ["-c", "user.name=ci", "-c", "user.email=ci@example.test", "-c", "core.hooksPath=/dev/null", "-c", "commit.gpgsign=false", ...args], { cwd: repo, encoding: "utf8" });
      expect(done.status, `git ${args.join(" ")}: ${done.stderr}`).toBe(0);
      return done.stdout.trim();
    };
    const commit = (...files: string[]) => {
      for (const file of files) {
        mkdirSync(join(repo, file, ".."), { recursive: true });
        const there = existsSync(join(repo, file)) ? readFileSync(join(repo, file), "utf8") : "";
        writeFileSync(join(repo, file), `${there}// ${Math.random()}\n`);
      }
      git("add", "-A");
      git("commit", "-q", "-m", files.join(" "));
      return git("rev-parse", "HEAD");
    };
    const verdict = (env: Record<string, string> = {}) => {
      const output = join(repo, "..", `${repo.split("/").pop()}.out`);
      writeFileSync(output, "");
      const done = bash(["-e", "-o", "pipefail", "-c", script], {
        cwd: repo,
        encoding: "utf8",
        env: { ...process.env, BY_HAND: "false", SHARED: "false", BEFORE: "", ...env, GITHUB_OUTPUT: output },
      });
      const said = readFileSync(output, "utf8");
      rmSync(output);
      return { status: done.status, run: said.match(/^run=(true|false)$/m)?.[1], files: said.match(/^files=(.*)$/m)?.[1], out: `${done.stdout}${done.stderr}` };
    };
    git("init", "-q", "-b", "v1.1");
    // Two desktop tests read the web's file; one other test and a desktop source file don't.
    for (const [file, text] of [["desktop/src/i18n/i18n.test.tsx", `join(here, ${joined}, "ur.json")\n`], ["desktop/src/views/Upgrade.test.tsx", `join(${joined})\n`], ["desktop/src/other.test.ts", "nothing\n"]]) {
      mkdirSync(join(repo, file, ".."), { recursive: true });
      writeFileSync(join(repo, file), text);
    }
    const left = commit("README.md");
    // Nothing that reads the web's file: the job has nothing to run, and says so.
    git("checkout", "-q", "-b", "none", left);
    git("rm", "-q", "desktop/src/i18n/i18n.test.tsx", "desktop/src/views/Upgrade.test.tsx");
    git("commit", "-q", "-m", "none");
    expect(verdict().status, "no test reads the web's words").not.toBe(0);
    // v1.1 moves on with both sides' words; a branch that left it before changes neither.
    git("checkout", "-q", "v1.1");
    const before = git("rev-parse", "HEAD");
    const later = commit("web/lang/ur.json", "desktop/src/i18n/ur.json");
    git("update-ref", "refs/remotes/origin/v1.1", "HEAD");
    git("checkout", "-q", "-b", "elsewhere", left);
    commit("docs/runbook.md", "desktop/src/other.test.ts", "desktop/src/views/Upgrade.tsx", "web/app/Later.php");
    const quiet = verdict();
    expect(quiet.run, quiet.out).toBe("false");
    expect(quiet.files?.split(" ").sort()).toEqual(["src/i18n/i18n.test.tsx", "src/views/Upgrade.test.tsx"]);
    expect(verdict({ BY_HAND: "true" }).run, "a run by hand always runs").toBe("true");
    // Each watched path, alone on a branch, runs it.
    for (const path of ["web/lang/ur.json", "web/lang/en/extra.json", "desktop/src/i18n/ur.json", "desktop/src/i18n/context.ts", "desktop/src/views/Upgrade.test.tsx", ".github/workflows/repo-checks.yml"]) {
      git("checkout", "-q", "-B", "probe", left);
      commit(path);
      expect(verdict().run, path).toBe("true");
    }
    // v1.1 and main compare with the push before: a push of the words runs, a push of anything else doesn't.
    git("checkout", "-q", "v1.1");
    expect(verdict({ SHARED: "true", BEFORE: before }).run, "v1.1: a push with the words").toBe("true");
    commit("docs/later.md");
    expect(verdict({ SHARED: "true", BEFORE: later }).run, "v1.1: a push without them").toBe("false");
    expect(verdict({ SHARED: "true", BEFORE: "0".repeat(40) }).run, "v1.1: a first push").toBe("true");
    expect(verdict({ SHARED: "true", BEFORE: "" }).run, "v1.1: no push before").toBe("true");
    // Without v1.1 to compare with, a branch runs it.
    git("checkout", "-q", "elsewhere");
    git("update-ref", "-d", "refs/remotes/origin/v1.1");
    expect(verdict().run, "no v1.1").toBe("true");
  });
});

describe("only main, v1.1 and v* tags are handed a signing secret (SIGN-REF)", () => {
  const SIGNING_REF = "SIGNING_REF: ${{ github.ref == 'refs/heads/main' || github.ref == 'refs/heads/v1.1' || startsWith(github.ref, 'refs/tags/v') }}";
  const SIGNING_SECRETS = [
    "APPLE_CERTIFICATE", "APPLE_CERTIFICATE_PASSWORD", "APPLE_ID", "APPLE_PASSWORD", "APPLE_TEAM_ID", "MACOS_SELF_SIGNED_P12",
    "MACOS_SELF_SIGNED_P12_PASSWORD", "WINDOWS_CERTIFICATE", "WINDOWS_CERTIFICATE_PASSWORD", "TAURI_SIGNING_PRIVATE_KEY", "TAURI_SIGNING_PRIVATE_KEY_PASSWORD",
  ];
  /** Every secret there, on a branch that is not main, v1.1 or a v* tag. */
  const branch = { HAS_APPLE_SIGNING: "true", HAS_SELF_SIGNING: "true", HAS_WINDOWS_CERTIFICATE: "true", HAS_UPDATER_KEY: "true", SIGNING_REF: "false" };

  for (const name of ["desktop-mac.yml", "desktop-windows.yml"]) {
    it(`${name}: on any other branch no step that runs is given a signing secret, even with every secret there`, () => {
      const workflow = read(`workflows/${name}`);
      expect(workflow).toContain(SIGNING_REF);
      let given = 0;
      for (const step of steps(workflow)) {
        for (const [whole, secret] of step.text.matchAll(/\$\{\{[^}]*?secrets\.(\w+)[^}]*?\}\}/g)) {
          if (!SIGNING_SECRETS.includes(secret)) continue;
          given += 1;
          // Either the step doesn't run there, or the secret comes only on those refs.
          if (runs(step.guard, branch)) expect(whole, `${step.name}: ${secret}`).toBe(`\${{ env.SIGNING_REF == 'true' && secrets.${secret} || '' }}`);
        }
      }
      expect(given, "the signing secrets are still passed somewhere").toBeGreaterThan(name === "desktop-mac.yml" ? 8 : 3);
    });
  }

  it("the Mac builds once, whatever the secrets and the ref: with the Developer ID only on main, v1.1 and v* tags", () => {
    const builds = steps(read("workflows/desktop-mac.yml")).filter((step) => step.text.includes("uses: tauri-apps/tauri-action@"));
    expect(builds).toHaveLength(2);
    const developerId = builds.find((step) => step.text.includes("secrets.APPLE_CERTIFICATE }}"))!;
    for (const apple of ["true", "false"]) {
      for (const ref of ["true", "false"]) {
        const env = { ...branch, HAS_APPLE_SIGNING: apple, SIGNING_REF: ref };
        expect(builds.filter((step) => runs(step.guard, env)), `Apple secrets ${apple}, release ref ${ref}`).toHaveLength(1);
        expect(runs(developerId.guard, env)).toBe(apple === "true" && ref === "true");
      }
    }
  });

  it.runIf(process.platform !== "win32")("the Mac checks the Developer ID signature only where it signs; elsewhere the summary says why it is ad hoc", () => {
    const check = steps(read("workflows/desktop-mac.yml")).find((step) => step.name === "Check the signature and the notarization")!;
    const body = check.text.slice(check.text.indexOf("run: |") + "run: |".length).split("\n").map((line) => line.replace(/^ {10}/, "")).join("\n");
    const run = (apple: string, ref: string) => {
      const dir = scratch("mac-check-");
      const bin = join(dir, "bin");
      mkdirSync(join(dir, "desktop", "scripts"), { recursive: true });
      mkdirSync(bin);
      // Stand-ins: the signature script and Apple's tools say they were asked; codesign answers nothing.
      writeFileSync(join(dir, "desktop", "scripts", "check-mac-signature.sh"), `echo "check $*" >> "${dir}/asked"\n`);
      for (const tool of ["codesign", "spctl", "xcrun"]) {
        writeFileSync(join(bin, tool), `#!/bin/sh\necho "${tool} $*" >> "${dir}/asked"\n`);
        chmodSync(join(bin, tool), 0o755);
      }
      const result = spawnSync("sh", ["-e", "-c", body], {
        cwd: dir,
        encoding: "utf8",
        env: { ...process.env, PATH: `${bin}:${process.env.PATH}`, GITHUB_WORKSPACE: dir, GITHUB_STEP_SUMMARY: join(dir, "summary"), HAS_APPLE_SIGNING: apple, HAS_SELF_SIGNING: "true", SIGNING_REF: ref },
      });
      expect(result.status, result.stderr).toBe(0);
      const asked = (() => { try { return readFileSync(join(dir, "asked"), "utf8"); } catch { return ""; } })();
      return { asked, summary: readFileSync(join(dir, "summary"), "utf8") };
    };
    const released = run("true", "true");
    expect(released.asked).toContain("check macos/EchoLedger.app\n");
    expect(released.asked).toContain("xcrun stapler validate macos/EchoLedger.app");
    expect(released.summary).toContain("Signed with the Developer ID certificate and notarized.");
    const other = run("true", "false");
    expect(other.asked).not.toMatch(/^check |^spctl |^xcrun /m);
    expect(other.summary).toContain("Ad hoc build: the signing identities sign only main, v1.1 and v* tags");
  });

  it("Windows imports the code-signing certificate, and checks the installer's signature, only on main, v1.1 and v* tags", () => {
    const windows = read("workflows/desktop-windows.yml");
    const imports = steps(windows).find((step) => step.name === "Import the code-signing certificate")!;
    expect(runs(imports.guard, branch)).toBe(false);
    expect(runs(imports.guard, { ...branch, SIGNING_REF: "true" })).toBe(true);
    const check = steps(windows).find((step) => step.name === "Check the installer's signature")!;
    expect(check.text).toContain("if ($env:HAS_WINDOWS_CERTIFICATE -eq 'true' -and $env:SIGNING_REF -eq 'true') {");
    expect(check.text).toContain('"Unsigned build: the code-signing certificate signs only main, v1.1 and v* tags (docs/SIGNING.md)."');
  });

  it("only a build of a branch ci/madad-… has test switches on, never one of main, v1.1, a tag or a pull request", () => {
    const only = "ECHOLEDGER_TEST_FLAGS: ${{ startsWith(github.ref, 'refs/heads/ci/madad-') && 'md_window' || '' }}";
    for (const name of workflows) {
      const workflow = read(`workflows/${name}`);
      const named = workflow.split("\n").filter((line) => line.includes("ECHOLEDGER_TEST_FLAGS"));
      const builds = ["desktop-mac.yml", "desktop-windows.yml", "desktop-windows-parts.yml"].includes(name);
      expect(named.map((line) => line.trim()), name).toEqual(builds ? [only] : []);
      if (!builds) continue;
      const step = steps(workflow).find((s) => s.text.includes(only))!;
      expect(step.text, name).toContain("tauri-apps/tauri-action@");
      // The step that signs with the Developer ID never names it, and no such branch is one that signs.
      expect(step.text, name).not.toContain("secrets.APPLE_CERTIFICATE");
    }
    // Every name given is one of Madad's that the app knows: the core passes over any other without a word.
    const given = only.match(/&& '([^']+)' \|\|/)![1].split(",");
    const known = readFileSync(join(root, "desktop/src-tauri/src/ui_flags.rs"), "utf8");
    for (const flag of given) {
      expect(flag).toMatch(/^(md|gt)_/);
      expect(known).toContain(`"${flag}",`);
    }
    // No build script or config gives one either: build.rs only reads it, to stop a build of EchoLedger that has any.
    const build = readFileSync(join(root, "desktop/src-tauri/build.rs"), "utf8");
    expect(build.split("\n").filter((line) => line.includes("ECHOLEDGER_TEST_FLAGS")).map((line) => line.trim())).toEqual([
      'match test_app_of(&value("TAURI_CONFIG"), &value("ECHOLEDGER_TEST_FLAGS")) {',
    ]);
    for (const path of ["desktop/package.json", "desktop/src-tauri/tauri.test.conf.json", "desktop/src-tauri/tauri.conf.json", "desktop/src-tauri/tauri.release.conf.json", "desktop/vite.config.ts"]) {
      expect(readFileSync(join(root, path), "utf8"), path).not.toContain("ECHOLEDGER_TEST_FLAGS");
    }
  });

  it("the app that is built beside the Windows tests in parts is desktop-windows.yml's, line by line, without the signing", () => {
    const build = (name: string) => steps(read(`workflows/${name}`)).find((step) => step.text.includes("tauri-apps/tauri-action@"))!.text.split("\n").map((line) => line.trim()).filter((line) => line && !line.startsWith("#"));
    const signed = build("desktop-windows.yml").filter((line) => !line.startsWith("TAURI_SIGNING_PRIVATE_KEY"));
    expect(build("desktop-windows-parts.yml")).toEqual(signed.map((line) => line.replace("${{ env.SIGNING_CONFIG }} ${{ env.UPDATER_CONFIG }} ", "")));
    const own = (name: string) => read(`workflows/${name}`).split("\n").filter((line) => /^ {6}TEST_(APP|CONFIG): /.test(line));
    expect(own("desktop-windows-parts.yml")).toEqual(own("desktop-windows.yml"));
    expect(own("desktop-windows-parts.yml")).toHaveLength(2);
    expect(read("workflows/desktop-windows-parts.yml")).not.toMatch(/SIGNING|UPDATER_CONFIG|CERTIFICATE/);
  });

  it("EchoLedger Test alone plays sound from a practice server on this computer; EchoLedger plays it over https only", () => {
    const security = (file: string) => JSON.parse(readFileSync(join(root, "desktop/src-tauri", file), "utf8")).app.security as { csp: Record<string, string> };
    const https = security("tauri.conf.json").csp["media-src"];
    expect(https).not.toContain("http:");
    expect(security("tauri.test.conf.json")).toEqual({ csp: { "media-src": `${https} http://localhost:* http://127.0.0.1:*` } });
  });

  it("a build of a branch ci/madad-… is EchoLedger Test, an app of its own; every other build is EchoLedger by its own names", () => {
    const on = "startsWith(github.ref, 'refs/heads/ci/madad-')";
    /** What such an expression gives on a ref (GitHub's && and || keep the operand, as JavaScript's do). */
    const vars = { ECHOLEDGER_DEFAULT_SERVER: "https://ledger.example.test", SENTRY_DSN_DESKTOP: "https://a@sentry.invalid/1", ECHOLEDGER_TEST_SERVER: "" };
    const value = (text: string, ref: string, set = vars) =>
      new Function("startsWith", "github", "vars", `return (${text});`)((s: string, start: string) => s.startsWith(start), { ref }, set) as string | boolean;
    const others = ["refs/heads/main", "refs/heads/v1.1", "refs/heads/ci/train-7", "refs/heads/madad/main", "refs/heads/madad/MC-03c", "refs/tags/v2.3.0", "refs/pull/7/merge"];
    const test = "refs/heads/ci/madad-desktop-3";
    for (const name of ["desktop-mac.yml", "desktop-windows.yml"]) {
      const workflow = read(`workflows/${name}`);
      const given = (key: string) => [...workflow.matchAll(new RegExp(`^ +${key}: \\$\\{\\{ (.+) \\}\\}$`, "gm"))].map((m) => m[1]);
      const one = (key: string, app: string | boolean, testApp: string | boolean, count: number) => {
        const found = given(key).filter((text) => text.includes(on));
        expect(found, `${name}: ${key}`).toHaveLength(count);
        for (const text of found) {
          expect(value(text, test), `${name}: ${key}`).toBe(testApp);
          for (const ref of others) expect(value(text, ref), `${name}: ${key} on ${ref}`).toBe(app);
        }
      };
      one("TEST_APP", false, true, 1);
      one("TEST_CONFIG", "", "--config src-tauri/tauri.test.conf.json", 1);
      one("APP_NAME", "EchoLedger", "EchoLedger Test", name === "desktop-mac.yml" ? 2 : 1);
      // EchoLedger's own server is never EchoLedger Test's, not even while its own is unset (then the app asks); and it
      // sends no error reports.
      one("ECHOLEDGER_DEFAULT_SERVER", "https://ledger.example.test", "", 1);
      const server = given("ECHOLEDGER_DEFAULT_SERVER").find((text) => text.includes(on))!;
      const set = { ...vars, ECHOLEDGER_TEST_SERVER: "https://staging.example.test" };
      expect([value(server, test, set), value(server, "refs/heads/v1.1", set)]).toEqual(["https://staging.example.test", "https://ledger.example.test"]);
      one("SENTRY_DSN_DESKTOP", "https://a@sentry.invalid/1", "", 1);
      // The one build that is given the switches is the one given the config; the step that signs with the Developer ID is not.
      const builds = steps(workflow).filter((step) => step.text.includes("tauri-apps/tauri-action@"));
      expect(builds.map((step) => step.text.includes("${{ env.TEST_CONFIG }}")), name).toEqual(builds.map((step) => step.text.includes("ECHOLEDGER_TEST_FLAGS")));
      // Beside the released EchoLedger, both run for real; on GitHub's machines only, and only for a test build.
      const beside = steps(workflow).filter((step) => step.text.includes("side-by-side-"));
      expect(beside.map((step) => step.name), name).toEqual(["EchoLedger Test beside EchoLedger"]);
      expect(beside[0].text).toContain(`        if: ${on}\n`);
      expect(beside[0].text).toContain("/releases/latest/download/EchoLedger-");
      expect(beside[0].text).not.toMatch(/github\.token|secrets\./);
    }
    for (const script of ["side-by-side-mac.sh", "side-by-side-windows.ps1"]) {
      const text = readFileSync(join(root, "desktop/scripts", script), "utf8");
      const refused = text.indexOf("runs on GitHub's runners only.");
      expect(refused, script).toBeGreaterThan(-1);
      expect(refused, script).toBeLessThan(text.indexOf("com.echoledger.desktop"));
    }
    // The names every installed EchoLedger has, read from the built app on a Mac; on Windows its uninstall entry and program.
    const mac = steps(read("workflows/desktop-mac.yml")).find((step) => step.name === "The app has its own names")!;
    const names = mac.text.match(/NAMES: \$\{\{ (.+) \}\}/)![1];
    expect(value(names, "refs/tags/v2.3.0")).toBe("com.echoledger.desktop, EchoLedger, echoledger-desktop, echoledger");
    expect(value(names, test)).toBe("com.echoledger.desktop.test, EchoLedger Test, echoledger-test, echoledger-test");
    const program = read("workflows/desktop-windows.yml").match(/APP_PROGRAM: \$\{\{ (.+) \}\}/)![1];
    expect([value(program, "refs/tags/v2.3.0"), value(program, test)]).toEqual(["echoledger-desktop.exe", "echoledger-test.exe"]);
    // No Store package and no updater package is ever made of it.
    const windows = read("workflows/desktop-windows.yml");
    for (const step of steps(windows).filter((s) => /make-msix\.ps1|artifact \}\}-msix/.test(s.text))) {
      expect(runs(step.guard, { TEST_APP: "true" }), step.name).toBe(false);
      expect(runs(step.guard, { TEST_APP: "false" }), step.name).toBe(true);
    }
    const msix = windows.slice(windows.indexOf("\n  msix:")).match(/\n {4}if: \$\{\{ (.+) \}\}\n/)![1];
    expect([value(msix, test), value(msix, "refs/heads/v1.1"), value(msix, "refs/tags/v2.3.0")]).toEqual([false, true, false]);
    const pack = steps(read("workflows/desktop-mac.yml")).find((step) => step.name === "Pack the updater package for the release shell")!;
    expect(runs(pack.guard, { TEST_APP: "true", HAS_UPDATER_KEY: "false", SIGNING_REF: "false" })).toBe(false);
    expect(runs(pack.guard, { TEST_APP: "false", HAS_UPDATER_KEY: "false", SIGNING_REF: "false" })).toBe(true);
    expect(runs(pack.guard, { TEST_APP: "false", HAS_UPDATER_KEY: "true", SIGNING_REF: "true" })).toBe(false);
  });

  it("docs/SIGNING.md, which the runs' summaries point to, says so", () => {
    const doc = readFileSync(join(root, "docs/SIGNING.md"), "utf8").replace(/\s+/g, " ");
    expect(doc).toContain("Only runs on `main`, `v1.1` and `v*` tags are given a signing secret (`SIGNING_REF` in both workflows)");
    expect(doc).toContain("Every other branch builds unsigned even when the secrets are there");
  });
});

describe("a v* tag's build starts from no cache; main and v1.1 keep theirs (SN-06)", () => {
  for (const name of ["desktop-mac.yml", "desktop-windows.yml"]) {
    it(`${name}: npm's and Rust's caches are neither restored nor saved on a v* tag`, () => {
      const workflow = read(`workflows/${name}`);
      // Known in both jobs that install packages: the front end's tests and the build.
      expect(workflow.split("\n      RELEASE_TAG: ${{ startsWith(github.ref, 'refs/tags/v') }}\n")).toHaveLength(3);
      const all = steps(workflow);
      // Every step that restores a cache, whatever action does it, is one of these three.
      const caching = all.filter((s) => /actions\/cache@|rust-cache@|\n {10}cache: /.test(`\n${s.text}`));
      expect(caching.map((s) => s.name.split("@")[0])).toEqual(["actions/setup-node", "actions/setup-node", "Swatinem/rust-cache"]);
      for (const node of caching.slice(0, 2)) expect(node.text).toContain("cache: ${{ env.RELEASE_TAG != 'true' && 'npm' || '' }}\n");
      // GitHub's && and || keep the operand, as JavaScript's do.
      const npmCache = (tag: string) => (tag !== "true" && "npm") || "";
      expect([npmCache("true"), npmCache("false")]).toEqual(["", "npm"]);
      const rust = caching[2];
      expect(runs(rust.guard, { RELEASE_TAG: "true" })).toBe(false);
      expect(runs(rust.guard, { RELEASE_TAG: "false" })).toBe(true);
    });
  }
});

describe("a branch runs the heavy jobs only when it changed what they check since it left v1.1 (CI-QUEUE)", () => {
  const HEAVY: Record<string, string[]> = { "desktop-mac.yml": ["front", "build"], "desktop-windows.yml": ["front", "build"], "web.yml": ["tests", "money"], "relay.yml": ["relay"] };
  const ALWAYS = "ALWAYS: ${{ github.event_name == 'workflow_dispatch' || github.ref == 'refs/heads/main' || github.ref == 'refs/heads/v1.1' || startsWith(github.ref, 'refs/tags/v') }}";
  /** The workflow's jobs, each name with its own lines. */
  const jobs = (workflow: string) =>
    [...workflow.slice(workflow.indexOf("\njobs:\n")).matchAll(/\n {2}([\w-]+):\n([\s\S]*?)(?=\n {2}[\w-]+:\n|$)/g)].map(([, name, text]) => ({ name, text }));
  /** The push trigger's paths, as the workflow lists them (up to its pull request or run-by-hand trigger). */
  const paths = (workflow: string) => {
    const from = workflow.indexOf("\n    paths:\n");
    const to = Math.min(...["\n  pull_request:", "\n  workflow_dispatch:"].map((key) => workflow.indexOf(key, from)).filter((at) => at > 0));
    return [...workflow.slice(from, to).matchAll(/\n {6}- '([^']+)'/g)].map((m) => m[1]);
  };

  for (const [name, heavy] of Object.entries(HEAVY)) {
    it(`${name}: the heavy jobs wait for the comparison and run only when it says so; the others follow them`, () => {
      const workflow = read(`workflows/${name}`);
      const all = jobs(workflow);
      expect(all[0].name).toBe("changes");
      for (const line of ["fetch-depth: 0", "filter: blob:none", "persist-credentials: false", ALWAYS, `WORKFLOW_FILE: .github/workflows/${name}`]) {
        expect(all[0].text).toContain(line);
      }
      for (const job of all.slice(1)) {
        if (heavy.includes(job.name)) expect(job.text, job.name).toMatch(/^ {4}name: .+\n {4}needs: changes\n {4}if: needs\.changes\.outputs\.run == 'true'\n/);
        else expect(job.text, `${job.name} needs a heavy job, so it is skipped with it`).toMatch(new RegExp(`\\n {4}needs: (\\[[^\\]]*\\b)?(${heavy.join("|")})\\b`));
      }
    });
  }

  it("relay.yml: a change in any crate that the relay is built from starts it", () => {
    // From the relay's own Cargo.toml through the crates that its crates need.
    const crates = new Set(["services/assist-relay"]);
    for (const crate of crates) {
      const needs = readFileSync(join(root, crate, "Cargo.toml"), "utf8").matchAll(/\bpath = "\.\.\/([\w-]+)"/g);
      for (const [, name] of needs) crates.add(`services/${name}`);
    }
    expect(crates.size).toBeGreaterThan(1);
    const listed = paths(read("workflows/relay.yml")).map((path) => new RegExp(`^${path.replaceAll("**", "\0").replaceAll("*", "[^/]*").replaceAll("\0", ".*")}$`));
    for (const crate of crates) expect(listed.some((path) => path.test(`${crate}/src/lib.rs`)), crate).toBe(true);
    // And every file outside of the crates that its code and its tests read.
    const own = ["src", "tests"].flatMap((folder) => readdirSync(join(root, "services/assist-relay", folder), { recursive: true, encoding: "utf8" }).map((name) => join(root, "services/assist-relay", folder, name)));
    const reads = own.filter((name) => name.endsWith(".rs")).flatMap((name) => [...readFileSync(name, "utf8").matchAll(/"(?:\.\.\/){2,}((?:deploy|docs|tools)\/[\w./-]+)"/g)].map((read) => read[1]));
    expect(reads.length).toBeGreaterThan(1);
    for (const file of new Set(reads)) expect(listed.some((path) => path.test(file)), file).toBe(true);
  });

  it.runIf(process.platform !== "win32")("the comparison reads the workflow's own paths and compares with where the branch left v1.1, not with its tip", () => {
    for (const name of Object.keys(HEAVY)) {
      const workflow = read(`workflows/${name}`);
      const text = jobs(workflow)[0].text;
      const script = text.slice(text.indexOf("        run: |\n") + "        run: |\n".length).split("\n").map((line) => line.replace(/^ {10}/, "")).join("\n");
      const repo = scratch("ci-changes-");
      const git = (...args: string[]) => {
        const done = spawnSync("git", ["-c", "user.name=ci", "-c", "user.email=ci@example.test", "-c", "core.hooksPath=/dev/null", "-c", "commit.gpgsign=false", ...args], { cwd: repo, encoding: "utf8" });
        expect(done.status, `git ${args.join(" ")}: ${done.stderr}`).toBe(0);
        return done.stdout.trim();
      };
      const write = (file: string, text = `${file}\n`) => {
        mkdirSync(join(repo, file, ".."), { recursive: true });
        writeFileSync(join(repo, file), text);
      };
      // A new file, or a line more at the end of one that is there (the workflow itself stays whole).
      const commit = (...files: string[]) => {
        for (const file of files) {
          const there = existsSync(join(repo, file)) ? readFileSync(join(repo, file), "utf8") : "";
          write(file, `${there}# ${Math.random()}\n`);
        }
        git("add", "-A");
        git("commit", "-q", "-m", files.join(" "));
      };
      const verdict = (always = "false") => {
        const output = join(repo, "..", `${repo.split("/").pop()}.out`);
        writeFileSync(output, "");
        const done = bash(["-e", "-c", script], {
          cwd: repo,
          encoding: "utf8",
          env: { ...process.env, ALWAYS: always, WORKFLOW_FILE: `.github/workflows/${name}`, GITHUB_OUTPUT: output },
        });
        expect(done.status, `${done.stdout}${done.stderr}`).toBe(0);
        const said = readFileSync(output, "utf8");
        rmSync(output);
        return said.match(/^run=(true|false)$/m)?.[1];
      };
      git("init", "-q", "-b", "v1.1");
      write(`.github/workflows/${name}`, workflow);
      commit("README.md");
      const left = git("rev-parse", "HEAD");
      // v1.1 moves on with changes every workflow checks; a branch that left it before only changes a runbook.
      git("checkout", "-q", "v1.1");
      commit("desktop/src/later.ts", "web/app/Later.php", "services/assist-relay/src/later.rs");
      git("update-ref", "refs/remotes/origin/v1.1", "HEAD");
      git("checkout", "-q", "-b", "runbook", left);
      commit("docs/runbook.md", "desktop-notes.md");
      expect(verdict(), `${name}: a runbook-only branch`).toBe("false");
      expect(verdict("true"), `${name}: main, v1.1, v* tags and runs by hand always run`).toBe("true");
      // Each of the workflow's own paths, alone on a branch, runs it.
      const listed = paths(workflow);
      expect(listed.length).toBeGreaterThan(2);
      for (const path of listed) {
        git("checkout", "-q", "-B", "probe", left);
        commit(path.replace(/\*\*$/, "deep/file.txt"));
        expect(verdict(), `${name}: ${path}`).toBe("true");
      }
      // Without v1.1 to compare with, it runs.
      git("checkout", "-q", "runbook");
      git("update-ref", "-d", "refs/remotes/origin/v1.1");
      expect(verdict(), `${name}: no v1.1`).toBe("true");
    }
  });

  it.runIf(process.platform !== "win32")("web.yml: a madad/ branch is compared with madad/main and tested once; madad/main, a run by hand and every other branch in both modes", () => {
    const [changes, tests] = jobs(read("workflows/web.yml"));
    expect(changes.text).toContain("modes: ${{ steps.diff.outputs.modes }}");
    expect(changes.text).toContain("BRANCH: ${{ github.ref_name }}");
    expect(tests.text).toContain("include: ${{ fromJSON(needs.changes.outputs.modes) }}");
    const script = changes.text.slice(changes.text.indexOf("        run: |\n") + "        run: |\n".length).split("\n").map((line) => line.replace(/^ {10}/, "")).join("\n");
    const repo = scratch("ci-modes-");
    const git = (...args: string[]) => {
      const done = spawnSync("git", ["-c", "user.name=ci", "-c", "user.email=ci@example.test", "-c", "core.hooksPath=/dev/null", "-c", "commit.gpgsign=false", ...args], { cwd: repo, encoding: "utf8" });
      expect(done.status, `git ${args.join(" ")}: ${done.stderr}`).toBe(0);
    };
    const commit = (file: string, text = `${file}\n`) => {
      mkdirSync(join(repo, file, ".."), { recursive: true });
      writeFileSync(join(repo, file), text);
      git("add", "-A");
      git("commit", "-q", "-m", file);
    };
    /** What a push of the commit checked out would run, as `branch`: nothing, or its modes. */
    const pushed = (branch: string, always = "false") => {
      const output = join(repo, "..", `${repo.split("/").pop()}.out`);
      writeFileSync(output, "");
      const done = bash(["-e", "-c", script], {
        cwd: repo,
        encoding: "utf8",
        env: { ...process.env, ALWAYS: always, BRANCH: branch, WORKFLOW_FILE: ".github/workflows/web.yml", GITHUB_OUTPUT: output },
      });
      expect(done.status, `${done.stdout}${done.stderr}`).toBe(0);
      const said = readFileSync(output, "utf8");
      rmSync(output);
      const modes = JSON.parse(said.match(/^modes=(.+)$/m)![1]) as { label: string; flags_on: string }[];
      return /^run=true$/m.test(said) ? modes : [];
    };
    const ships = { label: "as it ships", flags_on: "" };
    const both = [ships, { label: "every Call Assistant flag on", flags_on: "ca_" }];
    git("init", "-q", "-b", "v1.1");
    commit(".github/workflows/web.yml", read("workflows/web.yml"));
    git("update-ref", "refs/remotes/origin/v1.1", "HEAD");
    git("checkout", "-q", "-b", "fix-web/one");
    commit("web/app/Fix.php");
    expect(pushed("fix-web/one"), "a launch branch, as before").toEqual(both);
    // madad/main has web changes v1.1 lacks: tested when they came in, so they start nothing for the branches after it.
    git("checkout", "-q", "-b", "madad/main", "v1.1");
    commit("web/app/Madad.php");
    git("update-ref", "refs/remotes/origin/madad/main", "HEAD");
    expect(pushed("madad/main")).toEqual(both);
    git("checkout", "-q", "-b", "madad/page");
    commit("docs/page.md");
    expect(pushed("madad/page"), "nothing of the web changed on it").toEqual([]);
    git("checkout", "-q", "-b", "madad/card", "madad/main");
    commit("web/app/Card.php");
    for (const branch of ["madad/card", "ci/madad-web-1"]) expect(pushed(branch), branch).toEqual([ships]);
    expect(pushed("madad/card", "true"), "a run by hand").toEqual(both);
    // Without madad/main to compare with, it runs.
    git("update-ref", "-d", "refs/remotes/origin/madad/main");
    git("checkout", "-q", "madad/page");
    expect(pushed("madad/page"), "no madad/main").toEqual([ships]);
  });
});

describe("the long random runs go once a night, never on a push (CI-NIGHT)", () => {
  it("madad-crates.yml: a push runs the crates' own tests, a night only the long one", () => {
    const crates = read("workflows/madad-crates.yml");
    expect(crates).toContain("\nenv:\n  NIGHT: ${{ github.event_name == 'schedule' || inputs.night || false }}\n");
    const cargo = steps(crates).filter((step) => /\bcargo (test|clippy) /.test(step.text));
    expect(cargo.map((step) => [step.name, step.guard.match(/env\.NIGHT [!=]= 'true'/)?.[0]])).toEqual([
      ["Tests", "env.NIGHT != 'true'"],
      ["Clippy", "env.NIGHT != 'true'"],
      ["Speed", "env.NIGHT != 'true'"],
      ["Three hours", "env.NIGHT != 'true'"],
      ["Twenty thousand texts", "env.NIGHT != 'true'"],
      ["Ten thousand random runs", "env.NIGHT == 'true'"],
    ]);
  });
});

describe("a push tests only the Madad crates it changes, several on one machine (CI-CRATES)", () => {
  const made = { "madad-core": [], "madad-days": ["madad-core"], "madad-engines": ["madad-core"], "madad-file": [], "madad-late": ["madad-days"], "madad-sound": [] } as Record<string, string[]>;
  const world = () => {
    const repo = scratch("ci-crates-");
    const git = (...args: string[]) => {
      const done = spawnSync("git", ["-c", "user.name=ci", "-c", "user.email=ci@example.test", "-c", "core.hooksPath=/dev/null", "-c", "commit.gpgsign=false", ...args], { cwd: repo, encoding: "utf8" });
      expect(done.status, `git ${args.join(" ")}: ${done.stderr}`).toBe(0);
    };
    const commit = (file: string, text = `${file}\n`) => {
      mkdirSync(join(repo, file, ".."), { recursive: true });
      writeFileSync(join(repo, file), text);
      git("add", "-A");
      git("commit", "-q", "-m", file);
    };
    /** The crates of each machine for the commit checked out. */
    const groups = (all = "") => {
      const done = bash([join(github, "scripts/madad-crates.sh")], { cwd: repo, encoding: "utf8", env: { ...process.env, ALL: all } });
      expect(done.status, `${done.stdout}${done.stderr}`).toBe(0);
      return (JSON.parse(done.stdout) as { name: string; crates: string }[]).map((group) => {
        expect(group.name).toBe(group.crates.split(" ").join(", "));
        return group.crates.split(" ");
      });
    };
    git("init", "-q", "-b", "madad/main");
    for (const [name, needs] of Object.entries(made)) {
      mkdirSync(join(repo, "services", name), { recursive: true });
      writeFileSync(join(repo, "services", name, "Cargo.toml"), `[package]\nname = "${name}"\n[dependencies]\nserde = "1"\n${needs.map((need) => `${need} = { path = "../${need}" }\n`).join("")}`);
    }
    commit("README.md");
    git("update-ref", "refs/remotes/origin/madad/main", "HEAD");
    return { repo, git, commit, groups };
  };
  const every = Object.keys(made);

  it.runIf(process.platform !== "win32")("a card's push: its own crates and those built with them, not what it took in from the joined branch", () => {
    const { git, commit, groups } = world();
    git("checkout", "-q", "-b", "ci/madad-1");
    commit("services/madad-core/src/lib.rs");
    git("update-ref", "refs/remotes/origin/ci/madad-1", "HEAD");
    git("checkout", "-q", "-b", "madad/card");
    commit("docs/card.md");
    expect(groups(), "nothing of a crate").toEqual([]);
    commit("services/madad-sound/src/lib.rs");
    expect(groups()).toEqual([["madad-sound"]]);
    commit("services/madad-days/src/lib.rs");
    expect(groups().flat().sort(), "madad-late is built with madad-days").toEqual(["madad-days", "madad-late", "madad-sound"]);
    commit("services/madad-core/src/again.rs");
    expect(groups().flat().sort(), "through madad-days too").toEqual(every.filter((name) => name !== "madad-file"));
    // Joined already: the joined branch says nothing about it, so it is compared with madad/main.
    git("update-ref", "refs/remotes/origin/ci/madad-1", "HEAD");
    expect(groups().flat().sort()).toEqual(every.filter((name) => name !== "madad-file"));
  });

  it.runIf(process.platform !== "win32")("every crate when asked, without a branch to compare with, and when a file that crates read or this list itself changed", () => {
    const { git, commit, groups } = world();
    git("checkout", "-q", "-b", "madad/card");
    commit("services/madad-file/src/lib.rs");
    expect(groups()).toEqual([["madad-file"]]);
    expect(groups("true").flat().sort()).toEqual(every);
    // The slowest crate and the two shortest fill one machine; the others share.
    expect(groups("true").length).toBeLessThan(every.length);
    for (const file of ["tools/madad-pretend-call/calls/story.jsonl", ".github/scripts/madad-crates.sh", ".github/workflows/madad-crates.yml"]) {
      git("checkout", "-q", "-B", "madad/other", "madad/main");
      commit(file);
      expect(groups().flat().sort(), file).toEqual(every);
    }
    git("checkout", "-q", "madad/card");
    git("update-ref", "-d", "refs/remotes/origin/madad/main");
    expect(groups().flat().sort(), "nothing to compare with").toEqual(every);
  });

  it.runIf(process.platform !== "win32")("a command goes on after a crate where it fails, names that crate and is red", () => {
    const { repo } = world();
    const each = (...args: string[]) => bash([join(github, "scripts/each-crate.sh"), ...args], { cwd: repo, encoding: "utf8", env: { ...process.env, CRATES: "madad-core services/madad-days madad-file" } });
    const all = each("grep", "-q", "serde", "Cargo.toml");
    expect(all.status, all.stdout + all.stderr).toBe(0);
    const some = each("sh", "-c", "pwd; grep -q madad-core Cargo.toml");
    expect(some.status).toBe(1);
    expect(some.stdout.match(/\/services\/madad-\w+/g)?.slice(0, 3)).toEqual(["/services/madad-core", "/services/madad-days", "/services/madad-file"]);
    expect(some.stdout.match(/::error title=[^:]+::/g)).toEqual(["::error title=madad-file::"]);
    expect(each("--with", "tests/speed.rs", "false").status, "no crate has that file").toBe(0);
    expect(each().status, "no command").toBe(2);
  });

  it("the outside files that a crate's code and tests read are in the list", () => {
    const script = read("scripts/madad-crates.sh");
    const outside = new Set<string>();
    for (const crate of readdirSync(join(root, "services")).filter((name) => name.startsWith("madad-"))) {
      const from = join(root, "services", crate);
      for (const file of readdirSync(from, { recursive: true, encoding: "utf8" }).filter((name) => name.endsWith(".rs") && !name.startsWith("target"))) {
        for (const [, path] of readFileSync(join(from, file), "utf8").matchAll(/"[^"\n]*?(?:\.\.\/)+((?:docs|tools|web|desktop)\/[\w./-]+)/g)) outside.add(path);
      }
    }
    expect(outside.size, "still found").toBeGreaterThan(2);
    const listed = [...script.matchAll(/ ((?:docs|tools|web|desktop)\/[\w./-]+)/g)].map((found) => found[1]);
    for (const path of outside) expect(listed.some((one) => path === one || path.startsWith(`${one}/`)), path).toBe(true);
    // And a push that changes nothing else starts the workflow.
    const starts = [...read("workflows/madad-crates.yml").matchAll(/\n {6}- '([^']+)'/g)].map((found) => found[1]);
    for (const path of listed) expect(starts.includes(path) || starts.includes(`${path}/**`), `${path} starts it`).toBe(true);
  });

  it("the workflow asks that script, and all of them run on madad/main, a joined branch and by hand", () => {
    const crates = read("workflows/madad-crates.yml");
    expect(crates).toContain("groups=$(bash .github/scripts/madad-crates.sh)");
    expect(crates).toContain("ALL: ${{ github.event_name == 'workflow_dispatch' || github.ref == 'refs/heads/madad/main' || startsWith(github.ref, 'refs/heads/ci/') || startsWith(github.ref, 'refs/heads/madad/ci-') }}");
    expect(crates).toContain("group: ${{ fromJSON(needs.find.outputs.groups) }}");
    const cargo = steps(crates).filter((step) => /\bcargo (test|clippy) /.test(step.text) && step.name !== "Ten thousand random runs");
    expect(cargo).toHaveLength(5);
    for (const step of cargo) expect(step.text, step.name).toContain("run: bash .github/scripts/each-crate.sh ");
  });
});

describe("the front end's tests run beside the build, not before it (CI-BESIDE)", () => {
  // Their three modes took the first 24 to 30 minutes of every build, and what the core's tests say was known only after them.
  for (const name of ["desktop-mac.yml", "desktop-windows.yml"]) {
    it(`${name}: on the build's machines, every mode whatever the one before it found, and no release without them`, () => {
      const job = (key: string) => read(`workflows/${name}`).split(`\n  ${key}:\n`)[1].split(/\n {2}[\w-]+:\n/)[0];
      const modes = (text: string) => [...text.matchAll(/npx vitest run (?:--config vitest\.([\w-]+)\.config\.ts )?--maxWorkers=2 --testTimeout=30000/g)].map((m) => m[1]);
      expect(modes(job("front"))).toEqual([undefined, "ca-flags-on", "launch-flags"]);
      expect(modes(job("build"))).toEqual([]);
      expect(job("front")).toContain("npx tsc --noEmit");
      for (const step of steps(read(`workflows/${name}`)).filter((one) => one.name.startsWith("Front end tests with"))) expect(step.guard, step.name).toBe("${{ !cancelled() && steps.packages.outcome == 'success' }}");
      const matrix = (text: string) => text.match(/\n {8}include: >-\n[\s\S]*?\n(?= {4}\w)/)![0];
      expect(matrix(job("front"))).toBe(matrix(job("build")));
      expect(job("release")).toMatch(/\n {4}needs: \[front, build, smoke\]\n/);
    });
  }
});

describe("a test that never ends gives its machine back after minutes and is named (CI-HANG)", () => {
  // One test of the core waited for ever on 25 Dec 2026: every run held a machine for the job's 45 minutes, and the builds
  // for Mac and Windows had no limit but GitHub's six hours.
  const minutes = (text: string) => Number(text.match(/^\s*timeout-minutes: (\d+)$/m)?.[1] ?? Infinity);
  const step = (workflow: string, name: string) => steps(read(`workflows/${workflow}`)).find((one) => one.name.startsWith(name))!;

  it("the core's tests have a limit of their own, without the compiling, and so have the two builds", () => {
    const names = steps(read("workflows/desktop-tests.yml")).map((one) => one.name);
    expect(names.indexOf("Compile its tests")).toBe(names.findIndex((name) => name.startsWith("Its tests")) - 1);
    // Two passes, each with its limit; the second runs and is counted also when the first is red or was cut.
    const passes = steps(read("workflows/desktop-tests.yml")).filter((one) => one.name.startsWith("Its tests"));
    expect(passes.map((one) => minutes(one.text))).toEqual([20, 10]);
    expect(passes[0].text).toContain('run: cargo test --locked --no-fail-fast 2>&1 | tee "$RUNNER_TEMP/core.log"');
    expect(passes[0].text).toContain("\n        id: core-tests\n");
    expect(passes[1].guard).toBe("${{ !cancelled() && steps.core-tests.outcome != 'skipped' }}");
    expect(passes[1].text).toContain("ECHOLEDGER_TEST_CA_FLAGS_ON: 1\n");
    expect(passes[1].text).toContain('run: cargo test --locked --lib --no-fail-fast 2>&1 | tee -a "$RUNNER_TEMP/core.log"');
    // The job's own limit leaves room for the build before them and for the step that names the tests after them.
    const job = minutes(read("workflows/desktop-tests.yml").split("\n  core:\n")[1].split("\n    steps:\n")[0]);
    expect(job - passes.reduce((all, one) => all + minutes(one.text), 0)).toBeGreaterThanOrEqual(30);
    expect(job).toBeLessThanOrEqual(60);
    for (const pass of passes) {
      expect(pass.text, "a fault before the pipe counts").toContain("\n        shell: bash\n");
    }
    for (const name of ["desktop-mac.yml", "desktop-windows.yml"]) {
      const all = steps(read(`workflows/${name}`)).map((one) => one.name);
      const first = all.findIndex((one) => one.startsWith("Rust tests"));
      expect(all[first - 1], name).toBe("Compile the tests");
      expect(minutes(step(name, "Compile the tests").text), name).toBeLessThanOrEqual(45);
      expect(minutes(step(name, "Rust tests").text), name).toBeLessThanOrEqual(45);
      const limit = (job: string) => minutes(read(`workflows/${name}`).split(`\n  ${job}:\n`)[1].split("\n    steps:\n")[0]);
      expect(limit("build"), name).toBeLessThanOrEqual(150);
      expect(limit("front"), name).toBeLessThanOrEqual(70);
    }
    // On an Intel Mac the first pass takes 27 minutes and the second 12, so both and clippy have a step and a limit of their
    // own there. Each of them runs whatever the one before it found.
    const mac = steps(read("workflows/desktop-mac.yml")).filter((one) => /^(Compile the tests|Rust tests|Clippy)/.test(one.name));
    expect(mac.map((one) => [one.name, minutes(one.text)])).toEqual([
      ["Compile the tests", 45], ["Rust tests (macOS code)", 45], ["Rust tests with every Call Assistant flag on", 30], ["Clippy (macOS code)", 30],
    ]);
    expect(mac[0].text).toContain("\n        id: compiled\n");
    expect(mac.slice(1).map((one) => one.guard)).toEqual(Array(3).fill("${{ !cancelled() && steps.compiled.outcome == 'success' }}"));
    expect(mac.map((one) => one.text.match(/^ {8}run: (.+)$/m)?.[1])).toEqual([
      "cargo test --no-run --target ${{ matrix.target }}",
      "cargo test --no-fail-fast --target ${{ matrix.target }}",
      "ECHOLEDGER_TEST_CA_FLAGS_ON=1 cargo test --lib --no-fail-fast --target ${{ matrix.target }}",
      "cargo clippy --all-targets --target ${{ matrix.target }} -- -D warnings",
    ]);
  });

  it.runIf(process.platform !== "win32")("a test without a result is named with the failed ones", () => {
    const { text } = step("desktop-tests.yml", "Name its failing tests");
    const script = text.slice(text.indexOf("        run: |\n") + "        run: |\n".length).split("\n\n")[0].replace(/^ {10}/gm, "");
    const dir = scratch("ci-hang-");
    const log = ["test quick::one ... ok", "test slow::one has been running for over 60 seconds", "test hangs::one has been running for over 60 seconds", "test slow::one ... ok", "test red::one ... FAILED"];
    writeFileSync(join(dir, "core.log"), `${log.join("\n")}\n`);
    const run = bash(["-e", "-c", script], { cwd: dir, encoding: "utf8", env: { PATH: process.env.PATH, RUNNER_TEMP: dir } });
    expect(run.status, run.stderr).toBe(0);
    expect(run.stdout.trim().split("\n")).toEqual(["RUST red::one", "RUST hangs::one"]);
    // Cut in the first pass, and done in the second: still named, once, and one that was only slow is not.
    const second = ["running 2 tests", "test hangs::one ... ok", "test slow::one ... ok"];
    writeFileSync(join(dir, "core.log"), `${["running 2 tests", ...log.slice(0, 4), ...second].join("\n")}\n`);
    const both = bash(["-e", "-c", script], { cwd: dir, encoding: "utf8", env: { PATH: process.env.PATH, RUNNER_TEMP: dir } });
    expect(both.stdout.trim().split("\n"), both.stderr).toEqual(["RUST hangs::one"]);
  });
});

describe("the heavy builds run only for v1.1, main, v* tags, pull requests into v1.1 and runs by hand (CI-HEAVY)", () => {
  // A push to every working branch queued for GitHub's scarce macOS runners and mailed the owner each failed run.
  const on = (workflow: string) => workflow.slice(workflow.indexOf("\non:\n"), workflow.indexOf("\npermissions:"));
  const listed = (block: string) => [...block.matchAll(/\n {6}- '([^']+)'/g)].map((m) => m[1]);

  for (const name of ["desktop-mac.yml", "desktop-windows.yml"]) {
    it(`${name}: no push to a working branch starts it; a pull request into v1.1 checks the same paths`, () => {
      const trigger = on(read(`workflows/${name}`));
      expect(trigger).toMatch(/\n {4}branches: \[v1\.1, main\]\n {4}tags: \['v\*'\]\n {4}paths:\n/);
      expect(trigger).not.toContain("'**'");
      const push = trigger.slice(trigger.indexOf("\n  push:\n"), trigger.indexOf("\n  pull_request:\n"));
      const pull = trigger.slice(trigger.indexOf("\n  pull_request:\n"), trigger.indexOf("\n  workflow_dispatch:"));
      expect(pull).toContain("\n    branches: [v1.1]\n");
      expect(listed(push)).toContain(`.github/workflows/${name}`);
      expect(listed(pull)).toEqual(listed(push));
      expect(trigger).toContain("\n  workflow_dispatch:");
    });
  }

  it("a run by hand of the Mac build adds Intel only when asked, so the combined builds stay on Apple Silicon", () => {
    expect(on(read("workflows/desktop-mac.yml"))).toMatch(/\n {2}workflow_dispatch:\n {4}inputs:\n {6}intel:\n[^\n]*\n {8}type: boolean\n {8}default: false\n/);
  });

  it("a run by hand on v1.1 or main follows intel too, and a v* tag always builds Intel", () => {
    // An Apple Silicon check of v1.1 run by hand waited about 70 min for Intel: v1.1 and main add Intel on their pushes
    // only, a run by hand follows its box, and a release (a v* tag) builds Intel however it started.
    const mac = read("workflows/desktop-mac.yml");
    const intel = "(startsWith(github.ref, 'refs/tags/v') || (github.event_name == 'workflow_dispatch' && inputs.intel) || (github.event_name != 'workflow_dispatch' && (github.ref == 'refs/heads/main' || github.ref == 'refs/heads/v1.1')))";
    expect(mac.split(intel), "the front end's, the build's and the smoke matrices, one rule").toHaveLength(4);
    expect(mac).not.toContain("inputs.intel) || github.ref == 'refs/heads/main'");
  });

  it("the desktop's tests on Linux start from a push to a ci/desk- branch or by hand, never from a working branch, v1.1 or a pull request", () => {
    const trigger = on(read("workflows/desktop-tests.yml")).split("\n").filter((line) => line.trim() && !line.trim().startsWith("#"));
    expect(trigger).toEqual(["on:", "  push:", "    branches: ['ci/desk-**']", "  workflow_dispatch:"]);
  });

  it("the Windows tests in parts start from a push to a ci/parts- branch or by hand, take no secret, and give each machine back", () => {
    const workflow = read("workflows/desktop-windows-parts.yml");
    const trigger = on(workflow).split("\n").filter((line) => line.trim() && !line.trim().startsWith("#"));
    expect(trigger.slice(0, 5)).toEqual(["on:", "  push:", "    branches: ['ci/parts-*']", "  workflow_dispatch:", "    inputs:"]);
    expect(workflow).not.toMatch(/secrets\.|contents: write/);
    // Only the download of the code may fail once: the same step comes again right behind it, and that one must not.
    const all = steps(workflow);
    const again = all.filter((step) => step.text.includes("continue-on-error"));
    expect(workflow.match(/continue-on-error/g)).toHaveLength(6);
    expect(again).toHaveLength(6);
    for (const step of again) {
      expect(step.name).toMatch(/^actions\/checkout@/);
      const next = all[all.indexOf(step) + 1];
      expect([next.name, next.guard]).toEqual([step.name, "steps.code.outcome != 'success'"]);
    }
    const jobs = workflow.slice(workflow.indexOf("\njobs:\n")).split(/\n {2}[\w-]+:\n/).slice(1);
    expect(jobs).toHaveLength(7);
    for (const job of jobs) expect(Number(job.match(/(?:^|\n) {4}timeout-minutes: (\d+)\n/)?.[1] ?? Infinity), job.slice(0, 60)).toBeLessThanOrEqual(job.includes("tauri-apps/tauri-action@") ? 90 : 45);
  });

  it("the web's suite on MariaDB starts from a push to a ci/maria- branch, by hand or once a week, and is not named like the Web runs", () => {
    const workflow = read("workflows/web-mariadb.yml");
    const trigger = on(workflow).split("\n").filter((line) => line.trim() && !line.trim().startsWith("#"));
    expect(trigger.filter((line) => /^( {2})?\S/.test(line))).toEqual(["on:", "  push:", "  workflow_dispatch:", "  schedule:"]);
    expect(trigger.slice(1, 3)).toEqual(["  push:", "    branches: ['ci/maria-**']"]);
    expect(trigger.slice(-2), "one night a week").toEqual(["  schedule:", "    - cron: '17 22 * * 6'"]);
    // As the live site, but for the weekly run; that one never stops a run asked for on v1.1.
    expect(workflow).toContain("\n  ISOLATION: ${{ inputs.isolation || (github.event_name == 'schedule' && 'REPEATABLE-READ') || 'READ-COMMITTED' }}\n");
    // The app's own connections choose their isolation themselves: they get the run's.
    for (const line of ['export DB_ISOLATION="${ISOLATION//-/ }"', 'if [ "$used" != "$ISOLATION" ]; then']) expect(workflow).toContain(`\n          ${line}\n`);
    expect(workflow).toContain("\n  group: mariadb-tests-${{ github.event_name == 'schedule' && 'weekly' || github.ref }}\n");
    // A green run named "Web" stands for the whole suite; this one must never be taken for it.
    expect(workflow).toMatch(/\nname: MariaDB tests\n/);
  });

  it("the web's tests on MariaDB use one server: 12.3 by its digest with READ COMMITTED, stopped when it is anything else", () => {
    const server = read("scripts/mariadb-server.sh");
    expect(server).toMatch(/\nIMAGE=mariadb:12\.3@sha256:[0-9a-f]{64}\nISOLATION=\$\{2:-READ-COMMITTED\}\n/);
    expect(server).toContain('if [ "$(ask @@global.transaction_isolation)" != "$ISOLATION" ]; then');
    for (const line of ["for try in 1 2 3; do", 'if timeout 150 docker pull --quiet "$IMAGE"; then']) expect(server).toContain(line);
    expect(server).toContain('if [ "$(ask @@global.innodb_snapshot_isolation)" != 1 ]; then');
    for (const name of ["web.yml", "web-mariadb.yml"]) {
      expect(steps(read(`workflows/${name}`)).filter((step) => step.text.includes("run: bash .github/scripts/mariadb-server.sh ")), name).toHaveLength(1);
    }
    // The joined runs count the jobs named "Tests (…)": the short job on MariaDB is not one of them.
    expect(read("workflows/web.yml")).toMatch(/\n {2}money:\n {4}name: Money and locks \(MariaDB 12\.3\)\n/);
  });

  it("a packages' mirror that hangs cannot hold a machine: packages come from one script, three tries, and its step has a limit", () => {
    const script = read("scripts/apt-install.sh");
    for (const line of ["for try in 1 2 3; do", "sudo timeout 150 "]) expect(script).toContain(line);
    for (const name of workflows) {
      for (const step of steps(read(`workflows/${name}`)).filter((s) => /apt-(get|install)/.test(s.text))) {
        expect(step.text, `${name}: ${step.name}`).toMatch(/\n {8}run: bash \.github\/scripts\/apt-install\.sh [\w .+-]+(\n|$)/);
        expect(step.text, `${name}: ${step.name}`).toMatch(/\n {8}timeout-minutes: 10\n/);
      }
    }
  });

  it("a refused download does not end a run: the web's Composer packages come from one script with three tries", () => {
    const script = read("scripts/composer-install.sh");
    for (const line of ["for try in 1 2 3; do", "timeout 240 composer install "]) expect(script).toContain(line);
    for (const name of workflows) {
      const text = read(`workflows/${name}`);
      expect(text, name).not.toMatch(/\n[^#\n]*\bcomposer install\b/);
      for (const step of steps(text).filter((s) => s.text.includes("composer-install.sh"))) {
        expect(step.text, `${name}: ${step.name}`).toMatch(/\n {8}timeout-minutes: 15\n/);
      }
    }
  });

  it("the browser tests start from a push to a ci/e2e- branch or by hand, and no script takes them for the Web runs", () => {
    const workflow = read("workflows/web-e2e.yml");
    const trigger = on(workflow).split("\n").filter((line) => line.trim() && !line.trim().startsWith("#"));
    expect(trigger).toEqual(["on:", "  push:", "    branches: ['ci/e2e-**']", "  workflow_dispatch:"]);
    // A green run named "Web" with its "Tests (...)" jobs stands for the server's whole suite.
    expect(workflow).toMatch(/\nname: Browser tests\n/);
    expect(workflow).not.toMatch(/\n {4}name: Tests/);
    expect(workflow).toMatch(/\npermissions:\n {2}contents: read\n/);
    expect(workflow).not.toMatch(/secrets\.\w|contents: write/);
  });

  it("the browser tests run in every look of the suite, each on its own machine, and every step that loads from the net has a limit", () => {
    const workflow = read("workflows/web-e2e.yml");
    const looks = [...workflow.slice(workflow.indexOf("\n        look:\n"), workflow.indexOf("\n    defaults:")).matchAll(/\n {10}- (\S+)/g)].map((m) => m[1]);
    expect(looks.sort()).toEqual(["desktop", "phone"].flatMap((form) => ["light", "dark"].flatMap((scheme) => ["en", "ur"].map((language) => `${form}-${scheme}-${language}`))).sort());
    for (const step of steps(workflow).filter((s) => /uses: |^uses|npm ci|composer.install|apt-install|playwright install/.test(s.text))) {
      // The summary's only step of the kind has its job's limit of five minutes.
      if (step.name !== "Every look's counts") expect(step.text, step.name).toMatch(/\n {8}timeout-minutes: \d+\n/);
    }
    // The pictures are a Mac's: left out here, and said so.
    expect(workflow).toContain("--ignore-snapshots");
    expect(workflow).toContain("The pictures were not compared");
  });

  it("the fast checks still run on every branch's push", () => {
    expect(on(read("workflows/repo-checks.yml"))).toContain("branches: ['**']");
    // A cc/ branch holds one commit for the second test place (.circleci/config.yml), which runs the relay's tests itself.
    expect(on(read("workflows/relay.yml"))).toContain("branches: ['**', '!cc/**']");
  });

  it("the web's whole suites run on v1.1, a main branch, a ci/ branch but not a ci/desk-, ci/maria- or ci/e2e- one, and by hand, not on a working branch's push", () => {
    // Both suites on every branch's every push filled the machines: finished branches are tested joined, on one ci/ branch.
    const trigger = on(read("workflows/web.yml"));
    expect(trigger).toMatch(/\n {2}push:\n(?: {4}#[^\n]*\n)* {4}branches: \[v1\.1, main, '\*\/main', 'ci\/\*\*', '!ci\/desk-\*\*', '!ci\/maria-\*\*', '!ci\/e2e-\*\*'\]\n {4}paths:\n/);
    expect(trigger).toContain("\n  workflow_dispatch:");
  });

  it("the phone's call screens: a run by hand takes names of test classes and nothing else", () => {
    const step = steps(read("workflows/madad-phone.yml")).find((one) => one.name.startsWith("Compile the app"))!;
    // The names reach the script through the environment, never as text put into it.
    expect(step.text).toMatch(/\n {10}CLASSES: \$\{\{ inputs\.classes( \|\| [^\n]*)? \}\}\n/);
    const script = step.text.slice(step.text.indexOf("        run: |\n") + "        run: |\n".length).split("\n\n")[0].replace(/^ {10}/gm, "");
    expect(script).not.toContain("${{");
    const dir = scratch("madad-phone-");
    writeFileSync(join(dir, "gradlew"), '#!/bin/sh\nprintf "%s\\n" "$@"\n');
    chmodSync(join(dir, "gradlew"), 0o755);
    // Without names it takes the packages that the branch has tests of: here the call screens, and no caption rules yet.
    mkdirSync(join(dir, "app/src/test/java/com/echoledger/mobile/madad"), { recursive: true });
    const ask = (classes: string) => {
      const run = bash(["-e", "-c", script], { cwd: dir, encoding: "utf8", env: { PATH: process.env.PATH, CLASSES: classes, RUNNER_TEMP: dir, JAVA_HOME_17_X64: dir } });
      return { status: run.status, tests: run.stdout.split("\n").filter((_, at, all) => all[at - 1] === "--tests") };
    };
    expect(ask("")).toEqual({ status: 0, tests: ["com.echoledger.mobile.madad.*"] });
    expect(ask("CallShotsTest com.echoledger.mobile.ui.*")).toEqual({ status: 0, tests: ["*.CallShotsTest", "com.echoledger.mobile.ui.*"] });
    for (const bad of ["--init-script=/tmp/x", "$(touch made)", "A;touch made", "../A"]) expect(ask(bad), bad).toEqual({ status: 1, tests: [] });
    expect(existsSync(join(dir, "made"))).toBe(false);
  });

  it("one alert for a broken v1.1 or release build, never for a working branch, with access to issues and re-runs only", () => {
    const alert = read("workflows/ci-alert.yml");
    expect(alert).toContain("workflows: [Desktop (macOS), Desktop (Windows), Web, Relay, Repository checks]");
    expect(alert).toContain("github.event.workflow_run.event == 'push'");
    // Working branches such as v16-web start with "v" too: the job needs a dot, the step the exact name or a real tag.
    expect(alert).toContain("startsWith(github.event.workflow_run.head_branch, 'v')");
    expect(alert).toContain("contains(github.event.workflow_run.head_branch, '.')");
    expect(alert).toMatch(/case "\$REF" in\n\s+v1\.1\) ;;\n\s+v\[0-9\]\*\.\[0-9\]\*\.\[0-9\]\*\) gh api "repos\/\$REPO\/git\/ref\/tags\/\$REF" --silent 2>\/dev\/null \|\| exit 0 ;;\n\s+\*\) exit 0 ;;/);
    expect(alert).toContain("github.event.workflow_run.conclusion != 'cancelled'");
    const perms = alert.slice(alert.indexOf("\npermissions:"), alert.indexOf("\nconcurrency:"));
    expect(perms.split("\n").filter((l) => /^\s+\w+: \w+$/.test(l))).toEqual(["  contents: read", "  issues: write", "  actions: write"]);
    expect(alert).not.toContain("uses:");
  });

  it("the alert never drops a result and never opens two issues", () => {
    const alert = read("workflows/ci-alert.yml");
    // One run at a time (GitHub keeps only the newest waiting one), and each run rebuilds every line from the latest
    // runs on v1.1 and the release tags, so the last run sees every result.
    expect(alert).toMatch(/concurrency:\n\s+group: ci-alert\n\s+cancel-in-progress: false/);
    for (const wf of ["desktop-mac.yml", "desktop-windows.yml", "web.yml", "relay.yml", "repo-checks.yml"]) {
      expect(alert).toContain(wf);
      expect(existsSync(join(github, "workflows", wf)), wf).toBe(true);
    }
    expect(alert).toContain('gh run list -R "$REPO" --workflow "$wf" --branch "$ref" --event push');
    // Only an issue the workflow opened itself is reused, and the owner stays assigned.
    expect(alert).toContain('.author.is_bot == true and .author.login == \\"app/github-actions\\"');
    expect(alert).toContain('--assignee "$OWNER"');
    expect(alert).toContain('--add-assignee "$OWNER"');
    // A job that never got a runner is re-run (at most twice), not reported.
    expect(alert).toMatch(/\[ "\$ATTEMPT" -lt 3 \]/);
    expect(alert).toContain('gh run rerun "$RUN_ID" -R "$REPO" --failed');
    // Only the newest push run of that workflow on the ref: re-running an older one would cancel a newer waiting run.
    expect(alert).toContain("WF_ID: ${{ github.event.workflow_run.workflow_id }}");
    expect(alert).toContain('newest=$(gh run list -R "$REPO" --workflow "$WF_ID" --branch "$REF" --event push --limit 1');
    expect(alert).toMatch(/if \[ "\$newest" = "\$RUN_ID" \] && \[ "\$other" = cancelled \] && gh run rerun "\$RUN_ID"/);
  });
});

describe("the phone's release file knows its server, as the desktop's does (ANDROID-SERVER)", () => {
  const release = read("workflows/android-release.yml");
  const build = steps(release).find((step) => step.text.includes(":app:assembleFullRelease"))!;

  it("the build gets the server and the share links' host from the repository variable", () => {
    expect(build.text).toContain("ECHOLEDGER_DEFAULT_SERVER: ${{ vars.ECHOLEDGER_DEFAULT_SERVER }}");
    expect(build.text).toMatch(/-Pecholedger\.appLinkHost="\$host"/);
  });

  it("a file without the server is refused before it is kept: a person would be asked for a server address", () => {
    const all = steps(release).map((step) => step.name);
    const check = all.indexOf("The app knows its server and opens its share links");
    expect(check).toBeGreaterThan(all.indexOf(build.name));
    expect(check).toBeLessThan(all.indexOf("Keep the checked unsigned APK"));
  });
});

describe.runIf(process.platform !== "win32")("a test's own programs come first, whatever the machine has", () => {
  it("bash does not read the machine's ~/.bashrc, in which GitHub's Intel Macs put the real `gh` first", () => {
    const home = scratch("own-first-");
    for (const whose of ["test", "machine"]) {
      mkdirSync(join(home, whose));
      writeFileSync(join(home, whose, "gh"), `#!/bin/sh\necho "the ${whose}'s"\n`);
      chmodSync(join(home, whose, "gh"), 0o755);
    }
    writeFileSync(join(home, ".bashrc"), `export PATH="${home}/machine:$PATH"\n`);
    const env = { HOME: home, PATH: `${home}/test:${process.env.PATH}` };
    expect(bash(["-c", "gh"], { encoding: "utf8", env }).stdout).toBe("the test's\n");
  });
});

describe("a build never makes, publishes or changes a public page (28 December 2026: one did, and the public download links were broken for 26 minutes)", () => {
  /** A page on GitHub: its tag, whether it is hidden (a draft) and whether it is a pre-release. */
  type Page = [tag: string, hidden: boolean, beta: boolean];
  const FILES = { "desktop-mac.yml": "EchoLedger_1.5.0_aarch64.dmg", "desktop-windows.yml": "EchoLedger_1.5.0_x64-setup.exe" };
  // The pages of other tags, around every case: none of them may count for the tag.
  const OTHERS: Page[] = [["v1.4.9", false, false], ["v1.5.0-beta.2", true, true], ["v1.5.01", true, false], ["xv1.5.0", true, false]];
  /** The whole question to GitHub, word for word: every page of this repository, read only. */
  const QUESTION = "api -X GET --paginate repos/someone/app/releases?per_page=100 --jq .[] | [.tag_name, .draft, .prerelease] | @tsv";

  /** Runs the step that attaches the files as GitHub does, with a `gh` of its own that knows these pages, or fails with these words. */
  const attach = (file: keyof typeof FILES, tag: string, github: Page[] | string) => {
    const step = steps(read(`workflows/${file}`)).find((one) => one.name === "Attach to the release of this tag")!;
    const script = step.text.slice(step.text.indexOf("run: |\n") + 7).replace(/^ {10}/gm, "");
    const dir = scratch("attach-");
    mkdirSync(join(dir, "downloaded"));
    for (const name of Object.values(FILES)) writeFileSync(join(dir, "downloaded", name), "file");
    writeFileSync(join(dir, "answer"), typeof github === "string" ? github : github.map((page) => `${page.join("\t")}\n`).join(""));
    const answer = typeof github === "string" ? `cat "${dir}/answer" >&2; exit 1` : `cat "${dir}/answer"`;
    writeFileSync(join(dir, "gh"), `#!/bin/sh\nprintf '%s\\n' "$*" >> "${dir}/asked"\ncase "$1" in api) ${answer} ;; esac\n`);
    chmodSync(join(dir, "gh"), 0o755);
    writeFileSync(join(dir, "asked"), "");
    const env = { PATH: `${dir}:${process.env.PATH}`, TAG: tag, GH_REPO: "someone/app", GITHUB_STEP_SUMMARY: join(dir, "summary") };
    const run = bash(["-e", "-c", script], { cwd: dir, encoding: "utf8", env });
    return { status: run.status, said: run.stdout, errors: run.stderr, asked: readFileSync(join(dir, "asked"), "utf8").split("\n").filter(Boolean) };
  };

  describe.runIf(process.platform !== "win32").each(Object.keys(FILES) as (keyof typeof FILES)[])("%s", (file) => {
    it.each<[string, Page]>([["v1.5.0", ["v1.5.0", true, false]], ["v1.5.0-beta.1", ["v1.5.0-beta.1", true, true]]])("the files of %s go to its one hidden page", (tag, page) => {
      const { status, said, errors, asked } = attach(file, tag, [...OTHERS, page]);
      expect(status, said + errors).toBe(0);
      expect(asked).toEqual([QUESTION, `release upload ${tag} --clobber downloaded/${FILES[file]}`]);
    });

    it.each<[string, string, Page[], RegExp]>([
      ["no page", "v1.5.0", [], /it has no page\. Make the hidden one as desktop\/RELEASE\.md says/],
      ["a public page", "v1.5.0", [["v1.5.0", false, false]], /its page is already public.* Do not make a second page/],
      ["a public pre-release", "v1.5.0-beta.1", [["v1.5.0-beta.1", false, true]], /its page is already public.* Do not make a second page/],
      ["a public page and a hidden one", "v1.5.0", [["v1.5.0", true, false], ["v1.5.0", false, false]], /its page is already public.* Do not make a second page/],
      ["a hidden page and a public one", "v1.5.0", [["v1.5.0", false, false], ["v1.5.0", true, false]], /its page is already public.* Do not make a second page/],
      ["two hidden pages", "v1.5.0", [["v1.5.0", true, false], ["v1.5.0", true, false]], /it has more than one hidden page/],
      ["two hidden pre-releases", "v1.5.0-beta.1", [["v1.5.0-beta.1", true, true], ["v1.5.0-beta.1", true, true]], /it has more than one hidden page/],
      ["a beta's page that is no pre-release", "v1.5.0-beta.1", [["v1.5.0-beta.1", true, false]], /a beta's page has to be a pre-release/],
    ])("%s: it stops, says so and changes nothing", (_, tag, pages, words) => {
      const { status, said, asked } = attach(file, tag, [...OTHERS, ...pages]);
      expect(status, said).toBe(1);
      expect(asked).toEqual([QUESTION]);
      const errors = said.split("\n").filter(Boolean);
      expect(errors).toHaveLength(1);
      expect(errors[0]).toMatch(new RegExp(`^::error::${tag}: .* Nothing was changed\\.$`));
      expect(errors[0]).toMatch(words);
      // Only a tag without a page is ever told to make one.
      expect(/Make the hidden/.test(said)).toBe(pages.length === 0);
    });

    it("an error of GitHub is shown as it is, and is never a reason to make a page", () => {
      const { status, said, errors, asked } = attach(file, "v1.5.0", "gh: Resource not accessible by integration (HTTP 403)\n");
      expect(status).toBe(1);
      expect(asked).toEqual([QUESTION]);
      expect(errors).toContain("gh: Resource not accessible by integration (HTTP 403)");
      expect(said).toMatch(/^::error::v1\.5\.0: GitHub did not say which pages there are.* This is no reason to make a page.* Nothing was changed\.$/m);
      expect(said).not.toMatch(/Make the hidden/);
    });
  });

  it("no workflow has a command that makes, publishes, changes or deletes a page", () => {
    for (const name of workflows) {
      // Whole lines of comment are out, and a command written over several lines is one.
      const commands = read(`workflows/${name}`).split("\n").filter((line) => !/^\s*#/.test(line)).join("\n").replace(/\\\n\s*/g, " ");
      // `gh release new` is another name of `create`, so the few that may be there are named, not those that may not.
      const asked = [...commands.matchAll(/\bgh\b[^\n|;&]*?\srelease\s+["']?([\w-]+)/g)].map((found) => found[1]);
      const release = name === "desktop-mac.yml" || name === "desktop-windows.yml";
      expect(asked.filter((word) => !["view", "list", "download"].includes(word)), name).toEqual(release ? ["upload"] : []);
      for (const [call] of commands.matchAll(/\bgh\b[^\n|;&]*?\sapi\s[^\n]*/g)) {
        const methods = [...call.matchAll(/\s(?:-X|--method)[\s=]*["']?(\w+)/g)].map((found) => found[1]);
        // With a field or a body, `gh api` writes (POST) unless it is told to read.
        if (/releases|\s(?:-f|-F|--field|--raw-field|--input)\b/.test(call)) expect(methods, `${name}: ${call}`).not.toEqual([]);
        expect(methods.filter((method) => method !== "GET"), `${name}: ${call}`).toEqual([]);
      }
      expect(commands, name).not.toMatch(/make_latest|action-gh-release|release-action|(?:create|upload)-release|(?:create|update|delete)Release|tagName|releaseId|uploads\.github\.com|api\.github\.com[^\n]*releases/);
    }
  });

  it("only the two jobs that attach the files may write to the repository, and they run nothing of it", () => {
    for (const name of workflows) {
      const workflow = read(`workflows/${name}`);
      // Said at the top of every workflow: without it a job gets what the repository's settings give.
      expect(workflow, name).toMatch(/^permissions:\n(?: {2}.*\n)*? {2}contents: read$/m);
      const at = workflow.indexOf("\n  release:\n");
      const release = name === "desktop-mac.yml" || name === "desktop-windows.yml" ? (workflow.slice(at + 1).match(/^ {2}release:\n(?: {4}.*\n|\n)*/)?.[0] ?? "") : "";
      expect((at < 0 ? workflow : workflow.replace(release, "")), name).not.toMatch(/contents["']?:\s*["']?write|write-all/);
      if (!release) continue;
      expect(release.match(/^ {4}permissions:\n {6}contents: write\n(?! {6})/gm), name).toHaveLength(1);
      expect(release, name).toContain("    if: startsWith(github.ref, 'refs/tags/v')\n");
      expect([...release.matchAll(/uses: ([\w./-]+)@/g)].map((found) => found[1]), name).toEqual(["actions/download-artifact"]);
      expect(release.match(/^ +run: /gm), name).toHaveLength(1);
    }
  });

  describe("desktop/RELEASE.md", () => {
    const doc = readFileSync(join(root, "desktop/RELEASE.md"), "utf8");
    const part = (from: string, to: string) => doc.slice(doc.indexOf(`## ${from}`), doc.indexOf(`## ${to}`));
    const page = part("The release page", "Releasing the Mac build");
    /** The page's numbered steps; each error of the jobs above names the one it means. */
    const step = (number: number) => page.slice(page.indexOf(`\n${number}. **`), number < 6 ? page.indexOf(`\n${number + 1}. **`) : undefined);
    const PUBLIC = 'gh release edit "v$v" --draft=false --prerelease=false --latest --tag "v$v" --verify-tag';
    const PUBLIC_BETA = 'gh release edit "v$v" --draft=false --prerelease --latest=false --tag "v$v" --verify-tag';
    const SHORT = ["EchoLedger-Mac-AppleSilicon.dmg", "EchoLedger-Mac-Intel.dmg", "EchoLedger-Windows-Setup.exe", "EchoLedger-Android.apk"];

    it.each([["Releasing the Mac build", "Release day"], ["Release day", "Privacy checklist"]])("%s: the hidden page first, then the tag", (from, to) => {
      const steps = part(from, to);
      const made = steps.indexOf("gh release create ");
      expect(made).toBeGreaterThan(0);
      expect(steps.indexOf("git tag ")).toBeGreaterThan(made);
      expect(steps.indexOf("git push origin ")).toBeGreaterThan(made);
    });

    it("every command that makes a page makes a hidden one and asks nothing (one answer would be \"Publish release\")", () => {
      const made = [...doc.matchAll(/gh release create [^`\n]*/g)].map(([command]) => command);
      expect(made).toHaveLength(3);
      for (const command of made) expect(command).toMatch(/^gh release create ("v\$v"|v1\.8\.1) --draft --latest=false --title "EchoLedger (\$v|1\.8\.1)" --notes ""$/);
      expect(doc).not.toMatch(/gh release new/);
      expect(step(1)).toContain("add `--prerelease` to that command");
      expect(step(1)).toContain('`gh release edit "v$v" --prerelease`');
    });

    it("the page goes public only with its eight files, then the four links are looked at, and the way back is there", () => {
      for (const file of ["EchoLedger_${v}_aarch64.dmg", "EchoLedger_${v}_x64.dmg", "EchoLedger_${v}_x64-setup.exe", ...SHORT, "SHA256SUMS.txt"]) expect(step(3), file).toContain(file);
      expect(step(4)).toContain(`   ${PUBLIC}\n`);
      for (const file of [...SHORT, "releases/latest/download/$file"]) expect(step(5), file).toContain(file);
      expect(step(6)).toContain('   gh release edit "v$old" --latest\n   gh release edit "v$v" --draft\n');
      // The jobs bring back only their own three; the other five would stay the old ones, under names that are all there.
      expect(step(6)).toContain('`gh release upload "v$v" <files> --clobber`');
    });

    it("a page is made public in one place only, a beta's as a pre-release and never as the latest", () => {
      expect(step(4)).toContain(`\`${PUBLIC_BETA}\``);
      expect([...doc.matchAll(/gh release edit [^`\n]*--draft=false[^`\n]*/g)].map(([command]) => command)).toEqual([PUBLIC, PUBLIC_BETA]);
    });

    it("the list of what is missing names exactly the files that are not there", () => {
      const script = step(3).slice(step(3).indexOf("```bash\n") + 8, step(3).lastIndexOf("```"));
      const dir = scratch("missing-");
      const run = (there: string[]) => {
        writeFileSync(join(dir, "gh"), `#!/bin/sh\nprintf '%s\\n' ${there.map((name) => `'${name}'`).join(" ")}\n`);
        chmodSync(join(dir, "gh"), 0o755);
        return bash(["-c", script], { encoding: "utf8", env: { PATH: `${dir}:${process.env.PATH}`, v: "1.9.0" } }).stdout.split("\n").filter(Boolean);
      };
      const all = ["EchoLedger_1.9.0_aarch64.dmg", "EchoLedger_1.9.0_x64.dmg", "EchoLedger_1.9.0_x64-setup.exe", ...SHORT, "SHA256SUMS.txt"];
      expect(run(all)).toEqual([]);
      expect(run(["EchoLedger_1.8.0_x64.dmg", ...all.slice(2, 7), "SHA256SUMS.txt.old"])).toEqual([all[0], all[1], all[7]].map((name) => `MISSING: ${name}`));
      expect(run([])).toEqual(all.map((name) => `MISSING: ${name}`));
    });
  });
});
