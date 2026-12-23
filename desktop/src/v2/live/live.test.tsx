import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import MainApp from "../../views/main/MainApp";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makeSettings, makeStatus } from "../../test/fixtures";
import type { Prep } from "../assist/adapter";
import { PrepScreen, TEMPLATES, newDraft, withType } from "../assist/PrepScreen";
import { CONSENT_LINE } from "../assist/AssistCard";
import { LiveV2 } from "./LiveV2";
import { CoachV2 } from "./CoachV2";
import { oldNameNow } from "../../test/caFlags";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const PREP: Prep = {
  ...newDraft("existing_client"), id: "pr1", title: "March order with Qureshi Textiles", counterpart: "Bilal Usmani", company: "Qureshi Textiles",
  project_id: "c1", status: "scheduled", scheduled_at: "2026-11-18T05:00:00Z", documents: [],
};

beforeEach(() => {
  resetTauriMock();
  respond("get_settings", makeSettings());
});

describe("prep templates", () => {
  it("bring the type's brief in, never over what the person wrote", () => {
    const d = newDraft("interview");
    expect(d.hint_level).toBe("outline");
    const client = withType(d, "existing_client");
    expect(client.goals).toBe(TEMPLATES.existing_client.goals);
    expect(client.hint_level).toBe("full");
    const own = withType({ ...d, goals: "Talk about the Lahore launch." }, "boss");
    expect(own.goals).toBe("Talk about the Lahore launch.");
  });
});

