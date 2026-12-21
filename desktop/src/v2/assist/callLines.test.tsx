// V23-27 on the card, both looks: "I can't hear the other person yet" with Fix it only while the other side is silent,
// Your notes from the prep held on this computer while the connection is down (nothing asked of the network), and
// headphones suggested once; never in a practice; English and Urdu.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import ur from "../../i18n/ur.json";
import type { AssistMessage, YourNotes } from "./adapter";
import AssistApp from "./AssistApp";
import { AssistCard } from "./AssistCard";
import { AssistCardV2 } from "./AssistCardV2";
import { EMPTY_CARD, cardReducer, type CardState } from "./card";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const play = (messages: readonly AssistMessage[], from: CardState = EMPTY_CARD) => messages.reduce(cardReducer, from);
const STARTED = { type: "started", session_id: "as-1", practice: false, mode: "balanced", allowed_modes: ["balanced"], meeting_type: "existing_client",
  title: "Mehran Foods call", source_app: "zoom", started_at: new Date().toISOString() } as unknown as AssistMessage;
const READY: AssistMessage = { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced"], resumed: false, practice: false, meeting_type: "existing_client" };
const NOTES: YourNotes = {
  opening: "Hi Bilal. Quick update: login is done and payments are at 70%.",
  intro: null,
  stories: [{ title: "Checkout rebuild", line: "Sales up 12% in a month" }, { title: "The API keys", line: null }],
  ask: ["Can your team send the API keys by Wednesday?", "Who signs off phase two?"],
};
const notes: AssistMessage = { type: "notes", ...NOTES };
const actions = () => ({ onSend: vi.fn(), onMode: vi.fn(), onHint: vi.fn(), onThinking: vi.fn(), onMute: vi.fn(), onHide: vi.fn(), onCopyConsent: vi.fn(),
  onStartOffer: vi.fn(), onDismissOffer: vi.fn(), onEndAndStart: vi.fn(), onKeepRunning: vi.fn(), onCopy: vi.fn(), onFixAudio: vi.fn() });
type Look = "classic" | "v2";
const draw = (look: Look, state: CardState, a = actions()) =>
  look === "v2"
    ? render(<AssistCardV2 state={state} hint="natural" muted={false} actions={a} />)
    : render(<AssistCard state={state} hint="outline" muted={false} actions={a} />);

beforeEach(() => {
  resetTauriMock();
  resetLanguageForTests();
});

describe("the card's state for the other side, the connection, the notes and headphones", () => {
  it("each line follows the core's messages; a new session starts clear; an end clears the lines but keeps nothing running", () => {
    let s = play([STARTED, notes, READY]);
    expect([s.otherSilent, s.offline, s.headphones]).toEqual([false, false, false]);
    expect(s.notes).toEqual(NOTES);
    s = play([{ type: "other_silent", on: true }, { type: "offline", on: true }, { type: "headphones" }], s);
    expect([s.otherSilent, s.offline, s.headphones]).toEqual([true, true, true]);
    s = play([{ type: "other_silent", on: false }], s);
    expect(s.otherSilent).toBe(false);
    // The relay's `ready` after a reconnect: the line goes at once.
    expect(play([{ ...READY, resumed: true }], s).offline).toBe(false);
    const ended = play([{ type: "other_silent", on: true }, { type: "ended" }], s);
    expect([ended.otherSilent, ended.offline]).toEqual([false, false]);
    const next = play([{ ...STARTED, session_id: "as-2" } as AssistMessage], ended);
    expect([next.notes, next.headphones]).toEqual([null, false]);
  });
});

describe.each<Look>(["classic", "v2"])("the %s card's lines (V23-27)", (look) => {
  it("says it can't hear the other person only while the other side is silent; Fix it opens the call's audio setting", () => {
    const a = actions();
    const { rerender } = draw(look, play([STARTED, READY]), a);
    expect(screen.queryByText("I can't hear the other person yet.")).toBeNull();
    const silent = play([STARTED, READY, { type: "other_silent", on: true }]);
    rerender(look === "v2" ? <AssistCardV2 state={silent} hint="natural" muted={false} actions={a} /> : <AssistCard state={silent} hint="outline" muted={false} actions={a} />);
    const line = screen.getByTestId("assist-other-silent");
    expect(line).toHaveTextContent("I can't hear the other person yet.");
    expect(line).toHaveAttribute("role", "status");
    fireEvent.click(within(line).getByRole("button", { name: "Fix it" }));
    expect(a.onFixAudio).toHaveBeenCalledTimes(1);
    const heard = play([{ type: "other_silent", on: false }], silent);
    rerender(look === "v2" ? <AssistCardV2 state={heard} hint="natural" muted={false} actions={a} /> : <AssistCard state={heard} hint="outline" muted={false} actions={a} />);
    expect(screen.queryByTestId("assist-other-silent")).toBeNull();
  });

  it("offers Your notes while offline and shows the prep's opening, stories and questions to ask; opened, they stay once connected", () => {
    const a = actions();
    const offline = play([STARTED, notes, READY, { type: "offline", on: true }]);
    const { rerender } = draw(look, offline, a);
    const line = screen.getByTestId("assist-offline");
    expect(line).toHaveTextContent("Reconnecting. Your notes work offline.");
    expect(screen.queryByTestId("assist-notes")).toBeNull();
    const open = within(line).getByRole("button", { name: "Your notes" });
    expect(open).toHaveAttribute("aria-expanded", "false");
    fireEvent.click(open);
    const shown = screen.getByTestId("assist-notes");
    expect(within(shown).getByRole("heading", { name: "Your opening" })).toBeInTheDocument();
    expect(shown).toHaveTextContent(NOTES.opening!);
    expect(within(shown).getByRole("heading", { name: "Your stories" })).toBeInTheDocument();
    expect(shown).toHaveTextContent("Checkout rebuild · Sales up 12% in a month");
    expect(shown).toHaveTextContent("The API keys");
    expect(within(shown).getByRole("heading", { name: "Questions to ask" })).toBeInTheDocument();
    expect(within(shown).getAllByRole("listitem").map((li) => li.textContent)).toContain("Who signs off phase two?");
    // Nothing was asked of the core or the network: the notes are the card's own.
    expect(callsOf("assist_send")).toEqual([]);
    // Connected again: the line keeps its place (its button does not move) until the notes are hidden.
    const back = play([{ type: "offline", on: false }], offline);
    rerender(look === "v2" ? <AssistCardV2 state={back} hint="natural" muted={false} actions={a} /> : <AssistCard state={back} hint="outline" muted={false} actions={a} />);
    expect(screen.getByTestId("assist-offline")).toHaveTextContent("Connected again.");
    fireEvent.click(screen.getByRole("button", { name: "Hide your notes" }));
    expect(screen.queryByTestId("assist-notes")).toBeNull();
    expect(screen.queryByTestId("assist-offline")).toBeNull();
  });

  it("offline without a prep's notes says only that it reconnects; an interview's notes lead with the introduction", () => {
    const { unmount } = draw(look, play([STARTED, READY, { type: "offline", on: true }]));
    expect(screen.getByTestId("assist-offline")).toHaveTextContent("Reconnecting…");
    expect(screen.queryByRole("button", { name: "Your notes" })).toBeNull();
    unmount();
    draw(look, play([STARTED, { type: "notes", opening: null, intro: "I'm Ayesha, a product designer.", stories: [], ask: [] }, READY, { type: "offline", on: true }]));
    fireEvent.click(screen.getByRole("button", { name: "Your notes" }));
    expect(screen.getByRole("heading", { name: "Your introduction" })).toBeInTheDocument();
    expect(screen.queryByRole("heading", { name: "Your stories" })).toBeNull();
  });

  it("suggests headphones once, until OK; a practice shows none of these lines", () => {
    const { unmount } = draw(look, play([STARTED, READY, { type: "headphones" }]));
    const tip = screen.getByTestId("assist-headphones");
    expect(tip).toHaveTextContent("Your microphone hears the other person through your speakers. Headphones stop that.");
    fireEvent.click(within(tip).getByRole("button", { name: "OK" }));
    expect(screen.queryByTestId("assist-headphones")).toBeNull();
    unmount();
    const practice = play([{ ...STARTED, practice: true } as AssistMessage, notes, { ...READY, practice: true }, { type: "other_silent", on: true }, { type: "offline", on: true }, { type: "headphones" }]);
    draw(look, practice);
    for (const id of ["assist-other-silent", "assist-offline", "assist-headphones"]) expect(screen.queryByTestId(id)).toBeNull();
  });

  it("in Urdu", async () => {
    resetLanguageForTests(ur as Record<string, string>);
    await act(() => setLanguage("ur", { root: false }));
    draw(look, play([STARTED, notes, READY, { type: "other_silent", on: true }, { type: "offline", on: true }]));
    expect(stripIsolates(screen.getByTestId("assist-other-silent").textContent ?? "")).toContain("مجھے ابھی دوسرے شخص کی آواز نہیں آ رہی۔");
    expect(screen.getByRole("button", { name: "ٹھیک کریں" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "آپ کے نوٹس" }));
    expect(screen.getByRole("heading", { name: "پوچھنے کے سوالات" })).toBeInTheDocument();
  });
});

describe("the card window's Fix it", () => {
  it("opens a Mac's System Audio Recording or Windows's sound output (the core's call_audio)", async () => {
    respond("assist_state", null);
    respond("set_hit_regions", null);
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    respond("open_privacy_settings", null);
    render(<AssistApp />);
    await act(flushAsync);
    for (const m of [STARTED, READY, { type: "other_silent", on: true } as AssistMessage]) await act(() => emitEvent("assist:message", m));
    fireEvent.click(await screen.findByRole("button", { name: "Fix it" }));
    await act(flushAsync);
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "call_audio" }]);
  });
});
