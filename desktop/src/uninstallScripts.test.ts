// The measuring of the published Windows app's uninstaller: only on GitHub's machines, without a build and without a secret.
import { readFileSync } from "node:fs";
import { join, resolve } from "node:path";
import { describe, expect, it } from "vitest";

const root = resolve(__dirname, "../..");
const read = (path: string) => readFileSync(join(root, path), "utf8");
const trial = read("desktop/scripts/uninstall-trial-windows.ps1");
const workflow = read(".github/workflows/desktop-uninstall-trial.yml");

describe("the uninstall trial of the published Windows app", () => {
  it("refuses to run anywhere but on GitHub's machines, before it touches anything of EchoLedger's", () => {
    const refused = trial.indexOf("runs on GitHub's runners only.");
    expect(refused).toBeGreaterThan(-1);
    expect(refused).toBeLessThan(trial.indexOf("com.echoledger.desktop"));
    expect(refused).toBeLessThan(trial.indexOf("Start-Process"));
  });

  it("starts only by hand or on its own branches, and is given no secret", () => {
    const on = workflow.slice(workflow.indexOf("\non:"), workflow.indexOf("\npermissions:"));
    expect(on.trim()).toBe("on:\n  workflow_dispatch:\n  push:\n    branches: ['ci/uninstall-*']");
    expect(workflow).not.toMatch(/secrets\.|github\.token/);
  });

  it("measures every case that the script knows, on Windows 11 on Arm", () => {
    const known = trial.match(/ValidateSet\(([^)]+)\)\]\[string\]\$Case/)![1].split(", ").map((name) => name.replaceAll("'", ""));
    const run = workflow.match(/runner: \[windows-11-arm\]\n +case: \[([^\]]+)\]/)![1].split(", ");
    expect(run).toEqual(known);
  });
});
