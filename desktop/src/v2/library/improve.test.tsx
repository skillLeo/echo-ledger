// Improve a transcript on the recording page (RTX-01, contract 2.0.0-ab and -ac), as the phone has it: "This is a quick
// transcript. Make a better one?" [Improve] over a backup engine's transcript; one sheet (Language: Auto (recommended)
// or one picked, starting at the recording's own; Speakers: Auto · 2 · 3 or more, only where the server says they are
// used; "Uses about N min of your plan." from the server's estimate, none when it bills nothing);
// "Improving transcript… 35%" with Cancel, read every 3 s, never a floating message; "Better transcript ready" with
// ⋯ › Versions and "Use this version"; a failure that says the transcript is safe and why, with Try again where it helps.
// One hidden announcer says the start and the end; a late answer never undoes a newer one. No "backup" and no "Final
// transcript" on the page.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import type { ImproveJob, LibraryItem, TranscriptDetail } from "../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { IMPROVE_POLL_MS, improveLine, improveRefusal, improveStateOf, jobOf, takeJob } from "../../lib/improve";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import { dayMonth } from "../../lib/format";
import { CONNECTION_WORDS } from "../../lib/connection";
import { LibraryV2 } from "./LibraryV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 11, 11, 15, 0);
const call = (transcript: Partial<NonNullable<LibraryItem["transcript"]>> = {}): LibraryItem => makeItem("bilal", {
  title: "Bilal Usmani", started_at: new Date(2026, 11, 11, 11, 42).toISOString(), duration_ms: 23 * 60_000 + 30_000, language: "ur", screen_count: 0,
  transcript: { final_status: "completed", final_transcript_id: "tr-bilal", live_available: false, preview: "Hello", ...transcript },
});
const job = (status: ImproveJob["status"], progress: number, extra: Partial<ImproveJob> = {}): ImproveJob => ({
  id: "job-1", session_id: "bilal", status, progress, language: "ur", speakers: null, minutes: 24, transcript_id: "tr-new",
  previous_transcript_id: "tr-bilal", error_code: null, started_at: NOW.toISOString(), finished_at: null, ...extra,
});

/** GET /improve's answer, and the session's `improve` (2.0.0-ac): the job, the plan minutes an Improve would use, Speakers. */
type Offer = { estimate_minutes?: number | null; speakers_supported?: boolean };
const OFFER: Offer = { estimate_minutes: 24, speakers_supported: true };

async function open(item: LibraryItem = call(), transcript: TranscriptDetail = makeTranscript({ id: "tr-bilal", backup_engine: true }), improve: ImproveJob | null = null, offer: Offer | null = OFFER) {
  respond("library_list", [item]);
  respond("library_refresh", [item]);
  // offer null: the session's `improve` is null, a recording that is not the person's own.
  respond("session_detail", { playback_url: "https://ledger.example.com/a.m4a", speaker_names: {}, improve: offer === null ? null : { job: improve, ...offer } });
  respond("transcript_detail", transcript);
  render(<LibraryV2 />);
  await act(flushAsync);
  fireEvent.click(screen.getByRole("button", { name: "Bilal Usmani" }));
  await act(flushAsync);
}
const banner = () => screen.getByTestId("improve");
const announcer = () => screen.getByTestId("improve-announcer");
const menuLabels = () => {
  fireEvent.click(screen.getByRole("button", { name: "Recording actions" }));
  const labels = screen.getAllByRole("menuitem").map((m) => m.textContent ?? "");
  fireEvent.keyDown(document.activeElement ?? document.body, { key: "Escape" });
  return labels;
};
/** An answer the test lets go of later: [promise] for the mock, [resolve] to answer. */
function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason: unknown) => void;
  const promise = new Promise<T>((ok, no) => {
    resolve = ok;
    reject = no;
  });
  return { promise, resolve, reject };
}
const later = async (ms = IMPROVE_POLL_MS) => {
  await act(async () => {
    vi.advanceTimersByTime(ms);
  });
  await act(flushAsync);
};

beforeEach(() => {
  resetTauriMock();
  vi.useFakeTimers({ toFake: ["Date", "setTimeout", "clearTimeout", "setInterval", "clearInterval"] });
  vi.setSystemTime(NOW);
  Object.assign(HTMLMediaElement.prototype, { play: vi.fn(() => Promise.resolve()), pause: vi.fn() });
});
afterEach(() => {
  vi.useRealTimers();
  resetLanguageForTests();
});

