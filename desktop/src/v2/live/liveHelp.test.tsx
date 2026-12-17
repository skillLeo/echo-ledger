// Live in parts and Live Assist as the interview and meeting coach: Live's overview is four cards (Live Assist, Live
// Translate, Dictation, Captions), each with its one Start; each part is a page of its own, chosen in Live's panel. The
// Coach place holds Live Assist: practice an interview, prepare a call, the upcoming sessions and "Help on every call
// automatically". During a call, "Get help on this call" starts Live Assist on that recording with no prep.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeSettings, makeStatus } from "../../test/fixtures";
import { LiveV2 } from "./LiveV2";
import { CoachV2, COACH_TITLE } from "./CoachV2";
import { LivePanel } from "../shell/PlacePanels";
import { PrepScreen } from "../assist/PrepScreen";
import { INTERVIEW_NOTE } from "../assist/AssistCard";
import { RAIL_PLACES, placeName, railItemProps } from "../shell/NavRail";
import { RecordingPill } from "../controls/RecordingPill";
import { oneSidedShown, rememberOneSidedDismissed, resetOneSidedForTests } from "../../views/main/oneSided";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const RECORDING = { clientRef: "rec-7", mode: "call" as const, sourceApp: "zoom", clientId: null, startedAt: "", backend: "mock" };
const props = () => ({ onCaptions: vi.fn(), onSettings: vi.fn(), onSetup: vi.fn(), run: <T,>(fn: () => Promise<T>) => fn() });
const NEVER = /undetectable|stealth|cheat/i;

beforeEach(() => {
  resetTauriMock();
  respond("get_settings", makeSettings());
  respond("assist_preps_list", []);
  respond("translate_apps", []);
  respond("translate_status", null);
});

