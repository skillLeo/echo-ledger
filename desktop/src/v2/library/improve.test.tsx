// Improve a transcript on the recording page (RTX-01, contract 2.0.0-ab and -ac), as the phone has it: "This is a quick
// transcript. Make a better one?" [Improve] over a backup engine's transcript; one sheet (Language: Auto (recommended)
// or one picked, starting at the recording's own; Speakers: Auto · 2 · 3 or more, only where the server says they are
// used; "Uses about N min of your plan." from the server's estimate, none when it bills nothing);
// "Improving transcript… 35%" with Cancel, read every 3 s, never a floating message; "Better transcript ready" with
// ⋯ › Versions and "Use this version"; a failure that says the transcript is safe, with Try again. No "backup" and no
// "Final transcript" on the page.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import type { ImproveJob, LibraryItem, TranscriptDetail } from "../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { IMPROVE_POLL_MS, improveLine, improveStateOf, jobOf } from "../../lib/improve";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import { dayMonth } from "../../lib/format";
import { LibraryV2 } from "./LibraryV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 11, 11, 15, 0);
const call = (transcript: Partial<NonNullable<LibraryItem["transcript"]>> = {}): LibraryItem => makeItem("bilal", {
  title: "Bilal Qureshi", started_at: new Date(2026, 11, 11, 11, 42).toISOString(), duration_ms: 23 * 60_000 + 30_000, language: "ur", screen_count: 0,
  transcript: { final_status: "completed", final_transcript_id: "tr-bilal", live_available: false, preview: "Hello", ...transcript },
});
const job = (status: ImproveJob["status"], progress: number, extra: Partial<ImproveJob> = {}): ImproveJob => ({
  id: "job-1", session_id: "bilal", status, progress, language: "ur", speakers: null, minutes: 24, transcript_id: "tr-new",
  previous_transcript_id: "tr-bilal", error_code: null, started_at: NOW.toISOString(), finished_at: null, ...extra,
});

/** GET /improve's answer, and the session's `improve` (2.0.0-ac): the job, the plan minutes an Improve would use, Speakers. */
type Offer = { estimate_minutes?: number | null; speakers_supported?: boolean };
const OFFER: Offer = { estimate_minutes: 24, speakers_supported: true };

