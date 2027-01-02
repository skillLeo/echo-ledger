// MX-219: a call that was closed with the × ("Close to keep audio only") in the older Library. Its sound is kept and
// nobody asked for its text, so none is being made: the row, the table and the page say "Audio only", and the page has the
// newer Library's Transcribe, with its words, its minutes and its one call. From the press on it is what it always was:
// Transcribing…, then the text. And its player: the clock runs without a text, and the length is right from the start.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { LibraryView } from "./LibraryView";
import type { LibraryItem, TranscriptDetail } from "../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { anyTarget, makeItem, makeTranscript } from "../../test/fixtures";
import { OPEN_SECTION_EVENT } from "../../lib/entitlements";
import { resetLanguageForTests, setLanguage } from "../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 9, 24, 12, 0, 0);
const UPDATED = new Date(2026, 9, 24, 11, 0, 0).toISOString();
const STARTED = new Date(2026, 9, 24, 9, 49, 0).toISOString();

const NO_TEXT = { final_status: null, final_transcript_id: null, live_available: false, preview: null };
type Text = Partial<NonNullable<LibraryItem["transcript"]>>;
/** The call as the server has it after the ×: 1:23 long, filed in a project, no text and none asked for. */
const call = (over: Partial<LibraryItem> = {}, text: Text = {}): LibraryItem => makeItem("call", {
  title: "Call with Omar", source_app: "whatsapp", source_app_label: "WhatsApp", updated_at: UPDATED, started_at: STARTED, duration_ms: 83_000,
  client: { id: "c1", name: "Harbour Works" }, status: "audio_only", facets: { status: "not_transcribed", state: "audio_only" }, ...over,
  transcript: { ...NO_TEXT, ...text },
});
/** The same once Transcribe was pressed: waiting for its engine, then (with `text`) as far as it is. */
const asked = (text: Text = {}) => call({ status: "processing", facets: { status: "processing", state: "transcribing" } }, { final_status: "pending", final_transcript_id: "tr-call", ...text });
const written = call({ status: "completed", facets: { status: "transcribed", state: "transcribed" } }, { final_status: "completed", final_transcript_id: "tr-call", preview: "Good morning." });
const OTHER = makeItem("done", { title: "Zoom with Acme", updated_at: UPDATED, started_at: STARTED });

const WORDS = makeTranscript({ id: "tr-call", segments: [{ channel: 2, speaker: "Client", start_ms: 0, end_ms: 4_000, text: "Good morning. Can you hear me well?" }] });
const SOUND = "https://audio.example.test/call.ogg";

let transcripts: Record<string, TranscriptDetail> = {};
function library(items: LibraryItem[]) {
  respond("library_list", items);
  respond("library_refresh", items);
}
async function show(items: LibraryItem[] = [call(), OTHER], props: Partial<Parameters<typeof LibraryView>[0]> = {}) {
  library(items);
  const notify = vi.fn();
  const view = render(<LibraryView notify={notify} {...props} />);
  await flushAsync();
  return { notify, ...view };
}
/** What the core's own sync after a start brings: the list as the server has it now. */
async function synced(items: LibraryItem[]) {
  library(items);
  await emitEvent("library:updated", 1);
  await flushAsync();
}

const list = () => screen.getByTestId("library-list");
const row = (title = "Call with Omar") => within(list()).getByText(title).closest("button") as HTMLElement;
const detail = () => document.querySelector(".detail") as HTMLElement;
const page = () => within(detail());
const open = async (title = "Call with Omar") => {
  fireEvent.click(row(title));
  await flushAsync();
};
const QUESTION = { name: "Transcribe this recording?" };
/** Presses Transcribe on the page, with the keyboard on it; the question, with the minutes it uses. */
async function press() {
  const button = page().getByRole("button", { name: "Transcribe" });
  button.focus();
  fireEvent.click(button);
  const question = await screen.findByRole("dialog", QUESTION);
  await flushAsync();
  return question;
}
const estimate = (minutes: number, minutes_left: number | null) => respond("sessions_transcribe_estimate", { minutes, minutes_left, items: [{ id: "call", minutes }] });

