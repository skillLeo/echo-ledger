import { beforeEach, describe, expect, it, vi } from "vitest";
import { clampSidebar, initials, listKey, loadOpenGroups, loadSidebarWidth, paletteKeys, parsePreferences, saveOpenGroups, saveSidebarWidth, savedLine,
  SIDEBAR_DEFAULT, stepIndex } from "./shell";
import { libraryPlaces } from "./folders";
import { applyPreferences, changePreferences, DEFAULT_PREFERENCES, loadPreferences, PREFERENCES_EVENT, savePreferences, watchPreferences } from "./shell";
import { formatWhen } from "./format";
import { rowTime } from "../views/main/LibraryView";
import { workspacesOf } from "../views/main/TopBar";
import { makeStatus } from "../test/fixtures";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

/** The server's real answer, kept true by its ApiSamplesTest. */
const accountSample = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../../../docs/api-samples/account.json"), "utf8");

beforeEach(() => window.localStorage.clear());

describe("the sidebar's width and groups (v1.6, P4.1)", () => {
  it("keeps the width between 200 and 320 px, 240 by default", () => {
    expect(clampSidebar(150)).toBe(200);
    expect(clampSidebar(400)).toBe(320);
    expect(clampSidebar(251.6)).toBe(252);
    expect(clampSidebar(Number.NaN)).toBe(SIDEBAR_DEFAULT);
    expect(loadSidebarWidth()).toBe(240);
    saveSidebarWidth(999);
    expect(loadSidebarWidth()).toBe(320);
    window.localStorage.setItem("echoledger-sidebar-width", "not a number");
    expect(loadSidebarWidth()).toBe(240);
  });

  it("opens Projects and Shared at first and remembers what was folded", () => {
    expect([...loadOpenGroups()]).toEqual(["projects", "shared"]);
    saveOpenGroups(new Set(["library"]));
    expect([...loadOpenGroups()]).toEqual(["library"]);
    window.localStorage.setItem("echoledger-sidebar-open", JSON.stringify(["library", "nonsense", 3]));
    expect([...loadOpenGroups()]).toEqual(["library"]);
  });
});

describe("Preferences kept on this computer (v1.6, P4.5)", () => {
  it("reads the saved choices and falls back to the defaults for anything else", () => {
    expect(parsePreferences(null)).toEqual({ sidebarStyle: "light", density: "comfortable", clock: "12", compactRail: false });
    expect(parsePreferences('{"sidebarStyle":"grey","density":"compact","clock":"24"}')).toEqual({ sidebarStyle: "grey", density: "compact", clock: "24", compactRail: false });
    expect(parsePreferences('{"sidebarStyle":"purple","clock":12}')).toEqual({ sidebarStyle: "light", density: "comfortable", clock: "12", compactRail: false });
    expect(parsePreferences("{broken")).toEqual({ sidebarStyle: "light", density: "comfortable", clock: "12", compactRail: false });
  });

  it("the compact rail is off unless it was turned on; a change is saved and told to every part at once", () => {
    expect(parsePreferences('{"compactRail":true}').compactRail).toBe(true);
    expect(parsePreferences('{"compactRail":"yes"}').compactRail).toBe(false);
    localStorage.clear();
    const told = vi.fn();
    const listen = (e: Event) => told((e as CustomEvent).detail);
    window.addEventListener(PREFERENCES_EVENT, listen);
    try {
      savePreferences({ ...DEFAULT_PREFERENCES, clock: "24" });
      const next = changePreferences({ compactRail: true });
      expect(next).toEqual({ ...DEFAULT_PREFERENCES, clock: "24", compactRail: true });
      expect(loadPreferences()).toEqual(next);
      expect(told).toHaveBeenCalledWith(next);
    } finally {
      window.removeEventListener(PREFERENCES_EVENT, listen);
      localStorage.clear();
      applyPreferences(DEFAULT_PREFERENCES);
    }
  });
});