describe("which line the page shows", () => {
  const ended = (status: ImproveJob["status"], minutesAgo: number) => job(status, 100, { finished_at: new Date(NOW.getTime() - minutesAgo * 60_000).toISOString() });

  it("how far a waiting or running one is, never 100 before it is done; Cancel only when it is not the only transcript", () => {
    expect(improveLine(job("waiting", 0), true, false, "tr-bilal")).toEqual({ kind: "running", progress: 0, cancellable: true });
    expect(improveLine(job("running", 35), false, false, "tr-bilal")).toEqual({ kind: "running", progress: 35, cancellable: true });
    expect(improveLine(job("running", 100), false, false, "tr-bilal")).toEqual({ kind: "running", progress: 99, cancellable: true });
    // The recording's only transcript (no previous one): the server cannot stop it, so no Cancel.
    expect(improveLine(job("running", 35, { previous_transcript_id: null }), false, false, null)).toEqual({ kind: "running", progress: 35, cancellable: false });
  });

  it("a recent end, or one the page saw; else Improve on a quick transcript", () => {
    const now = NOW.getTime();
    expect(improveLine(ended("done", 2), false, false, "tr-new", now)).toEqual({ kind: "done" });
    expect(improveLine(ended("done", 30), false, false, "tr-new", now)).toBeNull();
    expect(improveLine(ended("done", 30), false, true, "tr-new", now)).toEqual({ kind: "done" });
    expect(improveLine(ended("failed", 60), true, false, "tr-bilal", now)).toEqual({ kind: "failed", code: null, refusal: null });
    expect(improveLine({ ...ended("failed", 1), error_code: "provider_timeout" }, true, false, "tr-bilal", now)).toEqual({ kind: "failed", code: "provider_timeout", refusal: null });
    expect(improveLine(ended("failed", 25 * 60), true, false, "tr-bilal", now)).toEqual({ kind: "quick" });
    expect(improveLine(ended("cancelled", 1), true, false, "tr-bilal", now)).toEqual({ kind: "quick" });
    expect(improveLine(null, true, false, "tr-bilal", now)).toEqual({ kind: "quick" });
    expect(improveLine(null, false, false, "tr-bilal", now)).toBeNull();
  });

  it("\"Better transcript ready\" only over the transcript it made, never over the one it replaced", () => {
    const now = NOW.getTime();
    // The moment before the page reads the new one, an earlier version put back, or Versions' previous one shown: no
    // line while the end is recent (as the phone), not the quick offer back; after that, the offer.
    expect(improveLine(ended("done", 1), true, true, "tr-bilal", now)).toBeNull();
    expect(improveLine(ended("done", 1), false, true, "tr-bilal", now)).toBeNull();
    expect(improveLine(ended("done", 30), true, false, "tr-bilal", now)).toEqual({ kind: "quick" });
    expect(improveLine(ended("done", 1), false, true, null, now)).toBeNull();
    expect(improveLine(ended("done", 1), false, true, "tr-new", now)).toEqual({ kind: "done" });
  });

  it("late answers never win: not an older job, not back from an end, not a lower percent; the same object when nothing changed", () => {
    const running = job("running", 50);
    // An answer asked before the page's own change (Cancel) is dropped, unless it names a newer job.
    const cancelled = job("cancelled", 50, { finished_at: NOW.toISOString() });
    expect(takeJob(cancelled, job("running", 60), false)).toBe(cancelled);
    const newer = job("waiting", 0, { id: "job-2" });
    expect(takeJob(cancelled, newer, false)).toBe(newer);
    // Asked after it: still never back from an end to running, nor an older job, nor a lower percent.
    expect(takeJob(cancelled, job("running", 60), true)).toBe(cancelled);
    expect(takeJob(newer, job("done", 100), true)).toBe(newer);
    expect(takeJob(running, job("running", 40), true)).toBe(running);
    expect(takeJob(running, job("running", 50), true)).toBe(running);
    expect(takeJob(running, job("running", 70), true)).toMatchObject({ status: "running", progress: 70 });
    expect(takeJob(running, job("waiting", 70), true)).toMatchObject({ status: "running", progress: 70 });
    expect(takeJob(running, job("done", 100, { finished_at: NOW.toISOString() }), true)).toMatchObject({ status: "done" });
    expect(takeJob(null, running, false)).toBe(running);
    expect(takeJob(running, null, true)).toBe(running);
  });

  it("the job, the plan minutes and Speakers from an answer (2.0.0-ac)", () => {
    expect(jobOf({ id: "j", status: "running", progress: 35 })).toMatchObject({ id: "j", status: "running", progress: 35, language: null, speakers: null });
    expect([jobOf(null), jobOf({ id: "j", status: "lost" }), jobOf("x")]).toEqual([null, null, null]);
    expect(improveStateOf({ job: { id: "j", status: "done", progress: 100 }, estimate_minutes: 6, speakers_supported: false }))
      .toMatchObject({ job: { id: "j", status: "done" }, offer: { estimateMinutes: 6, speakersSupported: false } });
    // Nothing billed (the person's own key on Free): no minutes line. Speakers unless the server says they aren't used.
    expect(improveStateOf({ job: null, estimate_minutes: null, speakers_supported: true })).toEqual({ job: null, offer: { estimateMinutes: null, speakersSupported: true } });
    expect(improveStateOf({ job: null })).toEqual({ job: null, offer: { estimateMinutes: null, speakersSupported: true } });
    expect([improveStateOf(null), improveStateOf("x")]).toEqual([null, null]);
  });
});