beforeEach(() => {
  resetTauriMock();
  window.localStorage.clear();
  transcripts = { "tr-call": WORDS };
  Object.defineProperty(HTMLMediaElement.prototype, "play", { configurable: true, value: vi.fn(() => Promise.resolve()) });
  respondWith("transcript_detail", ({ id }) => transcripts[id as string] ?? makeTranscript({ id: id as string }));
  respondWith("session_detail", ({ id }) => ({ id, playback_url: SOUND }));
  respond("pending_list", []);
  respond("upload_list", []);
  respond("list_clients", { data: [] });
  vi.useFakeTimers({ toFake: ["Date"], now: NOW });
});

afterEach(async () => {
  await flushAsync();
  vi.useRealTimers();
  vi.restoreAllMocks();
});

describe("a recording kept as audio only (MX-219)", () => {
  it("says Audio only in the list, with its length and its project, and nothing spins for a text nobody asked for", async () => {
    await show();
    expect(row().querySelector(".item-sub")).toHaveTextContent(/^Audio only · 1:23 · Harbour Works$/);
    expect(row()).not.toHaveTextContent(/Transcribing/);
    expect(row().querySelector(".spinner")).toBeNull();
    // And nobody asks the server about it every five seconds.
    expect(row("Zoom with Acme")).not.toHaveTextContent(/Audio only/);
  });

  it("says it in the table's Status and in the group by Status too", async () => {
    window.localStorage.setItem("echoledger-library-layout", "table");
    window.localStorage.setItem("echoledger-library-view", JSON.stringify({ all: { group: "status", sort: "newest" } }));
    await show();
    const table = screen.getByRole("table", { name: "Recordings" });
    const cells = within(within(table).getByRole("button", { name: "Call with Omar" }).closest("tr") as HTMLElement);
    expect(cells.getByText("Audio only")).toBeInTheDocument();
    expect(table).not.toHaveTextContent(/Transcribing/);
    expect([...table.querySelectorAll(".group-row")].map((g) => g.textContent?.replace(/\d+/g, "").trim())).toEqual(["Audio only", "Ready"]);
  });

  it("its page says what it is and has the button Transcribe, in the newer Library's words; no step runs and no notification is offered", async () => {
    await show();
    await open();
    expect(page().getByText("Audio only")).toBeInTheDocument();
    expect(page().getByText("Transcribe this recording to read, search and share what was said. It is 1:23 long.")).toBeInTheDocument();
    expect(page().getByRole("button", { name: "Transcribe" })).toBeEnabled();
    expect(detail()).not.toHaveTextContent(/Transcribing|No transcript yet/);
    expect(page().queryByTestId("recording-steps")).toBeNull();
    expect(page().queryByRole("button", { name: "Notify me when ready" })).toBeNull();
    expect(detail().querySelector(".spinner")).toBeNull();
  });

  it("without a length from the server it says the same, without a length", async () => {
    await show([call({ duration_ms: null })]);
    await open();
    expect(page().getByText("Transcribe this recording to read, search and share what was said.")).toBeInTheDocument();
    expect(row().querySelector(".item-sub")).toHaveTextContent(/^Audio only · Harbour Works$/);
  });

  it("Transcribe asks with the minutes and starts it once, also when it is pressed twice; then it is transcribed, in parts, and the text comes", async () => {
    estimate(2, 120);
    let answer: (v: unknown) => void = () => undefined;
    respondWith("sessions_transcribe", () => new Promise((yes) => { answer = yes; }));
    const { notify } = await show();
    await open();
    const question = await press();
    expect(question).toHaveAccessibleDescription("About 2 minutes of the 120 minutes left this month.");
    expect(callsOf("sessions_transcribe_estimate")).toEqual([{ ids: ["call"] }]);
    expect(callsOf("sessions_transcribe")).toHaveLength(0);

    fireEvent.click(within(question).getByRole("button", { name: "Transcribe" }));
    fireEvent.click(within(question).getByRole("button", { name: "Starting…" }));
    await flushAsync();
    expect(callsOf("sessions_transcribe")).toEqual([{ ids: ["call"] }]);
    // No other way to start it was used.
    for (const other of ["session_transcribe", "session_retranscribe", "session_improve"]) expect(callsOf(other)).toHaveLength(0);

    // The core syncs the list before it answers.
    transcripts["tr-call"] = makeTranscript({ id: "tr-call", status: "pending", segments: [] });
    await synced([asked(), OTHER]);
    await act(async () => answer({ started: ["call"], skipped: [], minutes: 2 }));
    await flushAsync();
    expect(screen.queryByRole("dialog", QUESTION)).toBeNull();
    expect(notify).toHaveBeenCalledWith("Transcribing 1 recording", false, { kind: "recording", id: "call" });

    // Asked for and waiting.
    expect(row().querySelector(".item-sub")).toHaveTextContent(/^Transcribing…$/);
    expect(page().getByTestId("recording-steps")).toHaveTextContent(/Transcribing/);
    expect(detail()).not.toHaveTextContent(/Audio only/);
    expect(page().queryByRole("button", { name: "Transcribe" })).toBeNull();

    // In parts.
    await synced([asked({ final_status: "processing", final_progress: { done: 1, total: 3, eta_seconds: 20 } }), OTHER]);
    expect(row().querySelector(".item-sub")).toHaveTextContent(/^Transcribing… part 2 of 3 · about 20 s left$/);
    expect(page().getByText("Transcribing… part 2 of 3 · about 20 s left")).toBeInTheDocument();

    // Written.
    transcripts["tr-call"] = WORDS;
    await synced([written, OTHER]);
    expect(page().getByText("Good morning. Can you hear me well?")).toBeInTheDocument();
    expect(row().querySelector(".item-sub")).toHaveTextContent(/^1:23 · Harbour Works$/);
    expect(detail()).not.toHaveTextContent(/Audio only|Transcribing/);
  });

  it("a double click on the page's Transcribe: one question, asked for its minutes once, and the second press doesn't close it", async () => {
    estimate(2, 120);
    await show();
    await open();
    const button = page().getByRole("button", { name: "Transcribe" });
    fireEvent.click(button, { detail: 1 });
    const question = await screen.findByRole("dialog", QUESTION);
    await flushAsync();
    fireEvent.mouseDown(question.parentElement as HTMLElement, { detail: 2 });
    expect(screen.getAllByRole("dialog")).toEqual([question]);
    expect(callsOf("sessions_transcribe_estimate")).toHaveLength(1);
    // A press beside it that is one of its own closes it, and nothing was started.
    fireEvent.mouseDown(question.parentElement as HTMLElement, { detail: 1 });
    expect(screen.queryByRole("dialog", QUESTION)).toBeNull();
    expect(callsOf("sessions_transcribe")).toHaveLength(0);
  });

  it("from the press on the list asks by itself until the text is there; before it, it never asked", async () => {
    vi.useFakeTimers({ toFake: ["Date", "setTimeout", "clearTimeout"], now: NOW });
    const wait = (ms: number) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });
    await show();
    const before = callsOf("library_refresh").length;
    await wait(30_000);
    expect(callsOf("library_refresh")).toHaveLength(before);
    transcripts["tr-call"] = makeTranscript({ id: "tr-call", status: "pending", segments: [] });
    await synced([asked(), OTHER]);
    transcripts["tr-call"] = WORDS;
    respond("library_refresh", [written, OTHER]);
    await wait(5_000);
    expect(row().querySelector(".item-sub")).toHaveTextContent(/^1:23 · Harbour Works$/);
  });

  it("no minutes left in the plan: the question says so and nothing can start", async () => {
    estimate(2, 0);
    await show();
    await open();
    const question = await press();
    expect(question).toHaveAccessibleDescription("About 2 minutes of the 0 minutes left this month. That is more than is left, so nothing will start. Pick fewer recordings.");
    expect(within(question).getByRole("button", { name: "Transcribe" })).toBeDisabled();
    fireEvent.click(within(question).getByRole("button", { name: "Cancel" }));
    expect(screen.queryByRole("dialog", QUESTION)).toBeNull();
    expect(callsOf("sessions_transcribe")).toHaveLength(0);
    expect(page().getByRole("button", { name: "Transcribe" })).toBeEnabled();
  });

  it("minutes used up meanwhile: the refusal stands in the question, and it stays audio only", async () => {
    estimate(2, 2);
    fail("sessions_transcribe", "This needs 2 minutes and no minutes are left this month.");
    const { notify } = await show();
    await open();
    const question = await press();
    fireEvent.click(within(question).getByRole("button", { name: "Transcribe" }));
    await flushAsync();
    expect(question).toHaveAccessibleDescription("This needs 2 minutes and no minutes are left this month.");
    expect(notify).not.toHaveBeenCalled();
    expect(row()).toHaveTextContent("Audio only");
    expect(page().getByRole("button", { name: "Transcribe" })).toBeInTheDocument();
  });

  it("a plan that transcribes with the person's own key: the way to add it, and nothing starts", async () => {
    fail("sessions_transcribe_estimate", "This plan transcribes with your own Groq key. Add it in Settings › Transcription key.");
    const opened = vi.fn();
    const listen = (e: Event) => opened((e as CustomEvent<string>).detail);
    window.addEventListener(OPEN_SECTION_EVENT, listen);
    try {
      await show();
      await open();
      const question = await press();
      expect(within(question).queryByRole("button", { name: "Transcribe" })).toBeNull();
      fireEvent.click(within(question).getByRole("button", { name: "Add my Groq key" }));
      expect(opened).toHaveBeenCalledWith("transcription-key");
      expect(callsOf("sessions_transcribe")).toHaveLength(0);
    } finally {
      window.removeEventListener(OPEN_SECTION_EVENT, listen);
    }
  });

  it("offline: the question says so, nothing can start, and it is still audio only", async () => {
    fail("sessions_transcribe_estimate", "You're offline. Check your internet connection and try again.");
    await show();
    await open();
    const question = await press();
    expect(question).toHaveAccessibleDescription("You're offline. Check your internet connection and try again.");
    expect(within(question).getByRole("button", { name: "Transcribe" })).toBeDisabled();
    fireEvent.keyDown(question, { key: "Escape" });
    await flushAsync();
    expect(screen.queryByRole("dialog", QUESTION)).toBeNull();
    // Esc closed the question alone: the recording is still open, and its button has the keyboard again.
    expect(page().getByRole("button", { name: "Transcribe" })).toHaveFocus();
    expect(callsOf("sessions_transcribe")).toHaveLength(0);
  });

  it("one that somebody started elsewhere meanwhile: nothing starts a second time, and the list brings its state", async () => {
    respond("sessions_transcribe_estimate", { minutes: 0, minutes_left: 120, items: [] });
    respond("sessions_transcribe", { started: [], skipped: [{ id: "call", code: "not_audio_only" }], minutes: 0 });
    const { notify } = await show();
    await open();
    const question = await press();
    fireEvent.click(within(question).getByRole("button", { name: "Transcribe" }));
    transcripts["tr-call"] = makeTranscript({ id: "tr-call", status: "pending", segments: [] });
    await synced([asked(), OTHER]);
    expect(notify).toHaveBeenCalledWith("Nothing to transcribe · 1 skipped (already transcribed or no audio)", false, anyTarget);
    expect(row()).toHaveTextContent("Transcribing…");
    expect(page().queryByRole("button", { name: "Transcribe" })).toBeNull();
  });

  it("the question is for the recording it was pressed on, and goes with it", async () => {
    estimate(2, 120);
    respond("sessions_transcribe", { started: ["call"], skipped: [], minutes: 2 });
    await show([call(), call({ id: "second", title: "Call with Sana", duration_ms: 61_000 })]);
    await open();
    await press();
    // The player goes on under the question, and the page is drawn again with every tick: the minutes are asked for once.
    const sound = screen.getByTestId("player") as HTMLAudioElement;
    for (const at of [1, 2, 3]) {
      Object.defineProperty(sound, "currentTime", { configurable: true, writable: true, value: at });
      fireEvent.timeUpdate(sound);
    }
    await flushAsync();
    expect(callsOf("sessions_transcribe_estimate")).toEqual([{ ids: ["call"] }]);
    await open("Call with Sana");
    expect(screen.queryByRole("dialog", QUESTION)).toBeNull();
  });

  it("a recording a teammate sent: it says that there is no text, and only its owner can have one made", async () => {
    const session = call({ id: "theirs", title: "Call with Omar" });
    respond("shared_with_me", { data: [{ id: "sh1", kind: "session", from: { name: "Imran" }, note: null, title: "Call with Omar", sent_at: null, saved_at: null, client: null, session }] });
    await show([OTHER], { smartFolder: "shared" });
    fireEvent.click(await screen.findByRole("button", { name: "Open" }));
    await flushAsync();
    expect(page().getByText("Audio only. No transcript yet.")).toBeInTheDocument();
    expect(page().queryByRole("button", { name: "Transcribe" })).toBeNull();
  });

  it("a phone's call that had live captions: they can be read, no final text is called pending, and Transcribe stands beside them", async () => {
    transcripts["tr-live"] = makeTranscript({ id: "tr-live", kind: "live", segments: [{ channel: 2, speaker: "Client", start_ms: 0, end_ms: 4_000, text: "Good morning from the phone." }] });
    const captions = { live_available: true, live_transcript_id: "tr-live", preview: "Good morning from the phone." };
    estimate(2, null);
    respond("sessions_transcribe", { started: ["call"], skipped: [], minutes: 2 });
    await show([call({ source_device: "phone", source_device_label: "Phone" }, captions), OTHER]);
    expect(row()).toHaveTextContent("Audio only");
    await open();
    expect(page().getByText("Good morning from the phone.")).toBeInTheDocument();
    expect(page().getByText("Live captions")).toBeInTheDocument();
    expect(detail()).not.toHaveTextContent(/pending/);
    const question = await press();
    expect(question).toHaveAccessibleDescription("About 2 minutes.");
    fireEvent.click(within(question).getByRole("button", { name: "Transcribe" }));
    await flushAsync();
    await synced([asked(captions), OTHER]);
    expect(callsOf("sessions_transcribe")).toEqual([{ ids: ["call"] }]);
    // Now one is pending.
    expect(page().getByText("Live captions (final transcript pending)")).toBeInTheDocument();
    expect(page().queryByRole("button", { name: "Transcribe" })).toBeNull();
  });

  it("one whose text failed keeps today's words and its Try again", async () => {
    transcripts["tr-call"] = makeTranscript({ id: "tr-call", status: "failed", segments: [], error: null, error_code: "provider_timeout" });
    await show([call({ status: "failed", facets: { status: "failed", state: "failed" } }, { final_status: "failed", final_transcript_id: "tr-call", final_error_code: "provider_timeout" }), OTHER]);
    expect(row().querySelector(".item-sub")).toHaveTextContent(/^Transcription failed$/);
    await open();
    expect(page().getByText("Transcription failed.")).toBeInTheDocument();
    expect(page().getByRole("button", { name: "Try again" })).toBeEnabled();
    expect(page().queryByRole("button", { name: "Transcribe" })).toBeNull();
    expect(detail()).not.toHaveTextContent(/Audio only/);
  });

  it("what is not audio only never says so: one just asked for, and one still on its way up", async () => {
    const claimed = call({ id: "claimed", title: "Just asked for", status: "processing", facets: { status: "processing", state: "transcribing" } });
    const going = call({ id: "going", title: "On its way", status: "uploading", facets: { status: "processing", state: "waiting_to_upload" } });
    await show([claimed, going]);
    await open("Just asked for");
    expect(page().getByText("Transcribing…")).toBeInTheDocument();
    expect(detail()).not.toHaveTextContent(/Audio only/);
    await open("On its way");
    expect(page().getByText("Waiting for the recording to finish uploading from the device that made it.")).toBeInTheDocument();
    expect(detail()).not.toHaveTextContent(/Audio only/);
    expect(page().queryByRole("button", { name: "Transcribe" })).toBeNull();
  });

  it("in Urdu: the state, the page, its button and the question", async () => {
    try {
      await setLanguage("ur", { root: false });
      estimate(2, 120);
      await show();
      expect(row()).toHaveTextContent("صرف آڈیو");
      await open();
      expect(page().getByText("صرف آڈیو")).toBeInTheDocument();
      fireEvent.click(page().getByRole("button", { name: "ٹرانسکرائب کریں" }));
      expect(await screen.findByRole("dialog", { name: "یہ ریکارڈنگ ٹرانسکرائب کریں؟" })).toBeInTheDocument();
      await flushAsync();
    } finally {
      resetLanguageForTests();
    }
  });
});

