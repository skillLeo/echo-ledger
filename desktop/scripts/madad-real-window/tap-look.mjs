// Makes tap-mac.swift into a small program of its own, TapLook: a Mac gives the computer's sound only to one with a name and a
// signature. It keeps no sound, it only counts.
import { execFileSync } from "node:child_process";
import { closeSync, mkdirSync, openSync, readFileSync, readSync, writeFileSync } from "node:fs";
import { basename, dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { allow } from "./permissions-mac.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const run = (file, args, more = {}) => execFileSync(file, args, { encoding: "utf8", stdio: ["pipe", "pipe", "pipe"], ...more }).trim();

/** `allowed`: its two permissions are written as a person's yes leaves them, on a machine of GitHub's only. */
export function makeTapLook(out, { allowed, name = "TapLook" }) {
  const identifier = `com.echoledger.${name.toLowerCase()}`;
  const app = join(out, `${name}.app`);
  const program = join(app, "Contents", "MacOS", name);
  mkdirSync(dirname(program), { recursive: true });
  run("swiftc", ["-O", join(here, "tap-mac.swift"), "-o", program]);
  writeFileSync(join(app, "Contents", "Info.plist"), `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict><key>CFBundleIdentifier</key><string>${identifier}</string><key>CFBundleName</key><string>${name}</string>
<key>CFBundleExecutable</key><string>${name}</string><key>CFBundlePackageType</key><string>APPL</string><key>LSUIElement</key><true/>
<key>NSMicrophoneUsageDescription</key><string>A test counts whether sound arrives. Nothing is kept.</string>
<key>NSAudioCaptureUsageDescription</key><string>A test counts whether the computer's sound arrives. Nothing is kept.</string></dict></plist>`);
  run("codesign", ["-f", "-s", "-", "-i", identifier, app]);
  if (allowed) {
    const requirement = run("sh", ["-c", 'codesign -d -r- "$1" 2>&1', "sh", app]).match(/designated => (.*)/)?.[1];
    const blob = join(out, "requirement.bin");
    run("csreq", ["-r-", "-b", blob], { input: requirement });
    allow(identifier, readFileSync(blob).toString("hex"));
  }
  return { app, program };
}

const attempt = (file, args) => { try { return run(file, args); } catch { return ""; } };
/** How many questions of macOS about a permission stand on the screen. */
export const questions = () => Number(attempt("osascript", ["-e", 'tell application "System Events" to count windows of process "UserNotificationCenter"'])) || 0;
/** Presses yes in macOS's own question about a permission, as a person does. What it could press, when it found no yes. */
export const sayYes = () => attempt("osascript", ["-l", "JavaScript", "-e", `
  const env = (name) => $.NSProcessInfo.processInfo.environment.objectForKey(name).js;
  if (env("GITHUB_ACTIONS") !== "true" || env("RUNNER_ENVIRONMENT") !== "github-hosted") throw new Error("This answers a question of macOS: on a machine of GitHub's only.");
  const asks = Application("System Events").processes.whose({ name: "UserNotificationCenter" })[0];
  const inside = (of, deep) => { let all = []; try { all = of.uiElements(); } catch (gone) { return []; } return all.flatMap((one) => [one, ...(deep ? inside(one, deep - 1) : [])]); };
  const buttons = asks.windows().flatMap((window) => inside(window, 8)).filter((one) => { try { return one.role() === "AXButton"; } catch (gone) { return false; } });
  const yes = buttons.find((button) => ["Allow", "OK"].includes(button.name()));
  if (yes) yes.click();
  yes ? "pressed " + "yes" : "no yes among: " + buttons.map((button) => button.name()).join(", ");`]);

/** Where programs stand that do not go on, which windows are open, and what macOS's permission and sound services said: `<place>-*.txt`. Only on
 *  a machine of GitHub's: on a person's own Mac nobody reads that. */
export function whereItStands(place, pids, lines = 1_500) {
  if (process.env.GITHUB_ACTIONS !== "true") return;
  const attempt = (file, args) => { try { return run(file, args, { maxBuffer: 256 * 1024 * 1024, timeout: 60_000 }); } catch (error) { return `(${String(error.message).slice(0, 200)})`; } };
  for (const pid of pids) {
    attempt("sudo", ["-n", "sample", String(pid), "2", "-mayDie", "-file", `${place}-${pid}.txt`]);
    attempt("sudo", ["-n", "chmod", "a+r", `${place}-${pid}.txt`]);
  }
  writeFileSync(`${place}-windows.txt`, attempt("osascript", ["-e", 'tell application "System Events" to get {name, name of windows} of (every process whose (count of windows) > 0)']));
  const said = attempt("sudo", ["-n", "log", "show", "--last", "3m", "--style", "compact", "--predicate", '(process == "tccd" OR process == "coreaudiod") AND (eventMessage CONTAINS[c] "echoledger" OR eventMessage CONTAINS[c] "aggregate" OR eventMessage CONTAINS[c] "tap" OR eventMessage CONTAINS[c] "prompt" OR messageType == error)']);
  writeFileSync(`${place}-system.txt`, said.split("\n").slice(-lines).join("\n"));
}

/** Starts it as a person starts a program, and hears each line of JSON it says. Only so it has its own permissions: for one that a script
 *  starts itself, macOS looks at who started the script. `end` stops the hearing, and the program with this name. */
export function opened(app, args, said, hear) {
  writeFileSync(said, "");
  run("open", ["-n", "--stdout", said, "--stderr", `${said}.errors`, app, "--args", ...args]);
  const [file, piece] = [openSync(said, "r"), Buffer.alloc(1 << 20)];
  let [place, rest] = [0, Buffer.alloc(0)];
  const look = () => {
    for (let many; (many = readSync(file, piece, 0, piece.length, place)) > 0; place += many) {
      rest = Buffer.concat([rest, piece.subarray(0, many)]);
      for (let end; (end = rest.indexOf(10)) >= 0; rest = rest.subarray(end + 1)) {
        const line = rest.subarray(0, end).toString("utf8");
        try { hear(JSON.parse(line)); } catch (error) { console.log(`  ${basename(app)} said: ${line.slice(0, 200)} (${error.message})`); }
      }
    }
  };
  const looks = setInterval(look, 100);
  return { end: () => { clearInterval(looks); look(); closeSync(file); try { run("pkill", ["-9", "-x", basename(app, ".app")]); } catch { /* It had ended. */ } } };
}