describe("Preferences changed in another window of the app", () => {
  it("this window applies them and tells its parts at once; any other key changes nothing", () => {
    const told = vi.fn();
    const listen = (e: Event) => told((e as CustomEvent).detail);
    window.addEventListener(PREFERENCES_EVENT, listen);
    try {
      applyPreferences(DEFAULT_PREFERENCES);
      watchPreferences();
      // The other window saved it: this one still has the look it was opened with.
      const compact = { ...DEFAULT_PREFERENCES, density: "compact" as const };
      window.localStorage.setItem("echoledger-preferences", JSON.stringify(compact));
      window.dispatchEvent(new StorageEvent("storage", { key: "unrelated", newValue: "x" }));
      expect(document.documentElement.dataset.density).toBe("comfortable");
      expect(told).not.toHaveBeenCalled();
      window.dispatchEvent(new StorageEvent("storage", { key: "echoledger-preferences", newValue: JSON.stringify(compact) }));
      expect(document.documentElement.dataset.density).toBe("compact");
      expect(told).toHaveBeenCalledTimes(1);
      expect(told).toHaveBeenCalledWith(compact);
      // Everything kept was cleared (key null): the defaults again.
      window.localStorage.clear();
      window.dispatchEvent(new StorageEvent("storage", { key: null }));
      expect(document.documentElement.dataset.density).toBe("comfortable");
    } finally {
      window.removeEventListener(PREFERENCES_EVENT, listen);
      applyPreferences(DEFAULT_PREFERENCES);
    }
  });

  it("every window watches them from its start, right after it applied its own", () => {
    const main = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../main.tsx"), "utf8");
    expect(main).toMatch(/\napplyPreferences\(loadPreferences\(\)\);\nwatchPreferences\(\);\n/);
  });
});

describe("12- or 24-hour times everywhere (Account → Preferences; MANUAL_QA 16-P13)", () => {
  it("shows every time as the preference says, and saving it applies it at once", () => {
    const now = new Date(2026, 10, 9, 18, 0);
    const at = new Date(2026, 10, 9, 14, 5).toISOString();
    try {
      expect(formatWhen(at, now)).toBe("Today · 2:05 PM");
      savePreferences({ ...DEFAULT_PREFERENCES, clock: "24" });
      expect(formatWhen(at, now)).toBe("Today · 14:05");
      expect(rowTime(new Date().toISOString())).toMatch(/^\d{2}:\d{2}$/);
      expect(document.documentElement.dataset.density).toBe("comfortable");
    } finally {
      applyPreferences(DEFAULT_PREFERENCES);
    }
    expect(formatWhen(at, now)).toBe("Today · 2:05 PM");
  });
});

describe("the list's keys (v1.6, P4.4)", () => {
  const key = (k: string, mods: Partial<KeyboardEvent> = {}) => listKey({ key: k, ctrlKey: false, metaKey: false, altKey: false, shiftKey: false, ...mods });
  it("reads J, K, Enter, X and Esc, never with a modifier", () => {
    expect(key("j")).toBe("next");
    expect(key("K")).toBe("previous");
    expect(key("Enter")).toBe("open");
    expect(key("x")).toBe("pick");
    expect(key("Escape")).toBe("close");
    expect(key("k", { ctrlKey: true })).toBeNull();
    expect(key("j", { shiftKey: true })).toBeNull();
    expect(key("a")).toBeNull();
  });

  it("moves one row, stays at the ends, and starts at the first or the last", () => {
    expect(stepIndex(-1, 3, 1)).toBe(0);
    expect(stepIndex(-1, 3, -1)).toBe(2);
    expect(stepIndex(0, 3, 1)).toBe(1);
    expect(stepIndex(2, 3, 1)).toBe(2);
    expect(stepIndex(0, 3, -1)).toBe(0);
    expect(stepIndex(0, 0, 1)).toBe(-1);
  });
});