describe("Improve on the recording page", () => {
  it("offers a better transcript over a quick one, in words without \"backup\", and no \"Final transcript\" label", async () => {
    await open();
    expect(banner()).toHaveTextContent("This is a quick transcript. Make a better one?");
    expect(within(banner()).getByRole("button", { name: "Improve" })).toBeInTheDocument();
    expect(document.body.textContent).not.toMatch(/backup/i);
    expect(screen.queryByText(/^Final transcript/)).toBeNull();
    expect(screen.getByRole("toolbar", { name: "Transcript tools" })).toBeInTheDocument();
    // As wide as the player: on the page under the header, not in the title's column beside Share and ⋯.
    expect(banner().closest("header")).toBeNull();
    expect(banner().parentElement).toHaveClass("el-recording__improve");
  });

  it("no line for the preferred engine's transcript, nor while it is still transcribed", async () => {
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: false }));
    expect(screen.queryByTestId("improve")).toBeNull();
  });

  it("the sheet: the recording's language first, Auto (recommended), Speakers and the plan minutes; Improve starts it with no floating message", async () => {
    respond("session_improve", { job: job("waiting", 0) });
    respond("session_improve_job", { job: job("running", 35) });
    await open();
    fireEvent.click(within(banner()).getByRole("button", { name: "Improve" }));
    const sheet = screen.getByRole("dialog", { name: "Improve transcript" });
    expect(within(sheet).getByRole("combobox", { name: /^Language/ })).toHaveTextContent("Urdu");
    fireEvent.click(within(sheet).getByRole("combobox", { name: /^Language/ }));
    expect(screen.getAllByRole("option")[0]).toHaveTextContent("Auto (recommended)");
    fireEvent.click(screen.getByRole("option", { name: "Auto (recommended)" }));
    expect(sheet).toHaveTextContent("Urdu, English, Roman Urdu, Arabic or mixed");
    const speakers = within(sheet).getByRole("radiogroup", { name: "Speakers" });
    expect(within(speakers).getAllByRole("radio").map((r) => r.textContent)).toEqual(["Auto", "2", "3 or more"]);
    expect(within(speakers).getByRole("radio", { name: "Auto" })).toBeChecked();
    fireEvent.click(within(speakers).getByRole("radio", { name: "2" }));
    expect(sheet).toHaveTextContent("Uses about 24 min of your plan.");
    // Separate fields, spaced as the other sheets' (.el-form--flush): Language with its hint, Speakers, the minutes.
    const form = sheet.querySelector(".el-form.el-form--flush") as HTMLElement;
    expect([...form.children].map((c) => c.textContent?.slice(0, 8))).toEqual(["Language", "Speakers", "Uses abo"]);
    fireEvent.click(within(sheet).getByRole("button", { name: "Improve" }));
    await act(flushAsync);
    expect(callsOf("session_improve")).toEqual([{ id: "bilal", language: "auto", speakers: 2 }]);
    expect(screen.queryByRole("dialog", { name: "Improve transcript" })).toBeNull();
    expect(banner()).toHaveTextContent("Improving transcript… 0%");
    expect(screen.queryByRole("status", { name: "Notifications" })?.textContent ?? "").toBe("");
    // Read every 3 s while it runs.
    await later();
    expect(callsOf("session_improve_job")).toEqual([{ id: "bilal" }]);
    expect(banner()).toHaveTextContent("Improving transcript… 35%");
    // One press at a time: no second Improve while it runs.
    expect(within(banner()).queryByRole("button", { name: "Improve" })).toBeNull();
  });

  it("the sheet's minutes are the server's estimate, and there is no minutes line when it bills nothing", async () => {
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), null, { estimate_minutes: 48, speakers_supported: true });
    fireEvent.click(within(banner()).getByRole("button", { name: "Improve" }));
    // Two channels billed: twice the 24 minutes of its length, as the server says.
    expect(screen.getByRole("dialog", { name: "Improve transcript" })).toHaveTextContent("Uses about 48 min of your plan.");
    fireEvent.click(within(screen.getByRole("dialog", { name: "Improve transcript" })).getByRole("button", { name: "Cancel" }));
    cleanup();
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), null, { estimate_minutes: null, speakers_supported: true });
    fireEvent.click(within(banner()).getByRole("button", { name: "Improve" }));
    const sheet = screen.getByRole("dialog", { name: "Improve transcript" });
    expect(sheet.textContent).not.toMatch(/Uses about|min of your plan/);
    expect(within(sheet).getByRole("radiogroup", { name: "Speakers" })).toBeInTheDocument();
  });

  it("no Speakers when the server says they aren't used (Urdu, Arabic, a call's two channels); Improve sends Auto", async () => {
    respond("session_improve", { job: job("waiting", 0) });
    respond("session_improve_job", { job: job("waiting", 0), estimate_minutes: 24, speakers_supported: false });
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), null, { estimate_minutes: 24, speakers_supported: false });
    fireEvent.click(within(banner()).getByRole("button", { name: "Improve" }));
    const sheet = screen.getByRole("dialog", { name: "Improve transcript" });
    expect(within(sheet).queryByRole("radiogroup", { name: "Speakers" })).toBeNull();
    expect(sheet.textContent).not.toContain("3 or more");
    expect(sheet).toHaveTextContent("Uses about 24 min of your plan.");
    fireEvent.click(within(sheet).getByRole("button", { name: "Improve" }));
    await act(flushAsync);
    expect(callsOf("session_improve")).toEqual([{ id: "bilal", language: "ur", speakers: null }]);
  });

  it("reads the newest estimate and Speakers as it polls", async () => {
    respond("session_improve_job", { job: job("cancelled", 35, { finished_at: NOW.toISOString() }), estimate_minutes: 12, speakers_supported: false });
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), job("running", 35), { estimate_minutes: 24, speakers_supported: true });
    await later();
    expect(banner()).toHaveTextContent("This is a quick transcript. Make a better one?");
    fireEvent.click(within(banner()).getByRole("button", { name: "Improve" }));
    const sheet = screen.getByRole("dialog", { name: "Improve transcript" });
    expect(sheet).toHaveTextContent("Uses about 12 min of your plan.");
    expect(within(sheet).queryByRole("radiogroup", { name: "Speakers" })).toBeNull();
  });

  it("the sheet keeps the recording's language and warns once before English only", async () => {
    respond("session_improve", { job: job("waiting", 0) });
    respond("session_improve_job", { job: job("waiting", 0) });
    await open(call({ final_language: "ur" }));
    fireEvent.click(within(banner()).getByRole("button", { name: "Improve" }));
    const sheet = screen.getByRole("dialog", { name: "Improve transcript" });
    fireEvent.click(within(sheet).getByRole("button", { name: "Improve" }));
    await act(flushAsync);
    expect(callsOf("session_improve")).toEqual([{ id: "bilal", language: "ur", speakers: null }]);
    // While it runs there is no second start from ⋯ either: Re-transcribe… comes back once it ended.
    expect(menuLabels()).not.toContain("Re-transcribe…");
    cleanup();
    resetTauriMock();
    respond("session_improve", { job: job("waiting", 0, { language: "en" }) });
    respond("session_improve_job", { job: job("waiting", 0) });
    await open(call({ final_language: "ur" }));
    fireEvent.click(screen.getByRole("button", { name: "Recording actions" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Re-transcribe…" }));
    const again = screen.getByRole("dialog", { name: "Improve transcript" });
    fireEvent.click(within(again).getByRole("combobox", { name: /^Language/ }));
    fireEvent.click(screen.getByRole("option", { name: "English only" }));
    fireEvent.click(within(again).getByRole("button", { name: "Improve" }));
    expect(again).toHaveTextContent(/English only would translate the Urdu/);
    expect(callsOf("session_improve")).toEqual([]);
    fireEvent.click(within(again).getByRole("button", { name: "Improve anyway" }));
    await act(flushAsync);
    expect(callsOf("session_improve")).toEqual([{ id: "bilal", language: "en", speakers: null }]);
  });

  it("Cancel stops it, once, says Cancelling… meanwhile, and the quick transcript's offer comes back; the announcer says it stopped", async () => {
    const stop = deferred<unknown>();
    respondWith("session_improve_cancel", () => stop.promise);
    respond("session_improve_job", { job: job("running", 35) });
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), job("running", 35));
    expect(banner()).toHaveTextContent("Improving transcript… 35%");
    // What the page found as it opened is not news.
    expect(announcer()).toHaveTextContent("");
    const cancel = within(banner()).getByRole("button", { name: "Cancel" });
    fireEvent.click(cancel);
    fireEvent.click(cancel);
    await act(flushAsync);
    expect(cancel).toHaveTextContent("Cancelling…");
    stop.resolve({ job: job("cancelled", 35, { finished_at: NOW.toISOString() }) });
    await act(flushAsync);
    expect(callsOf("session_improve_cancel")).toEqual([{ id: "bilal" }]);
    expect(banner()).toHaveTextContent("This is a quick transcript. Make a better one?");
    expect(announcer()).toHaveTextContent("Stopped. Your transcript is unchanged.");
  });

  it("a Cancel the server refuses says why under the line and reads how it is at once (it may have ended meanwhile)", async () => {
    fail("session_improve_cancel", "The transcript isn't being improved any more.");
    respond("session_improve_job", { job: job("running", 60) });
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), job("running", 35));
    fireEvent.click(within(banner()).getByRole("button", { name: "Cancel" }));
    await act(flushAsync);
    expect(banner()).toHaveTextContent("Couldn't stop it. Try again in a moment.");
    expect(announcer()).toHaveTextContent("Couldn't stop it.");
    expect(screen.queryByRole("status", { name: "Notifications" })?.textContent ?? "").toBe("");
    // Read at once, not 3 s later.
    expect(callsOf("session_improve_job")).toEqual([{ id: "bilal" }]);
    expect(banner()).toHaveTextContent("Improving transcript… 60%");
    respond("session_improve_job", { job: job("failed", 60, { error_code: "provider_timeout", finished_at: NOW.toISOString() }) });
    await later();
    // Why a Cancel did not stop it matters only while it runs.
    expect(banner().textContent).not.toContain("Couldn't stop it.");
  });

  it("no Cancel while the run is the recording's only transcript (the server cannot stop it)", async () => {
    respond("session_improve_job", { job: job("running", 35, { previous_transcript_id: null }) });
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), job("running", 35, { previous_transcript_id: null }));
    expect(banner()).toHaveTextContent("Improving transcript… 35%");
    expect(within(banner()).queryByRole("button", { name: "Cancel" })).toBeNull();
  });

  it("a poll asked before Cancel that answers after it never brings the run back, nor a lower percent", async () => {
    const late = deferred<unknown>();
    respondWith("session_improve_job", () => late.promise);
    respond("session_improve_cancel", { job: job("cancelled", 50, { finished_at: NOW.toISOString() }) });
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), job("running", 50));
    await later();
    expect(callsOf("session_improve_job")).toHaveLength(1);
    fireEvent.click(within(banner()).getByRole("button", { name: "Cancel" }));
    await act(flushAsync);
    expect(banner()).toHaveTextContent("This is a quick transcript. Make a better one?");
    late.resolve({ job: job("running", 55) });
    await act(flushAsync);
    expect(banner()).toHaveTextContent("This is a quick transcript. Make a better one?");
    cleanup();
    resetTauriMock();
    respond("session_improve_job", { job: job("running", 30) });
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), job("running", 50));
    await later();
    expect(banner()).toHaveTextContent("Improving transcript… 50%");
  });

  it("done: \"Better transcript ready\", the new transcript is read, and ⋯ › Versions switches back with Use this version", async () => {
    let status: ImproveJob["status"] = "running";
    respondWith("session_improve_job", () => ({ job: job(status, status === "done" ? 100 : 80, status === "done" ? { finished_at: NOW.toISOString() } : {}) }));
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), job("running", 80));
    expect(screen.queryByRole("menuitem", { name: "Versions" })).toBeNull();
    // Once it is done the server's item has the better transcript, and the one it replaced as the earlier version.
    const improved = call({ final_transcript_id: "tr-new", alternate_status: "completed", alternate_transcript_id: "tr-bilal", alternate_language: "en" });
    respond("library_refresh", [improved]);
    respond("library_list", [improved]);
    respondWith("transcript_detail", ({ id }) => makeTranscript({ id: String(id) }));
    const refreshes = callsOf("library_refresh").length;
    status = "done";
    await later();
    // Not over the quick transcript still on screen (no line then): only once the better one is the one shown.
    expect(screen.queryByTestId("improve")).toBeNull();
    expect(callsOf("library_refresh").length).toBeGreaterThan(refreshes);
    await emitEvent("library:updated");
    await act(flushAsync);
    expect(callsOf("transcript_detail").at(-1)).toEqual({ id: "tr-new" });
    expect(banner()).toHaveTextContent("Better transcript ready");
    expect(announcer()).toHaveTextContent("Better transcript ready");
    // Versions: the transcript, then the one Improve replaced, kept 30 days.
    const versions = { versions: [
      { transcript_id: "tr-new", current: true, language: "ur", completed_at: NOW.toISOString(), kept_until: null },
      { transcript_id: "tr-bilal", current: false, language: "en", completed_at: NOW.toISOString(), kept_until: new Date(2027, 0, 10).toISOString() },
    ] };
    respond("session_versions", versions);
    respond("session_use_version", versions);
    fireEvent.click(screen.getByRole("button", { name: "Recording actions" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Versions" }));
    const dialog = screen.getByRole("dialog", { name: "Versions" });
    await act(flushAsync);
    const rows = within(dialog).getAllByRole("listitem");
    expect(rows[0]).toHaveTextContent("Urdu");
    expect(rows[0]).toHaveTextContent(`${dayMonth(NOW)} · Current`);
    expect(rows[1]).toHaveTextContent("English");
    expect(rows[1]).toHaveTextContent(`Kept until ${dayMonth(new Date(2027, 0, 10))}`);
    expect(within(rows[0]).queryByRole("button", { name: "Use this version" })).toBeNull();
    fireEvent.click(within(rows[1]).getByRole("button", { name: "Use this version" }));
    await act(flushAsync);
    expect(callsOf("session_use_version")).toEqual([{ id: "bilal", transcriptId: "tr-bilal" }]);
    expect(screen.queryByRole("dialog", { name: "Versions" })).toBeNull();
  });

  it("failed: says the transcript is safe, and Try again runs it as before", async () => {
    respond("session_improve", { job: job("waiting", 0) });
    respond("session_improve_job", { job: job("waiting", 0) });
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }),
      job("failed", 40, { language: null, speakers: 3, error_code: "provider_unreachable", finished_at: NOW.toISOString() }));
    expect(banner()).toHaveTextContent("Couldn't improve the transcript. Your current transcript is safe.");
    // Why, in the app's words.
    expect(banner()).toHaveTextContent("The transcription service couldn't be reached. Try again later.");
    fireEvent.click(within(banner()).getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(callsOf("session_improve")).toEqual([{ id: "bilal", language: "auto", speakers: 3 }]);
    expect(banner()).toHaveTextContent("Improving transcript… 0%");
    expect(announcer()).toHaveTextContent("Improving transcript…");
    // Each percent is not news: the announcer says the start once, and is emptied a few seconds later.
    respond("session_improve_job", { job: job("running", 40) });
    await later();
    expect(banner()).toHaveTextContent("Improving transcript… 40%");
    expect(announcer().textContent).toBe("Improving transcript…");
    await later();
    expect(announcer().textContent).toBe("");
  });

  it("a start that waits for the server neither reads nor says the failed job before it", async () => {
    const start = deferred<unknown>();
    respondWith("session_improve", () => start.promise);
    respond("session_improve_job", { job: job("failed", 40, { error_code: "provider_timeout", finished_at: NOW.toISOString() }) });
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), job("failed", 40, { error_code: "provider_timeout", finished_at: NOW.toISOString() }));
    fireEvent.click(within(banner()).getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(banner()).toHaveTextContent("Improving transcript… 0%");
    await later();
    await later();
    // No poll on the page's own placeholder: the server would still name the failed one.
    expect(callsOf("session_improve_job")).toEqual([]);
    expect(banner()).toHaveTextContent("Improving transcript… 0%");
    expect(announcer().textContent).not.toContain("Couldn't improve");
    start.resolve({ job: job("waiting", 0, { id: "job-2" }) });
    await act(flushAsync);
    respond("session_improve_job", { job: job("running", 20, { id: "job-2" }) });
    await later();
    expect(callsOf("session_improve_job")).toHaveLength(1);
    expect(banner()).toHaveTextContent("Improving transcript… 20%");
  });

  it.each([
    ["failed", job("failed", 40, { error_code: "provider_timeout", finished_at: new Date(NOW.getTime() - 60_000).toISOString() }), "Couldn't improve the transcript."],
    ["finished", job("done", 100, { transcript_id: "tr-bilal", finished_at: new Date(NOW.getTime() - 60_000).toISOString() }), "Better transcript ready"],
  ])("a %s job found on open is shown, never said", async (_, found, words) => {
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), found);
    expect(banner()).toHaveTextContent(words);
    expect(announcer().textContent).toBe("");
    await later();
    expect(announcer().textContent).toBe("");
  });

  it.each([
    ["needs_transcription_key", "Add my Groq key"],
    ["own_key_rejected", "Check my Groq key"],
  ])("failed with %s: the key's button, not Try again", async (code, words) => {
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), job("failed", 0, { error_code: code, finished_at: NOW.toISOString() }));
    expect(within(banner()).getByRole("button", { name: words })).toBeInTheDocument();
    expect(within(banner()).queryByRole("button", { name: "Try again" })).toBeNull();
  });

  it("failed where trying again cannot help (no audio): why, and no Try again", async () => {
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), job("failed", 0, { error_code: "no_audio", finished_at: NOW.toISOString() }));
    expect(banner()).toHaveTextContent("No audio was captured in this recording.");
    expect(within(banner()).queryByRole("button")).toBeNull();
  });

  it("the line is not a live region; only the one hidden announcer is", async () => {
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), job("running", 35));
    expect(banner()).not.toHaveAttribute("role");
    expect(banner().querySelector("[role=status], [role=alert], [aria-live]")).toBeNull();
    expect(announcer()).toHaveAttribute("aria-live", "polite");
    expect(announcer()).toHaveAttribute("role", "status");
  });

  it("not the person's own recording (improve: null): no Improve line and no Re-transcribe…", async () => {
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), null, null);
    expect(screen.queryByTestId("improve")).toBeNull();
    expect(menuLabels()).not.toContain("Re-transcribe…");
  });

  it("a start the server refuses reads as failed, never silent", async () => {
    fail("session_improve", "The transcript is being improved. Try again when it is done.");
    await open();
    fireEvent.click(within(banner()).getByRole("button", { name: "Improve" }));
    fireEvent.click(within(screen.getByRole("dialog", { name: "Improve transcript" })).getByRole("button", { name: "Improve" }));
    await act(flushAsync);
    expect(banner()).toHaveTextContent("Couldn't improve the transcript. Your current transcript is safe.");
    // Why, in the app's words (the core's English is known by its words, never shown as it is).
    expect(banner()).toHaveTextContent("Another change to this recording is still being made. Try again in a moment.");
    expect(banner()).not.toHaveTextContent("Try again when it is done");
    expect(announcer()).toHaveTextContent("Couldn't improve the transcript. Your current transcript is safe.");
  });

  it("a start over the day's three says when it goes on, and offers no Try again", async () => {
    fail("session_improve", "You can improve a recording 3 times a day. Try again tomorrow.");
    await open();
    fireEvent.click(within(banner()).getByRole("button", { name: "Improve" }));
    fireEvent.click(within(screen.getByRole("dialog", { name: "Improve transcript" })).getByRole("button", { name: "Improve" }));
    await act(flushAsync);
    expect(banner()).toHaveTextContent("You can improve a recording 3 times a day. Try again tomorrow.");
    expect(within(banner()).queryByRole("button", { name: "Try again" })).toBeNull();
  });

  it("a start refused for the key keeps its code: Add my Groq key, not Try again", async () => {
    fail("session_improve", "This plan transcribes with your own Groq key. Add it in Settings › Transcription key.");
    await open();
    fireEvent.click(within(banner()).getByRole("button", { name: "Improve" }));
    fireEvent.click(within(screen.getByRole("dialog", { name: "Improve transcript" })).getByRole("button", { name: "Improve" }));
    await act(flushAsync);
    expect(within(banner()).getByRole("button", { name: "Add my Groq key" })).toBeInTheDocument();
    expect(within(banner()).queryByRole("button", { name: "Try again" })).toBeNull();
  });

  it("knows the core's refusals by its own words (desktop/src-tauri/src/error.rs), else says try again later", () => {
    const core = readFileSync(resolve(__dirname, "../../../src-tauri/src/error.rs"), "utf8");
    for (const words of ["This plan transcribes with your own Groq key.", "The transcript is being improved.", "This recording's audio isn't on the server yet",
      "The server is busy.", "You can improve a recording 3 times a day.", "The transcript isn't being improved any more.", "That is no longer on the server.", ...CONNECTION_WORDS]) {
      expect(core).toContain(words);
    }
    expect([
      "The transcript is being improved. Try again when it is done.", "The server is busy. Try again in 30 s.", "The server took too long to answer. Try again in a moment.",
      "That is no longer on the server.", "You can improve a recording 3 times a day. Try again tomorrow.", "Something else",
    ].map(improveRefusal)).toEqual(["busy", "rate_limited", "offline", "gone", "improved_often", "later"]);
  });

  it("says it all in Urdu", async () => {
    await setLanguage("ur", { root: false });
    respond("session_improve_job", { job: job("running", 35) });
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), null);
    expect(banner()).toHaveTextContent("یہ فوری ٹرانسکرپٹ ہے۔ بہتر ٹرانسکرپٹ بنائیں؟");
    fireEvent.click(within(banner()).getByRole("button", { name: "بہتر بنائیں" }));
    const sheet = screen.getByRole("dialog", { name: "ٹرانسکرپٹ بہتر بنائیں" });
    expect(within(sheet).getByRole("radiogroup", { name: "بولنے والے" })).toBeInTheDocument();
    expect(sheet.textContent).toContain("منٹ استعمال ہوں گے");
  });

  it("says why a start was refused in Urdu too", async () => {
    await setLanguage("ur", { root: false });
    fail("session_improve", "The transcript is being improved. Try again when it is done.");
    await open();
    fireEvent.click(within(banner()).getByRole("button", { name: "بہتر بنائیں" }));
    fireEvent.click(within(screen.getByRole("dialog", { name: "ٹرانسکرپٹ بہتر بنائیں" })).getByRole("button", { name: "بہتر بنائیں" }));
    await act(flushAsync);
    expect(banner()).toHaveTextContent("اس ریکارڈنگ میں ابھی ایک اور تبدیلی ہو رہی ہے۔ تھوڑی دیر بعد دوبارہ کوشش کریں۔");
  });
});

