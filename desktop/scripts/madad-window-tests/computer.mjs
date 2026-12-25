// Which computer this is, in the words of the table. The window has to work on four: Windows 10, Windows 11, a Mac with an
// Apple chip and a Mac with an Intel chip. A relative of one of them (a Windows Server) is never called by its name.
import { execFileSync } from "node:child_process";
import os from "node:os";

const ask = (command, ...args) => execFileSync(command, args, { encoding: "utf8", maxBuffer: 32 * 1024 * 1024 });

export async function computer() {
  if (process.platform === "darwin") {
    // A program for Intel chips also runs on an Apple one: the system says which chip it is.
    const isApple = ask("sysctl", "-n", "machdep.cpu.brand_string").startsWith("Apple");
    const version = ask("sw_vers", "-productVersion").trim();
    const name = `Mac with an ${isApple ? "Apple" : "Intel"} chip, macOS ${version}`;
    return { name, short: name, note: "" };
  }
  if (process.platform === "win32") {
    const name = `${os.version()} (build ${os.release().split(".").at(-1)}), ${os.arch()}`;
    const note = os.version().includes("Server") ? "a server's Windows: a relative of Windows 10 and 11, neither of them" : os.arch() === "arm64" ? "an Arm chip: most computers with Windows 11 have another one" : "";
    return { name, short: os.version(), note };
  }
  return { name: `${os.type()} ${os.release()}`, short: os.type(), note: "none of the four computers: it only shows that the tests work" };
}

/** MB of the browser's page processes. Only this test's browser may run then. */
export function processMb() {
  if (process.platform === "win32") return NaN;
  // Playwright's own WebKit, never another program's: a Mac's Safari and the apps on it have the same process names.
  const rows = ask("ps", "-axo", "rss=,command=").split("\n").filter((row) => /ms-playwright.*webkit/i.test(row) && /WebContent|WebProcess/.test(row));
  return rows.reduce((sum, row) => sum + Number(row.trim().split(/\s+/)[0]), 0) / 1024;
}