describe("small words of the shell", () => {
  it("says when a setting was saved", () => {
    const now = 1_000_000_000;
    expect(savedLine(now, now)).toBe("Saved · just now");
    expect(savedLine(now - 30_000, now)).toBe("Saved · just now");
    expect(savedLine(now - 3 * 60_000, now)).toBe("Saved · 3 min ago");
    expect(savedLine(now - 2 * 3_600_000, now)).toBe("Saved · 2 h ago");
  });

  it("makes initials and names the palette's keys per computer", () => {
    expect(initials("Sara Ahmed")).toBe("SA");
    expect(initials("ayesha")).toBe("A");
    // D-251: the first and the last word (lib/personInitials.ts); no name gives none, and the avatar shows a person.
    expect(initials("Saif Ali Raza")).toBe("SR");
    expect(initials("  ")).toBe("");
    expect(initials(null)).toBe("");
    expect(paletteKeys("macos")).toBe("⌘K");
    expect(paletteKeys("windows")).toBe("Ctrl+K");
  });
});

describe("the Library's places (v1.6, P4.2)", () => {
  it("lists All, Waiting, Pinned and Failed uploads, then the smart folders, adding what only this computer knows", () => {
    const places = libraryPlaces({ views: { waiting: 1, pinned: 3, failed: 2 }, folders: { inbox: 4, whatsapp: 2, zoom: 0, shared: 0 } }, { total: 9, waiting: 2, failed: 1, pinned: 0 }, null);
    expect(places.map((p) => [p.label, p.count])).toEqual([
      ["All", 9], ["Waiting", 3], ["Pinned", 3], ["Failed uploads", 3], ["Inbox", 4], ["WhatsApp", 2], ["Shared with me", 0],
    ]);
    expect(places.find((p) => p.label === "Inbox")?.drop).toBe(true);
    expect(places.filter((p) => p.drop)).toHaveLength(1);
  });

  it("keeps the views on a server that counts no folders", () => {
    expect(libraryPlaces(null, { total: 0, waiting: 0, failed: 0, pinned: 0 }, null).map((p) => p.label)).toEqual(["All", "Waiting", "Pinned", "Failed uploads"]);
  });
});

describe("the workspace switcher (v1.6, P4.3)", () => {
  it("lists the workspaces of the server's real answer (docs/api-samples/account.json)", () => {
    const account = JSON.parse(accountSample);
    expect(workspacesOf(account, makeStatus())).toEqual([{ key: "1", name: "Personal", role: "owner", current: true }]);
    expect(account.super_admin).toBe(true);
  });

  const account = { name: "Sara", email: "s@example.test", email_verified: true, two_factor: false, google: false, created_at: null,
    workspace: { id: 2, name: "Acme team", role: "member" }, deletes_at: null };
  it("lists the server's workspaces with the current one ticked, else the one this computer works in", () => {
    const status = makeStatus();
    expect(workspacesOf({ ...account, workspaces: [{ id: 1, name: "Personal", role: "owner" }, { id: 2, name: "Acme team", role: "member" }] }, status)
      .map((w) => [w.name, w.current])).toEqual([["Personal", false], ["Acme team", true]]);
    expect(workspacesOf(account, status)).toEqual([{ key: "current", name: "Acme team", role: "member", current: true }]);
    expect(workspacesOf(null, makeStatus({ plan: { ...status.plan, workspace: null } }))[0].name).toBe("Personal");
  });
});

describe("the sidebar in a window too narrow for it", () => {
  it("shows the rail under 780 px (a half screen) unless opened there, and the choice otherwise", async () => {
    const { AUTO_RAIL_BELOW, sidebarFolded } = await import("./shell");
    expect(AUTO_RAIL_BELOW).toBe(780);
    expect(sidebarFolded(false, 430, false)).toBe(true);
    expect(sidebarFolded(false, 430, true)).toBe(false);
    // Half of a 1440 or 1512 pt screen: the rail, so the page keeps its width.
    expect(sidebarFolded(false, 720, false)).toBe(true);
    expect(sidebarFolded(false, 756, false)).toBe(true);
    expect(sidebarFolded(true, 860, false)).toBe(true);
    expect(sidebarFolded(false, 860, true)).toBe(false);
  });
});