describe("⋯ › Versions", () => {
  const withEarlier = () => call({ final_transcript_id: "tr-new", alternate_status: "completed", alternate_transcript_id: "tr-bilal", alternate_language: "en" });
  const current = { transcript_id: "tr-new", current: true, language: "ur", completed_at: NOW.toISOString(), kept_until: null };
  const earlier = (kept: string | null) => ({ transcript_id: "tr-bilal", current: false, language: "en", completed_at: new Date(2026, 11, 9, 10, 0).toISOString(), kept_until: kept });
  const openVersions = () => {
    fireEvent.click(screen.getByRole("button", { name: "Recording actions" }));
    const item = screen.getByRole("menuitem", { name: "Versions" });
    // Its own glyph (layers), not History's clock.
    expect(item.querySelector("circle")).toBeNull();
    fireEvent.click(item);
    return screen.getByRole("dialog", { name: "Versions" });
  };

  it("says it is loading, says when it can't with Try again, and gives each row its day; no \"Kept until\" without a date", async () => {
    const first = deferred<unknown>();
    respondWith("session_versions", () => first.promise);
    await open(withEarlier(), makeTranscript({ id: "tr-new" }));
    const dialog = openVersions();
    await act(flushAsync);
    expect(dialog).toHaveTextContent("Loading versions…");
    first.reject("The connection dropped.");
    await act(flushAsync);
    expect(within(dialog).getByRole("alert")).toHaveTextContent("Couldn't load the versions.");
    respond("session_versions", { versions: [current, earlier(null)] });
    fireEvent.click(within(dialog).getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    const rows = within(dialog).getAllByRole("listitem");
    expect(rows[1]).toHaveTextContent(dayMonth(new Date(2026, 11, 9)));
    expect(rows[1].textContent).not.toContain("Kept until");
    expect(callsOf("session_versions")).toHaveLength(2);
  });

  it("a switch says Switching…, and one that fails says why in the dialog and reads the list again (a version no longer kept goes away)", async () => {
    respond("session_versions", { versions: [current, earlier(new Date(2027, 0, 8).toISOString())] });
    const switching = deferred<unknown>();
    respondWith("session_use_version", () => switching.promise);
    await open(withEarlier(), makeTranscript({ id: "tr-new" }));
    const dialog = openVersions();
    await act(flushAsync);
    const use = within(dialog).getByRole("button", { name: "Use this version" });
    fireEvent.click(use);
    await act(flushAsync);
    expect(use).toHaveTextContent("Switching…");
    const reread = deferred<unknown>();
    respondWith("session_versions", () => reread.promise);
    switching.reject("That is no longer on the server.");
    await act(flushAsync);
    expect(screen.getByRole("dialog", { name: "Versions" })).toBe(dialog);
    const alert = within(dialog).getByRole("alert");
    expect(alert).toHaveTextContent("Couldn't switch to this version. That version is no longer kept.");
    // Focus on why, and the list stays while it is read again (never "Loading versions…" under the pressed button).
    expect(document.activeElement).toBe(alert);
    expect(within(dialog).getAllByRole("listitem")).toHaveLength(2);
    expect(dialog).not.toHaveTextContent("Loading versions…");
    reread.resolve({ versions: [current] });
    await act(flushAsync);
    expect(callsOf("session_versions")).toHaveLength(2);
    expect(dialog).toHaveTextContent("There are no earlier versions.");
    expect(screen.queryByRole("status", { name: "Notifications" })?.textContent ?? "").toBe("");
  });
});

describe("Try again after a failed transcription", () => {
  it("failed → Try again → transcribing → completed: the page reads the same transcript again and shows its lines, with no floating message", async () => {
    respond("session_retranscribe", {});
    const failed = call({ final_status: "failed", final_error_code: "provider_timeout" });
    await open(failed, makeTranscript({ id: "tr-bilal", status: "failed", segments: [] }));
    expect(screen.getByText("The transcription failed")).toBeInTheDocument();
    const refreshes = callsOf("library_refresh").length;
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(callsOf("session_retranscribe")).toEqual([{ id: "bilal", language: "ur" }]);
    expect(callsOf("library_refresh").length).toBeGreaterThan(refreshes);
    expect(screen.queryByRole("status", { name: "Notifications" })?.textContent ?? "").toBe("");
    // The same transcript id, its state changing on the server.
    const processing = call({ final_status: "processing", final_progress: 40 });
    respond("library_list", [{ ...processing, status: "processing" }]);
    respond("library_refresh", [{ ...processing, status: "processing" }]);
    respond("transcript_detail", makeTranscript({ id: "tr-bilal", status: "processing", segments: [] }));
    await emitEvent("library:updated");
    await act(flushAsync);
    expect(screen.getByRole("list", { name: "Progress" })).toHaveTextContent("Transcribing…");
    expect(screen.getByText("The transcript appears here when it is ready. You can keep working meanwhile.")).toBeInTheDocument();
    const reads = callsOf("transcript_detail").length;
    respond("library_list", [call()]);
    respond("library_refresh", [call()]);
    respond("transcript_detail", makeTranscript({ id: "tr-bilal" }));
    await emitEvent("library:updated");
    await act(flushAsync);
    expect(callsOf("transcript_detail").length).toBeGreaterThan(reads);
    expect(within(screen.getByRole("list", { name: "Transcript" })).getByText("Hello, this is Sam.")).toBeInTheDocument();
  });
});