describe("Live's overview", () => {
  it("is four cards, each with a one-line purpose and its own Start; no form on it", async () => {
    render(<LiveV2 status={makeStatus({ plan: { ...makeStatus().plan, liveTranslate: true } })} assistOn projects={[]} {...props()} />);
    await act(flushAsync);
    const cards = within(screen.getByRole("list", { name: "Live tools" })).getAllByRole("listitem");
    expect(cards.map((c) => within(c).getByRole("heading", { level: 2 }).textContent)).toEqual(["Live Assist", "Live Translate", "Dictation", "Captions"]);
    expect(cards.map((c) => within(c).getByRole("button").textContent)).toEqual(["New session", "Start translating", "Start dictation", "Turn on captions"]);
    for (const c of cards) expect(c.querySelector("p")?.textContent).toBeTruthy();
    // The Live Translate form and its shortcut line are only on its own page.
    expect(screen.queryByRole("region", { name: "Live Translate" })).toBeNull();
    expect(screen.queryByRole("textbox")).toBeNull();
    expect(screen.getByTestId("live-auto-record")).toBeInTheDocument();
    expect(document.body.textContent).not.toMatch(NEVER);
  });

  it("while a call records, Live Assist's Start is 'Get help on this call': Live Assist on this recording, no prep", async () => {
    respond("assist_start", { session_id: "s1" });
    const p = props();
    render(<LiveV2 status={makeStatus({ recording: RECORDING, captionsLive: false })} assistOn projects={[]} {...p} />);
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Get help on this call" }));
    await act(flushAsync);
    expect(callsOf("assist_start").at(-1)).toEqual({ prepId: null, mode: null, practice: false, clientRef: "rec-7" });
    // Captions' Start turns them on for this recording, in place.
    fireEvent.click(screen.getByRole("button", { name: "Turn on captions" }));
    expect(p.onCaptions).toHaveBeenCalledTimes(1);
  });

  it("without live_assist there is no Live Assist card", async () => {
    render(<LiveV2 status={makeStatus()} assistOn={false} projects={[]} {...props()} />);
    await act(flushAsync);
    expect(within(screen.getByRole("list", { name: "Live tools" })).getAllByRole("heading", { level: 2 }).map((h) => h.textContent)).not.toContain("Live Assist");
    expect(screen.queryByRole("button", { name: "Get help on this call" })).toBeNull();
  });

  it("each Start opens its page; the panel shows which page is chosen", async () => {
    const onPart = vi.fn();
    const { rerender } = render(<LiveV2 status={makeStatus({ plan: { ...makeStatus().plan, liveTranslate: true } })} assistOn projects={[]} {...props()} onPart={onPart} part="overview" />);
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Start translating" }));
    expect(onPart).toHaveBeenLastCalledWith("translate");
    fireEvent.click(screen.getByRole("button", { name: "Start dictation" }));
    expect(onPart).toHaveBeenLastCalledWith("dictation");
    rerender(<LiveV2 status={makeStatus({ plan: { ...makeStatus().plan, liveTranslate: true } })} assistOn projects={[]} {...props()} onPart={onPart} part="translate" />);
    await act(flushAsync);
    expect(screen.getByRole("heading", { level: 1, name: "Live Translate" })).toBeInTheDocument();
    expect(screen.getByRole("region", { name: "Live Translate" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Live" }));
    expect(onPart).toHaveBeenLastCalledWith("overview");
  });

  it("Dictation's page says how to start it, with its shortcut; Captions' page has the every-recording switch", async () => {
    respond("get_settings", makeSettings({ shortcuts: { ...makeSettings().shortcuts, dictation: "CommandOrControl+Shift+D" } }));
    respondWith("update_settings", (args) => ({ ...makeSettings(), ...(args as { patch: object }).patch }));
    const p = props();
    const { rerender } = render(<LiveV2 status={makeStatus()} assistOn projects={[]} {...p} part="dictation" onPart={vi.fn()} />);
    await act(flushAsync);
    expect(screen.getByRole("heading", { level: 1, name: "Dictation" })).toBeInTheDocument();
    expect(screen.getByTestId("live-dictation-how")).toHaveTextContent(/⇧⌘D|Ctrl \+ Shift \+ D/);
    fireEvent.click(screen.getByRole("button", { name: "Dictation settings" }));
    expect(p.onSettings).toHaveBeenCalledWith("voice");
    rerender(<LiveV2 status={makeStatus()} assistOn projects={[]} {...p} part="captions" onPart={vi.fn()} />);
    await act(flushAsync);
    expect(screen.getByRole("heading", { level: 1, name: "Captions" })).toBeInTheDocument();
    const every = screen.getByRole("switch", { name: "Captions on every recording" });
    fireEvent.click(every);
    await act(flushAsync);
    expect(callsOf("update_settings").at(-1)).toEqual({ patch: { captionsOnRecord: !makeSettings().captionsOnRecord } });
  });

  it("Live's panel lists Overview and the three tools, the chosen one current", () => {
    const onPart = vi.fn();
    render(<ul><LivePanel onPart={onPart} current="dictation" /></ul>);
    const rows = screen.getAllByRole("button");
    expect(rows.map((r) => r.textContent)).toEqual(["Overview", "Live Translate", "Dictation", "Captions"]);
    expect(screen.getByRole("button", { name: "Dictation" })).toHaveAttribute("aria-current", "page");
    fireEvent.click(screen.getByRole("button", { name: "Overview" }));
    expect(onPart).toHaveBeenCalledWith("overview");
  });
});

describe("Coach: Live Assist, the interview and meeting coach", () => {
  const coach = (recording: string | null = null) => render(<CoachV2 projects={[]} recordingRef={recording} run={(fn) => fn()} />);

  it("is named everywhere 'Live Assist · your interview and meeting coach', between Live and Ask in the rail", () => {
    expect(COACH_TITLE).toBe("Live Assist · your interview and meeting coach");
    expect(RAIL_PLACES.slice(RAIL_PLACES.indexOf("live"), RAIL_PLACES.indexOf("ask") + 1)).toEqual(["live", "coach", "ask"]);
    expect(placeName("coach")).toBe("Coach");
    expect(railItemProps("coach").name).toBe("Live Assist, interview and meeting coach");
    // ⌘1…⌘6 stay where they were.
    expect(railItemProps("ask").shortcut).toMatch(/^(⌘|Ctrl\+)4$/);
    expect(railItemProps("coach").shortcut).toBeUndefined();
  });

  it("one wide card: practice an interview (free) or prepare a call, in place of 'No sessions scheduled'", async () => {
    coach();
    await act(flushAsync);
    expect(screen.getByRole("heading", { level: 1, name: COACH_TITLE })).toBeInTheDocument();
    const card = screen.getByRole("region", { name: "Interview or important meeting coming up?" });
    expect(within(card).getByRole("button", { name: "Practice an interview (free)" })).toBeInTheDocument();
    expect(within(card).getByRole("button", { name: "Prepare a call" })).toBeInTheDocument();
    expect(screen.queryByText("No sessions scheduled")).toBeNull();
    expect(document.body.textContent).not.toMatch(NEVER);
  });

  it("Practice an interview opens the interview prep and starts in practice", async () => {
    respond("assist_prep_save", { id: "pr1", status: "draft", documents: [] });
    respond("assist_start", { session_id: "s1" });
    coach();
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Practice an interview (free)" }));
    expect(screen.getByRole("heading", { level: 1, name: "Practice an interview" })).toBeInTheDocument();
    expect(screen.getByRole("combobox", { name: /Meeting type/ })).toHaveAccessibleName("Meeting type Interview");
    fireEvent.click(screen.getByRole("button", { name: "Start now" }));
    await act(flushAsync);
    await act(flushAsync);
    expect(callsOf("assist_start").at(-1)).toMatchObject({ prepId: "pr1", practice: true });
  });

  it("'Help on every call automatically' is Off unless turned on, says what it costs, and saves", async () => {
    respondWith("update_settings", (args) => ({ ...makeSettings(), ...(args as { patch: object }).patch }));
    coach();
    await act(flushAsync);
    const every = screen.getByRole("switch", { name: "Help on every call automatically" });
    expect(every).toHaveAttribute("aria-checked", "false");
    expect(every).toHaveAccessibleDescription(/Live Assist minutes/);
    fireEvent.click(every);
    await act(flushAsync);
    expect(callsOf("update_settings").at(-1)).toEqual({ patch: { assistEveryCall: true } });
    expect(every).toHaveAttribute("aria-checked", "true");
  });

  it("during a call it offers Get help on this call", async () => {
    respond("assist_start", { session_id: "s1" });
    coach("rec-7");
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Get help on this call" }));
    await act(flushAsync);
    expect(callsOf("assist_start").at(-1)).toEqual({ prepId: null, mode: null, practice: false, clientRef: "rec-7" });
  });
});

describe("the prep screen", () => {
  it("an interview says some interviews don't allow AI help", () => {
    expect(INTERVIEW_NOTE).toBe("Some interviews don't allow AI help. Check the rules.");
    render(<PrepScreen projects={[]} onBack={vi.fn()} onStarted={vi.fn()} />);
    expect(screen.getByRole("note")).toHaveTextContent(INTERVIEW_NOTE);
  });
});

describe("the pill's More during a call", () => {
  it("offers Get help on this call while no Live Assist runs", async () => {
    const onAssistNow = vi.fn();
    const actions = { onCaptions: vi.fn(), onPause: vi.fn(), onStop: vi.fn(), onScreens: vi.fn(), onCapture: vi.fn(), onLanguage: vi.fn(), onChoice: vi.fn(), onAssistNow };
    const model = { elapsed: "0:42", name: "Zoom", saving: false, paused: false, captions: false, language: null, notice: null, problem: null, screens: null, call: true, choice: null, defaultChoice: null, banner: null };
    const more = async () => {
      if (!document.getElementById("el-pill-controls")) fireEvent.click(screen.getByRole("button", { name: /Show the controls$/ }));
      fireEvent.click(screen.getByRole("button", { name: "More" }));
      await act(flushAsync);
    };
    const { unmount } = render(<RecordingPill model={{ ...model, assistHelp: true }} actions={actions} />);
    await more();
    fireEvent.click(screen.getByRole("menuitem", { name: "Get help on this call" }));
    expect(onAssistNow).toHaveBeenCalledTimes(1);
    unmount();
    render(<RecordingPill model={{ ...model, assistHelp: false }} actions={actions} />);
    await more();
    expect(screen.getByRole("menu")).toBeInTheDocument();
    expect(screen.queryByRole("menuitem", { name: "Get help on this call" })).toBeNull();
  });
});

describe("'Only your voice was recorded'", () => {
  beforeEach(() => resetOneSidedForTests());
  const said = (ref: string) => ({ title: "Only your voice was recorded", reason: "r", fix: "f", clientRef: ref });

  it("once dismissed, never comes back for the same recording; a later recording's shows", () => {
    expect(oneSidedShown(said("rec-1"))).toBe(true);
    rememberOneSidedDismissed("rec-1");
    expect(oneSidedShown(said("rec-1"))).toBe(false);
    expect(oneSidedShown(said("rec-2"))).toBe(true);
    // Kept across the window's restarts.
    expect(localStorage.getItem("echoledger.oneSided.dismissed")).toContain("rec-1");
  });
});
