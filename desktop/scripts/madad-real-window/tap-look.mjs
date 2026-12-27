// Makes tap-mac.swift into a small program of its own, TapLook: a Mac gives the computer's sound only to one with a name and a
// signature. It keeps no sound, it only counts.
import { execFileSync } from "node:child_process";
import { mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { allow } from "./permissions-mac.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const run = (file, args, more = {}) => execFileSync(file, args, { encoding: "utf8", stdio: ["pipe", "pipe", "pipe"], ...more }).trim();
const IDENTIFIER = "com.echoledger.taplook";

/** `allowed`: its two permissions are written as a person's yes leaves them, on a machine of GitHub's only. */
export function makeTapLook(out, { allowed }) {
  const app = join(out, "TapLook.app");
  const program = join(app, "Contents", "MacOS", "TapLook");
  mkdirSync(dirname(program), { recursive: true });
  run("swiftc", ["-O", join(here, "tap-mac.swift"), "-o", program]);
  writeFileSync(join(app, "Contents", "Info.plist"), `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict><key>CFBundleIdentifier</key><string>${IDENTIFIER}</string><key>CFBundleName</key><string>TapLook</string>
<key>CFBundleExecutable</key><string>TapLook</string><key>CFBundlePackageType</key><string>APPL</string><key>LSUIElement</key><true/>
<key>NSMicrophoneUsageDescription</key><string>A test counts whether sound arrives. Nothing is kept.</string>
<key>NSAudioCaptureUsageDescription</key><string>A test counts whether the computer's sound arrives. Nothing is kept.</string></dict></plist>`);
  run("codesign", ["-f", "-s", "-", "-i", IDENTIFIER, app]);
  if (allowed) {
    const requirement = run("sh", ["-c", 'codesign -d -r- "$1" 2>&1', "sh", app]).match(/designated => (.*)/)?.[1];
    const blob = join(out, "requirement.bin");
    run("csreq", ["-r-", "-b", blob], { input: requirement });
    allow(IDENTIFIER, readFileSync(blob).toString("hex"));
  }
  return { app, program };
}