describe("the prep screen", () => {
  const show = () => render(<PrepScreen projects={[{ id: "c1", name: "Qureshi Textiles" }]} onBack={vi.fn()} onStarted={vi.fn()} />);

  it("asks for the meeting, documents, brief and how it helps; an interview has no warning line (decision D9)", () => {
    show();
    expect(screen.getByRole("heading", { level: 1, name: "New Live Assist session" })).toBeInTheDocument();
    expect(screen.getByRole("combobox", { name: /Meeting type/ })).toHaveAccessibleName("Meeting type Interview");
    for (const name of ["Goals", "Done so far", "Not done yet", "To discuss", "Instructions for the assistant"]) expect(screen.getByRole("textbox", { name })).toBeInTheDocument();
    expect(screen.getByRole("radio", { name: "Outline" })).toHaveAttribute("aria-checked", "true");
    expect(screen.queryByRole("note")).toBeNull();
    expect(document.body.textContent).not.toMatch(/Some interviews don't allow/);
  });

  it("a client meeting shows the consent line with Copy", () => {
    show();
    fireEvent.click(screen.getByRole("combobox", { name: /Meeting type/ }));
    fireEvent.click(screen.getByRole("option", { name: "Existing client" }));
    expect(screen.getByRole("note")).toHaveTextContent(CONSENT_LINE);
    expect(within(screen.getByRole("note")).getByRole("button", { name: "Copy" })).toBeInTheDocument();
  });

  it("documents come from the linked project; ticking one saves the prep and attaches it", async () => {
    respond("client_workspace", { data: { client: { id: "c1", name: "Qureshi Textiles", ai_notes: true }, ai: { configured: true, spent_usd: 0, budget_usd: 0, client_spent_usd: 0 }, brief: null, memory: [], notes: [],
      files: [{ id: "f1", name: "Proforma March.pdf", mime: "application/pdf", size_bytes: 1000, pages: 3, status: "ready", error: null, instructions: false }] } });
    respond("assist_prep_save", { ...PREP, id: "pr9", status: "draft" });
    respond("assist_prep_documents_add", { ...PREP, id: "pr9", documents: [{ file_id: "f1", name: "Proforma March.pdf", tokens: 1200 }] });
    show();
    fireEvent.click(screen.getByRole("combobox", { name: /Project/ }));
    fireEvent.click(screen.getByRole("option", { name: "Qureshi Textiles" }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("checkbox", { name: "Proforma March.pdf" }));
    await act(flushAsync);
    expect(callsOf("assist_prep_save")).toHaveLength(1);
    expect(callsOf("assist_prep_documents_add")).toEqual([{ id: "pr9", fileIds: ["f1"] }]);
    expect(screen.getByRole("checkbox", { name: "Proforma March.pdf" })).toBeChecked();
  });

  it("Start now saves the prep and starts the session in its mode", async () => {
    respond("assist_prep_save", { ...PREP, id: "pr9", status: "draft" });
    respond("assist_start", { session_id: "as-1", auto_saved: true, mode: "balanced", allowed_modes: ["balanced", "fast"], seconds_left: 31200 });
    const onStarted = vi.fn();
    render(<PrepScreen projects={[]} onBack={vi.fn()} onStarted={onStarted} />);
    fireEvent.change(screen.getByRole("textbox", { name: "Title" }), { target: { value: "Interview at Kestrel Foods" } });
    fireEvent.click(screen.getByRole("button", { name: "Start now" }));
    await act(flushAsync);
    expect(callsOf("assist_prep_save")[0]).toMatchObject({ prep: { title: "Interview at Kestrel Foods", meeting_type: "interview" } });
    expect(callsOf("assist_start")).toEqual([{ prepId: "pr9", mode: "balanced", practice: false, clientRef: null }]);
    expect(onStarted).toHaveBeenCalled();
  });

  it("a refusal is said in place (a mode the plan hasn't)", async () => {
    respond("assist_prep_save", { ...PREP, id: "pr9", status: "draft" });
    fail("assist_start", "Deep is in the Business plan.");
    render(<PrepScreen projects={[]} onBack={vi.fn()} onStarted={vi.fn()} />);
    fireEvent.click(screen.getByRole("button", { name: "Start now" }));
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("Deep is in the Business plan.");
  });
});

describe("the prep per contract 1.9.0-n", () => {
  const WORKSPACE = { data: { client: { id: "c1", name: "Qureshi Textiles", ai_notes: true }, ai: { configured: true, spent_usd: 0, budget_usd: 0, client_spent_usd: 0 }, brief: null, memory: [], notes: [],
    files: [{ id: "f1", name: "Proforma March.pdf", mime: "application/pdf", size_bytes: 1000, pages: 3, status: "ready", error: null, instructions: false }] } };
  const pickProject = async () => {
    fireEvent.click(screen.getByRole("combobox", { name: /Project/ }));
    fireEvent.click(screen.getByRole("option", { name: "Qureshi Textiles" }));
    await act(flushAsync);
  };

  it("documents_too_large from attaching is said on the prep; the earlier documents stay", async () => {
    respond("client_workspace", WORKSPACE);
    respond("assist_prep_save", { ...PREP, id: "pr9", status: "draft" });
    respondWith("assist_prep_documents_add", () => { throw { code: "documents_too_large", message: "too large" }; });
    render(<PrepScreen projects={[{ id: "c1", name: "Qureshi Textiles" }]} onBack={vi.fn()} onStarted={vi.fn()} />);
    await pickProject();
    fireEvent.click(screen.getByRole("checkbox", { name: "Proforma March.pdf" }));
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("The documents are too large for this session. The earlier ones are still used.");
  });

  it("documents_too_large from the relay is said on the prep too", async () => {
    respond("client_workspace", WORKSPACE);
    render(<PrepScreen projects={[{ id: "c1", name: "Qureshi Textiles" }]} onBack={vi.fn()} onStarted={vi.fn()} />);
    await pickProject();
    await act(() => emitEvent("assist:message", { type: "error", code: "documents_too_large", message: "x", retry: false, suggestion_id: null, in_reply_to: null, fatal: false }));
    expect(screen.getByRole("alert")).toHaveTextContent("The documents are too large for this session.");
  });

  it("409 session_active on Start now offers to end the running session and start this one", async () => {
    respond("assist_prep_save", { ...PREP, id: "pr9", status: "draft" });
    respondWith("assist_start", () => {
      throw { code: "session_active", session_id: "as-0", practice: true, text: "Your practice session is still running.", action: "End practice and start" };
    });
    respond("assist_start_replacing", { session_id: "as-2", auto_saved: true, mode: "balanced", allowed_modes: ["balanced"], seconds_left: 3600, practice: false });
    const onStarted = vi.fn();
    render(<PrepScreen projects={[]} onBack={vi.fn()} onStarted={onStarted} />);
    fireEvent.click(screen.getByRole("button", { name: "Start now" }));
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("Your practice session is still running.");
    expect(onStarted).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "End practice and start" }));
    await act(flushAsync);
    expect(callsOf("assist_start_replacing")).toEqual([{ sessionId: "as-0", prepId: "pr9", mode: "balanced", practice: false, clientRef: null }]);
    expect(onStarted).toHaveBeenCalled();
  });

  it("Keep running on the prep keeps the running session", async () => {
    respond("assist_prep_save", { ...PREP, id: "pr9", status: "draft" });
    respondWith("assist_start", () => { throw { code: "session_active", session_id: "as-0", practice: false, text: "Another Live Assist session is running.", action: "End it and start this one" }; });
    respond("assist_keep_running", null);
    render(<PrepScreen projects={[]} onBack={vi.fn()} onStarted={vi.fn()} />);
    fireEvent.click(screen.getByRole("button", { name: "Start now" }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Keep running" }));
    await act(flushAsync);
    expect(callsOf("assist_keep_running")).toHaveLength(1);
    expect(screen.queryByRole("alert")).toBeNull();
  });
});

describe("ending the running session from the prep", () => {
  it("asks the core which session runs here when the refusal names none; never ends a guess", async () => {
    const { activeSessionId, NOT_HERE } = await import("../assist/adapter");
    expect(activeSessionId({ messages: [{ type: "ready", session_id: "as-1" }, { type: "turn" }, { type: "ready", session_id: "as-2" }] })).toBe("as-2");
    expect(activeSessionId(null)).toBeNull();

    respond("assist_prep_save", { ...PREP, id: "pr9", status: "draft" });
    respondWith("assist_start", () => { throw { code: "session_active", practice: false, text: "Another Live Assist session is running.", action: "End it and start this one" }; });
    respond("assist_state", { messages: [{ type: "ready", session_id: "as-local", mode: "fast", requested_mode: "fast", allowed_modes: ["fast"], resumed: false, practice: false }], hint_level: "full", paused: false, muted_until: null, meeting_type: null });
    respond("assist_start_replacing", { session_id: "as-2", auto_saved: true, mode: "balanced", allowed_modes: ["balanced"], seconds_left: 3600, practice: false });
    const onStarted = vi.fn();
    const { unmount } = render(<PrepScreen projects={[]} onBack={vi.fn()} onStarted={onStarted} />);
    fireEvent.click(screen.getByRole("button", { name: "Start now" }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "End it and start this one" }));
    await act(flushAsync);
    expect(callsOf("assist_start_replacing")).toEqual([{ sessionId: "as-local", prepId: "pr9", mode: "balanced", practice: false, clientRef: null }]);
    expect(callsOf("assist_end")).toHaveLength(0);
    unmount();

    resetTauriMock();
    respond("get_settings", makeSettings());
    respond("assist_prep_save", { ...PREP, id: "pr9", status: "draft" });
    respondWith("assist_start", () => { throw { code: "session_active", practice: false, text: "Another Live Assist session is running.", action: "End it and start this one" }; });
    respond("assist_state", null);
    render(<PrepScreen projects={[]} onBack={vi.fn()} onStarted={vi.fn()} />);
    fireEvent.click(screen.getByRole("button", { name: "Start now" }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "End it and start this one" }));
    await act(flushAsync);
    expect(callsOf("assist_start_replacing")).toHaveLength(0);
    expect(callsOf("assist_end")).toHaveLength(0);
    expect(screen.getByRole("alert")).toHaveTextContent(NOT_HERE);
  });

  it("leaving the prep while it asks keeps the running session", async () => {
    respond("assist_prep_save", { ...PREP, id: "pr9", status: "draft" });
    respondWith("assist_start", () => { throw { code: "session_active", session_id: "as-0", practice: false, text: "Another Live Assist session is running.", action: "End it and start this one" }; });
    respond("assist_keep_running", null);
    const { unmount } = render(<PrepScreen projects={[]} onBack={vi.fn()} onStarted={vi.fn()} />);
    fireEvent.click(screen.getByRole("button", { name: "Start now" }));
    await act(flushAsync);
    unmount();
    await flushAsync();
    expect(callsOf("assist_keep_running")).toHaveLength(1);
  });

  it("leaving the prep after the question was answered keeps nothing extra", async () => {
    respond("assist_keep_running", null);
    const { unmount } = render(<PrepScreen projects={[]} onBack={vi.fn()} onStarted={vi.fn()} />);
    unmount();
    await flushAsync();
    expect(callsOf("assist_keep_running")).toHaveLength(0);
  });
});