describe("the player of a recording without a text (MX-219)", () => {
  const sound = () => screen.getByTestId("player") as HTMLAudioElement;
  const time = () => detail().querySelector(".player-time")?.textContent;
  const at = (seconds: number) => {
    Object.defineProperty(sound(), "currentTime", { configurable: true, writable: true, value: seconds });
    fireEvent.timeUpdate(sound());
  };
  const guess = (seconds: number, event: "loadedMetadata" | "durationChange") => {
    Object.defineProperty(sound(), "duration", { configurable: true, value: seconds });
    fireEvent[event](sound());
  };

  it("the clock runs, and jumps with 10 s back and forward", async () => {
    await show();
    await open();
    expect(time()).toBe("0:00 / 1:23");
    fireEvent.play(sound());
    at(12.4);
    expect(time()).toBe("0:12 / 1:23");
    fireEvent.click(page().getByRole("button", { name: "Forward 10 seconds" }));
    expect(time()).toBe("0:22 / 1:23");
    fireEvent.click(page().getByRole("button", { name: "Back 10 seconds" }));
    expect(time()).toBe("0:12 / 1:23");
    // Skip silence has no lines to go by: the sound plays on where it is.
    Object.defineProperty(sound(), "paused", { configurable: true, get: () => false });
    fireEvent.click(page().getByLabelText("Skip silence"));
    at(30);
    expect(time()).toBe("0:30 / 1:23");
  });

  it("the length is the recording's from the start, whatever the web view guesses while the file loads", async () => {
    await show();
    await open();
    guess(170, "loadedMetadata");
    expect(time()).toBe("0:00 / 1:23");
    guess(121, "durationChange");
    expect(time()).toBe("0:00 / 1:23");
    guess(83.2, "durationChange");
    expect(time()).toBe("0:00 / 1:23");
  });

  it("without a length from the server it is the file's, as it gets to know it", async () => {
    await show([call({ duration_ms: null })]);
    await open();
    expect(time()).toBe("0:00 / 0:00");
    guess(121, "loadedMetadata");
    guess(83.2, "durationChange");
    expect(time()).toBe("0:00 / 1:23");
  });

  it("a file a little longer than what was measured: the clock never passes the length", async () => {
    await show();
    await open();
    at(84.6);
    await waitFor(() => expect(time()).toBe("1:24 / 1:24"));
  });
});
