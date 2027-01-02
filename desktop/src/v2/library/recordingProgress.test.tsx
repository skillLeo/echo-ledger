// The v2 recording page's remaining parts against classic's recording view (docs/v2/audit/parity.csv DT-REC-033,
// DT-REC-034, DT-REC-037, DT-REC-044, DT-REC-049, DT-REC-058, DT-REC-071, DT-REC-088, DT-REC-104, DT-REC-105): the
// steps and Notify me when ready, Improve over a quick transcript, Current / Previous, Filed by, the Groq key, the
// converting bar, speaker turns, and the offers after an edit. Each asserts the command sent and what the page shows.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem, TranscriptDetail, TranscriptViewsState } from "../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makeTranscript, makeUploadItem } from "../../test/fixtures";
import { forgetTook } from "../../lib/took";
import { LibraryV2 } from "./LibraryV2";
import { resetReadyIn } from "./readyIn";
import { NOTIFY_ASKED } from "./recordingExtras";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 10, 17, 15, 0);
const call = (extra: Partial<LibraryItem> = {}, transcript: Partial<NonNullable<LibraryItem["transcript"]>> = {}): LibraryItem => makeItem("bilal", {
  title: "Bilal Usmani", started_at: new Date(2026, 10, 17, 11, 42).toISOString(), duration_ms: 3_730_000, language: "ur", screen_count: 0,
  transcript: { final_status: "completed", final_transcript_id: "tr-bilal", live_available: false, preview: "Hello", ...transcript },
  ...extra,
});
const ACME = { id: "p1", name: "Acme" } as LibraryItem["client"];

const SOUND = "https://ledger.example.com/a.m4a";
async function open(item: LibraryItem, transcript: TranscriptDetail | null = makeTranscript({ id: "tr-bilal" }), playback_url: string | null = SOUND) {
  respond("library_list", [item]);
  respond("library_refresh", [item]);
  respond("session_detail", { playback_url, speaker_names: { Client: "Bilal" } });
  // null: the test answers transcript_detail itself.
  if (transcript) respond("transcript_detail", transcript);
  render(<LibraryV2 />);
  await act(flushAsync);
  fireEvent.click(screen.getByRole("button", { name: "Bilal Usmani" }));
  await act(flushAsync);
}
const toast = () => screen.getByRole("status", { name: "Notifications" });
const lines = () => [...screen.getByRole("list", { name: "Transcript" }).querySelectorAll(".el-segment__text")].map((p) => p.textContent);

beforeEach(() => {
  resetTauriMock();
  forgetTook();
  resetReadyIn();
  vi.useFakeTimers({ toFake: ["Date"] });
  vi.setSystemTime(NOW);
  Object.assign(HTMLMediaElement.prototype, { play: vi.fn(() => Promise.resolve()), pause: vi.fn() });
});

