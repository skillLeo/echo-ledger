// The Call notes tab of a recording filed under a project (CallNotesV2): what was added, taken out or changed is said in
// front of the line, the headings are in the window's language, and the notes in sight stay until newer ones are there.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { CallNotes, NoteSection } from "../../lib/ipc";
import { callsOf, fail, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { POLL_MS } from "../../lib/usePoll";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { CallNotesV2, NOTES_WAIT_MS } from "./TranscriptToolsV2";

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
afterEach(() => {
  vi.useRealTimers();
  resetLanguageForTests();
});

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
    // A line without its moment can't play, but says it all the same: as words to read and to copy, not as a button that does nothing.
    expect(lineOf("Export packing")).toHaveTextContent(/^Removed\s*Export packing$/);
    expect(within(lineOf("Export packing")).queryByRole("button")).toBeNull();
    expect(lineOf("Export packing").querySelector(".el-notes__line")).toHaveAttribute("data-ptr", "text");
    fireEvent.click(within(lineOf("Export packing")).getByText("Export packing"));
    expect(onSeek).toHaveBeenCalledTimes(1);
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

describe("writing the call notes again", () => {
  const chosen = () => screen.getByRole("radio", { checked: true }).textContent;
  const again = () => screen.getByRole("button", { name: /^Write again in / });
  const orders = () => callsOf("session_notes_write");
  const WRITING = "Writing the call notes… this takes a minute.";
  /** The notes ordered in Roman Urdu: the server answers that it is writing, with the earlier lines. */
  async function order() {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    respond("session_notes_write", { data: notes({ status: "pending", language: "roman_urdu" }) });
    respond("session_notes", { data: notes({ status: "pending", language: "roman_urdu" }) });
    fireEvent.click(screen.getByRole("radio", { name: "Roman Urdu" }));
    fireEvent.click(again());
    await act(async () => { await vi.advanceTimersByTimeAsync(0); });
  }
  /** Five seconds later the page asks how far they are. */
  const ask = () => act(async () => { await vi.advanceTimersByTimeAsync(POLL_MS); });

  it("the switch only chooses the language, by mouse and by key: nothing is ordered and the notes stay", async () => {
    await open(notes());
    expect(again()).toHaveTextContent("Write again in English");
    fireEvent.click(screen.getByRole("radio", { name: "English" }));
    fireEvent.click(screen.getByRole("radio", { name: "Roman Urdu" }));
    await act(flushAsync);
    expect(chosen()).toBe("Roman Urdu");
    expect(again()).toHaveTextContent("Write again in Roman Urdu");
    fireEvent.keyDown(screen.getByRole("radio", { name: "Roman Urdu" }), { key: "ArrowLeft" });
    await act(flushAsync);
    expect(chosen()).toBe("English");
    expect(orders()).toEqual([]);
    expect(lineOf("Air freight")).toBeVisible();
  });

  it("the button writes in the chosen language, once; the earlier notes stay until the new ones are there", async () => {
    await open(notes());
    await order();
    expect(screen.getByRole("status")).toHaveTextContent(WRITING);
    expect(lineOf("Air freight")).toBeVisible();
    expect(again()).toHaveAttribute("aria-busy", "true");
    fireEvent.click(again());
    fireEvent.click(again());
    await ask();
    expect(orders()).toEqual([{ id: "s1", language: "roman_urdu" }]);
    respond("session_notes", { data: notes({ language: "roman_urdu", sections: [{ key: "asked", heading: "Asked for", items: [{ text: "Hawai jahaz se nahi", at_ms: null, verify: false, lines: [] }] }] }) });
    await ask();
    expect(screen.getByText("Hawai jahaz se nahi")).toBeVisible();
    expect(screen.queryByText("Air freight")).toBeNull();
    expect(screen.queryByText(WRITING)).toBeNull();
    expect(again()).not.toHaveAttribute("aria-busy");
  });

  it("they could not be written: that is said over the earlier notes, which stay, and it can be tried again", async () => {
    await open(notes());
    await order();
    respond("session_notes", { data: notes({ status: "failed", language: "roman_urdu", error: "The month's AI budget is used up." }) });
    await ask();
    expect(screen.getByRole("alert")).toHaveTextContent("The notes could not be writtenThe month's AI budget is used up.The notes below are the earlier ones.");
    expect(lineOf("Air freight")).toBeVisible();
    fireEvent.click(again());
    await ask();
    expect(orders()).toHaveLength(2);
  });

  it("no answer while they are written: the earlier notes stay, and it is asked again", async () => {
    await open(notes());
    await order();
    fail("session_notes", "The server didn't answer.");
    await ask();
    expect(screen.queryByText("The call notes didn't load")).toBeNull();
    expect(lineOf("Air freight")).toBeVisible();
    respond("session_notes", { data: notes({ language: "roman_urdu" }) });
    await ask();
    expect(screen.queryByText(WRITING)).toBeNull();
  });

  it("when it can't ask how far they are, one line says so in place of \"a minute\"; it goes again with the next answer", async () => {
    await open(notes());
    await order();
    fail("session_notes", "The server didn't answer.");
    await ask();
    expect(screen.getByRole("status")).toHaveTextContent(/^Couldn't check how far the notes are\. EchoLedger keeps trying\.$/);
    respond("session_notes", { data: notes({ status: "pending", language: "roman_urdu" }) });
    await ask();
    expect(screen.getByRole("status")).toHaveTextContent(WRITING);
  });

  it("notes that never come don't hold the button: after 10 minutes they can be ordered again, and the wait is the new order's", async () => {
    await open(notes());
    await order();
    const wait = (ms: number) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });
    await wait(NOTES_WAIT_MS - 60_000);
    expect(again()).toHaveAttribute("aria-busy", "true");
    fireEvent.click(again());
    expect(orders()).toHaveLength(1);
    await wait(60_000);
    expect(NOTES_WAIT_MS).toBe(600_000);
    expect(screen.getByRole("status")).toHaveTextContent(/^This is taking longer than usual\. You can write them again\.$/);
    expect(again()).not.toHaveAttribute("aria-busy");
    expect(lineOf("Air freight")).toBeVisible();
    fireEvent.click(again());
    await wait(0);
    expect(orders()).toHaveLength(2);
    expect(screen.getByRole("status")).toHaveTextContent(WRITING);
    expect(again()).toHaveAttribute("aria-busy", "true");
    fireEvent.click(again());
    expect(orders()).toHaveLength(2);
    // It never stopped asking: when they come after all, they are there.
    respond("session_notes", { data: notes({ language: "roman_urdu" }) });
    await ask();
    expect(screen.queryByRole("status")).toBeNull();
    expect(again()).not.toHaveAttribute("aria-busy");
  });

  it("leaving the recording and coming back doesn't begin the 10 minutes anew; without earlier notes the button is there too", async () => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "Date"] });
    const pending = { data: notes({ id: "n9", session_id: "s9", status: "pending", sections: [] }) };
    respond("session_notes", pending);
    const page = () => render(<CallNotesV2 sessionId="s9" onSeek={onSeek} say={say} />);
    const wait = (ms: number) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });
    const first = page();
    await wait(0);
    await wait(NOTES_WAIT_MS / 2);
    expect(screen.getByRole("status")).toHaveTextContent(WRITING);
    expect(screen.queryByRole("button", { name: /^Write again/ })).toBeNull();
    first.unmount();
    await wait(NOTES_WAIT_MS / 2);
    page();
    await wait(0);
    await wait(0);
    expect(screen.getByRole("status")).toHaveTextContent("This is taking longer than usual.");
    respond("session_notes_write", pending);
    fireEvent.click(again());
    await wait(0);
    expect(orders()).toEqual([{ id: "s9", language: "en" }]);
  });

  it("notes ordered again an hour later have their own 10 minutes, whatever this window saw of the earlier order", async () => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "Date"] });
    respond("session_notes", { data: notes({ id: "n7", session_id: "s7", status: "pending" }) });
    const page = async () => {
      const view = render(<CallNotesV2 sessionId="s7" onSeek={onSeek} say={say} />);
      await wait(0);
      await wait(0);
      return view;
    };
    const wait = (ms: number) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });
    const first = await page();
    await wait(60_000);
    first.unmount();
    // They came while another page was open, and were ordered again on the phone.
    await wait(6 * NOTES_WAIT_MS);
    const second = await page();
    expect(screen.getByRole("status")).toHaveTextContent(WRITING);
    expect(again()).toHaveAttribute("aria-busy", "true");
    fireEvent.click(again());
    expect(orders()).toEqual([]);
    await wait(2 * NOTES_WAIT_MS);
    expect(screen.getByRole("status")).toHaveTextContent("This is taking longer than usual.");
    // The page was in sight all that time: five minutes away from it make no new order of this one.
    second.unmount();
    await wait(NOTES_WAIT_MS / 2);
    await page();
    expect(screen.getByRole("status")).toHaveTextContent("This is taking longer than usual.");
    expect(again()).not.toHaveAttribute("aria-busy");
  });

  it("in Urdu these lines are Urdu, and so is the server's reason that there is no transcript yet", async () => {
    await act(() => setLanguage("ur", { root: false }));
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "Date"] });
    respond("session_notes", { data: notes({ id: "n8", session_id: "s8", status: "pending" }) });
    render(<CallNotesV2 sessionId="s8" onSeek={onSeek} say={say} />);
    await act(async () => { await vi.advanceTimersByTimeAsync(0); });
    await act(async () => { await vi.advanceTimersByTimeAsync(NOTES_WAIT_MS); });
    expect(screen.getByRole("status").textContent).toBe("اس میں معمول سے زیادہ وقت لگ رہا ہے۔ آپ انہیں دوبارہ لکھوا سکتے ہیں۔");
    fail("session_notes", "The server didn't answer.");
    await ask();
    expect(screen.getByRole("status").textContent).toBe("پتا نہیں چل سکا کہ نوٹس کہاں تک پہنچے۔ EchoLedger کوشش جاری رکھے ہوئے ہے۔");
    respond("session_notes", { data: notes({ id: "n8", session_id: "s8", status: "skipped", error: "The transcript is not ready yet." }) });
    await ask();
    expect(screen.getByRole("alert")).toHaveTextContent("ٹرانسکرپٹ ابھی تیار نہیں ہے۔");
    expect(screen.queryByText("The transcript is not ready yet.")).toBeNull();
  });

  it("nothing earlier to show: the reason has the page, with Try again in the chosen language", async () => {
    await open(notes({ status: "skipped", error: "Nobody said a word.", sections: [] }));
    expect(screen.getByRole("alert", { name: "No notes were written for this call" })).toHaveTextContent("Nobody said a word.");
    expect(screen.queryByRole("button", { name: /^Write again/ })).toBeNull();
    respond("session_notes_write", { data: notes({ status: "pending", sections: [] }) });
    fireEvent.click(screen.getByRole("radio", { name: "Roman Urdu" }));
    expect(orders()).toEqual([]);
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(orders()).toEqual([{ id: "s1", language: "roman_urdu" }]);
    expect(screen.getByRole("status")).toHaveTextContent(WRITING);
    expect(screen.queryByText("Nothing to note from this call.")).toBeNull();
  });
});
