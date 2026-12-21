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
import { HOW_IT_WORKS_KEY, KIND_KEY, remember } from "./prep";
import { assistantPlanRows } from "./planRows";
import { CONSENT_LINE } from "../assist/adapter";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

// The three banned words are checked in every source file (wording.test.ts); the page also never says these.
const NEVER = /cheat|invisible/i;
const ACCOUNT = { name: "Sara Khan", email: "sara@example.com", email_verified: true, two_factor: false, google: false, created_at: null, workspace: null, deletes_at: null };

const prep = (over: Partial<AssistPrepV2> = {}): AssistPrepV2 => ({
  id: "p1", meeting_type: "interview", title: "", counterpart: "", company: "", project_id: null, goals: "", done: "", not_done: "", to_discuss: "",
  instructions: "", hint_level: "natural", mode: "balanced", language_help: "off", scheduled_at: null, status: "draft", documents: [],
  my_name: "Sara", use_project: null, keep: null, items: [], prep: null, limits: null, ...over,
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
    const choices = within(screen.getByRole("radiogroup", { name: "What kind of call?" })).getAllByRole("radio");
    expect(choices.map((c) => c.querySelector(".el-hub-choice__name")?.textContent)).toEqual(["Job interview", "Client or boss meeting", "Practice"]);
    expect(choices.map((c) => c.className)).toEqual(Array(3).fill("el-hub-choice"));
    expect(choices.every((c) => c.getAttribute("aria-checked") === "false")).toBe(true);
    expect(screen.getByRole("button", { name: "Prospective client" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Other meeting" })).toBeInTheDocument();
    // Empty lists are not shown; "On every call" stays.
    expect(screen.queryByRole("region", { name: "Coming up" })).toBeNull();
    expect(screen.getByRole("switch", { name: "Help on every call automatically" })).toBeInTheDocument();
    expect(document.body.textContent).not.toMatch(NEVER);
  });

  it("the last choice is remembered and checked; the arrow keys move between the choices", async () => {
    remember(KIND_KEY, "client");
    hub();
    await act(flushAsync);
    const choices = within(screen.getByRole("radiogroup")).getAllByRole("radio");
    expect(choices.map((c) => c.getAttribute("aria-checked"))).toEqual(["false", "true", "false"]);
    expect(choices[1]).toHaveAttribute("tabindex", "0");
    choices[1].focus();
    fireEvent.keyDown(choices[1], { key: "ArrowRight" });
    expect(document.activeElement).toBe(choices[2]);
  });

  it("'Free' sits on Practice only on the Free plan", async () => {
    const { unmount } = hub();
    await act(flushAsync);
    expect(within(screen.getByRole("radio", { name: /Practice/ })).getByText("Free")).toBeInTheDocument();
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
    expect(how.textContent?.split(/\s+/).length).toBeLessThan(110);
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

  it("during a call with no assistant: 'On a call · Zoom · m:ss' and Get help on this call, on that recording", async () => {
    respond("assist_start", { session_id: "s1" });
    const startedAt = new Date(Date.now() - 135_000).toISOString();
    hub({ call: { clientRef: "rec-7", sourceApp: "zoom", startedAt } });
    await act(flushAsync);
    expect(screen.getByText(/^On a call · Zoom · 2:1\d$/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Get help on this call" }));
    await act(flushAsync);
    expect(callsOf("assist_start").at(-1)).toEqual({ prepId: null, mode: null, practice: false, clientRef: "rec-7" });
  });

  it("Coming up lists the armed preps with Start; with no call, Start keeps it waiting for the call", async () => {
    respondWith("assist_preps_list", ({ status }) => (status === "scheduled"
      ? [{ ...prep({ id: "p9", title: "Acme catch-up", meeting_type: "existing_client", status: "armed" }) }] : []));
    respond("assist_schedule", prep({ id: "p9", status: "armed" }));
    hub();
    await act(flushAsync);
    const coming = screen.getByRole("region", { name: "Coming up" });
    expect(within(coming).getByText("Ready")).toBeInTheDocument();
    fireEvent.click(within(coming).getByRole("button", { name: "Start" }));
    await act(flushAsync);
    expect(callsOf("assist_schedule").at(-1)).toMatchObject({ prepId: "p9" });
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

  it("a refused file says the server's number; files_per_box is learned from the refusal", async () => {
    respond("assist_prep_pick_files", ["/Users/s/a.pdf", "/Users/s/b.pdf"]);
    respondWith("assist_prep_add_file", () => Promise.reject({ code: "limit_reached", limit: "files_per_box", value: 5 }));
    form({ prep: prep() });
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Attach a file to The job (optional)" }));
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
    fireEvent.click(screen.getByRole("button", { name: "Record a voice note for About you" }));
    await act(flushAsync);
    expect(callsOf("voice_note_start").at(-1)).toEqual({ longestSecs: 180 });
    // The other box's mic waits.
    expect(screen.getByRole("button", { name: "Record a voice note for The job (optional)" })).toBeDisabled();
    await act(async () => emitEvent("voice_note:level", { level: 0.5, seconds: 7 }));
    expect(screen.getByLabelText("Recording a voice note, 0:07")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Send the voice note" }));
    await act(flushAsync);
    expect(callsOf("voice_note_send").at(-1)).toEqual({ prepId: "p1", section: "cv" });
    expect(screen.getByText("I built two shops.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Send the voice note" })).toBeNull();

    fireEvent.click(screen.getByRole("button", { name: "Record a voice note for About you" }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Cancel the voice note" }));
    await act(flushAsync);
    expect(callsOf("voice_note_cancel")).toHaveLength(1);
  });

  it("every control has a name a screen reader says", async () => {
    form({ prep: prep({ items: [item()] }) });
    await act(flushAsync);
    for (const b of screen.getAllByRole("button")) expect(b.textContent?.trim() || b.getAttribute("aria-label")).toBeTruthy();
    expect(screen.getByRole("button", { name: "More for React developer, Lahore" })).toBeInTheDocument();
  });

  it("the tier row shows only the plan's tiers, with ca_tiers; Best says what it counts as", async () => {
    const e: Entitlements = makeEntitlements({ call_assistant: { tiers: ["light", "standard", "best"], features: [], trial: null } });
    const { unmount } = form({ entitlements: e, tiersOn: true });
    await act(flushAsync);
    const tiers = screen.getByRole("group", { name: "Go deeper and Get ready use" });
    expect(within(tiers).getAllByRole("radio").map((r) => r.getAttribute("value"))).toEqual(["light", "standard", "best"]);
    expect(tiers.textContent).toContain("Counts as 2.5 Get ready.");
    unmount();
    form({ entitlements: makeEntitlements(), tiersOn: true });
    await act(flushAsync);
    expect(screen.queryByRole("group", { name: "Go deeper and Get ready use" })).toBeNull();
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
    fireEvent.click(screen.getByRole("button", { name: "Update my preparation" }));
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

describe("in Urdu", () => {
  const urdu = () => act(() => setLanguage("ur", { root: false }));
  /** Latin letters but the names kept as they are (people's, files', CV, the consent line said in English). */
  const latinLines = (kept: readonly string[]) => [
    document.body.textContent ?? "",
    ...[...document.querySelectorAll("[aria-label], [title], [placeholder]")].flatMap((el) => ["aria-label", "title", "placeholder"].map((a) => el.getAttribute(a) ?? "")),
  ].filter((w) => /[A-Za-z]/.test([...kept].sort((a, b) => b.length - a.length).reduce((rest, name) => rest.split(name).join(""), stripIsolates(w))));
  afterEach(() => resetLanguageForTests());

  it("the page, every box and the result speak Urdu; only names, CV and the data stay as they are", async () => {
    await urdu();
    const { unmount } = hub();
    await act(flushAsync);
    expect(screen.getByRole("heading", { level: 1, name: "کال اسسٹنٹ" })).toBeInTheDocument();
    expect(within(screen.getByRole("radiogroup")).getAllByRole("radio").map((c) => c.querySelector(".el-hub-choice__name")?.textContent))
      .toEqual(["نوکری کا انٹرویو", "کلائنٹ یا باس سے میٹنگ", "مشق"]);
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

  it("the plan rows in Urdu", async () => {
    await urdu();
    const e = makeEntitlements({ limits: { ...makeEntitlements().limits, get_ready: { limit: 30, used: 4 } }, call_assistant: { tiers: ["light"], features: [], trial: null } });
    const rows = assistantPlanRows(e);
    expect(rows.map((r) => [r.title, stripIsolates(r.value)])).toEqual([["تیاری کریں", "30 میں سے 4 استعمال ہو چکے"],
      ["اسکرین مدد", "شامل نہیں"], ["بہترین ماڈل", "شامل نہیں"], ["پروجیکٹ فولڈر", "شامل نہیں"]]);
  });
});