describe("the recording page's progress", () => {
  it("DT-REC-033: Upload · Transcribe · Improve while transcribing, the running one marked; none once it is ready", async () => {
    await open(call({ status: "processing" }, { final_status: "processing", final_progress: { done: 1, total: 3, eta_seconds: 40 } }),
      makeTranscript({ id: "tr-bilal", status: "processing", segments: [] }));
    const steps = within(screen.getByRole("list", { name: "Progress" }));
    expect(steps.getAllByRole("listitem").map((li) => li.textContent)).toEqual(["Uploaded (done)", "Transcribing… part 2 of 3", "Improve"]);
    expect(steps.getByText(/^Transcribing…/).closest("li")).toHaveAttribute("aria-current", "step");
    expect(steps.getByText("Uploaded").closest("li")).toHaveClass("el-rec-step--done");
  });

  it("MX-219: one kept as audio only is at no step and offers no notification: nobody asked for its text, so only Transcribe stands there", async () => {
    const kept = { status: "audio_only", duration_ms: 83_000, facets: { status: "not_transcribed", state: "audio_only" } };
    const none = { final_status: null, final_transcript_id: null, preview: null };
    await open(call(kept, none), null);
    expect(screen.getByRole("heading", { name: "Audio only" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Transcribe" })).toBeEnabled();
    expect(screen.queryByTestId("recording-steps")).toBeNull();
    expect(screen.queryByRole("button", { name: "Notify me when ready" })).toBeNull();
    expect(document.querySelector("[data-v2=library] main, [data-v2=library]")).not.toHaveTextContent(/Transcribing/);
    // A phone's call that had live captions: no final transcript is pending either.
    const captions = { ...none, live_available: true, live_transcript_id: "tr-live", preview: "Good morning." };
    respond("transcript_detail", makeTranscript({ id: "tr-live", kind: "live", segments: [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 900, text: "Good morning." }] }));
    respond("library_list", [call(kept, captions)]);
    await act(() => emitEvent("library:updated", 1));
    await act(flushAsync);
    expect(screen.getByTestId("live-line")).toHaveTextContent(/^Live captions$/);
  });

  it("DS-11: each step has the list's sign: a tick, the ring of the running one as far as its parts are done, an empty circle", async () => {
    await open(call({ status: "processing" }, { final_status: "processing", final_progress: { done: 1, total: 4, eta_seconds: 40 } }),
      makeTranscript({ id: "tr-bilal", status: "processing", segments: [] }));
    const [uploaded, transcribing, improve] = within(screen.getByRole("list", { name: "Progress" })).getAllByRole("listitem");
    expect(uploaded.querySelector(".el-icon")).not.toBeNull();
    expect(within(transcribing).getByRole("progressbar", { name: "Transcribing" })).toHaveAttribute("aria-valuenow", "25");
    expect(improve.querySelector(".el-ring")).toHaveAttribute("aria-hidden", "true");
    // Said by the steps alone: no chip beside the facts says it again.
    expect(within(document.querySelector(".el-page__meta") as HTMLElement).queryByText("Transcribing…")).toBeNull();
  });

  it("DS-11: while it goes up from this computer the page says how far, and doesn't offer a Transcribe the server refuses", async () => {
    respond("upload_list", [makeUploadItem("u1", { imported: true, title: "Bilal Usmani", state: "uploading", progress: 42, sessionId: "bilal" })]);
    await open(call({ status: "uploading" }, { final_status: null, final_transcript_id: null, preview: null }), null);
    const step = within(screen.getByRole("list", { name: "Progress" })).getAllByRole("listitem")[0];
    expect(step).toHaveTextContent("Uploading… 42%");
    expect(step).toHaveAttribute("aria-current", "step");
    expect(screen.queryByRole("heading", { name: "Uploading" }), "the step says it").toBeNull();
    expect(screen.queryByRole("button", { name: "Transcribe" })).toBeNull();
    expect(document.body).not.toHaveTextContent("Waiting to upload");
    await act(() => emitEvent("uploads:changed", [makeUploadItem("u1", { imported: true, title: "Bilal Usmani", state: "uploading", progress: 58, sessionId: "bilal" })]));
    expect(step).toHaveTextContent("Uploading… 58%");
    // A call goes up in up to three files: a percent of one of them is no percent of the call.
    await act(() => emitEvent("uploads:changed", [makeUploadItem("u1", { title: "Bilal Usmani", state: "uploading", progress: 100, sessionId: "bilal" })]));
    expect(step).toHaveTextContent(/^Uploading…$/);
  });

  it("DS-11: an imported film says that its transcript comes by itself; a recording from a phone that it waits for it", async () => {
    respond("upload_list", [makeUploadItem("u1", { imported: true, title: "Bilal Usmani", state: "queued", sessionId: "bilal" })]);
    await open(call({ status: "uploading" }, { final_status: null, final_transcript_id: null, preview: null }), null);
    expect(pageText().match(/Waiting to upload/g)).toHaveLength(1);
    expect(screen.getByText("The transcript appears here when it is ready. You can keep working meanwhile.")).toBeInTheDocument();
    await act(() => emitEvent("uploads:changed", []));
    expect(screen.getByText("Waiting for the recording to finish uploading from the device that made it.")).toBeInTheDocument();
  });

  const film = (over: Partial<LibraryItem> = {}) => call({ source_app: "voice_note", source_app_label: "Voice note", file_name: "WhatsApp Video 2027-01-01 at 09.14.22", duration_ms: null, ...over });
  const NOTHING = { final_status: null, final_transcript_id: null, preview: null };
  const pageText = () => document.querySelector("[data-v2=library]")!.textContent ?? "";

  it("DS-11: a film's page while it goes up: it is a video, nothing that can't be played stands there, and what goes on is said once", async () => {
    const going = (progress: number) => [makeUploadItem("u1", { imported: true, sourceApp: "voice_note", title: "Bilal Usmani", state: "uploading", progress, sessionId: "bilal" })];
    respond("upload_list", going(42));
    await open(film({ status: "uploading", transcript: null }), null, null);
    expect(pageText()).not.toContain("Voice note");
    expect(screen.getByText(/^Video · /)).toBeInTheDocument();
    expect(pageText().match(/Uploading/g)).toHaveLength(1);
    expect(within(screen.getByRole("list", { name: "Progress" })).getAllByRole("listitem")[0]).toHaveTextContent(/^Uploading… 42%$/);
    expect(screen.getByText("The transcript appears here when it is ready. You can keep working meanwhile.")).toBeInTheDocument();
    for (const name of ["Play", "Transcribe"]) expect(screen.queryByRole("button", { name })).toBeNull();
    expect(document.querySelector(".el-page__player")).toBeNull();
    fireEvent.click(screen.getByRole("tab", { name: "Details" }));
    expect(pageText()).not.toContain("Voice note");
    fireEvent.click(screen.getByRole("tab", { name: "Transcript" }));
    // The server has its sound: it can be played now, and the page asks for it.
    const asked = callsOf("session_detail").length;
    respond("session_detail", { playback_url: SOUND, speaker_names: {} });
    const there = film({ status: "processing", transcript: { ...call().transcript!, ...NOTHING, final_status: "processing" } });
    respond("library_list", [there]);
    respond("library_refresh", [there]);
    respond("upload_list", []);
    await act(() => emitEvent("uploads:changed", []));
    await act(() => emitEvent("library:updated", null));
    await act(flushAsync);
    expect(callsOf("session_detail").length).toBeGreaterThan(asked);
    expect(screen.getByRole("button", { name: "Play" })).toBeInTheDocument();
  });

  it("DS-11: transcribing is said once too, with its parts, and when it will be ready as at its row; the transcript's place says only that it comes", async () => {
    window.localStorage.setItem("echoledger-took", JSON.stringify({ at: NOW.getTime(), took: [{ sound: 30, words: 270, views: 180 }] }));
    forgetTook({ restart: true });
    await open(call({ status: "processing" }, { final_status: "processing", final_progress: { done: 1, total: 4, eta_seconds: 40 } }),
      makeTranscript({ id: "tr-bilal", status: "processing", segments: [] }));
    expect(within(screen.getByRole("list", { name: "Progress" })).getAllByRole("listitem")[1]).toHaveTextContent(/^Transcribing… part 2 of 4$/);
    // The server's 40 seconds, and 62 minutes of sound at six seconds each for its Roman Urdu.
    expect(screen.getByTestId("ready-in")).toHaveTextContent(/^Ready in about 7 min$/);
    expect(pageText()).not.toMatch(/left/);
    expect(pageText().match(/Transcribing/g)).toHaveLength(1);
    expect(screen.getByText("The transcript appears here when it is ready. You can keep working meanwhile.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Play" }), "its sound is there").toBeInTheDocument();
  });

  it("DS-11: the player draws no wave before there are words to draw it from: no flat line, no dashes, though it has bookmarks and can play", async () => {
    await open(call({ status: "processing" }, { final_status: "processing" }), makeTranscript({ id: "tr-bilal", status: "processing", segments: [] }));
    expect(screen.getByRole("button", { name: "Play" })).toBeInTheDocument();
    expect(screen.getByRole("slider", { name: "Position" })).toBeInTheDocument();
    expect(screen.queryByTestId("waveform")).toBeNull();
    // Its words come, and the wave with them.
    respond("transcript_detail", makeTranscript({ id: "tr-bilal" }));
    await act(() => emitEvent("library:updated", null));
    const ready = call();
    respond("library_list", [ready]);
    respond("library_refresh", [ready]);
    await act(() => emitEvent("library:updated", null));
    await act(flushAsync);
    expect(screen.getByTestId("waveform").querySelectorAll(".el-wave__bar").length).toBeGreaterThan(0);
  });

  it("DS-11: an upload that stopped says on its page that it did and why, with one Try again; nothing there says that it goes up", async () => {
    respond("upload_retry", undefined);
    const stopped = makeUploadItem("u1", { imported: true, title: "Bilal Usmani", state: "failed", progress: 60, sessionId: "bilal", lastError: "This file is too large for the server." });
    respond("upload_list", [stopped]);
    await open(call({ status: "uploading" }, { final_status: null, final_transcript_id: null, preview: null }), null);
    const place = screen.getByRole("heading", { name: "Couldn't upload" }).parentElement as HTMLElement;
    expect(place).toHaveTextContent("This file is too large for the server. It is still on this computer.");
    expect(document.querySelector("[data-v2=library]")).not.toHaveTextContent(/Uploading|Waiting to upload|appears here/);
    expect(screen.queryByRole("list", { name: "Progress" }), "no step is running").toBeNull();
    expect(screen.queryByRole("button", { name: "Notify me when ready" })).toBeNull();
    expect(screen.getAllByRole("button", { name: "Try again" })).toHaveLength(1);
    fireEvent.click(within(place).getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(callsOf("upload_retry")).toEqual([{ id: "u1" }]);
    await act(() => emitEvent("uploads:changed", [{ ...stopped, state: "queued", lastError: null }]));
    expect(screen.queryByRole("heading", { name: "Couldn't upload" })).toBeNull();
    expect(screen.getByRole("list", { name: "Progress" })).toHaveTextContent("Waiting to upload");
  });

  it("DS-11: one kept here for a full storage says that it waits for space, and how to get some", async () => {
    respond("upload_list", [makeUploadItem("u1", { imported: true, title: "Bilal Usmani", state: "storage_full", progress: 60, sessionId: "bilal", storageFullAt: NOW.toISOString(), storageFullDays: 7 })]);
    await open(call({ status: "uploading" }, { final_status: null, final_transcript_id: null, preview: null }), null);
    const place = screen.getByRole("heading", { name: "Waiting for space" }).parentElement as HTMLElement;
    expect(place).toHaveTextContent("When storage is full, new recordings stay on this computer until there's space, then upload.");
    expect(within(place).getByRole("button", { name: "Free up space" })).toBeInTheDocument();
    expect(document.querySelector("[data-v2=library]")).not.toHaveTextContent(/Uploading|Waiting to upload|appears here/);
    expect(screen.queryByRole("list", { name: "Progress" })).toBeNull();
  });

  it("DT-REC-033: the steps have their own classes, never the Home checklist's", () => {
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    // .el-steps / .el-step belong to the get-started checklist and Setup: one rule each, none from the recording page.
    expect(css.match(/^\.el-steps \{/gm)).toHaveLength(1);
    expect(css.match(/^\.el-step \{/gm)).toHaveLength(1);
    expect(css).toMatch(/^\.el-rec-steps \{/m);
  });

  it("DT-REC-033: no steps on a recording that is ready", async () => {
    await open(call());
    expect(screen.queryByRole("list", { name: "Progress" })).toBeNull();
  });

  it("DT-REC-034: Notify me when ready asks the core for this recording, then says it will; a refusal is said", async () => {
    respond("notify_when_ready", undefined);
    await open(call({ status: "processing" }, { final_status: "processing" }), makeTranscript({ id: "tr-bilal", status: "processing", segments: [] }));
    fireEvent.click(screen.getByRole("button", { name: "Notify me when ready" }));
    await act(flushAsync);
    expect(callsOf("notify_when_ready")).toEqual([{ sessionId: "bilal" }]);
    expect(screen.getByText(NOTIFY_ASKED)).toHaveAttribute("role", "status");
    expect(screen.queryByRole("button", { name: "Notify me when ready" })).toBeNull();
  });

  it("DT-REC-034: a Notify that fails says why and keeps the button", async () => {
    fail("notify_when_ready", "Notifications are off for EchoLedger.");
    await open(call({ status: "processing" }, { final_status: "processing" }), makeTranscript({ id: "tr-bilal", status: "processing", segments: [] }));
    fireEvent.click(screen.getByRole("button", { name: "Notify me when ready" }));
    await act(flushAsync);
    expect(toast()).toHaveTextContent("Notifications are off for EchoLedger.");
    expect(screen.getByRole("button", { name: "Notify me when ready" })).toBeInTheDocument();
  });

  it("DT-REC-071: the Roman Urdu view being written shows Improving in the steps and a bar with its percent", async () => {
    const making: TranscriptViewsState = {
      status: "making", available: ["roman", "urdu", "english"], default: "roman", progress: { roman: { done: 6, total: 10 } }, model: "m", made_at: null, error: null,
      roman: null, english: null, urdu: null,
    };
    respondWith("transcript_views", () => making);
    await open(call({}, { views: { status: "making", default: "roman", progress: {} } }),
      makeTranscript({ id: "tr-bilal", language: "ur", views: { available: ["roman", "urdu", "english"], default: "roman", status: "making", progress: { roman: { done: 6, total: 10 } } } }));
    await act(flushAsync);
    expect(screen.getByTestId("converting-line")).toHaveTextContent("Converting to Roman Urdu… 60%");
    const bar = screen.getByRole("progressbar", { name: "Converting to Roman Urdu…" });
    expect(bar).toHaveAttribute("aria-valuenow", "60");
    expect(within(screen.getByRole("list", { name: "Progress" })).getByText("Improving").closest("li")).toHaveAttribute("aria-current", "step");
    // The transcript itself is readable meanwhile.
    expect(lines()[0]).toBe("Hello, this is Sam.");
  });
});

describe("the recording page's engine and versions", () => {
  it("DT-REC-037, RTX-01: a quick transcript (a backup engine wrote it) offers Improve, which opens its sheet", async () => {
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }));
    const line = screen.getByTestId("improve");
    expect(line).toHaveTextContent("This is a quick transcript. Make a better one?");
    fireEvent.click(within(line).getByRole("button", { name: "Improve" }));
    expect(screen.getByRole("dialog", { name: "Improve transcript" })).toBeInTheDocument();
    expect(callsOf("session_retranscribe")).toEqual([]);
  });

  it("DT-REC-037: no Improve line for the preferred engine, or while it is transcribed again", async () => {
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: false }));
    expect(screen.queryByTestId("improve")).toBeNull();
  });

  it("DT-REC-037: a quick transcript being transcribed again has no Improve line", async () => {
    await open(call({ status: "processing" }, { final_status: "processing" }), makeTranscript({ id: "tr-bilal", backup_engine: true }));
    expect(screen.queryByTestId("improve")).toBeNull();
    expect(screen.getByRole("list", { name: "Progress" })).toBeInTheDocument();
  });

  it("DT-REC-044: after Re-transcribe as, Current / Previous (Urdu) switches the transcript shown", async () => {
    respondWith("transcript_detail", ({ id }) => (id === "tr-old"
      ? makeTranscript({ id: "tr-old", language: "ur", segments: [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 2000, text: "Purana transcript." }] })
      : makeTranscript({ id: "tr-bilal" })));
    await open(call({}, { alternate_status: "completed", alternate_transcript_id: "tr-old", alternate_language: "ur" }), null);
    const version = screen.getByRole("radiogroup", { name: "Version" });
    expect(within(version).getByRole("radio", { name: "Current" })).toBeChecked();
    expect(lines()[0]).toBe("Hello, this is Sam.");
    fireEvent.click(within(version).getByRole("radio", { name: "Previous (Urdu)" }));
    await act(flushAsync);
    expect(callsOf("transcript_detail").at(-1)).toEqual({ id: "tr-old" });
    expect(lines()).toEqual(["Purana transcript."]);
    fireEvent.click(within(screen.getByRole("radiogroup", { name: "Version" })).getByRole("radio", { name: "Current" }));
    await act(flushAsync);
    expect(callsOf("transcript_detail").at(-1)).toEqual({ id: "tr-bilal" });
    expect(lines()[0]).toBe("Hello, this is Sam.");
  });

  it("DT-REC-044: no Version switch without a kept previous transcript", async () => {
    await open(call({}, { alternate_status: "processing", alternate_transcript_id: "tr-old" }));
    expect(screen.queryByRole("radiogroup", { name: "Version" })).toBeNull();
  });

  it("DT-REC-058: failed for want of a Groq key: Add my Groq key opens Settings there; a refused key says Check my Groq key", async () => {
    const opened: string[] = [];
    const listen = (e: Event) => opened.push((e as CustomEvent<string>).detail);
    window.addEventListener("echoledger:open-settings-section", listen);
    try {
      await open(call({ status: "failed" }, { final_status: "failed", final_error_code: "needs_transcription_key" }),
        makeTranscript({ id: "tr-bilal", status: "failed", error_code: "needs_transcription_key", segments: [] }));
      expect(screen.getByText("This recording wasn't transcribed. Add your Groq key in Settings › Transcription key.")).toBeInTheDocument();
      fireEvent.click(screen.getByRole("button", { name: "Add my Groq key" }));
      expect(opened).toEqual(["transcription-key"]);
      // Trying again can't fix it: no Try again beside it.
      expect(screen.queryByRole("button", { name: "Try again" })).toBeNull();
    } finally {
      window.removeEventListener("echoledger:open-settings-section", listen);
    }
  });

  it("DT-REC-058: a key Groq refused offers Check my Groq key", async () => {
    await open(call({ status: "failed" }, { final_status: "failed", final_error_code: "own_key_rejected" }),
      makeTranscript({ id: "tr-bilal", status: "failed", error_code: "own_key_rejected", segments: [] }));
    expect(screen.getByRole("button", { name: "Check my Groq key" })).toBeInTheDocument();
    expect(screen.getByText(/Groq did not accept your key/)).toBeInTheDocument();
  });
});

