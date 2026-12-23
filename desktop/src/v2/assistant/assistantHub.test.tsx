// The Assistant page (V23-22, CA-B1..B3): three equal choices, none chosen the first time and the last one remembered;
// "Free" on Practice only on the Free plan; during a call "On a call · Zoom · m:ss" with Get help; How it works once;
// More types. A choice opens its boxes (CA-B2), whose limits and refusals are the server's; a voice note records in the
// box; Get ready shows "Here's what I understood"; Practice first and Practice this both go through the one practice
// entry; Start joins a running call or waits for it.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeEntitlements, makeSettings } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import type { AssistPrepV2, Entitlements, PrepItem, PrepResult } from "../../lib/ipc";
import { Hub, HUB_LINE, HUB_TITLE, type HubProps } from "./Hub";
import { PrepForm } from "./PrepForm";
import { litBars } from "./Composer";
import { HOW_IT_WORKS_KEY, KIND_KEY, PREP_INTRO, remember } from "./prep";
import { assistantPlanRows } from "./planRows";
import { CONSENT_LINE } from "../assist/adapter";
import { Icons } from "../components";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

// The three banned words are checked in every source file (wording.test.ts); the page also never says these.
const NEVER = /cheat|invisible/i;
const ACCOUNT = { name: "Sara Khan", email: "sara@example.com", email_verified: true, two_factor: false, google: false, created_at: null, workspace: null, deletes_at: null };

// As the server sends a prep (AssistPrepController::payload): its Get ready is always there, "none" until it ran.
const NOT_BUILT = { status: "none", tier: null, model: null, built_at: null, error: null, notice: null, corrections_used: 0, corrections_left: 5 } as unknown as AssistPrepV2["prep"];
const prep = (over: Partial<AssistPrepV2> = {}): AssistPrepV2 => ({
  id: "p1", meeting_type: "interview", title: "", counterpart: "", company: "", project_id: null, goals: "", done: "", not_done: "", to_discuss: "",
  instructions: "", hint_level: "natural", mode: "balanced", language_help: "off", scheduled_at: null, status: "draft", documents: [],
  my_name: "Sara", use_project: null, keep: null, items: [], prep: NOT_BUILT, limits: null, updated_at: "2026-12-03T09:00:00+00:00", ...over,
} as AssistPrepV2);
const item = (over: Partial<PrepItem> = {}): PrepItem => ({
  id: "i1", section: "job", kind: "text", name: null, mime: null, size_bytes: null, pages: null, duration_ms: null, library_file_id: null,
  language: null, status: "ready", error: null, edited: null, position: 0, text: "React developer, Lahore", ...over,
});
const RESULT: PrepResult = {
  summary: "A React job in Lahore; you built two shops.",
  questions: [
    { q: "Tell me about yourself", answer: "I build web shops in React." },
    { q: "Why React?", answer: "It is quick to build with." },
  ],
  missing_info: [{ key: "notice", question: "When can you start?" }, { key: "salary", question: "What salary do you expect?" },
    { key: "visa", question: "Do you need a visa?" }, { key: "fourth", question: "A fourth question?" }],
  intro: "I am Sara, a React developer.",
  ask_them: ["What does a good first month look like?"],
};
const ready = (over: Partial<AssistPrepV2> = {}) => prep({
  items: [item()],
  prep: { status: "ready", tier: "light", model: null, built_at: null, error: null, notice: null, corrections_used: 0, corrections_left: 3, result: RESULT },
  ...over,
});

const hub = (over: Partial<HubProps> = {}) => render(<Hub projects={[]} call={null} run={(fn) => fn()} tiersOn={false} {...over} />);
const form = (over: Partial<Parameters<typeof PrepForm>[0]> = {}) => {
  const props = { onBack: vi.fn(), onStarted: vi.fn() };
  const view = render(<PrepForm kind="interview" projects={[]} callRef={null} entitlements={makeEntitlements()} tiersOn={false} profileName="Sara" {...props} {...over} />);
  return { ...props, unmount: view.unmount };
};
/** A box's mic: named "Voice note" as the paperclip is named Attach; its box's region says which box. */
const micOf = (box: string) => within(screen.getByRole("region", { name: box })).getByRole("button", { name: "Voice note" });

beforeEach(() => {
  resetTauriMock();
  localStorage.clear();
  resetEntitlementsForTests(makeEntitlements());
  respond("get_settings", makeSettings());
  respond("account_get", ACCOUNT);
  respond("assist_preps_list", []);
  respond("assist_answer_language", null);
  respond("assist_library_list", []);
  respond("assist_prep_save", prep());
  respond("assist_prep_get", prep());
  respond("assist_prep_set_fields", prep());
  respond("assist_start", { session_id: "s1", auto_saved: false, mode: "balanced", allowed_modes: [], seconds_left: null, practice: true });
});
afterEach(() => {
  localStorage.clear();
  resetEntitlementsForTests();
});

