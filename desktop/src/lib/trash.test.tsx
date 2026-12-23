import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { readFileSync, readdirSync, statSync } from "node:fs";
import { join } from "node:path";
import { act, render, screen } from "@testing-library/react";
import { flushAsync, resetTauriMock, respond } from "../test/tauri";
import { TRASH_KEEP_HOURS_FALLBACK, hoursWords, resetTrashKeepHoursForTests, trashKeepHours } from "./trash";
import { BinPanel } from "../views/main/LibraryOrganise";
import { StoragePage } from "../views/main/SecuritySettings";
import { FSI, PDI, resetLanguageForTests, setLanguage } from "../i18n";
import { LibraryV2 } from "../v2/library/LibraryV2";
import { binHours, binSentence } from "../v2/library/model";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../test/tauri")).eventModule);

beforeEach(() => {
  resetTauriMock();
  resetTrashKeepHoursForTests();
});
afterEach(() => resetLanguageForTests());

const iso = (value: string | number) => `${FSI}${value}${PDI}`;

describe("how long Trash keeps a recording", () => {
  it("is the server's number from the core; the server's default, 168, while the core has no such command", async () => {
    expect(await trashKeepHours()).toBeNull();
    expect(hoursWords(null)).toBe("7 days");
    expect(TRASH_KEEP_HOURS_FALLBACK).toBe(168);
    respond("trash_keep_hours", 72);
    expect(await trashKeepHours()).toBe(72);
  });

  it("says whole days as days and the rest as hours, as the web's binWords(), with a singular", () => {
    expect([1, 24, 36, 48, 72, 168, 720].map(hoursWords)).toEqual(["1 hour", "1 day", "36 hours", "2 days", "3 days", "7 days", "30 days"]);
  });

  it("says them in Urdu with a singular", async () => {
    await act(() => setLanguage("ur", { root: false }));
    expect([1, 24, 36, 168].map(hoursWords)).toEqual([`${iso(1)} گھنٹہ`, `${iso(1)} دن`, `${iso(36)} گھنٹے`, `${iso(7)} دن`]);
    expect(hoursWords(null)).toBe(`${iso(7)} دن`);
  });

  it("ignores an answer that is not a whole number of hours", async () => {
    respond("trash_keep_hours", "two days");
    expect(await trashKeepHours()).toBeNull();
    resetTrashKeepHoursForTests();
    respond("trash_keep_hours", 0);
    expect(await trashKeepHours()).toBeNull();
  });

  it("v2 Trash takes the server's number before what the items show", () => {
    const items = [{ deleted_at: "2026-11-16T12:00:00Z", erase_at: "2026-11-18T12:00:00Z" }];
    expect(binHours(items, 72)).toBe(72);
    expect(binHours(items, null)).toBe(48);
    expect(binHours([], null)).toBe(168);
    expect(binSentence(72)).toBe("Deleted recordings stay here for 3 days, then their audio and transcripts are erased.");
  });
});

describe("the sentences keep their words; only the number is the server's", () => {
  it("classic Trash", async () => {
    respond("trash_keep_hours", 72);
    respond("bin_list", { data: [] });
    render(<BinPanel notify={vi.fn()} onClose={vi.fn()} />);
    await act(flushAsync);
    expect(screen.getByText("Deleted recordings stay here for 3 days, then their audio and transcripts are erased.")).toBeInTheDocument();
    expect(screen.getByText("Nothing deleted in the last 3 days.")).toBeInTheDocument();
  });

  it("classic Trash with an older core says the server's default, 7 days", async () => {
    respond("bin_list", { data: [] });
    render(<BinPanel notify={vi.fn()} onClose={vi.fn()} />);
    await act(flushAsync);
    expect(screen.getByText("Deleted recordings stay here for 7 days, then their audio and transcripts are erased.")).toBeInTheDocument();
  });

  it.each([[24, "1 day"], [168, "7 days"], [36, "36 hours"], [null, "7 days"]] as const)("classic Storage: Trash keeps the server's %s hours (%s), never a fixed 2 days", async (hours, time) => {
    respond("storage_info", { recordings_bytes: 10_000, recordings_count: 1, disk_free_bytes: null, disk_total_bytes: null, retention_days: 30 });
    if (hours !== null) respond("trash_keep_hours", hours);
    const { container } = render(<StoragePage limitBytes={null} />);
    await act(flushAsync);
    expect(screen.getByText(`Recordings are deleted after the time your plan keeps them, unless you keep them or their project does. Deleted recordings stay in Trash for ${time}.`)).toBeInTheDocument();
    expect(container.querySelector('[data-setting="storage.bin"]')).toHaveTextContent(time);
    expect(container).not.toHaveTextContent("2 days");
  });

  it("v2 Trash", async () => {
    respond("trash_keep_hours", 72);
    respond("library_list", []);
    respond("library_refresh", []);
    respond("bin_list", { data: [] });
    // Trash, from the sidebar's foot.
    render(<LibraryV2 scopeRequest={{ scope: { kind: "trash" }, seq: 1 }} />);
    await act(flushAsync);
    expect(screen.getByRole("region", { name: "Trash is empty" })).toHaveTextContent("Deleted recordings stay here for 3 days, then their audio and transcripts are erased.");
  });
});

describe("one name for deleted recordings", () => {
  // The owner's call (23 Dec): deleted recordings go to "Trash" everywhere, Urdu ردی, as on the web.
  const files = (dir: string): string[] =>
    readdirSync(dir).flatMap((name) => {
      const path = join(dir, name);
      if (statSync(path).isDirectory()) return files(path);
      return /\.(ts|tsx|json)$/.test(name) && !/\.test\.tsx?$/.test(name) ? [path] : [];
    });

  it("no screen or message says Recently deleted or the Bin", () => {
    const root = join(__dirname, "..");
    const old = files(root).filter((path) => /Recently deleted|\bthe Bin\b|"Bin"/.test(readFileSync(path, "utf8")));
    expect(old.map((path) => path.slice(root.length + 1))).toEqual([]);
  });

  it("Urdu calls it ردی", async () => {
    await setLanguage("ur", { root: false });
    const { t } = await import("../i18n");
    expect([t("Trash"), t("Move to Trash"), t("Empty Trash")]).toEqual(["ردی", "ردی میں ڈالیں", "ردی خالی کریں"]);
  });
});