describe("the recording page's project lines and transcript", () => {
  /** Why it stands in its project is said in Details, under the project. */
  const details = async () => {
    fireEvent.click(screen.getByRole("tab", { name: "Details" }));
    await act(flushAsync);
  };

  it("DT-REC-049: Filed by rule names the project's rule that matched; Filed by contact says why", async () => {
    respond("client_rules", { data: [{ id: 7, kind: "title", value: "Bilal" }] });
    await open(call({ client: ACME, filed_by: "rule" }));
    expect(screen.queryByTestId("filed-by")).toBeNull();
    await details();
    expect(callsOf("client_rules")).toEqual([{ id: "p1" }]);
    expect(screen.getByText("Project").nextElementSibling).toContainElement(screen.getByTestId("filed-by"));
    expect(screen.getByTestId("filed-by")).toHaveTextContent("Filed by rule: title contains Bilal");
  });

  it("DT-REC-049: filed by contact, and nothing for a recording moved by hand", async () => {
    await open(call({ client: ACME, filed_by: "contact" }));
    await details();
    expect(screen.getByTestId("filed-by")).toHaveTextContent("Filed by contact: the caller is one of Acme's contacts");
    expect(callsOf("client_rules")).toEqual([]);
  });

  it("DT-REC-049: a recording moved by hand has no Filed by line", async () => {
    await open(call({ client: ACME, filed_by: "user" }));
    await details();
    expect(screen.queryByTestId("filed-by")).toBeNull();
  });

  it("DT-REC-088: each turn starts with the speaker's avatar and name; the lines after it keep the name for screen readers only", async () => {
    const segments = [
      { channel: 1, speaker: "Me", start_ms: 0, end_ms: 2_000, text: "Hello." },
      { channel: 1, speaker: "Me", start_ms: 2_000, end_ms: 4_000, text: "Can you hear me?" },
      { channel: 2, speaker: "Client", start_ms: 5_000, end_ms: 7_000, text: "Yes, clearly." },
      { channel: 1, speaker: "Me", start_ms: 8_000, end_ms: 9_000, text: "Good." },
    ];
    await open(call(), makeTranscript({ id: "tr-bilal", segments }));
    const items = within(screen.getByRole("list", { name: "Transcript" })).getAllByRole("listitem");
    expect(items.map((li) => li.classList.contains("el-segment--cont"))).toEqual([false, true, false, false]);
    expect(items.map((li) => li.querySelector(".el-avatar")?.textContent ?? null)).toEqual(["M", null, "B", "M"]);
    // The continuing line's name is there for screen readers, hidden on screen; its play button still says who.
    expect(within(items[1]).getByText("Me")).toHaveClass("el-visually-hidden");
    expect(within(items[1]).getByRole("button", { name: "Play from 0:02 · Me" })).toBeInTheDocument();
    expect(within(items[2]).getByText("Bilal")).not.toHaveClass("el-visually-hidden");
  });
});

