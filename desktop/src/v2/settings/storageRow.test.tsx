// Storage as its own row in Settings (like "Storage and data"): right after Privacy & data, with the drive icon and a
// live line under its name (what is used, of how much, and how long recordings are kept; amber from warning, red when
// full; the size alone from an older server), found by "storage", "space" and their Urdu, and Privacy & data no longer
// about what is kept.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeSettings, makeStatus } from "../../test/fixtures";
import { makeSpace } from "../../test/storageFixtures";
import { GB, storageChanged } from "../../lib/storage";
import { fileSize } from "../../lib/format";
import { searchSettings } from "../../lib/settingsIndex";
import { SettingsPanel } from "../shell/PlacePanels";
import { SettingsV2 } from "./SettingsV2";
import { GOAL_GROUPS, entryOf, groupOf } from "./groups";
import * as Icons from "../components/icons";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import ur from "../../i18n/ur.json";
import { RENAMED } from "../../i18n/names";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const everything = () => true;
const flush = () => act(flushAsync);
const info = (over: Partial<{ recordings_bytes: number; retention_days: number }> = {}) =>
  ({ recordings_bytes: 812_000_000, recordings_count: 42, disk_free_bytes: null, disk_total_bytes: null, retention_days: 30, ...over });

beforeEach(() => {
  resetTauriMock();
  respond("get_settings", makeSettings());
  respond("app_status", makeStatus());
  respond("storage_info", info());
});
afterEach(() => {
  cleanup();
  resetLanguageForTests();
});

describe("Storage is a group of its own", () => {
  it("right after Privacy & data, with the drive icon, opening the Storage page; Privacy & data holds privacy and the app lock", () => {
    const titles = GOAL_GROUPS.map((g) => g.title);
    expect(titles.indexOf("Storage")).toBe(titles.indexOf("Privacy & data") + 1);
    const storage = GOAL_GROUPS.find((g) => g.title === "Storage")!;
    expect(storage.icon).toBe(Icons.StorageIcon);
    expect(storage.ids).toEqual(["storage"]);
    expect(entryOf(storage)).toBe("storage");
    expect(groupOf("storage")?.title).toBe("Storage");
    expect(groupOf("storage#storage.retention")?.title).toBe("Storage");
    const privacy = GOAL_GROUPS.find((g) => g.title === "Privacy & data")!;
    expect(privacy.ids).toEqual(["privacy", "lock"]);
    expect(privacy.description).not.toMatch(/kept|how long|storage/i);
    expect(privacy.description).toMatch(/app lock/);
  });

  it("the sweep opens every group the panel lists, Storage too, by the names the launch gives them", () => {
    const sweep = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "gallery", "sweep.mjs"), "utf8");
    const listed = /const GROUPS = \[([^\]]+)\]/.exec(sweep)?.[1];
    expect(listed).toBeTruthy();
    const groups = [...listed!.matchAll(/"([^"]+)"/g)].map((m) => m[1]);
    // Labels is offered only with labels_v2, which the launch's pictures leave off.
    const atLaunch = GOAL_GROUPS.filter((g) => g.title !== "Labels");
    expect(groups).toEqual(atLaunch.map((g) => RENAMED[g.title] ?? g.title));
  });

  it("the panel lists it right after Privacy & data, and its row opens the Storage page", async () => {
    respond("storage_space", makeSpace({ level: "ok" }));
    const onOpen = vi.fn();
    render(<SettingsPanel current={null} onOpen={onOpen} available={everything} />);
    await flush();
    const names = screen.getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent);
    expect(names[names.indexOf("Privacy & data") + 1]).toBe("Storage");
    const row = screen.getByRole("button", { name: "Storage" });
    expect(row.querySelector(".el-icon")).not.toBeNull();
    fireEvent.click(row);
    expect(onOpen).toHaveBeenLastCalledWith("storage");
  });
});

