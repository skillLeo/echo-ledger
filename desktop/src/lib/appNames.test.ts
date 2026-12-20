// The names people know apps by: the same table as the core's (src-tauri/src/detect/names.rs), and never a bundle id or a
// file name for an app the table doesn't know (CA-A6).
import { describe, expect, it } from "vitest";
import namesRs from "../../src-tauri/src/detect/names.rs?raw";
import { KNOWN_APPS, appName, knownAppName } from "./appNames";
import { processName } from "./format";

/** `app("com.google.chrome", "Google Chrome", None)` lines of names.rs. */
function rustTable(): [string, string][] {
  const start = namesRs.indexOf("pub const KNOWN_APPS");
  const body = namesRs.slice(start, namesRs.indexOf("];", start));
  return [...body.matchAll(/app\("([^"]+)", "([^"]+)"/g)].map((m) => [m[1], m[2]]);
}

describe("app names", () => {
  it("are the core's table, in the same order", () => {
    expect(rustTable().length).toBeGreaterThan(30);
    expect(KNOWN_APPS.map(([id, name]) => [id, name])).toEqual(rustTable());
  });

  it("name known apps as people know them", () => {
    for (const [identity, name] of [
      ["com.google.Chrome", "Google Chrome"], ["com.google.Chrome.helper.Renderer", "Google Chrome"], ["chrome.exe", "Google Chrome"],
      ["C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe", "Google Chrome"], ["com.apple.Safari", "Safari"], ["MSEDGE.EXE", "Microsoft Edge"],
      ["company.thebrowser.Browser", "Arc"], ["com.brave.Browser", "Brave"], ["net.whatsapp.WhatsApp", "WhatsApp"], ["us.zoom.xos", "Zoom"],
      ["ms-teams.exe", "Microsoft Teams"], ["com.tinyspeck.slackmacgap", "Slack"],
    ]) {
      expect(appName(identity), identity).toBe(name);
    }
    expect(knownAppName("com.google.chromecast")).toBeNull();
    expect(knownAppName("notzoom.exe")).toBeNull();
  });

  it("make an unknown identity readable, never a bundle id or a file name", () => {
    expect(appName("Softphone.exe")).toBe("Softphone");
    expect(appName("com.acme.SoftPhone")).toBe("SoftPhone");
    expect(appName("com.acme.softphone.mac")).toBe("Softphone");
    expect(appName("com.example.my-app")).toBe("My app");
    expect(appName("")).toBe("");
    // What Settings and "Why a call wasn't recorded" show for a process.
    expect(processName("com.google.Chrome")).toBe("Google Chrome");
    expect(processName("chrome.exe")).toBe("Google Chrome");
    expect(processName("a protected process")).toBe("a protected process");
  });
});
