// The Call notes tab of a recording filed under a project (CallNotesV2): what was added, taken out or changed is said in
// front of the line, the headings are in the window's language, and the notes in sight stay until newer ones are there.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { CallNotes, NoteSection } from "../../lib/ipc";
import { flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { CallNotesV2 } from "./TranscriptToolsV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const SECTIONS: NoteSection[] = [
  { key: "asked", heading: "Asked for", items: [{ text: "40,000 metres of cotton lawn", at_ms: 65_000, verify: false, lines: [1] }] },
  { key: "changes", heading: "Changes", items: [
    { text: "Delivery moved to the 25th", at_ms: 31_000, verify: false, lines: [2], kind: "modify" },
    { text: "Insurance by the buyer", at_ms: 42_000, verify: true, lines: [3], kind: "add" },
    { text: "Air freight", at_ms: 90_000, verify: false, lines: [4], kind: "remove" },
    { text: "Export packing", at_ms: null, verify: false, lines: [], kind: "remove" },
  ] },
  { key: "own", heading: "A heading nobody knows yet", items: [{ text: "Call the bank", at_ms: null, verify: false, lines: [] }] },
];
const notes = (over: Partial<CallNotes> = {}): CallNotes =>
  ({ id: "n1", session_id: "s1", status: "ready", error: null, language: "en", created_at: null, sections: SECTIONS, ...over });

const say = vi.fn();
const onSeek = vi.fn();
async function open(value: CallNotes | null) {
  respond("session_notes", value ? { data: value } : null);
  render(<CallNotesV2 sessionId="s1" onSeek={onSeek} say={say} />);
  await act(flushAsync);
}
const lineOf = (text: string) => screen.getByText(text).closest<HTMLElement>("li")!;

beforeEach(() => {
  resetTauriMock();
  say.mockReset();
  onSeek.mockReset();
});
afterEach(() => resetLanguageForTests());

describe("the lines of the call notes", () => {
  it("a change says whether it was added, taken out or changed, to the eye and to a screen reader; other lines say nothing more", async () => {
    await open(notes());
    // The thing the customer took out must never read like a thing they want.
    expect(within(lineOf("Air freight")).getByText("Removed")).toHaveClass("el-badge--danger");
    expect(within(lineOf("Insurance by the buyer")).getByText("Added")).toBeVisible();
    expect(within(lineOf("Delivery moved to the 25th")).getByText("Changed")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Removed: Air freight · Play from 1:30" }));
    expect(onSeek).toHaveBeenCalledWith(90_000);
    expect(screen.getByRole("button", { name: "Added: Insurance by the buyer · Play from 0:42" })).toBeEnabled();
    expect(screen.getByRole("button", { name: "Changed: Delivery moved to the 25th · Play from 0:31" })).toBeEnabled();
    // A line without its moment can't play, but says it all the same.
    expect(lineOf("Export packing")).toHaveTextContent(/^Removed\s*Export packing$/);
    expect(within(lineOf("Export packing")).getByRole("button")).toBeDisabled();
    // What was asked for is no change: its line and its name are as they were.
    expect(screen.getByRole("button", { name: "40,000 metres of cotton lawn · Play from 1:05" })).toBeEnabled();
    expect(lineOf("40,000 metres of cotton lawn")).toHaveTextContent(/^1:0540,000 metres of cotton lawn$/);
  });

  it("in Urdu the headings and the kind of a change are Urdu; a heading the app doesn't know stays as the server wrote it", async () => {
    await act(() => setLanguage("ur", { root: false }));
    await open(notes());
    const changes = screen.getByRole("region", { name: "تبدیلیاں" });
    expect(within(changes).getByRole("heading", { level: 3 })).toHaveTextContent("تبدیلیاں");
    expect(screen.getByRole("region", { name: "کیا مانگا گیا" })).toHaveTextContent("40,000 metres of cotton lawn");
    expect(screen.queryByText("Changes")).toBeNull();
    expect(screen.queryByText("Asked for")).toBeNull();
    expect(within(lineOf("Air freight")).getByText("حذف")).toHaveClass("el-badge--danger");
    expect(within(lineOf("Insurance by the buyer")).getByText("اضافہ")).toBeVisible();
    expect(within(lineOf("Delivery moved to the 25th")).getByText("ترمیم")).toBeVisible();
    expect(stripIsolates(within(lineOf("Air freight")).getByRole("button").getAttribute("aria-label")!)).toBe("حذف: Air freight · 1:30 سے چلائیں");
    expect(screen.getByRole("region", { name: "A heading nobody knows yet" })).toHaveTextContent("Call the bank");
  });
});
