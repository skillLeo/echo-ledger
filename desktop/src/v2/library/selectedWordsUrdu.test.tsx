// Words selected in the transcript of an Urdu window: the bar over them comes, and Select all in the right-click menu
// marks the whole transcript, as in English (pageMenus.test.tsx). Both find the transcript whatever it is called.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import { LibraryV2 } from "./LibraryV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ITEM = makeItem("bilal", { title: "Bilal Usmani", transcript: { final_status: "completed", final_transcript_id: "tr-1", live_available: false, preview: "Hello" } });
const setPlatform = (platform: string) => Object.defineProperty(navigator, "platform", { value: platform, configurable: true });
const LINE = "Hi Sam, thanks for calling back.";

describe("words selected in the transcript, in Urdu", () => {
  beforeEach(async () => {
    resetTauriMock();
    Object.assign(HTMLMediaElement.prototype, { play: vi.fn(() => Promise.resolve()), pause: vi.fn() });
    respond("library_list", [ITEM]);
    respond("library_refresh", [ITEM]);
    respond("bin_list", { data: [] });
    respond("session_detail", { playback_url: "https://ledger.example.com/a.m4a", speaker_names: {} });
    respond("transcript_detail", makeTranscript());
    await act(() => setLanguage("ur", { root: false }));
    render(<LibraryV2 openRequest={{ id: "bilal", seq: 1 }} />);
    await act(flushAsync);
  });
  afterEach(() => {
    window.getSelection()?.removeAllRanges();
    setPlatform("");
    resetLanguageForTests();
  });

  /** The words of one line, marked as with the mouse. */
  const select = () => {
    const text = within(screen.getByRole("list", { name: "ٹرانسکرپٹ" })).getByText(LINE);
    const range = document.createRange();
    range.selectNodeContents(text);
    window.getSelection()!.removeAllRanges();
    window.getSelection()!.addRange(range);
    return text;
  };

  it("the bar stands over them: play from here, copy with the time", async () => {
    setPlatform("MacIntel");
    const writeText = vi.fn(() => Promise.resolve());
    Object.assign(navigator, { clipboard: { writeText } });
    select();
    act(() => void document.dispatchEvent(new Event("selectionchange")));
    await act(() => new Promise((r) => requestAnimationFrame(() => r(undefined))));
    const bar = screen.getByRole("toolbar", { name: "منتخب الفاظ" });
    expect(within(bar).getAllByRole("button").map((b) => b.textContent)).toEqual(["یہاں سے چلائیں", "وقت کے ساتھ کاپی کریں"]);
    fireEvent.click(within(bar).getByRole("button", { name: "وقت کے ساتھ کاپی کریں" }));
    await act(flushAsync);
    expect(writeText).toHaveBeenCalledWith(`[0:12] ${LINE}`);
  });

  it("Select all in the right-click menu marks the whole transcript", () => {
    setPlatform("Win32");
    fireEvent.contextMenu(select(), { clientX: 30, clientY: 40 });
    fireEvent.click(within(screen.getByRole("menu", { name: "منتخب الفاظ" })).getByRole("menuitem", { name: "سب منتخب کریں" }));
    expect(window.getSelection()!.toString()).toContain(LINE);
    expect(window.getSelection()!.toString()).toContain("Let us go over the invoice.");
  });
});
