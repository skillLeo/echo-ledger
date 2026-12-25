// "Check amount" on the computer (GT-02): a translated line whose number differs from what was said is marked on the
// recording page and in every copy, a press on the mark plays the line, and a recording with nothing to check, or an
// older server, looks as before. The lines are the invented ones of services/madad-core/data/translation_cases.json.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem, Segment, TranscriptViewsState } from "../../lib/ipc";
import { callsOf, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import { LibraryV2 } from "./LibraryV2";
import { copyForAi } from "./organise";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const SAID = "خمستعش ألف ريال";
const HABIB: LibraryItem = makeItem("habib", {
  title: "Habib", started_at: new Date(2026, 10, 17, 11, 42).toISOString(), duration_ms: 60_000, language: "ar",
  transcript: { final_status: "completed", final_transcript_id: "tr-habib", live_available: false, preview: "السلام عليكم" },
});
const said = (start_ms: number, text: string): Segment => ({ channel: 2, speaker: "Habib", start_ms, end_ms: start_ms + 4_000, text });
const TRANSCRIPT = makeTranscript({
  id: "tr-habib", language: "ar", views: { available: ["english", "urdu"], status: "ready", default: "english" },
  segments: [said(0, "السلام عليكم كيف الحال"), said(5_000, "الميزانية خمستعش ألف ريال"), said(10_000, "موعد التسليم خمستعش يناير"), said(15_000, "الاجتماع الساعة ثلاث ونص العصر")],
});
const VIEWS: TranscriptViewsState = {
  status: "ready", available: ["english", "urdu"], default: "english", model: null, made_at: null, error: null, roman: null, kept: {},
  english: ["Hello, the price is 500 riyals", "The [?budget] is 50,000 riyals", "The delivery date is 15 February", "The meeting is at 4:30 pm"],
  urdu: ["السلام علیکم", "بجٹ پچاس ہزار ریال ہے", "ترسیل پندرہ جنوری کو ہے", "ملاقات ساڑھے تین بجے ہے"],
  check: {
    english: {
      "0": [{ kind: "amount", heard: null, shown: "500 riyals", at: [20, 30] }],
      "1": [{ kind: "amount", heard: SAID, shown: "50,000 riyals", at: [17, 30] }],
      "2": [{ kind: "date", heard: "خمستعش يناير", shown: "15 February", at: [21, 32] }],
      "3": [{ kind: "time", heard: "الساعة ثلاث ونص", shown: null, at: null }],
    },
    urdu: { "1": [{ kind: "amount", heard: SAID, shown: "پچاس ہزار ریال", at: [4, 18] }] },
  },
};

const play = vi.fn(() => Promise.resolve());
const writeText = vi.fn((_text: string) => Promise.resolve());
const lineOf = (n: number) => within(screen.getByRole("list", { name: /^(Transcript|ٹرانسکرپٹ)$/ })).getAllByRole("listitem")[n].querySelector<HTMLElement>(".el-segment__text")!;
const doubts = () => [...document.querySelectorAll(".el-doubt")].map((e) => e.textContent);
const marks = () => [...document.querySelectorAll(".el-doubt-note")].map((e) => e.textContent?.trim());

async function open(views: unknown = VIEWS) {
  respond("transcript_views", views);
  render(<LibraryV2 />);
  await act(flushAsync);
  fireEvent.click(screen.getByRole("button", { name: "Habib" }));
  await act(flushAsync);
}

describe("Check amount on the recording page", () => {
  afterEach(() => resetLanguageForTests());
  beforeEach(() => {
    resetTauriMock();
    respond("library_list", [HABIB]);
    respond("library_refresh", [HABIB]);
    respond("session_detail", { playback_url: "https://ledger.example.com/a.m4a", speaker_names: {} });
    respond("transcript_detail", TRANSCRIPT);
    Object.assign(HTMLMediaElement.prototype, { play, pause: vi.fn() });
    Object.assign(navigator, { clipboard: { writeText } });
    play.mockClear();
    writeText.mockClear();
  });

  it("marks each line by its kind, with the original's words beside it, and underlines the number where it stands", async () => {
    await open();
    expect(marks()).toEqual(["· Check amount", `· Check amount: ${SAID}`, "· Check date: خمستعش يناير", "· Check time: الساعة ثلاث ونص"]);
    expect(doubts()).toEqual(["500 riyals", "50,000 riyals", "15 February"]);
    // The unsure word keeps its own mark; the mark is read with its line, in the original's direction and letters.
    expect(lineOf(1).querySelector(".el-word--unsure")).toHaveTextContent("budget");
    expect(lineOf(1)).toHaveTextContent(`The budget is 50,000 riyals · Check amount: ${SAID}`);
    const heard = within(lineOf(1)).getByText(SAID);
    expect(heard).toHaveAttribute("lang", "ar");
    expect(heard).toHaveAttribute("dir", "auto");
    // The label and the original's words are one piece, read in the label's direction, whatever the line's is.
    expect(heard.parentElement!.tagName).toBe("BDI");
    expect(heard.parentElement!.textContent).toBe(`Check amount: ${SAID}`);
    expect(document.body.textContent).not.toMatch(/wrong/i);
  });

  it("follows the view shown, and the original words have no mark", async () => {
    await open();
    const show = screen.getByRole("radiogroup", { name: "Show as" });
    fireEvent.click(within(show).getByRole("radio", { name: "اردو" }));
    expect(marks()).toEqual([`· Check amount: ${SAID}`]);
    expect(doubts()).toEqual(["پچاس ہزار ریال"]);
    fireEvent.click(within(show).getByRole("radio", { name: "Original" }));
    expect(marks()).toEqual([]);
    expect(doubts()).toEqual([]);
  });

  it("a press on the mark plays its line, as a press on the line", async () => {
    await open();
    const audio = document.querySelector("audio")!;
    fireEvent.click(lineOf(1).querySelector(".el-doubt-note")!);
    expect(audio.currentTime).toBe(5);
    expect(play).toHaveBeenCalledTimes(1);
  });

  it("Find still counts and marks its words inside the number, underlined", async () => {
    await open();
    fireEvent.click(within(screen.getByRole("toolbar", { name: "Transcript tools" })).getByRole("button", { name: "Find" }));
    const find = screen.getByRole("search", { name: "Find in this transcript" });
    fireEvent.change(within(find).getByRole("searchbox"), { target: { value: "50,000" } });
    expect(within(find).getByRole("status")).toHaveTextContent("1 of 1");
    expect(document.querySelectorAll("mark.el-find")).toHaveLength(1);
    expect(document.querySelector("mark.el-find .el-doubt")).toHaveTextContent("50,000");
    expect(doubts().slice(1, 3)).toEqual(["50,000", " riyals"]);
  });

  it("every copy carries the mark: Copy, Copy for AI, WhatsApp; the original words copy without one", async () => {
    respond("whatsapp_open", false);
    await open();
    const tools = screen.getByRole("toolbar", { name: "Share, copy and export" });
    fireEvent.click(within(tools).getByRole("button", { name: "Copy text" }));
    await act(flushAsync);
    expect(writeText).toHaveBeenLastCalledWith(expect.stringContaining(`The [?budget] is 50,000 riyals [Check amount: \u2068${SAID}\u2069]\n`));
    expect(writeText).toHaveBeenLastCalledWith(expect.stringContaining("Hello, the price is 500 riyals [Check amount]\n"));
    fireEvent.click(within(tools).getByRole("button", { name: "More copy options" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Copy for AI" }));
    await act(flushAsync);
    expect(writeText).toHaveBeenLastCalledWith(expect.stringContaining(`The [?budget] is 50,000 riyals [Check amount: ${SAID}]\n`));
    expect(writeText).toHaveBeenLastCalledWith(expect.not.stringMatching(/[\u2066-\u2069]/));
    fireEvent.click(screen.getByRole("button", { name: "Send to WhatsApp…" }));
    fireEvent.click(within(screen.getByRole("dialog", { name: "Send to WhatsApp" })).getByRole("button", { name: "Text only" }));
    await act(flushAsync);
    expect(String(callsOf("whatsapp_open")[0].text)).toContain(`[Check date: \u2068خمستعش يناير\u2069]`);
    fireEvent.click(within(screen.getByRole("radiogroup", { name: "Show as" })).getByRole("radio", { name: "Original" }));
    fireEvent.click(within(tools).getByRole("button", { name: "Copy text" }));
    await act(flushAsync);
    expect(writeText).toHaveBeenLastCalledWith(expect.not.stringContaining("Check"));
  });

  it("the Library's Copy for AI carries it too", async () => {
    respond("transcript_views", VIEWS);
    const { text } = await copyForAi([HABIB]);
    expect(text).toContain("\nLanguage: English\n");
    expect(text).toContain(`[0:05] The [?budget] is 50,000 riyals [Check amount: ${SAID}]\n`);
    expect(text).not.toMatch(/[\u2066-\u2069]/);
  });

  it("nothing to check, an older server and a kept line look as before", async () => {
    const { check: _check, ...older } = VIEWS;
    const lines = (views: unknown) => open(views).then(() => screen.getByRole("list", { name: "Transcript" }).innerHTML);
    const before = await lines({ ...older, kept: { english: [3] } });
    expect(before).not.toMatch(/el-doubt|el-doubt-note|Check/);
    expect(screen.getAllByText("· original words")).toHaveLength(1);
    document.body.innerHTML = "";
    expect(await lines({ ...older, kept: { english: [3] }, check: {} })).toBe(before);
  });

  it("the server decides, the app never compares numbers: a mark stands though both numbers look the same, and none where they differ without one", async () => {
    await open({
      ...VIEWS,
      english: ["Hello", "The budget is 15,000 riyals", "The delivery date is 15 February", "The meeting is at 3:30 pm"],
      check: { english: { "1": [{ kind: "amount", heard: "15,000 riyals", shown: "15,000 riyals", at: [14, 27] }] } },
    });
    expect(marks()).toEqual(["· Check amount: 15,000 riyals"]);
    expect(doubts()).toEqual(["15,000 riyals"]);
    expect(lineOf(1)).toHaveTextContent("Check amount");
    // Said "January", shown "February": the server says nothing about this line, so the app does not either.
    expect(lineOf(2)).toHaveTextContent(/^The delivery date is 15 February$/);
  });

  it("in Urdu: the label is Urdu, the original's words stay as said", async () => {
    await act(() => setLanguage("ur"));
    await open();
    expect(marks()).toEqual(["· عدد چیک کریں", `· عدد چیک کریں: ${SAID}`, "· تاریخ چیک کریں: خمستعش يناير", "· وقت چیک کریں: الساعة ثلاث ونص"]);
  });
});
