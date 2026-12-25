// A recording in a window of its own (the row menu's "Open in new window", ROW_MENU.md 5): the recording page without
// the list and without Back, the window titled for the recording, following the Library and speaking the main window's
// language; a recording no longer on this computer says so, with Close window.
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen } from "@testing-library/react";
import type { LibraryItem } from "../../lib/ipc";
import { emitEvent, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { resetLanguageForTests } from "../../i18n";
import { KEPT_LANGUAGE_KEY } from "../../i18n/language";
import RecordingWindowApp, { ownMenu, recordingIdOf } from "./RecordingWindowApp";
import type { MenuItem } from "../../v2/components/Menu";

const win = vi.hoisted(() => ({
  label: "recording-bilal",
  setTitle: vi.fn(async (_title: string): Promise<void> => undefined),
  close: vi.fn(async (): Promise<void> => undefined),
}));
vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
vi.mock("@tauri-apps/api/webviewWindow", () => ({ getCurrentWebviewWindow: () => win }));

const BILAL: LibraryItem = makeItem("bilal", {
  title: "Bilal Usmani", source_app: "whatsapp", started_at: new Date(2026, 10, 17, 11, 42).toISOString(), duration_ms: 3_730_000,
  transcript: { final_status: "completed", final_transcript_id: "tr-bilal", live_available: false, preview: "Assalam o alaikum" },
});
const OTHER = makeItem("other", { title: "Someone else" });
const UR = JSON.parse(readFileSync(join(__dirname, "../../i18n/ur.json"), "utf8")) as Record<string, string>;

async function show(items: LibraryItem[] = [OTHER, BILAL]) {
  respond("library_list", items);
  render(<RecordingWindowApp />);
  await act(flushAsync);
}

describe("a recording in a window of its own", () => {
  beforeEach(() => {
    resetTauriMock();
    window.localStorage.clear();
    win.label = "recording-bilal";
    win.setTitle.mockClear();
    win.close.mockClear();
    respond("session_detail", { playback_url: "https://ledger.example.com/a.m4a", speaker_names: {} });
    respond("transcript_detail", makeTranscript({ id: "tr-bilal" }));
  });
  afterEach(() => resetLanguageForTests());

  it("reads its recording from its label, and only a label a recording's window can have", () => {
    expect(recordingIdOf("recording-bilal")).toBe("bilal");
    expect(recordingIdOf("recording-8f14e45f-ceea-467f-a0e6-1e2b3c4d5e6f")).toBe("8f14e45f-ceea-467f-a0e6-1e2b3c4d5e6f");
    for (const other of ["main", "recording-", "recordings-x", "recording-../x", "recording-a b", `recording-${"a".repeat(65)}`]) {
      expect(recordingIdOf(other)).toBeNull();
    }
  });

  it("shows that recording's page, titled for it, with no way back to a Library it doesn't have", async () => {
    await show();
    expect(screen.getByRole("heading", { name: "Bilal Usmani" })).toBeTruthy();
    expect(screen.queryByText("Someone else")).toBeNull();
    expect(win.setTitle).toHaveBeenLastCalledWith("Bilal Usmani — EchoLedger");
    expect(screen.queryByRole("button", { name: "Library" })).toBeNull();
    fireEvent.keyDown(document.activeElement ?? document.body, { key: "Escape" });
    expect(win.close).not.toHaveBeenCalled();
  });

  it("follows the Library: a new title shows at once", async () => {
    await show();
    respond("library_list", [{ ...BILAL, title: "Bilal, invoice call" }]);
    await act(() => emitEvent("library:updated"));
    await act(flushAsync);
    expect(screen.getByRole("heading", { name: "Bilal, invoice call" })).toBeTruthy();
    expect(win.setTitle).toHaveBeenLastCalledWith("Bilal, invoice call — EchoLedger");
  });

  it("a recording no longer on this computer says so, and Close window closes it", async () => {
    await show([OTHER]);
    expect(screen.getByText("This recording isn't on this computer any more")).toBeTruthy();
    expect(screen.getByText("It was deleted, or it belongs to another account.")).toBeTruthy();
    expect(win.setTitle).toHaveBeenLastCalledWith("EchoLedger");
    fireEvent.click(screen.getByRole("button", { name: "Close window" }));
    expect(win.close).toHaveBeenCalled();
  });

  it("it speaks the main window's language (Urdu here)", async () => {
    resetLanguageForTests(UR);
    window.localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    await show([OTHER]);
    expect(document.documentElement).toHaveAttribute("dir", "rtl");
    expect(screen.getByText("یہ ریکارڈنگ اب اس کمپیوٹر پر نہیں ہے")).toBeTruthy();
    expect(screen.getByRole("button", { name: "ونڈو بند کریں" })).toBeTruthy();
  });

  it("its menu is the page's own: organise and export, never the Library's Move or Delete", () => {
    const item = (label: string): MenuItem => ({ label });
    expect(ownMenu({ organise: [item("Rename…")], export: item("Export"), export_more: [item("Copy for AI")] }).map((i) => i.label))
      .toEqual(["Rename…", "Export", "Copy for AI"]);
    expect(ownMenu({}).map((i) => i.label)).toEqual([]);
  });
});
