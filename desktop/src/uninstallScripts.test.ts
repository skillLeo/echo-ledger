// EchoLedger's Windows setup and uninstaller close the running app themselves, also on Windows 11 on Arm (MX-96), and the
// trial that measures it: only on GitHub's machines, without a build and without a secret.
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

  it("only looks at the released setup, and demands of this branch's setup that it does its work", () => {
    expect(trial).toContain("if ($Repaired -and -not $ok) { throw $words }");
    expect(workflow).toContain("        setup: [released, repaired]\n");
    // The repaired one is Tauri's own setup around the released program, with the hooks of the checked out branch.
    expect(workflow).toMatch(/7z x -y "-o\$release" setups\/released\.exe echoledger-desktop\.exe/);
    expect(workflow).toContain("npx tauri bundle --target x86_64-pc-windows-msvc --bundles nsis --ci --config ../version.json");
    expect(workflow).not.toMatch(/cargo (build|test)|tauri build|tauri-action@/);
  });
});

describe("the Windows setup and uninstaller while EchoLedger runs", () => {
  const close = read("desktop/src-tauri/windows/close-first.nsh");
  const code = close.replace(/;.*$/gm, "");

  it("close it before Tauri looks who holds the program, in EchoLedger's setup and in the test app's", () => {
    for (const hook of ["NSIS_HOOK_PREINSTALL", "NSIS_HOOK_PREUNINSTALL"]) {
      expect(close).toContain(`!macro ${hook}\n  !insertmacro CLOSE_FIRST_IN_SECTION\n!macroend\n`);
    }
    expect(JSON.parse(read("desktop/src-tauri/tauri.windows.conf.json")).bundle.windows.nsis.installerHooks).toBe("./windows/hooks.nsh");
    expect(read("desktop/src-tauri/windows/hooks.nsh")).toContain('\n!include "${__FILEDIR__}\\close-first.nsh"\n');
    expect(JSON.parse(read("desktop/src-tauri/tauri.test.conf.json")).bundle.windows.nsis.installerHooks).toBe("./windows/close-first.nsh");
  });

  it("close it at the first Next of the setup too: the next page starts the uninstaller that is there, and that one gives up", () => {
    expect(code).toMatch(/\n!define MUI_PAGE_CUSTOMFUNCTION_LEAVE CloseFirst\nFunction CloseFirst\n/);
    const first = code.slice(code.indexOf("\nFunction CloseFirst"), code.indexOf("\nFunctionEnd"));
    expect(first).toMatch(/StrCpy \$R5 0\n +!insertmacro CLOSE_FIRST "\$INSTDIR\\\$R3"\n +\$\{If\} \$R5 = 2\n +Abort/);
  });

  it("never close what is Windows' own, a service or its compiler of x64 programs, and never end anything by force themselves", () => {
    // Restart Manager closes what its session was given: that session is given processes that are no service, and no file.
    const [, given] = code.split("!insertmacro RestartManager_StartSession $R9");
    expect(given).toMatch(/\$\{If\} \$1 <> \$\{RmService\}\n +\$\{AndIf\} \$1 <> \$\{RmCritical\}\n +System::Call 'RSTRTMGR::RmRegisterResources\(i R9, i 0, p 0, i 1, p r0, i 0, p 0\) i \.r1'/);
    expect(given).not.toContain("RegisterFile");
    expect(code.match(/RmShutdown\([^,]+/g)).toEqual(["RmShutdown(i R9"]);
    expect(code).not.toMatch(/taskkill|TerminateProcess|KillProcess|ControlService|net stop/i);
  });

  it("ask the person first when there is a window, and stop when they say no", () => {
    const asked = code.indexOf("$(appRunningOkKill)"), closes = code.indexOf("RmShutdown(");
    expect(asked).toBeLessThan(closes);
    expect(code.slice(0, asked)).toMatch(/\$\{If\} \$R5 = 0\n +StrCpy \$R5 1\n[^\n]*$/);
    expect(code.slice(asked, closes)).toMatch(/MessageBox MB_OKCANCEL \$0 IDCANCEL`\n +StrCpy \$R5 2\n[^]*\$\{If\} \$R5 <> 2\n/);
    // Only a silent or passive setup, as our updater's, closes it without a question, as Tauri's does.
    expect(code.match(/StrCpy \$R5 1/g)).toHaveLength(2);
    expect(code).toMatch(/\$\{If\} \$\{Silent\}\n +\$\{OrIf\} \$PassiveMode = 1\n +StrCpy \$R5 1\n/);
    expect(code).toMatch(/CLOSE_FIRST "\$INSTDIR\\\$\{MAINBINARYNAME\}\.exe"\n +\$\{If\} \$R5 = 2\n[^\n]*\$\(appRunning\)[^\n]*\n +Abort \$0\n/);
  });

  it("wait for the service to let go, and not for ever", () => {
    expect(code).toMatch(/!define LETS_GO_WITHIN \d{4,5}\n/);
    expect(code).toMatch(/\$\{OrIf\} \$R6 >= \$\{LETS_GO_WITHIN\}\n +\$\{Break\}/);
    expect(code).toMatch(/Sleep 250\n +IntOp \$R6 \$R6 \+ 250\n/);
  });
});

describe("EchoLedger Test beside EchoLedger on Windows", () => {
  const beside = read("desktop/scripts/side-by-side-windows.ps1").replaceAll("\r\n", "\n");

  it("starts the released uninstaller when nobody holds the program, the test app's own at once, and names who holds it", () => {
    expect(beside).toContain("$realRun.WaitForExit()\nWait-Free $realApp\nRemove-App $realApp\n");
    expect(beside.match(/\$testRun\.WaitForExit\(\)\nRemove-App \$testApp\n/g)).toHaveLength(2);
    expect(beside).toMatch(/is still installed 120 s after its uninstaller, held by: \$\(\(Holders \$App\.Exe\)/);
  });
});