describe("the Live tab", () => {
  const props = () => ({ onCaptions: vi.fn(), onSettings: vi.fn(), onSetup: vi.fn(), run: <T,>(fn: () => Promise<T>) => fn() });

  it("UX-10: the live tools as cards (Live Assist when on, Live Translate, Dictation, Captions); no Record or Voice note of its own", async () => {
    const p = props();
    respond("translate_apps", [{ pid: 4242, name: "Valorant" }]);
    respond("translate_status", null);
    render(<LiveV2 status={makeStatus({ plan: { ...makeStatus().plan, liveTranslate: true } })} assistOn projects={[]} {...p} />);
    await act(flushAsync);
    // Record is the rail's (and Record's menu has the voice note): the page has none of its own.
    expect(screen.queryByRole("region", { name: "Record" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Record" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Voice note" })).toBeNull();
    expect(document.body.textContent).not.toMatch(/by (it|them)sel(f|ves)/);
    // The upcoming sessions are Coach's.
    expect(callsOf("assist_preps_list")).toHaveLength(0);
    const tools = screen.getByRole("list", { name: "Live tools" });
    fireEvent.click(within(tools).getByRole("button", { name: "Prepare a call" }));
    expect(screen.getByRole("heading", { level: 1, name: "New Live Assist session" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: oldNameNow("Live") }));
    await act(flushAsync);
    fireEvent.click(within(screen.getByRole("list", { name: "Live tools" })).getByRole("button", { name: "Start translating" }));
    await act(flushAsync);
    expect(screen.getByRole("region", { name: "Live Translate" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: oldNameNow("Live") }));
    fireEvent.click(screen.getByRole("button", { name: "How to dictate" }));
    fireEvent.click(screen.getByRole("button", { name: "Dictation settings" }));
    expect(p.onSettings).toHaveBeenCalledWith("voice");
    fireEvent.click(screen.getByRole("button", { name: oldNameNow("Live") }));
    fireEvent.click(screen.getByRole("button", { name: "Captions settings" }));
    fireEvent.click(screen.getByRole("button", { name: "Captions settings" }));
    expect(p.onSettings).toHaveBeenCalledWith("captions");
  });

  it("each tool's card shows its icon bare, as the Assistant page's choices do: the accent's colour, at their size, no tinted circle", async () => {
    respond("translate_apps", []);
    respond("translate_status", null);
    render(<LiveV2 status={makeStatus()} projects={[]} {...props()} />);
    await act(flushAsync);
    const icons = [...document.querySelectorAll(".el-live-card__icon")];
    expect(icons.length).toBeGreaterThanOrEqual(3);
    // The Assistant's choices draw theirs large (Hub.tsx: <Icon … size="lg" />).
    for (const icon of icons) expect(icon.querySelector(".el-icon")).toHaveClass("el-icon--lg");
    const { readFileSync } = await import("node:fs");
    const { dirname, join } = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const here = dirname(fileURLToPath(import.meta.url));
    const rule = (css: string, selector: string) => {
      const at = css.indexOf(`\n${selector} {`);
      expect(at, selector).toBeGreaterThan(-1);
      return css.slice(at, css.indexOf("}", at));
    };
    const tools = rule(readFileSync(join(here, "..", "styles", "v2.css"), "utf8"), ".el-live-card__icon");
    const choice = rule(readFileSync(join(here, "..", "assistant", "assistant.css"), "utf8"), ".el-hub-choice__icon");
    expect(tools).not.toMatch(/background|border-radius|inline-size|block-size/);
    expect(tools).toMatch(/color: var\(--el-role-accent-text\)/);
    expect(choice).toMatch(/color: var\(--el-role-accent-text\)/);
  });

  it("Coach: the upcoming sessions, each opening its prep", async () => {
    respond("assist_preps_list", [PREP]);
    render(<CoachV2 projects={[]} recordingRef={null} run={(fn) => fn()} />);
    await act(flushAsync);
    expect(callsOf("assist_preps_list")).toEqual([{ status: "scheduled" }]);
    const upcoming = screen.getByRole("list", { name: "Upcoming sessions" });
    fireEvent.click(within(upcoming).getByRole("button", { name: "March order with Qureshi Textiles" }));
    expect(screen.getByRole("heading", { level: 1, name: "Edit prep" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Coach" }));
    await act(flushAsync);
    expect(screen.getByRole("list", { name: "Upcoming sessions" })).toBeInTheDocument();
  });

  it("V23-01: a menu's Practice an Interview… opens the practice, as its button does", async () => {
    respond("assist_preps_list", [PREP]);
    const view = render(<CoachV2 projects={[]} recordingRef={null} run={(fn) => fn()} practiceRequest={0} />);
    await act(flushAsync);
    expect(screen.getByRole("list", { name: "Upcoming sessions" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Practice an interview (free)" }));
    const byButton = screen.getByRole("heading", { level: 1 }).textContent;
    view.unmount();
    const menu = render(<CoachV2 projects={[]} recordingRef={null} run={(fn) => fn()} practiceRequest={0} />);
    await act(flushAsync);
    menu.rerender(<CoachV2 projects={[]} recordingRef={null} run={(fn) => fn()} practiceRequest={1} />);
    await act(flushAsync);
    expect(screen.queryByRole("list", { name: "Upcoming sessions" })).toBeNull();
    expect(screen.getByRole("heading", { level: 1 }).textContent).toBe(byButton);
  });

  it("UX-10: Auto-record calls & meetings is one line, On or Off with Change (Calls & meetings), or Needs setup with Fix (the setup)", async () => {
    const p = props();
    const line = () => screen.getByTestId("live-auto-record");
    const dot = () => line().querySelector(".el-status");
    const { rerender } = render(<LiveV2 status={makeStatus({ autoMode: true, callsReady: true })} assistOn={false} projects={[]} {...p} />);
    await act(flushAsync);
    expect(line()).toHaveTextContent("Auto-record calls and meetings: On · Change");
    expect(dot()).toHaveClass("el-status--ready");
    // One line, no switch: the switch is Record's menu's, and Calls & meetings has it with the call rules.
    expect(screen.queryByRole("switch")).toBeNull();
    // The button says what it changes: the line is its description.
    expect(within(line()).getByRole("button", { name: "Change" })).toHaveAccessibleDescription("Auto-record calls and meetings: On");
    fireEvent.click(within(line()).getByRole("button", { name: "Change" }));
    expect(p.onSettings).toHaveBeenCalledWith("calls");
    rerender(<LiveV2 status={makeStatus({ autoMode: false, callsReady: true })} assistOn={false} projects={[]} {...p} />);
    expect(line()).toHaveTextContent("Auto-record calls and meetings: Off · Change");
    expect(dot()).toHaveClass("el-status--idle");
    // The Ready check found a problem while it is on: Needs setup (the panel footer's words and dot), and Fix opens the setup.
    rerender(<LiveV2 status={makeStatus({ autoMode: true, callsReady: false })} assistOn={false} projects={[]} {...p} />);
    expect(line()).toHaveTextContent("Auto-record calls and meetings: Needs setup · Fix");
    expect(dot()).toHaveClass("el-status--setup");
    expect(within(line()).getByRole("button", { name: "Fix" })).toHaveAccessibleDescription("Auto-record calls and meetings: Needs setup");
    fireEvent.click(within(line()).getByRole("button", { name: "Fix" }));
    expect(p.onSetup).toHaveBeenCalledTimes(1);
    // Off is Off, whatever the setup: nothing records, so nothing needs fixing here.
    rerender(<LiveV2 status={makeStatus({ autoMode: false, callsReady: false })} assistOn={false} projects={[]} {...p} />);
    expect(line()).toHaveTextContent("Auto-record calls and meetings: Off · Change");
  });

  it("UX-10: a role that can't record sees that recording is off for viewers, with no Change or Fix", async () => {
    const p = props();
    const viewer = { ...makeStatus().plan, role: "viewer" as const };
    const { rerender } = render(<LiveV2 status={makeStatus({ autoMode: true, callsReady: true, plan: viewer })} assistOn={false} projects={[]} {...p} canRecord={false} />);
    await act(flushAsync);
    const line = screen.getByTestId("live-auto-record");
    expect(line).toHaveTextContent(/^Recording is off for viewers$/);
    expect(within(line).queryByRole("button")).toBeNull();
    rerender(<LiveV2 status={makeStatus({ autoMode: true, callsReady: false, plan: viewer })} assistOn={false} projects={[]} {...p} canRecord={false} />);
    expect(screen.getByTestId("live-auto-record")).toHaveTextContent(/^Recording is off for viewers$/);
    expect(within(screen.getByTestId("live-auto-record")).queryByRole("button")).toBeNull();
  });

  it("without live_assist there is no Live Assist; while recording, captions turn on in place", async () => {
    const p = props();
    render(<LiveV2 status={makeStatus({ recording: { clientRef: "r", mode: "call", sourceApp: "zoom", clientId: null, startedAt: "", backend: "mock" }, captionsLive: false })} assistOn={false} projects={[]} {...p} />);
    await act(flushAsync);
    expect(screen.queryByRole("heading", { name: "Live Assist" })).toBeNull();
    expect(callsOf("assist_preps_list")).toHaveLength(0);
    fireEvent.click(screen.getByRole("button", { name: "Turn on captions" }));
    expect(p.onCaptions).toHaveBeenCalled();
    // Stop is Record's, in the rail (UX-10: no second Record).
    expect(screen.queryByRole("button", { name: "Stop and save" })).toBeNull();
  });
});

describe("the Live tab's and the prep's states", () => {
  const props = () => ({ onCaptions: vi.fn(), onSettings: vi.fn(), run: <T,>(fn: () => Promise<T>) => fn() });

  it("sessions: loading, then an error with Try again, never a false 'none scheduled'", async () => {
    let answer: (v: unknown) => void = () => undefined;
    const { respondWith } = await import("../../test/tauri");
    respondWith("assist_preps_list", () => new Promise((r) => (answer = r)));
    render(<CoachV2 projects={[]} recordingRef={null} run={(fn) => fn()} />);
    await act(flushAsync);
    expect(screen.getByRole("status", { busy: true })).toHaveTextContent("Loading sessions");
    expect(screen.queryByText("No sessions scheduled")).toBeNull();
    // None scheduled: Coach's card says what to do next, with no empty list under it.
    await act(async () => answer([]));
    expect(screen.queryByRole("list", { name: "Upcoming sessions" })).toBeNull();
    expect(screen.queryByText("No sessions scheduled")).toBeNull();
    expect(screen.getByRole("button", { name: "Prepare a call" })).toBeInTheDocument();
  });

  it("sessions that fail to load say so", async () => {
    fail("assist_preps_list", "offline");
    render(<CoachV2 projects={[]} recordingRef={null} run={(fn) => fn()} />);
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("Sessions didn't load");
    expect(screen.queryByText("No sessions scheduled")).toBeNull();
  });

  it("the prep's documents: loading, and an error that doesn't claim the project is empty", async () => {
    fail("client_workspace", "offline");
    render(<PrepScreen projects={[{ id: "c1", name: "Qureshi Textiles" }]} onBack={vi.fn()} onStarted={vi.fn()} />);
    fireEvent.click(screen.getByRole("combobox", { name: /Project/ }));
    fireEvent.click(screen.getByRole("option", { name: "Qureshi Textiles" }));
    expect(screen.getByRole("status", { busy: true })).toHaveTextContent("Reading the project's files");
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("The project's files didn't load");
    expect(screen.queryByText("No files in this project")).toBeNull();
  });
});

describe("the app with ui_v2.live", () => {
  it("the shell's Live opens the Live tab", async () => {
    respond("app_status", makeStatus());
    respond("library_list", [makeItem("a")]);
    respond("library_refresh", [makeItem("a")]);
    respond("list_clients", { data: [] });
    respond("mic_users", []);
    respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.live": true } });
    render(<MainApp />);
    await act(flushAsync);
    await act(flushAsync);
    fireEvent.click(within(await screen.findByRole("navigation", { name: "Main" })).getByRole("button", { name: oldNameNow("Live") }));
    await act(flushAsync);
    expect(await screen.findByRole("heading", { level: 1, name: oldNameNow("Live") })).toBeInTheDocument();
    expect(screen.queryByRole("region", { name: oldNameNow("Live Assist") })).toBeNull();
  });

  it("UX-10: in the app, a viewer's Live says recording is off for viewers, with no Change", async () => {
    respond("app_status", makeStatus({ autoMode: true, plan: { ...makeStatus().plan, role: "viewer" } }));
    respond("library_list", [makeItem("a")]);
    respond("library_refresh", [makeItem("a")]);
    respond("list_clients", { data: [] });
    respond("mic_users", []);
    respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.live": true } });
    render(<MainApp />);
    await act(flushAsync);
    await act(flushAsync);
    fireEvent.click(within(await screen.findByRole("navigation", { name: "Main" })).getByRole("button", { name: oldNameNow("Live") }));
    await act(flushAsync);
    const line = await screen.findByTestId("live-auto-record");
    expect(line).toHaveTextContent(/^Recording is off for viewers$/);
    expect(within(line).queryByRole("button")).toBeNull();
  });

  it("UX-10: in the app, Live's line says Auto-record is on; Record's menu turns it off and the line follows", async () => {
    respond("app_status", makeStatus({ autoMode: true }));
    respond("library_list", [makeItem("a")]);
    respond("library_refresh", [makeItem("a")]);
    respond("list_clients", { data: [] });
    respond("mic_users", []);
    respondWith("update_settings", (args) => ({ ...makeSettings(), ...(args as { patch: object }).patch }));
    // Every Auto-record control goes through one core command (decision 29: the account's After each call while its
    // call rules are kept, this computer's own switch otherwise), as the tray does.
    respondWith("auto_record_set", (args) => makeStatus({ autoMode: (args as { on: boolean }).on }));
    // The rail's Record (the Library's sections on), whose menu has the Auto-record tick.
    respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true, "ui_v2.live": true } });
    render(<MainApp />);
    await act(flushAsync);
    await act(flushAsync);
    const rail = within(await screen.findByRole("navigation", { name: "Main" }));
    fireEvent.click(rail.getByRole("button", { name: oldNameNow("Live") }));
    await act(flushAsync);
    expect(await screen.findByTestId("live-auto-record")).toHaveTextContent("Auto-record calls and meetings: On · Change");
    // Record's menu (its arrow now; the one button after REC-01).
    fireEvent.click(document.querySelector(".el-rail__record button:last-of-type")!);
    fireEvent.click(screen.getByRole("menuitemcheckbox", { name: /^Auto-record calls & meetings/ }));
    await act(flushAsync);
    expect(callsOf("auto_record_set").at(-1)).toEqual({ on: false });
    // Its message has the line's name (one name for the setting).
    expect(await screen.findByText("Auto-record calls and meetings: Off")).toBeInTheDocument();
    // The core says its new status, as it does after every change.
    await act(async () => emitEvent("app:status", makeStatus({ autoMode: false })));
    expect(screen.getByTestId("live-auto-record")).toHaveTextContent("Auto-record calls and meetings: Off · Change");
  });
});