describe("the page", () => {
  it("Call Assistant, its line, and three equal choices with none chosen the first time; More types under them", async () => {
    hub();
    await act(flushAsync);
    expect(screen.getByRole("heading", { level: 1, name: HUB_TITLE })).toBeInTheDocument();
    expect(screen.getByText(HUB_LINE)).toBeInTheDocument();
    // CA-B1's order: Client or boss meeting first. Plain buttons, none marked the first time.
    const choices = within(screen.getByRole("group", { name: "What kind of call?" })).getAllByRole("button");
    expect(choices.map((c) => c.querySelector(".el-hub-choice__name")?.textContent)).toEqual(["Client or boss meeting", "Job interview", "Practice"]);
    expect(choices.map((c) => c.className)).toEqual(Array(3).fill("el-hub-choice"));
    expect(choices.every((c) => !c.hasAttribute("aria-current") && !c.hasAttribute("role"))).toBe(true);
    expect(screen.getByRole("button", { name: "Prospective client" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Other meeting" })).toBeInTheDocument();
    // Empty lists are not shown; "On every call" stays.
    expect(screen.queryByRole("region", { name: "Coming up" })).toBeNull();
    expect(screen.getByRole("switch", { name: "Help on every call automatically" })).toBeInTheDocument();
    expect(document.body.textContent).not.toMatch(NEVER);
  });

  it("the last choice is remembered and marked (aria-current); every tile is a button in the tab order", async () => {
    remember(KIND_KEY, "interview");
    hub();
    await act(flushAsync);
    const choices = within(screen.getByRole("group", { name: "What kind of call?" })).getAllByRole("button");
    expect(choices.map((c) => c.getAttribute("aria-current"))).toEqual([null, "true", null]);
    expect(choices.every((c) => !c.hasAttribute("tabindex"))).toBe(true);
    fireEvent.click(choices[0]);
    expect(localStorage.getItem(KIND_KEY)).toBe("client");
    expect(screen.getByRole("heading", { level: 1, name: "Client or boss meeting" })).toBeInTheDocument();
  });

  it("'Free' sits on Practice only on the Free plan", async () => {
    const { unmount } = hub();
    await act(flushAsync);
    expect(within(within(screen.getByRole("group", { name: "What kind of call?" })).getByRole("button", { name: /Practice/ })).getByText("Free")).toBeInTheDocument();
    unmount();
    act(() => resetEntitlementsForTests(makeEntitlements({ plan: { key: "pro", name: "Pro", badge: "PRO", color: null, expires_at: null, trial_minutes_left: null } })));
    hub();
    await act(flushAsync);
    expect(screen.queryByText("Free")).toBeNull();
  });

  it("How it works shows until OK; 'Try a practice first' opens Practice", async () => {
    const { unmount } = hub();
    await act(flushAsync);
    const how = screen.getByRole("region", { name: "How Call Assistant works" });
    // A plain card: its title, three short steps and two quiet buttons (OK is no second accent button by the page's).
    expect(within(how).getAllByRole("listitem").map((li) => li.textContent)).toEqual(["Tell it about the call.", "Get ready.", "Start the call. It listens and helps."]);
    expect(how.textContent?.split(/\s+/).length).toBeLessThan(30);
    expect(within(how).getByRole("button", { name: "OK" })).not.toHaveClass("el-button--primary");
    expect(how.querySelector(".el-how__icon")).toBeNull();
    fireEvent.click(within(how).getByRole("button", { name: "OK" }));
    expect(screen.queryByRole("region", { name: "How Call Assistant works" })).toBeNull();
    expect(localStorage.getItem(HOW_IT_WORKS_KEY)).toBe("1");
    unmount();
    localStorage.removeItem(HOW_IT_WORKS_KEY);
    hub();
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Try a practice first" }));
    expect(screen.getByRole("heading", { level: 1, name: "Practice" })).toBeInTheDocument();
  });

  it("How it works never shows during a call, even the first time", async () => {
    hub({ call: { clientRef: "rec-7", sourceApp: "zoom", startedAt: new Date().toISOString(), elapsedMs: 0, paused: false } });
    await act(flushAsync);
    expect(screen.queryByRole("region", { name: "How Call Assistant works" })).toBeNull();
    expect(localStorage.getItem(HOW_IT_WORKS_KEY)).toBeNull();
  });

  it("during a call with no assistant: 'On a call · Zoom · m:ss' and Get help on this call, on that recording", async () => {
    respond("assist_start", { session_id: "s1" });
    // The recorded time is the core's (a paused minute not counted), not the time since the call started.
    const startedAt = new Date(Date.now() - 600_000).toISOString();
    vi.useFakeTimers({ shouldAdvanceTime: true });
    const view = hub({ call: { clientRef: "rec-7", sourceApp: "zoom", startedAt, elapsedMs: 135_000, paused: false } });
    await act(flushAsync);
    expect(screen.getByText("On a call · Zoom · 2:15")).toBeInTheDocument();
    // The window's one recording clock drives it (the side bar's too): never a second of its own.
    await act(async () => { vi.advanceTimersByTime(2_000); });
    expect(screen.getByText("On a call · Zoom · 2:15")).toBeInTheDocument();
    view.rerender(<Hub projects={[]} call={{ clientRef: "rec-7", sourceApp: "zoom", startedAt, elapsedMs: 137_000, paused: false }} run={(fn) => fn()} tiersOn={false} />);
    expect(screen.getByText("On a call · Zoom · 2:17")).toBeInTheDocument();
    // Paused: it stands still.
    view.rerender(<Hub projects={[]} call={{ clientRef: "rec-7", sourceApp: "zoom", startedAt, elapsedMs: 140_000, paused: true }} run={(fn) => fn()} tiersOn={false} />);
    await act(async () => { vi.advanceTimersByTime(3_000); });
    expect(screen.getByText("On a call · Zoom · 2:20")).toBeInTheDocument();
    // A core that sent no elapsed time: from the call's start, ticking here.
    view.rerender(<Hub projects={[]} call={{ clientRef: "rec-7", sourceApp: "zoom", startedAt, paused: false }} run={(fn) => fn()} tiersOn={false} />);
    await act(flushAsync);
    const seconds = () => {
      const [m, sec] = (screen.getByText(/^On a call · Zoom · \d+:\d\d$/).textContent ?? "").split(" · ")[2].split(":").map(Number);
      return m * 60 + sec;
    };
    const from = seconds();
    expect(from).toBeGreaterThanOrEqual(600);
    await act(async () => { vi.advanceTimersByTime(2_000); });
    expect(seconds() - from).toBe(2);
    vi.useRealTimers();
    fireEvent.click(screen.getByRole("button", { name: "Get help on this call" }));
    await act(flushAsync);
    expect(callsOf("assist_start").at(-1)).toEqual({ prepId: null, mode: null, practice: false, clientRef: "rec-7" });
  });

  it("Coming up: the scheduled, the armed and the drafts with something in them; Start for the armed, Continue opens the prep", async () => {
    // As the server lists them (AssistPrepController@index): every prep with no status, else only those in it.
    const all = [
      prep({ id: "p9", title: "Acme catch-up", meeting_type: "existing_client", status: "armed" }),
      prep({ id: "p8", title: "Ali's review", meeting_type: "boss", status: "scheduled", scheduled_at: "2026-12-30T10:00:00Z" }),
      prep({ id: "p7", meeting_type: "interview", status: "draft", goals: "A React job" }),
      prep({ id: "p6", meeting_type: "interview", status: "draft" }),
      prep({ id: "p5", title: "Old call", meeting_type: "general", status: "done" }),
    ];
    respondWith("assist_preps_list", ({ status }) => all.filter((p) => status == null || p.status === status));
    respond("assist_schedule", prep({ id: "p9", status: "armed" }));
    respond("assist_prep_get", prep({ id: "p8", meeting_type: "boss", status: "scheduled" }));
    hub();
    await act(flushAsync);
    const coming = screen.getByRole("region", { name: "Coming up" });
    expect(within(coming).getAllByRole("listitem").map((r) => r.textContent)).toEqual([
      expect.stringContaining("Acme catch-up"), expect.stringContaining("Ali's review"), expect.stringContaining("Job interview"),
    ]);
    expect(within(coming).getByText("Ready")).toBeInTheDocument();
    expect(within(screen.getByRole("region", { name: "Past sessions" })).getByText("Old call")).toBeInTheDocument();
    fireEvent.click(within(coming).getByRole("button", { name: "Start" }));
    await act(flushAsync);
    expect(callsOf("assist_schedule")).toHaveLength(1);
    expect(callsOf("assist_schedule").at(-1)).toMatchObject({ prepId: "p9" });
    // Continue opens the prep and schedules nothing.
    fireEvent.click(within(screen.getByRole("region", { name: "Coming up" })).getAllByRole("button", { name: "Continue" })[0]);
    await act(flushAsync);
    expect(callsOf("assist_prep_get").at(-1)).toEqual({ prepId: "p8" });
    expect(callsOf("assist_schedule")).toHaveLength(1);
    expect(screen.getByRole("heading", { level: 1, name: "Client or boss meeting" })).toBeInTheDocument();
  });

  it("Coming up: armed, then soonest, then drafts by their last change; an untitled draft's line; Delete after asking", async () => {
    const all = [
      prep({ id: "d1", meeting_type: "interview", status: "draft", goals: "x", updated_at: "2026-12-01T09:00:00+00:00" }),
      prep({ id: "s1", title: "Late review", meeting_type: "boss", status: "scheduled", scheduled_at: "2026-12-30T10:00:00Z" }),
      prep({ id: "d2", meeting_type: "general", status: "draft", items: [item({ kind: "file", name: "agenda.pdf" })], updated_at: "2026-12-20T09:00:00+00:00" }),
      prep({ id: "a1", title: "Acme catch-up", meeting_type: "existing_client", status: "armed", scheduled_at: "2026-12-22T10:00:00Z" }),
      prep({ id: "s2", title: "Soon review", meeting_type: "boss", status: "scheduled", scheduled_at: "2026-12-23T10:00:00Z" }),
      // The server's Get ready that never ran is nothing: an empty draft stays out.
      prep({ id: "e1", meeting_type: "interview", status: "draft" }),
    ];
    let listed = all;
    respondWith("assist_preps_list", ({ status }) => listed.filter((p) => status == null || p.status === status));
    respond("assist_prep_delete", null);
    hub();
    await act(flushAsync);
    const rows = () => within(screen.getByRole("region", { name: "Coming up" })).getAllByRole("listitem");
    expect(rows().map((r) => r.querySelector(".el-row__title")?.textContent)).toEqual(["Acme catch-up", "Soon review", "Late review", "Other meeting", "Job interview"]);
    // An untitled draft is named by its kind once: its first file, or when it was saved.
    expect(rows()[3].textContent).toContain("agenda.pdf");
    expect(rows()[3].textContent?.match(/Other meeting/g)).toHaveLength(1);
    expect(rows()[4].textContent).toMatch(/Saved \S+/);
    expect(rows()[4].textContent?.match(/Job interview/g)).toHaveLength(1);
    // Delete asks first; Cancel keeps it.
    fireEvent.click(within(rows()[1]).getByRole("button", { name: "Delete Soon review" }));
    const dialog = screen.getByRole("alertdialog", { name: "Delete this session?" });
    expect(dialog).toHaveTextContent("Its notes, files and voice notes are deleted. Your project files and saved CVs stay. Sessions started from it keep their reports.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    expect(callsOf("assist_prep_delete")).toHaveLength(0);
    fireEvent.click(within(rows()[1]).getByRole("button", { name: "Delete Soon review" }));
    listed = all.filter((p) => p.id !== "s2");
    fireEvent.click(within(screen.getByRole("alertdialog")).getByRole("button", { name: "Delete" }));
    await act(flushAsync);
    expect(callsOf("assist_prep_delete")).toEqual([{ id: "s2" }]);
    expect(rows().map((r) => r.querySelector(".el-row__title")?.textContent)).not.toContain("Soon review");
  });

  it("the menus' Practice opens Practice", async () => {
    const { rerender } = render(<Hub projects={[]} call={null} run={(fn) => fn()} tiersOn={false} practiceRequest={0} />);
    await act(flushAsync);
    rerender(<Hub projects={[]} call={null} run={(fn) => fn()} tiersOn={false} practiceRequest={1} />);
    await act(flushAsync);
    expect(screen.getByRole("heading", { level: 1, name: "Practice" })).toBeInTheDocument();
  });

  it("MainApp puts the page in Coach's place behind ca_prep_v2, and the plan rows behind ca_tiers", () => {
    const main = readFileSync(resolve(__dirname, "../../views/main/MainApp.tsx"), "utf8");
    expect(main).toMatch(/ui\.flags\.ca_prep_v2\s*\? <AssistantHub /);
    expect(main).toMatch(/<ChangePlanSheet assistantRows=\{!!ui\.flags\.ca_tiers\} \/>/);
  });
});

describe("the boxes (CA-B2)", () => {
  it("Job interview: two boxes with CA-B2's labels, and no interview reminder line (D9)", async () => {
    form();
    await act(flushAsync);
    expect(screen.getAllByRole("textbox").filter((b) => b.tagName === "TEXTAREA").slice(0, 2).map((b) => b.getAttribute("aria-label"))).toEqual(["The job (optional)", "About you"]);
    expect(document.body.textContent).not.toMatch(/AI help|Check the rules/);
    expect(screen.queryByText("Say this at the start")).toBeNull();
  });

  it("Client or boss meeting: Who is it with, its two boxes and the consent line where it was", async () => {
    form({ kind: "client" });
    await act(flushAsync);
    expect(within(screen.getByRole("radiogroup", { name: "Who is it with?" })).getAllByRole("radio").map((r) => r.textContent)).toEqual(["Client", "Boss", "Team"]);
    expect(screen.getByRole("textbox", { name: "What did they ask for?" })).toBeInTheDocument();
    expect(screen.getByRole("textbox", { name: "What have you done, and what's left?" })).toBeInTheDocument();
    expect(screen.getByText("Say this at the start")).toBeInTheDocument();
  });

  it("nothing is made on the server until something is sent; then the prep, the name and the text", async () => {
    respond("assist_prep_add_text", item({ id: "t1", text: "React developer" }));
    form();
    await act(flushAsync);
    expect(callsOf("assist_prep_save")).toHaveLength(0);
    const job = screen.getByRole("textbox", { name: "The job (optional)" });
    fireEvent.change(job, { target: { value: "React developer" } });
    fireEvent.keyDown(job, { key: "Enter" });
    await act(flushAsync);
    expect(callsOf("assist_prep_save")).toHaveLength(1);
    expect(callsOf("assist_prep_set_fields").at(-1)).toEqual({ prepId: "p1", myName: "Sara", useProject: null, keep: null });
    expect(callsOf("assist_prep_add_text").at(-1)).toEqual({ prepId: "p1", section: "job", text: "React developer" });
    expect(screen.getByText("React developer")).toBeInTheDocument();
    expect(job).toHaveValue("");
  });

  it("says once, under the title, that any language is fine; under the boxes only the counts", async () => {
    form({ prep: prep({ limits: { files: 10, voice_notes: 10 } }) });
    await act(flushAsync);
    expect(document.querySelector(".el-prep > .el-page__line")).toHaveTextContent(PREP_INTRO);
    expect(document.body.textContent?.split("Any language is fine.").length).toBe(2);
    const hints = [...document.querySelectorAll(".el-box__hint")].map((p) => p.textContent);
    expect(hints).toEqual(["0 of 10 files · 0 of 10 voice notes"]);
    // A box with no line under it isn't described by one.
    const fields = screen.getAllByRole("textbox").filter((f) => f.classList.contains("el-box__field"));
    expect(fields.map((f) => !!f.getAttribute("aria-describedby"))).toEqual([false, true]);
  });

  it("More options opens with the app's chevron, not the browser's triangle", async () => {
    form();
    await act(flushAsync);
    const more = screen.getByText("More options").closest("summary")!;
    expect(more.closest("details")).toHaveClass("el-more");
    expect(more.querySelector("svg")).not.toBeNull();
  });

  it("the footer says each plan's own limits: two payloads, two lines", async () => {
    const { unmount } = render(<PrepForm kind="interview" prep={prep({ items: [item({ kind: "file", name: "cv.pdf", section: "cv" })], limits: { files: 10, voice_notes: 10 } })}
      projects={[]} callRef={null} entitlements={makeEntitlements()} tiersOn={false} profileName="" onBack={vi.fn()} onStarted={vi.fn()} />);
    await act(flushAsync);
    expect(screen.getByText(/1 of 10 files · 0 of 10 voice notes/)).toBeInTheDocument();
    unmount();
    render(<PrepForm kind="interview" prep={prep({ items: [item({ kind: "file", name: "cv.pdf", section: "cv" })], limits: null })}
      projects={[]} callRef={null} entitlements={makeEntitlements({ prep_limits: { files: 3 } })} tiersOn={false} profileName="" onBack={vi.fn()} onStarted={vi.fn()} />);
    await act(flushAsync);
    expect(screen.getByText(/1 of 3 files/)).toBeInTheDocument();
    expect(screen.queryByText(/voice notes/)).toBeNull();
  });

  it("each box's mic says Voice note, as its name and its tooltip, in its box's region (as the paperclip says Attach)", async () => {
    form({ prep: prep() });
    await act(flushAsync);
    for (const box of ["The job (optional)", "About you"]) expect(micOf(box), box).toHaveAttribute("title", "Voice note");
  });

  it("an empty box reads as the window does: auto in English; typed, as its words do", async () => {
    form({ prep: prep() });
    await act(flushAsync);
    const field = screen.getByRole("textbox", { name: "About you" });
    expect(field).toHaveAttribute("dir", "auto");
    fireEvent.change(field, { target: { value: "I built two shops." } });
    expect(field).toHaveAttribute("dir", "auto");
  });

  it("each box's paperclip says Attach, as its name and its tooltip (as the web's), in its box's region", async () => {
    form({ prep: prep() });
    await act(flushAsync);
    for (const box of ["The job (optional)", "About you"]) {
      const clip = within(screen.getByRole("region", { name: box })).getByRole("button", { name: "Attach" });
      expect(clip, box).toHaveAttribute("title", "Attach");
    }
  });

  it("a refused file says the server's number; files_per_box is learned from the refusal", async () => {
    respond("assist_prep_pick_files", ["/Users/s/a.pdf", "/Users/s/b.pdf"]);
    respondWith("assist_prep_add_file", () => Promise.reject({ code: "limit_reached", limit: "files_per_box", value: 5 }));
    form({ prep: prep() });
    await act(flushAsync);
    fireEvent.click(within(screen.getByRole("region", { name: "The job (optional)" })).getByRole("button", { name: "Attach" }));
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("One box takes 5 files.");
    expect(callsOf("assist_prep_add_file")).toHaveLength(1);
  });

  it("a voice note: the mic records in its box (time and level), Send sends it to that box, Cancel drops it", async () => {
    respond("voice_note_start", null);
    respond("voice_note_cancel", null);
    respond("voice_note_send", item({ id: "v1", kind: "voice", section: "cv", duration_ms: 12_000, text: "I built two shops." }));
    form({ prep: prep({ limits: { voice_seconds: 180 } }) });
    await act(flushAsync);
    fireEvent.click(micOf("About you"));
    await act(flushAsync);
    expect(callsOf("voice_note_start").at(-1)).toEqual({ longestSecs: 180 });
    // The other box's mic waits.
    expect(micOf("The job (optional)")).toBeDisabled();
    await act(async () => emitEvent("voice_note:level", { level: 0.15, seconds: 7 }));
    expect(screen.getByLabelText("Recording a voice note, 0:07")).toBeInTheDocument();
    // The level is a meter of five small bars (three lit for ordinary speech), never a line beside "0:07 / 3:00" that
    // reads as progress.
    const meter = document.querySelector(".el-box__level") as HTMLElement;
    expect(meter.querySelectorAll(".el-box__bar")).toHaveLength(5);
    expect(meter.querySelectorAll(".el-box__bar--on")).toHaveLength(3);
    expect(meter.querySelector("[style]")).toBeNull();
    await act(async () => emitEvent("voice_note:level", { level: 0, seconds: 8 }));
    expect(document.querySelectorAll(".el-box__bar--on")).toHaveLength(0);
    // The core's RMS on the Record meters' scale: the room's hum lights none, quiet speech one, ordinary speech three,
    // a loud voice all five.
    expect([0, 0.003, 0.012, 0.06, 0.15, 0.25, 2, Number.NaN].map(litBars)).toEqual([0, 0, 0, 1, 3, 5, 5, 0]);
    fireEvent.click(screen.getByRole("button", { name: "Send the voice note" }));
    await act(flushAsync);
    expect(callsOf("voice_note_send").at(-1)).toEqual({ prepId: "p1", section: "cv" });
    expect(screen.getByText("I built two shops.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Send the voice note" })).toBeNull();

    fireEvent.click(micOf("About you"));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Cancel the voice note" }));
    await act(flushAsync);
    expect(callsOf("voice_note_cancel")).toHaveLength(1);
  });

  it("a voice note makes the prep only when it is sent: a refused microphone or a cancelled note leaves nothing", async () => {
    respondWith("voice_note_start", () => Promise.reject({ code: "microphone_off", text: "The microphone is off for EchoLedger." }));
    respond("voice_note_cancel", null);
    respond("voice_note_send", item({ id: "v1", kind: "voice", section: "cv", text: "I built two shops." }));
    form();
    await act(flushAsync);
    fireEvent.click(micOf("About you"));
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("The microphone is off for EchoLedger.");
    expect(callsOf("assist_prep_save"), "refused: nothing made").toHaveLength(0);
    respond("voice_note_start", null);
    fireEvent.click(micOf("About you"));
    await act(flushAsync);
    // Get ready waits while it records.
    expect(screen.getByRole("button", { name: "Get ready" })).toBeDisabled();
    fireEvent.click(screen.getByRole("button", { name: "Cancel the voice note" }));
    await act(flushAsync);
    expect(callsOf("assist_prep_save"), "cancelled: nothing made").toHaveLength(0);
    expect(screen.getByRole("button", { name: "Get ready" })).toBeEnabled();
    fireEvent.click(micOf("About you"));
    await act(flushAsync);
    expect(callsOf("assist_prep_save")).toHaveLength(0);
    fireEvent.click(screen.getByRole("button", { name: "Send the voice note" }));
    await act(flushAsync);
    expect(callsOf("assist_prep_save"), "made at Send").toHaveLength(1);
    expect(callsOf("voice_note_send").at(-1)).toEqual({ prepId: "p1", section: "cv" });
    expect(screen.getByText("I built two shops.")).toBeInTheDocument();
  });

  it("voice notes count as the server counts them: a deleted one still counts", async () => {
    form({ prep: prep({ limits: { voice_notes: 3 }, voice_notes_added: 3, items: [item()] }) });
    await act(flushAsync);
    expect(screen.getByText(/3 of 3 voice notes/)).toBeInTheDocument();
    fireEvent.click(micOf("About you"));
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("This prep takes 3 voice notes.");
    expect(callsOf("voice_note_start")).toHaveLength(0);
  });

  it("every control has a name a screen reader says", async () => {
    form({ prep: prep({ items: [item()] }) });
    await act(flushAsync);
    for (const b of screen.getAllByRole("button")) expect(b.textContent?.trim() || b.getAttribute("aria-label")).toBeTruthy();
    expect(screen.getByRole("button", { name: "More for React developer, Lahore" })).toBeInTheDocument();
  });

  it("the tier row shows only the plan's tiers, with ca_tiers; no count of the app's own", async () => {
    const e: Entitlements = makeEntitlements({ call_assistant: { tiers: ["light", "standard", "best"], features: [], trial: null } });
    const { unmount } = form({ entitlements: e, tiersOn: true });
    await act(flushAsync);
    const tiers = screen.getByRole("group", { name: "Quality" });
    expect(within(tiers).getAllByRole("radio").map((r) => r.getAttribute("value"))).toEqual(["light", "standard", "best"]);
    expect(tiers.textContent).not.toMatch(/2\.5|Counts as/);
    unmount();
    form({ entitlements: makeEntitlements(), tiersOn: true });
    await act(flushAsync);
    expect(screen.queryByRole("group", { name: "Quality" })).toBeNull();
  });
});

describe("Here's what I understood (CA-B3)", () => {
  it("Get ready shows the progress, then the result: summary, at most 3 quick questions, likely questions, intro", async () => {
    respond("assist_prep_prepare", prep({ items: [item()], prep: { status: "building", tier: null, model: null, built_at: null, error: null, notice: null, corrections_used: null, corrections_left: null, result: null } }));
    form({ prep: prep({ items: [item()] }) });
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Get ready" }));
    await act(flushAsync);
    expect(callsOf("assist_prep_prepare").at(-1)).toEqual({ prepId: "p1", tier: null });
    expect(screen.getByTestId("understood-progress")).toHaveTextContent("Understanding the job…");
  });

  it("the result: at most 3 quick questions answered in one update; corrections used → Press Get ready again", async () => {
    respond("assist_prep_correct", ready());
    form({ prep: ready() });
    await act(flushAsync);
    expect(screen.getByRole("heading", { name: "Here’s what I understood" })).toBeInTheDocument();
    expect(screen.getByText(RESULT.summary as string)).toBeInTheDocument();
    expect(screen.getAllByRole("textbox").filter((b) => b.id.startsWith("quick-"))).toHaveLength(3);
    expect(screen.queryByText("A fourth question?")).toBeNull();
    fireEvent.change(screen.getByLabelText("When can you start?"), { target: { value: "In two weeks" } });
    fireEvent.click(screen.getByRole("button", { name: "Update my prep" }));
    await act(flushAsync);
    expect(callsOf("assist_prep_correct").at(-1)).toEqual({ prepId: "p1", text: "When can you start?\nIn two weeks" });
  });

  it("no corrections left: the page asks for Get ready again", async () => {
    form({ prep: ready({ prep: { ...ready().prep!, corrections_used: 3, corrections_left: 0 } }) });
    await act(flushAsync);
    expect(screen.getByText("Press Get ready again.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Get ready again" })).toBeInTheDocument();
  });

  it("Practice first and Practice this both start practice through the one entry; no call is recorded", async () => {
    const p = form({ prep: ready() });
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Practice first" }));
    await act(flushAsync);
    expect(callsOf("assist_start").at(-1)).toEqual({ prepId: "p1", mode: null, practice: true, clientRef: null });
    fireEvent.click(screen.getByRole("button", { name: "Practice this" }));
    await act(flushAsync);
    expect(callsOf("assist_start")).toHaveLength(2);
    expect(callsOf("assist_start").at(-1)).toMatchObject({ practice: true, clientRef: null });
    expect(p.onStarted).toHaveBeenCalledTimes(2);
    // One call site: only practiceEntry starts a practice.
    const sources = ["PrepForm.tsx", "Understood.tsx", "Hub.tsx", "Composer.tsx"].map((f) => readFileSync(resolve(__dirname, f), "utf8"));
    expect(sources.join("\n").match(/startPractice\(/g)).toHaveLength(1);
    expect(sources.join("\n")).not.toMatch(/assist\.start\([^)]*true\)/);
  });

  it("Start on this call joins the running call at once", async () => {
    const p = form({ prep: ready(), callRef: "rec-7" });
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Start on this call" }));
    await act(flushAsync);
    expect(callsOf("assist_start").at(-1)).toEqual({ prepId: "p1", mode: "balanced", practice: false, clientRef: "rec-7" });
    expect(p.onStarted).toHaveBeenCalled();
  });

  it("Start on a call with nothing sent: the prep is made first when Answers in, the name or who it is with was chosen", async () => {
    respond("assist_answer_language_set", "urdu");
    const plain = form({ callRef: "rec-7" });
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Start on this call" }));
    await act(flushAsync);
    expect(callsOf("assist_prep_save"), "nothing chosen: nothing made").toHaveLength(0);
    expect(callsOf("assist_start").at(-1)).toMatchObject({ prepId: null, clientRef: "rec-7" });
    plain.unmount();
    form({ callRef: "rec-7" });
    await act(flushAsync);
    fireEvent.click(screen.getByRole("combobox", { name: /Answers in/ }));
    fireEvent.click(screen.getByRole("option", { name: "Urdu" }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Start on this call" }));
    await act(flushAsync);
    expect(callsOf("assist_prep_save")).toHaveLength(1);
    expect(callsOf("assist_answer_language_set").at(-1)).toEqual({ prepId: "p1", language: "urdu" });
    expect(callsOf("assist_start").at(-1)).toMatchObject({ prepId: "p1", clientRef: "rec-7" });
  });

  it("a meeting's time shows as it is here (UTC+5) and isn't moved when Start leaves it as it was", async () => {
    const zone = process.env.TZ;
    process.env.TZ = "Asia/Karachi";
    try {
      expect(new Date("2026-12-23T10:00:00Z").getHours(), "this run is in UTC+5").toBe(15);
      respond("assist_schedule", prep({ status: "scheduled", scheduled_at: "2026-12-23T10:00:00+00:00" }));
      const view = form({ prep: prep({ status: "scheduled", scheduled_at: "2026-12-23T10:00:00+00:00" }) });
      await act(flushAsync);
      expect(screen.getByLabelText("Date and time")).toHaveValue("2026-12-23T15:00");
      fireEvent.click(screen.getByRole("button", { name: "Start at that time" }));
      await act(flushAsync);
      expect(callsOf("assist_schedule").at(-1)).toEqual({ prepId: "p1", at: "2026-12-23T10:00:00+00:00" });
      view.unmount();
      form({ prep: prep({ status: "scheduled", scheduled_at: "2026-12-23T10:00:00+00:00" }) });
      await act(flushAsync);
      fireEvent.change(screen.getByLabelText("Date and time"), { target: { value: "2026-12-23T16:30" } });
      fireEvent.click(screen.getByRole("button", { name: "Start at that time" }));
      await act(flushAsync);
      expect(callsOf("assist_schedule").at(-1)).toEqual({ prepId: "p1", at: "2026-12-23T11:30:00.000Z" });
    } finally {
      if (zone === undefined) delete process.env.TZ;
      else process.env.TZ = zone;
    }
  });

  it("Start with no call: the prep waits for the call, and the page says it is ready", async () => {
    respond("assist_schedule", ready({ status: "armed" }));
    form({ prep: ready() });
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Start the call" }));
    await act(flushAsync);
    expect(callsOf("assist_schedule")).toHaveLength(1);
    expect(screen.getByRole("button", { name: "Ready for your call" })).toBeDisabled();
    expect(screen.getByText("Ready for your call. When it starts, the card asks to help.")).toBeInTheDocument();
  });
});

describe("Get ready's details", () => {
  const quickRow = (question: string) => screen.getByText(question, { selector: "label" }).closest("li") as HTMLElement;

  /** Speaks an answer to "When can you start?" and presses Done: the bar's last step. */
  const speakTo = async (question = "When can you start?") => {
    fireEvent.click(screen.getByRole("button", { name: `Answer by speaking: ${question}` }));
    await act(flushAsync);
    fireEvent.click(within(quickRow(question)).getByRole("button", { name: "Done" }));
    await act(flushAsync);
  };

  it("a quick question answered by voice: the bar in its field's place, only the words back into the field, nothing added to the prep", async () => {
    respond("voice_note_start", null);
    let heard: (text: string) => void = () => undefined;
    respondWith("voice_note_words", () => new Promise((resolve) => { heard = resolve; }));
    form({ prep: ready({ limits: { voice_words: true } }) });
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Answer by speaking: When can you start?" }));
    await act(flushAsync);
    const row = quickRow("When can you start?");
    // The keyboard goes to the bar's Done (a check: it ends the answer, it sends nothing).
    const done = within(row).getByRole("button", { name: "Done" });
    expect(document.activeElement).toBe(done);
    const glyph = (el: Element | null) => [...(el?.querySelectorAll("svg path, svg polyline") ?? [])].map((p) => p.getAttribute("d") ?? p.getAttribute("points")).join("|");
    const check = render(<Icons.CheckIcon />);
    expect(glyph(done)).not.toBe("");
    expect(glyph(done)).toBe(glyph(check.container));
    check.unmount();
    // The bar names an answer: its words come back, no voice note is kept.
    expect(within(row).getByRole("timer")).toHaveAccessibleName("Recording your answer, 0:00");
    // Its two buttons say their words (Cancel, Done), never a voice note.
    expect(within(row).getByRole("button", { name: "Cancel" })).toHaveTextContent("Cancel");
    expect(done).toHaveTextContent("Done");
    expect(row.textContent).not.toMatch(/voice note/i);
    for (const b of within(row).getAllByRole("button")) expect(b.getAttribute("aria-label") ?? "").not.toMatch(/voice note/i);
    expect(within(row).queryByRole("button", { name: "Send the voice note" })).toBeNull();
    expect(within(row).queryByRole("textbox")).toBeNull();
    // The other questions' microphones wait, and the page stays while it records: its words would be lost.
    expect(screen.getByRole("button", { name: "Answer by speaking: What salary do you expect?" })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Edit prep" })).toBeDisabled();
    fireEvent.click(within(row).getByRole("button", { name: "Done" }));
    await act(flushAsync);
    expect(within(quickRow("When can you start?")).getByRole("button", { name: "Reading your answer…" })).toHaveAttribute("aria-busy", "true");
    await act(async () => heard("In two weeks"));
    await act(flushAsync);
    expect(callsOf("voice_note_words")).toEqual([{ prepId: "p1" }]);
    expect(within(quickRow("When can you start?")).getByRole("textbox")).toHaveValue("In two weeks");
    expect(document.activeElement, "back to its field as the bar goes").toBe(within(quickRow("When can you start?")).getByRole("textbox"));
    expect(callsOf("voice_note_send"), "no bubble: nothing is added to the prep").toHaveLength(0);
    expect(callsOf("assist_prep_item_delete")).toHaveLength(0);
    expect(screen.queryByRole("alert")).toBeNull();
    expect(screen.getByRole("button", { name: "Edit prep" })).toBeEnabled();
  });

  it("the quick questions take no spoken answer until the server reads its words without keeping a voice note", async () => {
    form({ prep: ready() });
    await act(flushAsync);
    expect(screen.queryByRole("button", { name: /^Answer by speaking/ }), "no voice note used up for a quick answer").toBeNull();
    expect(within(quickRow("When can you start?")).getByRole("textbox")).toBeEnabled();
  });

  it("a spoken answer takes none of the prep's voice notes: its microphone works with them all used", async () => {
    respond("voice_note_start", null);
    respond("voice_note_words", "In two weeks");
    form({ prep: ready({ limits: { voice_notes: 1, voice_words: true }, voice_notes_added: 1 }) });
    await act(flushAsync);
    await speakTo();
    expect(callsOf("voice_note_start")).toHaveLength(1);
    expect(within(quickRow("When can you start?")).getByRole("textbox")).toHaveValue("In two weeks");
    expect(screen.queryByRole("alert")).toBeNull();
  });

  it("spoken words come after what was typed, and the same words said again come again", async () => {
    respond("voice_note_start", null);
    respond("voice_note_words", " next month ");
    form({ prep: ready({ limits: { voice_words: true } }) });
    await act(flushAsync);
    fireEvent.change(within(quickRow("When can you start?")).getByRole("textbox"), { target: { value: "Early " } });
    await speakTo();
    expect(within(quickRow("When can you start?")).getByRole("textbox")).toHaveValue("Early next month");
    await speakTo();
    expect(within(quickRow("When can you start?")).getByRole("textbox")).toHaveValue("Early next month next month");
    expect(within(quickRow("What salary do you expect?")).getByRole("textbox"), "only the question spoken to").toHaveValue("");
  });

  it("a server that can't hear spoken words now: the microphone goes, the question says to type, typing still answers", async () => {
    respond("voice_note_start", null);
    respondWith("voice_note_words", () => Promise.reject({ code: "voice_not_set_up", status: 503, text: "Voice notes are not set up." }));
    form({ prep: ready({ limits: { voice_words: true } }) });
    await act(flushAsync);
    await speakTo();
    expect(screen.queryByRole("alert"), "nothing to fix: no error").toBeNull();
    expect(screen.queryByRole("button", { name: /^Answer by speaking/ })).toBeNull();
    const row = quickRow("When can you start?");
    const line = within(row).getByRole("status");
    expect(line).toHaveTextContent("Speaking isn't available right now. Type your answer.");
    expect(within(quickRow("What salary do you expect?")).queryByRole("status"), "in that question's place alone").toBeNull();
    const field = within(row).getByRole("textbox");
    expect(field).toHaveValue("");
    expect(document.activeElement).toBe(field);
    expect(field).toHaveAttribute("aria-describedby", line.id);
    fireEvent.change(field, { target: { value: "In two weeks" } });
    expect(screen.getByRole("button", { name: "Update my prep" })).toBeEnabled();
    expect(within(quickRow("When can you start?")).queryByRole("status"), "the next answer clears it").toBeNull();
    expect(screen.queryByRole("button", { name: /^Answer by speaking/ }), "the microphone stays hidden").toBeNull();
  });

  it("Cancel and a refused microphone: the keyboard back in the field, the refusal under its own question", async () => {
    respond("voice_note_start", null);
    respond("voice_note_cancel", null);
    form({ prep: ready({ limits: { voice_words: true } }) });
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Answer by speaking: When can you start?" }));
    await act(flushAsync);
    expect(document.activeElement).toBe(within(quickRow("When can you start?")).getByRole("button", { name: "Done" }));
    fireEvent.click(within(quickRow("When can you start?")).getByRole("button", { name: "Cancel" }));
    await act(flushAsync);
    expect(document.activeElement).toBe(within(quickRow("When can you start?")).getByRole("textbox"));
    // The microphone refused as it starts (microphone_off): said under that question, never at the page's foot.
    respondWith("voice_note_start", () => Promise.reject({ code: "microphone_off", text: "The microphone is off for EchoLedger. Allow it in your computer's privacy settings." }));
    fireEvent.click(screen.getByRole("button", { name: "Answer by speaking: What salary do you expect?" }));
    await act(flushAsync);
    const row = quickRow("What salary do you expect?");
    const alert = within(row).getByRole("alert");
    expect(alert).toHaveTextContent("The microphone is off for EchoLedger. Allow it in your computer's privacy settings.");
    expect(screen.getAllByRole("alert")).toEqual([alert]);
    expect(within(row).getByRole("textbox")).toHaveAttribute("aria-describedby", alert.id);
    expect(within(quickRow("When can you start?")).getByRole("textbox")).not.toHaveAttribute("aria-describedby");
    fireEvent.change(within(row).getByRole("textbox"), { target: { value: "Market rate" } });
    expect(within(quickRow("What salary do you expect?")).queryByRole("alert"), "the next answer clears it").toBeNull();
  });

  it("the bar going leaves a keyboard taken elsewhere meanwhile where it is", async () => {
    respond("voice_note_start", null);
    let heard: (text: string) => void = () => undefined;
    respondWith("voice_note_words", () => new Promise((resolve) => { heard = resolve; }));
    form({ prep: ready({ limits: { voice_words: true } }) });
    await act(flushAsync);
    // Done pressed, and while its words are read the person goes to "Something wrong? Tell me".
    await speakTo();
    const tell = screen.getByLabelText("Something wrong? Tell me");
    act(() => tell.focus());
    await act(async () => heard("In two weeks"));
    await act(flushAsync);
    expect(within(quickRow("When can you start?")).getByRole("textbox")).toHaveValue("In two weeks");
    expect(document.activeElement, "never pulled out of Tell me").toBe(tell);
    // Or to another question's field: it stays there too.
    await speakTo();
    const salary = within(quickRow("What salary do you expect?")).getByRole("textbox");
    act(() => salary.focus());
    await act(async () => heard("next month"));
    await act(flushAsync);
    expect(document.activeElement).toBe(salary);
  });

  it("a new result clears the refusals under the quick questions; the note that speaking is off stays", async () => {
    respond("voice_note_start", null);
    respondWith("voice_note_words", () => Promise.reject({ code: "voice_unreadable", status: 422 }));
    respond("assist_prep_correct", ready({ limits: { voice_words: true } }));
    form({ prep: ready({ limits: { voice_words: true } }) });
    await act(flushAsync);
    // Update my prep took another answer: the refusal under the first question goes with the old result.
    await speakTo();
    expect(within(quickRow("When can you start?")).getByRole("alert")).toHaveTextContent("I couldn't hear your answer. Try again.");
    fireEvent.change(within(quickRow("What salary do you expect?")).getByRole("textbox"), { target: { value: "Market rate" } });
    fireEvent.click(screen.getByRole("button", { name: "Update my prep" }));
    await act(flushAsync);
    expect(callsOf("assist_prep_correct")).toHaveLength(1);
    expect(screen.queryByRole("alert")).toBeNull();
    expect(within(quickRow("When can you start?")).getByRole("textbox")).not.toHaveAttribute("aria-describedby");
    // A refusal under one question, then speaking off under another; Edit prep and Get ready: only the note stays.
    await speakTo("What salary do you expect?");
    expect(within(quickRow("What salary do you expect?")).getByRole("alert")).toBeInTheDocument();
    respondWith("voice_note_words", () => Promise.reject({ code: "voice_not_set_up", status: 503 }));
    await speakTo();
    expect(within(quickRow("When can you start?")).getByRole("status")).toHaveTextContent("Speaking isn't available right now. Type your answer.");
    respond("assist_prep_prepare", ready({ limits: { voice_words: true } }));
    fireEvent.click(screen.getByRole("button", { name: "Edit prep" }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Get ready" }));
    await act(flushAsync);
    expect(screen.queryByRole("alert")).toBeNull();
    expect(within(quickRow("What salary do you expect?")).getByRole("textbox")).not.toHaveAttribute("aria-describedby");
    const note = within(quickRow("When can you start?")).getByRole("status");
    expect(note).toHaveTextContent("Speaking isn't available right now. Type your answer.");
    expect(within(quickRow("When can you start?")).getByRole("textbox")).toHaveAttribute("aria-describedby", note.id);
    expect(screen.queryByRole("button", { name: /^Answer by speaking/ }), "speaking stays off").toBeNull();
  });

  it("an answer too long says so as an answer; one applied comes back nowhere when the page is drawn again", async () => {
    respond("voice_note_start", null);
    respondWith("voice_note_words", () => Promise.reject({ code: "voice_too_long", status: 422 }));
    form({ prep: ready({ limits: { voice_words: true, voice_seconds: 60 } }) });
    await act(flushAsync);
    await speakTo();
    expect(within(quickRow("When can you start?")).getByRole("alert")).toHaveTextContent("Answers can be up to 1:00.");
    respond("voice_note_words", "In two weeks");
    await speakTo();
    expect(within(quickRow("When can you start?")).queryByRole("alert")).toBeNull();
    expect(within(quickRow("When can you start?")).getByRole("textbox")).toHaveValue("In two weeks");
    // Edit prep and Get ready again: the result is drawn afresh, without the answer said before.
    respond("assist_prep_prepare", ready({ limits: { voice_words: true, voice_seconds: 60 } }));
    fireEvent.click(screen.getByRole("button", { name: "Edit prep" }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Get ready" }));
    await act(flushAsync);
    expect(within(quickRow("When can you start?")).getByRole("textbox")).toHaveValue("");
  });

  it("nothing heard, or audio the server couldn't read: said as an answer, the field kept as it was", async () => {
    respond("voice_note_start", null);
    respond("voice_note_words", "  ");
    form({ prep: ready({ limits: { voice_words: true } }) });
    await act(flushAsync);
    await speakTo();
    // Under its own question.
    expect(within(quickRow("When can you start?")).getByRole("alert")).toHaveTextContent("I couldn't hear your answer. Try again.");
    expect(within(quickRow("When can you start?")).getByRole("textbox")).toHaveValue("");
    respondWith("voice_note_words", () => Promise.reject({ code: "voice_unreadable", status: 422 }));
    await speakTo();
    expect(within(quickRow("When can you start?")).getByRole("alert")).toHaveTextContent("I couldn't hear your answer. Try again.");
    // A limit says the plan's words, as a voice note's does; the microphone stays for next month.
    respondWith("voice_note_words", () => Promise.reject({ code: "limit_reached", limit: "voice_notes_month", value: 100, status: 403 }));
    await speakTo();
    expect(within(quickRow("When can you start?")).getByRole("alert")).toHaveTextContent("You've used this month's 100 voice notes.");
    expect(screen.getByRole("button", { name: "Answer by speaking: When can you start?" })).toBeEnabled();
  });

  it("leaving the page while a voice note starts or records stops it", async () => {
    let started: (v: null) => void = () => undefined;
    respondWith("voice_note_start", () => new Promise((resolve) => { started = resolve; }));
    respond("voice_note_cancel", null);
    const starting = form({ prep: prep() });
    await act(flushAsync);
    fireEvent.click(micOf("About you"));
    await act(flushAsync);
    starting.unmount();
    expect(callsOf("voice_note_cancel")).toHaveLength(1);
    // The start finishes after the page went: cancelled again, so the microphone never stays on.
    await act(async () => started(null));
    await act(flushAsync);
    expect(callsOf("voice_note_cancel")).toHaveLength(2);

    respond("voice_note_start", null);
    const recording = form({ prep: prep() });
    await act(flushAsync);
    fireEvent.click(micOf("About you"));
    await act(flushAsync);
    expect(screen.getByRole("button", { name: "Send the voice note" })).toBeInTheDocument();
    recording.unmount();
    expect(callsOf("voice_note_cancel")).toHaveLength(3);
  });

  it("a tier chosen for a saved prep saves its mode, and Start waits for that save", async () => {
    let saved: (v: unknown) => void = () => undefined;
    respondWith("assist_prep_save", () => new Promise((resolve) => { saved = resolve; }));
    respond("assist_schedule", prep({ status: "armed" }));
    const e: Entitlements = makeEntitlements({ call_assistant: { tiers: ["light", "standard"], features: [], trial: null } });
    // A saved prep opens with its own tier (balanced: Standard), not the one kept from another prep.
    remember("echoledger.assistantTier", "light");
    form({ prep: prep({ items: [item()], mode: "balanced" }), entitlements: e, tiersOn: true });
    await act(flushAsync);
    const radios = within(screen.getByRole("group", { name: "Quality" })).getAllByRole("radio") as HTMLInputElement[];
    expect(radios.find((r) => r.checked)?.value).toBe("standard");
    const other = radios.find((r) => r.value === "light") as HTMLInputElement;
    fireEvent.click(other);
    await act(flushAsync);
    expect(callsOf("assist_prep_save").at(-1)).toMatchObject({ prep: { id: "p1", mode: "fast" } });
    fireEvent.click(screen.getByRole("button", { name: "Start the call" }));
    await act(flushAsync);
    expect(callsOf("assist_schedule")).toHaveLength(0);
    await act(async () => saved(prep()));
    await act(flushAsync);
    expect(callsOf("assist_schedule")).toHaveLength(1);
  });

  it("corrections: each change says it uses one; a 429 corrections_used asks for Get ready again; the example fits the kind", async () => {
    respondWith("assist_prep_correct", () => Promise.reject({ code: "corrections_used" }));
    const view = form({ prep: ready() });
    await act(flushAsync);
    expect(within(quickRow("When can you start?").closest("section") as HTMLElement).getByText("Uses 1 correction. 3 left.")).toBeInTheDocument();
    const tell = screen.getByLabelText("Something wrong? Tell me");
    expect(tell).toHaveAttribute("placeholder", "e.g. I left that job in March.");
    fireEvent.change(tell, { target: { value: "I left in May" } });
    fireEvent.click(screen.getByRole("button", { name: "Send" }));
    await act(flushAsync);
    expect(screen.queryByLabelText("Something wrong? Tell me")).toBeNull();
    expect(screen.getByRole("button", { name: "Get ready again" })).toBeInTheDocument();
    view.unmount();

    form({ kind: "client", prep: ready({ meeting_type: "existing_client", prep: { ...ready().prep!, result: { ...RESULT, opening: "Hello Bilal." } } }) });
    await act(flushAsync);
    expect(screen.getByLabelText("Something wrong? Tell me")).toHaveAttribute("placeholder", "e.g. The payment page is done now.");
    const opening = screen.getByRole("region", { name: "Your opening" });
    expect(within(opening).getByText("Uses 1 correction. 3 left.")).toBeInTheDocument();
  });

  it("a text longer than a box takes is refused here, in words, with the server's number", async () => {
    form({ prep: prep({ limits: { item_chars: 10 } }) });
    await act(flushAsync);
    const job = screen.getByRole("textbox", { name: "The job (optional)" });
    fireEvent.change(job, { target: { value: "React developer" } });
    fireEvent.keyDown(job, { key: "Enter" });
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("This is longer than one box takes (10 characters). Attach it as a file, or send it in parts.");
    expect(callsOf("assist_prep_add_text")).toHaveLength(0);
    expect(job).toHaveValue("React developer");
  });

  it("a pasted picture is attached only when no text comes with it", async () => {
    respond("assist_prep_add_data", item({ id: "ph", kind: "file", name: "Pasted picture.png" }));
    form({ prep: prep() });
    await act(flushAsync);
    const job = screen.getByRole("textbox", { name: "The job (optional)" });
    const picture = new File([new Uint8Array([137, 80, 78, 71])], "", { type: "image/png" });
    fireEvent.paste(job, { clipboardData: { files: [picture], getData: (kind: string) => (kind === "text/plain" ? "React developer, Lahore" : "") } });
    await act(async () => { await new Promise((r) => setTimeout(r, 30)); });
    await act(flushAsync);
    expect(callsOf("assist_prep_add_data")).toHaveLength(0);
    fireEvent.paste(job, { clipboardData: { files: [picture], getData: () => "  " } });
    await act(async () => { await new Promise((r) => setTimeout(r, 30)); });
    await act(flushAsync);
    expect(callsOf("assist_prep_add_data")).toHaveLength(1);
    expect(callsOf("assist_prep_add_data").at(-1)).toMatchObject({ prepId: "p1", section: "job", name: "Pasted picture.png" });
    // The extension from the type; a picture that isn't a JPEG, PNG or WebP is refused in the file-type words.
    fireEvent.paste(job, { clipboardData: { files: [new File([new Uint8Array([255, 216])], "photo.png", { type: "image/jpeg" })], getData: () => "" } });
    await act(async () => { await new Promise((r) => setTimeout(r, 30)); });
    await act(flushAsync);
    expect(callsOf("assist_prep_add_data").at(-1)).toMatchObject({ name: "photo.jpg" });
    fireEvent.paste(job, { clipboardData: { files: [new File([new Uint8Array([71, 73, 70])], "moving.gif", { type: "image/gif" })], getData: () => "" } });
    await act(flushAsync);
    expect(callsOf("assist_prep_add_data")).toHaveLength(2);
    expect(screen.getByRole("alert")).toHaveTextContent("Add a PDF, a Word file, a photo or text.");
  });

  it("Team is kept for the prep on this computer; a meeting type that changed elsewhere wins", async () => {
    respond("assist_prep_save", prep({ id: "p3", meeting_type: "boss" }));
    const first = form({ kind: "client", prep: prep({ id: "p3", meeting_type: "existing_client" }) });
    await act(flushAsync);
    const who = () => within(screen.getByRole("radiogroup", { name: "Who is it with?" })).getAllByRole("radio").map((r) => r.getAttribute("aria-checked"));
    expect(who()).toEqual(["true", "false", "false"]);
    fireEvent.click(screen.getByRole("radio", { name: "Team" }));
    await act(flushAsync);
    expect(callsOf("assist_prep_save").at(-1)).toMatchObject({ prep: { id: "p3", meeting_type: "boss" } });
    first.unmount();
    const again = form({ kind: "client", prep: prep({ id: "p3", meeting_type: "boss" }) });
    await act(flushAsync);
    expect(who()).toEqual(["false", "false", "true"]);
    again.unmount();
    form({ kind: "client", prep: prep({ id: "p3", meeting_type: "existing_client" }) });
    await act(flushAsync);
    expect(who()).toEqual(["true", "false", "false"]);
  });

  it("the answer language is kept with the prep: read and set for it, a new prep gets it when it is made", async () => {
    respondWith("assist_answer_language", ({ prepId }) => (prepId === "p1" ? "urdu" : null));
    respond("assist_answer_language_set", "roman_urdu");
    const view = form({ prep: prep() });
    await act(flushAsync);
    expect(callsOf("assist_answer_language").at(-1)).toEqual({ prepId: "p1" });
    const answers = screen.getByRole("combobox", { name: /Answers in/ });
    expect(answers).toHaveTextContent("Urdu");
    fireEvent.click(answers);
    fireEvent.click(screen.getByRole("option", { name: "Roman Urdu" }));
    await act(flushAsync);
    expect(callsOf("assist_answer_language_set").at(-1)).toEqual({ prepId: "p1", language: "roman_urdu" });
    view.unmount();

    // A new page: nothing is made for a language alone; the prep gets it when it is made.
    respond("assist_prep_add_text", item({ id: "t1" }));
    form();
    await act(flushAsync);
    fireEvent.click(screen.getByRole("combobox", { name: /Answers in/ }));
    fireEvent.click(screen.getByRole("option", { name: "Arabic" }));
    await act(flushAsync);
    expect(callsOf("assist_answer_language_set")).toHaveLength(1);
    expect(callsOf("assist_prep_save")).toHaveLength(0);
    const job = screen.getByRole("textbox", { name: "The job (optional)" });
    fireEvent.change(job, { target: { value: "React developer" } });
    fireEvent.keyDown(job, { key: "Enter" });
    await act(flushAsync);
    expect(callsOf("assist_answer_language_set").at(-1)).toEqual({ prepId: "p1", language: "arabic" });
  });

  it("Practice this says which question; End it and start this one goes through the same practice entry", async () => {
    respondWith("assist_start", () => Promise.reject({ code: "session_active", session_id: "as-0", practice: false, text: null, action: null }));
    respond("assist_start_replacing", { session_id: "s2", auto_saved: false, mode: "fast", allowed_modes: [], seconds_left: null, practice: true });
    const p = form({ prep: ready() });
    await act(flushAsync);
    fireEvent.click(screen.getAllByRole("button", { name: "Practice this" })[0]);
    await act(flushAsync);
    expect(callsOf("assist_start").at(-1)).toEqual({ prepId: "p1", mode: null, practice: true, clientRef: null, practiceFrom: { question: 0 } });
    fireEvent.click(screen.getByRole("button", { name: "End it and start this one" }));
    await act(flushAsync);
    expect(callsOf("assist_start_replacing").at(-1)).toEqual({ sessionId: "as-0", prepId: "p1", mode: null, practice: true, clientRef: null, practiceFrom: { question: 0 } });
    expect(p.onStarted).toHaveBeenCalledTimes(1);
  });
});

describe("in Urdu", () => {
  const urdu = () => act(() => setLanguage("ur", { root: false }));
  /** Latin letters but the names kept as they are (people's, files', CV, the consent line said in English). */
  const latinLines = (kept: readonly string[]) => [
    document.body.textContent ?? "",
    ...[...document.querySelectorAll("[aria-label], [title], [placeholder]")].flatMap((el) => ["aria-label", "title", "placeholder"].map((a) => el.getAttribute(a) ?? "")),
  ].filter((w) => /[A-Za-z]/.test([...kept].sort((a, b) => b.length - a.length).reduce((rest, name) => rest.split(name).join(""), stripIsolates(w))));
  afterEach(() => resetLanguageForTests());

  it("the mic says Voice note in Urdu in the web's words (web/lang/ur.json: وائس نوٹ)", async () => {
    await urdu();
    form({ prep: prep() });
    await act(flushAsync);
    const mics = screen.getAllByRole("button", { name: "وائس نوٹ" });
    expect(mics.length).toBeGreaterThanOrEqual(2);
    for (const mic of mics) expect(mic).toHaveAttribute("title", "وائس نوٹ");
  });

  it("an empty box reads right to left, so its Urdu placeholder starts at the right and keeps its parts in order", async () => {
    await urdu();
    form({ prep: prep() });
    await act(flushAsync);
    const fields = [...document.querySelectorAll<HTMLTextAreaElement>("textarea.el-box__field")];
    expect(fields.length).toBeGreaterThanOrEqual(2);
    for (const field of fields) expect(field, field.placeholder).toHaveAttribute("dir", "rtl");
    fireEvent.change(fields[0], { target: { value: "I built two shops." } });
    expect(fields[0]).toHaveAttribute("dir", "auto");
  });

  it("the paperclip says Attach in Urdu in the web's words (web/lang/ur.json: فائل لگائیں)", async () => {
    await urdu();
    form({ prep: prep() });
    await act(flushAsync);
    const clips = screen.getAllByRole("button", { name: "فائل لگائیں" });
    expect(clips.length).toBeGreaterThanOrEqual(2);
    for (const clip of clips) expect(clip).toHaveAttribute("title", "فائل لگائیں");
  });

  it("the page, every box and the result speak Urdu; only names, CV and the data stay as they are", async () => {
    await urdu();
    const { unmount } = hub();
    await act(flushAsync);
    expect(screen.getByRole("heading", { level: 1, name: "کال اسسٹنٹ" })).toBeInTheDocument();
    expect(within(screen.getByRole("group", { name: "کس قسم کی کال ہے؟" })).getAllByRole("button").map((c) => c.querySelector(".el-hub-choice__name")?.textContent))
      .toEqual(["کلائنٹ یا باس سے میٹنگ", "نوکری کا انٹرویو", "مشق"]);
    expect(latinLines(["EchoLedger", "CV"])).toEqual([]);
    unmount();

    for (const kind of ["interview", "client", "new_client", "general", "practice"] as const) {
      const view = form({ kind, prep: prep({ items: [item({ kind: "file", name: "cv.pdf", pages: 2, section: kind === "interview" || kind === "practice" ? "job" : kind === "general" ? "notes" : "client_asked" })], limits: { files: 10, voice_notes: 5 } }) });
      await act(flushAsync);
      expect(latinLines(["cv.pdf", "Sara", "EchoLedger", "CV", "API", CONSENT_LINE])).toEqual([]);
      view.unmount();
    }

    form({ prep: ready() });
    await act(flushAsync);
    const data = [RESULT.summary, RESULT.intro, ...(RESULT.questions ?? []).flatMap((q) => [q.q, q.answer]), ...(RESULT.missing_info ?? []).map((m) => m.question), ...(RESULT.ask_them ?? [])];
    expect(latinLines(data as string[])).toEqual([]);
    expect(screen.getByRole("heading", { name: "میں نے یہ سمجھا" })).toBeInTheDocument();
  });

  it("an empty box reads right to left, its English example in its place; typed, it reads as its words", async () => {
    await urdu();
    form({ kind: "client" });
    await act(flushAsync);
    const field = screen.getAllByRole("textbox").find((f) => f.classList.contains("el-box__field") && /API/.test(f.getAttribute("placeholder") ?? ""))!;
    expect(field).toHaveAttribute("dir", "rtl");
    fireEvent.change(field, { target: { value: "Login done" } });
    expect(field).toHaveAttribute("dir", "auto");
  });

  it("Here's what I understood's own field reads right to left while empty, too", async () => {
    await urdu();
    const view = render(<PrepForm kind="interview" prep={ready()} projects={[]} callRef={null} entitlements={makeEntitlements()} tiersOn={false} profileName="Sara" onBack={vi.fn()} onStarted={vi.fn()} />);
    await act(flushAsync);
    const tell = view.container.querySelector<HTMLInputElement>("#understood-tell")!;
    expect(tell).toHaveAttribute("dir", "rtl");
    fireEvent.change(tell, { target: { value: "I left in March" } });
    expect(tell).toHaveAttribute("dir", "auto");
  });

  it("the plan rows in Urdu", async () => {
    await urdu();
    const e = makeEntitlements({ limits: { ...makeEntitlements().limits, get_ready: { limit: 30, used: 4 } }, call_assistant: { tiers: ["light"], features: [], trial: null } });
    const rows = assistantPlanRows(e);
    expect(rows.map((r) => [r.title, stripIsolates(r.value)])).toEqual([["تیاری کریں", "30 میں سے 4 استعمال ہو چکے"],
      ["اسکرین مدد", "شامل نہیں"], ["بہترین ماڈل", "شامل نہیں"], ["پروجیکٹ فولڈر", "شامل نہیں"]]);
  });
});
