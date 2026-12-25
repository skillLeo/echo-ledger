// The long-recording soak scripts (desktop-soak.yml) sign the app in with a throwaway token, write its settings and data
// and change the computer's sound, permission and keychain setup: each refuses to run anywhere but a GitHub runner, and
// says so before it touches anything.
import { describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";

// As written (a Windows checkout has CRLF line ends).
const script = (name: string) => readFileSync(resolve(__dirname, "../scripts", name), "utf8").replace(/\r\n/g, "\n");

/** Where `pattern` first matches in `text`, or the end when it never does. */
const first = (text: string, pattern: RegExp) => {
  const at = text.search(pattern);
  return at < 0 ? text.length : at;
};

describe("the soak scripts run on a GitHub runner only", () => {
  it("soak-windows.ps1 throws first unless it is on a GitHub Actions runner with its temp folder", () => {
    const text = script("soak-windows.ps1");
    const guard = text.search(/if \(-not \$IsWindows -or \$env:GITHUB_ACTIONS -ne 'true' -or -not \$env:RUNNER_TEMP\) \{\s*throw /);
    expect(guard, "the guard is gone").toBeGreaterThan(0);
    // Right after the parameters: nothing is set, made, started or written before it.
    const body = text.slice(text.search(/^param\(/m));
    const afterParams = body.slice(body.search(/^\)$/m) + 1).trimStart();
    expect(afterParams.startsWith("#") || afterParams.startsWith("if (-not $IsWindows")).toBe(true);
    const firstCode = afterParams.split("\n").find((line) => line.trim() && !line.trim().startsWith("#"));
    expect(firstCode).toMatch(/^if \(-not \$IsWindows -or \$env:GITHUB_ACTIONS/);
    expect(guard).toBeLessThan(first(text, /New-Item|Add-Type|cmdkey|Set-ItemProperty|Start-Process|Remove-Item|Out-File|Set-Content/));
    // No fallback to a person's own temp folder.
    expect(text).not.toContain("GetTempPath()");
  });

  it("soak-mac.mjs exits first unless it is on a GitHub Actions macOS runner with its temp folder", () => {
    const text = script("soak-mac.mjs");
    const guard = text.search(/if \(process\.platform !== "darwin" \|\| process\.env\.GITHUB_ACTIONS !== "true" \|\| !process\.env\.RUNNER_TEMP\) \{[^}]*process\.exit\(2\);/);
    expect(guard, "the guard is gone").toBeGreaterThan(0);
    const code = text.replace(/^import .*$/gm, "");
    const guardInCode = code.search(/if \(process\.platform !== "darwin"/);
    expect(guardInCode).toBeLessThan(first(code, /\b(mkdirSync|writeFileSync|appendFileSync|copyFileSync|rmSync|execFileSync|spawnSync|spawn)\(/));
  });
});

describe("which app the soak scripts sign in", () => {
  // The name stands once in each script, as what is taken when nobody names another.
  it("is EchoLedger, unless another build is named", () => {
    const mac = script("soak-mac.mjs");
    expect(mac).toContain('const identifier = options.identifier ?? "com.echoledger.desktop";');
    const windows = script("soak-windows.ps1");
    expect(windows).toContain("[string]$Identifier = 'com.echoledger.desktop'");
    expect(windows).toContain('$target = "device-token.$Identifier"');
    expect(windows).toContain("$dataDir = Join-Path $env:APPDATA $Identifier");
    for (const text of [mac, windows]) {
      const code = text.split("\n").filter((line) => !/^\s*(#|\/\/)/.test(line)).join("\n");
      expect(code.match(/com\.echoledger\.desktop/g)).toHaveLength(1);
    }
    expect(readFileSync(resolve(__dirname, "../../.github/workflows/desktop-soak.yml"), "utf8")).not.toMatch(/identifier/i);
  });
});