describe("the Storage row's live line", () => {
  const line = async (space: ReturnType<typeof makeSpace> | null, retention = 30, name = "Storage") => {
    respond("storage_space", space);
    respond("storage_info", info({ retention_days: retention }));
    render(<SettingsPanel current={null} onOpen={() => undefined} available={everything} />);
    await flush();
    const row = screen.getByRole("button", { name });
    const sub = row.querySelector(".el-nav-item__sub");
    expect(sub, "the row has a line under its name").not.toBeNull();
    expect(row).toHaveAccessibleDescription(sub!.textContent!);
    return sub as HTMLElement;
  };

  it("normal: what is used of how much, and how long recordings are kept, untinted", async () => {
    const sub = await line(makeSpace({ level: "ok", used_bytes: Math.round(1.2 * GB), total_bytes: 10 * GB }));
    expect(sub).toHaveTextContent("1.2 GB of 10 GB used · kept 30 days");
    expect(sub.className).not.toMatch(/--warn|--full/);
  });

  it("warning and urgent: the warning colour; full: the danger colour", async () => {
    expect((await line(makeSpace({ level: "warning" }))).className).toMatch(/el-storage-value--warn/);
    cleanup();
    expect((await line(makeSpace({ level: "urgent", used_bytes: Math.round(1.9 * GB) }))).className).toMatch(/el-storage-value--warn/);
    cleanup();
    const full = await line(makeSpace({ level: "full", used_bytes: 2 * GB }));
    expect(full).toHaveTextContent("2 GB of 2 GB used · kept 30 days");
    expect(full.className).toMatch(/el-storage-value--full/);
    expect(screen.getByRole("button", { name: "Storage" }).querySelector(".el-icon")?.className ?? "").not.toMatch(/warn|full|danger/);
  });

  it("Unlimited: what is used only; a plan that keeps recordings until they're deleted says so", async () => {
    const space = makeSpace({ total_bytes: null, percent: null, level: "ok", used_bytes: Math.round(1.2 * GB), plan: { key: "business", name: "Business", storage_bytes: null } });
    expect(await line(space)).toHaveTextContent(/^1\.2 GB used · kept 30 days$/);
    cleanup();
    expect(await line(space, 0)).toHaveTextContent(/^1\.2 GB used · kept forever$/);
  });

  it("the person's own Keep recordings for (storage's retention_days, 2.0.0-ao), not the plan's days", async () => {
    // The plan keeps 30 days (GET /api/storage); the person chose 14.
    expect(await line(makeSpace({ level: "ok", retention_days: 14 }), 30)).toHaveTextContent(/· kept 14 days$/);
    cleanup();
    // null: nothing is deleted.
    expect(await line(makeSpace({ level: "ok", retention_days: null }), 30)).toHaveTextContent(/· kept forever$/);
    cleanup();
    // No field (an older server): GET /api/storage's days, as before.
    const older = makeSpace({ level: "ok" });
    delete (older as { retention_days?: unknown }).retention_days;
    expect(await line(older, 90)).toHaveTextContent(/· kept 90 days$/);
  });

  it("follows a change to Keep recordings for: the storage is read again", async () => {
    const sub = await line(makeSpace({ level: "ok", retention_days: 30 }));
    expect(sub).toHaveTextContent(/kept 30 days$/);
    respond("storage_space", makeSpace({ level: "ok", retention_days: 7 }));
    await act(() => storageChanged());
    await flush();
    expect(sub).toHaveTextContent(/kept 7 days$/);
  });

  it("an older server (no storage to say): today's size of the recordings", async () => {
    const sub = await line(null);
    expect(sub).toHaveTextContent(new RegExp(`^${fileSize(812_000_000).replace(".", "\\.")}$`));
    expect(sub.className).not.toMatch(/--warn|--full/);
  });

  it("follows the core's status: full now, red now", async () => {
    const { emitEvent } = await import("../../test/tauri");
    const sub = await line(makeSpace({ level: "ok" }));
    await act(() => emitEvent("app:status", makeStatus({ storage: makeSpace({ level: "full", used_bytes: 2 * GB }) })));
    expect(sub.className).toMatch(/el-storage-value--full/);
  });

  it("in Urdu: the line in Urdu, the sizes as values", async () => {
    await setLanguage("ur", { root: false });
    const sub = await line(makeSpace({ level: "ok", used_bytes: Math.round(1.2 * GB), total_bytes: 10 * GB }), 30, "اسٹوریج");
    expect(sub.textContent).toContain("1.2 GB");
    expect(sub.textContent!.replace(/[\u2066-\u2069]/g, "")).toContain("30 دن رکھی جاتی ہیں");
    cleanup();
    const forever = await line(makeSpace({ level: "ok", retention_days: null }), 30, "اسٹوریج");
    expect(forever.textContent).toContain("ہمیشہ رکھی جاتی ہیں");
    expect(sub).toHaveAttribute("dir", "rtl");
    expect(sub.textContent).not.toMatch(/used|kept|days/);
  });

  it("the row shows only its name as words of its own: the line is drawn from a hidden-to-readers copy, so the name holds all the row's text (WCAG 2.5.3)", async () => {
    const sub = await line(makeSpace({ level: "warning", used_bytes: Math.round(1.6 * GB) }));
    const row = screen.getByRole("button", { name: "Storage" });
    // What readers hear as the description is out of sight; what is seen is a copy readers skip.
    expect(sub).toHaveClass("el-visually-hidden");
    const drawn = row.querySelector<HTMLElement>(".el-nav-item__line")!;
    expect(drawn, "the row draws its line").not.toBeNull();
    expect(drawn).toHaveAttribute("aria-hidden", "true");
    expect(drawn.dataset.line).toBe(sub.textContent);
    expect(drawn.textContent, "drawn by the stylesheet, not words in the page").toBe("");
    expect(drawn).toHaveAttribute("dir", sub.getAttribute("dir")!);
    expect(drawn).toHaveClass("el-caption", "el-storage-value--warn");
    // The row's own words on screen (neither the hidden description nor what readers skip): just its name.
    const onScreen = (node: Node): string => node.nodeType === Node.TEXT_NODE ? node.textContent ?? ""
      : node instanceof HTMLElement && (node.classList.contains("el-visually-hidden") || node.getAttribute("aria-hidden") === "true") ? ""
        : [...node.childNodes].map(onScreen).join("");
    expect(onScreen(row).trim()).toBe("Storage");
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    expect(css).toMatch(/\.el-nav-item__line::before \{ content: attr\(data-line\); \}/);
    expect(css).toMatch(/\.el-nav-item__sub, \.el-nav-item__line \{ font-weight: var\(--el-text-body-weight\); overflow-wrap: anywhere; \}/);
  });

  it("the one-level Settings home says the same line as the Storage row's value", async () => {
    respond("storage_space", makeSpace({ level: "full", used_bytes: 2 * GB }));
    respond("entitlements", null);
    render(<SettingsV2 available={everything} renderPage={() => null} />);
    await flush();
    const group = screen.getByRole("region", { name: "Storage" });
    expect(group).toHaveTextContent("2 GB of 2 GB used · kept 30 days");
    expect(screen.getByRole("region", { name: "Privacy & data" })).not.toHaveTextContent(/Storage/);
  });
});

describe("Settings' search finds the Storage page", () => {
  it.each(["storage", "space", "اسٹوریج", "جگہ"])("by %s", (words) => {
    expect(searchSettings(words, everything).settings[0]?.entry.id).toBe("storage");
  });

  it("the panel's search opens it", () => {
    const onOpen = vi.fn();
    render(<SettingsPanel current={null} onOpen={onOpen} available={everything} />);
    fireEvent.change(screen.getByRole("searchbox", { name: "Search settings" }), { target: { value: "space" } });
    fireEvent.click(screen.getAllByRole("button", { name: "Storage" })[0]);
    expect(onOpen).toHaveBeenLastCalledWith("storage");
  });
});

describe("its words in Urdu", () => {
  it("the group, its description and Privacy & data's new one", () => {
    for (const g of GOAL_GROUPS.filter((x) => x.title === "Storage" || x.title === "Privacy & data")) {
      expect(ur).toHaveProperty([g.title]);
      expect(ur).toHaveProperty([g.description]);
    }
  });
});