describe("the offers after an edit", () => {
  const edit = async (from: string, to: string) => {
    fireEvent.click(screen.getByRole("button", { name: "Edit text" }));
    fireEvent.click(screen.getByRole("button", { name: `Edit line 1: ${from}` }));
    const box = screen.getByRole("textbox", { name: "Edit line" });
    fireEvent.change(box, { target: { value: to } });
    fireEvent.keyDown(box, { key: "Enter", metaKey: true });
    await act(flushAsync);
  };
  const edited = (text: string, learn?: unknown[]) => ({ ...makeTranscript({ id: "tr-bilal", edited_at: "2026-11-17T14:00:00Z" }), segments: [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 4_000, text }], learn });

  it("DT-REC-104: Always write X as Y for Acme? Yes adds the project's rule; offers come one at a time; No drops it", async () => {
    respondWith("transcript_edit", ({ text }) => edited(text as string, [
      { from: "Akmi", to: "Acme", client_id: "p1", client_name: "Acme" },
      { from: "invois", to: "invoice", client_id: "p1", client_name: "Acme" },
    ]));
    respond("vocabulary_replace_add", { replacements: [] });
    await open(call({ client: ACME }));
    await edit("Hello, this is Sam.", "Hello, this is Sam from Acme.");
    const offer = screen.getByRole("group", { name: "Always write it this way" });
    expect(offer).toHaveTextContent("Always write Akmi as Acme for Acme?");
    // The rule's offer takes the vocabulary's place.
    expect(screen.queryByRole("group", { name: "Add to the vocabulary" })).toBeNull();
    fireEvent.click(within(offer).getByRole("button", { name: "Yes" }));
    await act(flushAsync);
    expect(callsOf("vocabulary_replace_add")).toEqual([{ from: "Akmi", to: "Acme", clientId: "p1" }]);
    expect(toast()).toHaveTextContent("Acme's transcripts will write “Acme” from now on");
    const next = screen.getByRole("group", { name: "Always write it this way" });
    expect(next).toHaveTextContent("Always write invois as invoice for Acme?");
    fireEvent.click(within(next).getByRole("button", { name: "No" }));
    await act(flushAsync);
    expect(callsOf("vocabulary_replace_add")).toHaveLength(1);
    expect(screen.queryByRole("group", { name: "Always write it this way" })).toBeNull();
  });

  it("DT-REC-105: new names typed in an edit are offered for the project's vocabulary; a press adds that word", async () => {
    respondWith("transcript_edit", ({ text }) => edited(text as string));
    respond("vocabulary_add", { keyterms: ["Qureshi"] });
    await open(call({ client: ACME }));
    await edit("Hello, this is Sam.", "Hello, this is Sam Qureshi from Faisalabad.");
    const offer = screen.getByRole("group", { name: "Add to the vocabulary" });
    expect(offer).toHaveTextContent("Add to Acme's vocabulary so the engine gets it right next time:");
    expect(within(offer).getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent)).toEqual([
      "Add Qureshi to the vocabulary", "Add Faisalabad to the vocabulary", "Not now",
    ]);
    fireEvent.click(within(offer).getByRole("button", { name: "Add Qureshi to the vocabulary" }));
    await act(flushAsync);
    expect(callsOf("vocabulary_add")).toEqual([{ term: "Qureshi", clientId: "p1" }]);
    expect(toast()).toHaveTextContent("Added “Qureshi” to the vocabulary");
    expect(within(offer).queryByRole("button", { name: "Add Qureshi to the vocabulary" })).toBeNull();
    fireEvent.click(within(offer).getByRole("button", { name: "Not now" }));
    expect(screen.queryByRole("group", { name: "Add to the vocabulary" })).toBeNull();
    expect(callsOf("vocabulary_add")).toHaveLength(1);
  });

  it("DT-REC-105: a word that couldn't be added says why and stays offered", async () => {
    respondWith("transcript_edit", ({ text }) => edited(text as string));
    fail("vocabulary_add", "The vocabulary is full.");
    await open(call());
    await edit("Hello, this is Sam.", "Hello, this is Sam Qureshi.");
    const offer = screen.getByRole("group", { name: "Add to the vocabulary" });
    expect(offer).toHaveTextContent("Add to the vocabulary so the engine gets it right next time:");
    fireEvent.click(within(offer).getByRole("button", { name: "Add Qureshi to the vocabulary" }));
    await act(flushAsync);
    expect(callsOf("vocabulary_add")).toEqual([{ term: "Qureshi", clientId: null }]);
    expect(toast()).toHaveTextContent("The vocabulary is full.");
    expect(within(offer).getByRole("button", { name: "Add Qureshi to the vocabulary" })).toBeInTheDocument();
  });
});