async function open(item: LibraryItem = call(), transcript: TranscriptDetail = makeTranscript({ id: "tr-bilal", backup_engine: true }), improve: ImproveJob | null = null, offer: Offer = OFFER) {
  respond("library_list", [item]);
  respond("library_refresh", [item]);
  respond("session_detail", { playback_url: "https://ledger.example.com/a.m4a", speaker_names: {}, improve: { job: improve, ...offer } });
  respond("transcript_detail", transcript);
  render(<LibraryV2 />);
  await act(flushAsync);
  fireEvent.click(screen.getByRole("button", { name: "Bilal Qureshi" }));
  await act(flushAsync);
}
const banner = () => screen.getByTestId("improve");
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

  it("how far a waiting or running one is, never 100 before it is done", () => {
    expect(improveLine(job("waiting", 0), true, false)).toEqual({ kind: "running", progress: 0 });
    expect(improveLine(job("running", 35), false, false)).toEqual({ kind: "running", progress: 35 });
    expect(improveLine(job("running", 100), false, false)).toEqual({ kind: "running", progress: 99 });
  });

  it("a recent end, or one the page saw; else Improve on a quick transcript", () => {
    const now = NOW.getTime();
    expect(improveLine(ended("done", 2), false, false, now)).toEqual({ kind: "done" });
    expect(improveLine(ended("done", 30), false, false, now)).toBeNull();
    expect(improveLine(ended("done", 30), false, true, now)).toEqual({ kind: "done" });
    expect(improveLine(ended("failed", 60), true, false, now)).toEqual({ kind: "failed" });
    expect(improveLine(ended("failed", 25 * 60), true, false, now)).toEqual({ kind: "quick" });
    expect(improveLine(ended("cancelled", 1), true, false, now)).toEqual({ kind: "quick" });
    expect(improveLine(null, true, false, now)).toEqual({ kind: "quick" });
    expect(improveLine(null, false, false, now)).toBeNull();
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
    resetTauriMock();
    respond("session_improve", { job: job("waiting", 0, { language: "en" }) });
    respond("session_improve_job", { job: job("waiting", 0) });
    fireEvent.click(screen.getByRole("button", { name: "Recording actions" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Re-transcribe…" }));
    const again = screen.getByRole("dialog", { name: "Improve transcript" });
    fireEvent.click(within(again).getByRole("combobox", { name: /^Language/ }));
    fireEvent.click(screen.getByRole("option", { name: "English only" }));
    fireEvent.click(within(again).getByRole("button", { name: "Improve" }));
    expect(again).toHaveTextContent(/English only would translate the Urdu/);
    expect(callsOf("session_improve")).toEqual([]);
    fireEvent.click(within(again).getByRole("button", { name: "Re-transcribe anyway" }));
    await act(flushAsync);
    expect(callsOf("session_improve")).toEqual([{ id: "bilal", language: "en", speakers: null }]);
  });

  it("Cancel stops it, once, and the quick transcript's offer comes back", async () => {
    respond("session_improve_cancel", { job: job("cancelled", 35) });
    respond("session_improve_job", { job: job("running", 35) });
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), job("running", 35));
    expect(banner()).toHaveTextContent("Improving transcript… 35%");
    const cancel = within(banner()).getByRole("button", { name: "Cancel" });
    fireEvent.click(cancel);
    fireEvent.click(cancel);
    await act(flushAsync);
    expect(callsOf("session_improve_cancel")).toEqual([{ id: "bilal" }]);
    expect(banner()).toHaveTextContent("This is a quick transcript. Make a better one?");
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
    expect(banner()).toHaveTextContent("Better transcript ready");
    expect(callsOf("library_refresh").length).toBeGreaterThan(refreshes);
    await emitEvent("library:updated");
    await act(flushAsync);
    expect(callsOf("transcript_detail").at(-1)).toEqual({ id: "tr-new" });
    expect(banner()).toHaveTextContent("Better transcript ready");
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
    expect(rows[0]).toHaveTextContent("Current");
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
    fireEvent.click(within(banner()).getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(callsOf("session_improve")).toEqual([{ id: "bilal", language: "auto", speakers: 3 }]);
    expect(banner()).toHaveTextContent("Improving transcript… 0%");
  });

  it("a start the server refuses reads as failed, never silent", async () => {
    fail("session_improve", "The transcript is being improved. Try again when it is done.");
    await open();
    fireEvent.click(within(banner()).getByRole("button", { name: "Improve" }));
    fireEvent.click(within(screen.getByRole("dialog", { name: "Improve transcript" })).getByRole("button", { name: "Improve" }));
    await act(flushAsync);
    expect(banner()).toHaveTextContent("Couldn't improve the transcript. Your current transcript is safe.");
  });

  it("says it all in Urdu", async () => {
    await setLanguage("ur", { root: false });
    respond("session_improve_job", { job: job("running", 35) });
    await open(call(), makeTranscript({ id: "tr-bilal", backup_engine: true }), null);
    expect(banner()).toHaveTextContent("یہ فوری ٹرانسکرپٹ ہے۔ اس سے بہتر بنائیں؟");
    fireEvent.click(within(banner()).getByRole("button", { name: "بہتر بنائیں" }));
    const sheet = screen.getByRole("dialog", { name: "ٹرانسکرپٹ بہتر بنائیں" });
    expect(within(sheet).getByRole("radiogroup", { name: "بولنے والے" })).toBeInTheDocument();
    expect(sheet.textContent).toContain("منٹ استعمال ہوں گے");
  });
});
