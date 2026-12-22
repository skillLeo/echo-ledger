// V23-27 on the card, both looks: "I can't hear the other person yet" with Fix it only while the other side is silent
// (then a Mac's Try again and what came of it, or Windows's speakers, kept in the card's state across hide and show),
// Your notes from the prep held on this computer while the connection is down (nothing asked of the network), and
// headphones suggested once; never in a practice; English and Urdu.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import ur from "../../i18n/ur.json";
import type { AssistMessage, YourNotes } from "./adapter";
import AssistApp from "./AssistApp";
import { AssistCard } from "./AssistCard";
import { AssistCardV2 } from "./AssistCardV2";
import { EMPTY_CARD, cardReducer, type CallLineAction, type CardState } from "./card";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const play = (messages: readonly (AssistMessage | CallLineAction)[], from: CardState = EMPTY_CARD) => messages.reduce(cardReducer, from);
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
/** The other side unheard, on a Mac (its system side can be opened again) or on Windows. */
const SILENT_MAC: AssistMessage = { type: "other_silent", on: true, can_retry: true };
const SILENT_WINDOWS: AssistMessage = { type: "other_silent", on: true, can_retry: false };
const MAC_ALLOW = "I can't hear the other person yet. Once you've allowed it, press Try again.";
const MAC_RETRIED = "Listening again. If they're still quiet, quit and reopen EchoLedger.";
const MAC_FAILED = "That didn't help. Quit and reopen EchoLedger to use the new setting.";
const WINDOWS_SPEAKERS = "I can't hear the other person yet. Choose the speakers or headset your call plays through.";
const actions = () => ({ onSend: vi.fn(), onMode: vi.fn(), onHint: vi.fn(), onThinking: vi.fn(), onMute: vi.fn(), onHide: vi.fn(), onCopyConsent: vi.fn(),
  onStartOffer: vi.fn(), onDismissOffer: vi.fn(), onEndAndStart: vi.fn(), onKeepRunning: vi.fn(), onCopy: vi.fn(), onFixAudio: vi.fn(), onRetryAudio: vi.fn(),
  onHeadphonesShown: vi.fn(), onHeadphonesOk: vi.fn() });
type Look = "classic" | "v2";
const card = (look: Look, state: CardState, a: ReturnType<typeof actions>, paused = false) =>
  look === "v2"
    ? <AssistCardV2 state={state} hint="natural" muted={false} paused={paused} actions={a} />
    : <AssistCard state={state} hint="outline" muted={false} paused={paused} actions={a} />;
const draw = (look: Look, state: CardState, a = actions()) => render(card(look, state, a));
/** The card's one live region for these lines. */
const said = () => screen.getByTestId("assist-call-lines-said");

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

  it("keeps how far Fix it got while the other side stays unheard, starting over with a new silence; OK takes headphones away", () => {
    const s = play([STARTED, READY]);
    expect(play([{ type: "audio_fix", step: "opened" }], s).audioFix, "nothing to fix while they are heard").toBe("none");
    const mac = play([SILENT_MAC, { type: "audio_fix", step: "opened" }], s);
    expect([mac.canRetry, mac.audioFix]).toEqual([true, "opened"]);
    expect(play([{ type: "audio_fix", step: "failed" }], mac).audioFix).toBe("failed");
    // Said again while still unheard (a window reading the snapshot): the step stays.
    expect(play([SILENT_MAC], mac).audioFix).toBe("opened");
    const heard = play([{ type: "other_silent", on: false }], mac);
    expect(heard.audioFix).toBe("none");
    expect(play([SILENT_MAC], heard).audioFix, "a new silence starts at Fix it").toBe("none");
    expect(play([{ type: "ended" }], mac).audioFix).toBe("none");
    // A core that doesn't say it can retry (Windows): no Try again.
    expect(play([{ type: "other_silent", on: true }], s).canRetry).toBe(false);
    expect(play([{ type: "headphones" }, { type: "headphones_ok" }], s).headphones).toBe(false);
  });
});

describe.each<Look>(["classic", "v2"])("the %s card's lines (V23-27)", (look) => {
  it("says it can't hear the other person only while the other side is silent; on a Mac, Fix it, then Try again in its place, then what came of it", () => {
    const a = actions();
    const { rerender } = draw(look, play([STARTED, READY]), a);
    expect(screen.queryByText("I can't hear the other person yet.")).toBeNull();
    // The live region is there, empty, before the line comes: the line is announced as it comes.
    const region = said();
    expect(region).toHaveAttribute("role", "status");
    expect(region).toBeEmptyDOMElement();
    const silent = play([STARTED, READY, SILENT_MAC]);
    rerender(card(look, silent, a));
    expect(said()).toBe(region);
    expect(region).toHaveTextContent("I can't hear the other person yet.");
    const line = screen.getByTestId("assist-other-silent");
    expect(line).toHaveTextContent("I can't hear the other person yet.");
    fireEvent.click(within(line).getByRole("button", { name: "Fix it" }));
    expect(a.onFixAudio).toHaveBeenCalledTimes(1);
    // Fix it's step is the card's state (its window's reducer), not the line's own.
    const opened = play([{ type: "audio_fix", step: "opened" }], silent);
    rerender(card(look, opened, a));
    expect(line).toHaveTextContent(MAC_ALLOW);
    expect(region).toHaveTextContent(MAC_ALLOW);
    // One button, in Fix it's place.
    expect(within(line).getAllByRole("button").map((b) => b.textContent)).toEqual(["Try again"]);
    fireEvent.click(within(line).getByRole("button", { name: "Try again" }));
    expect(a.onRetryAudio).toHaveBeenCalledTimes(1);
    rerender(card(look, play([{ type: "audio_fix", step: "retried" }], opened), a));
    expect(line).toHaveTextContent(MAC_RETRIED);
    expect(within(line).getByRole("button", { name: "Try again" })).toBeInTheDocument();
    // The retry couldn't be: said, with nothing left to press.
    rerender(card(look, play([{ type: "audio_fix", step: "failed" }], opened), a));
    expect(line).toHaveTextContent(MAC_FAILED);
    expect(region).toHaveTextContent(MAC_FAILED);
    expect(within(line).queryByRole("button")).toBeNull();
    const heard = play([{ type: "other_silent", on: false }], silent);
    rerender(card(look, heard, a));
    expect(screen.queryByTestId("assist-other-silent")).toBeNull();
    expect(region).toBeEmptyDOMElement();
  });

  it("on Windows, Fix it stays and says to choose the call's speakers or headset; never Try again", () => {
    const a = actions();
    const silent = play([STARTED, READY, SILENT_WINDOWS]);
    const { rerender } = draw(look, silent, a);
    const line = screen.getByTestId("assist-other-silent");
    expect(line).toHaveTextContent("I can't hear the other person yet.");
    fireEvent.click(within(line).getByRole("button", { name: "Fix it" }));
    expect(a.onFixAudio).toHaveBeenCalledTimes(1);
    rerender(card(look, play([{ type: "audio_fix", step: "opened" }], silent), a));
    expect(line).toHaveTextContent(WINDOWS_SPEAKERS);
    expect(line).not.toHaveTextContent("allowed");
    expect(said()).toHaveTextContent(WINDOWS_SPEAKERS);
    expect(within(line).getAllByRole("button").map((b) => b.textContent)).toEqual(["Fix it"]);
    fireEvent.click(within(line).getByRole("button", { name: "Fix it" }));
    expect(a.onFixAudio).toHaveBeenCalledTimes(2);
    expect(a.onRetryAudio).not.toHaveBeenCalled();
  });

  it("hides the line while the card is paused", () => {
    const a = actions();
    const silent = play([STARTED, READY, { type: "other_silent", on: true }]);
    const { rerender } = render(card(look, silent, a, true));
    expect(screen.queryByTestId("assist-other-silent")).toBeNull();
    rerender(card(look, silent, a, false));
    expect(screen.getByTestId("assist-other-silent")).toBeInTheDocument();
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
    rerender(card(look, back, a));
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

  it("notes longer than the room the card leaves them scroll inside their box: the edge with more says so, and the box takes the keyboard while it scrolls", () => {
    // Notes that fit: no edge, and no stop for the keyboard.
    const offline = play([STARTED, notes, READY, { type: "offline", on: true }]);
    const { unmount } = draw(look, offline);
    fireEvent.click(screen.getByRole("button", { name: "Your notes" }));
    const fits = screen.getByTestId("assist-notes");
    for (const name of ["data-more-above", "data-more-below", "tabindex"]) expect(fits).not.toHaveAttribute(name);
    unmount();
    // Twice the room they have (the reviewed Urdu card: the second question below the card's edge).
    const sizes = { scrollHeight: 400, clientHeight: 200 };
    for (const name of ["scrollHeight", "clientHeight"] as const) {
      Object.defineProperty(HTMLElement.prototype, name, { configurable: true, get(this: HTMLElement) { return this.classList.contains("el-assist__notes") ? sizes[name] : 0; } });
    }
    try {
      draw(look, offline);
      fireEvent.click(screen.getByRole("button", { name: "Your notes" }));
      const box = screen.getByTestId("assist-notes");
      expect(box).toHaveAttribute("data-more-below");
      expect(box).not.toHaveAttribute("data-more-above");
      expect(box).toHaveAttribute("tabindex", "0");
      expect(box).toHaveAccessibleName("Your notes");
      // Scrolled to its end: the edge above says so now, and the box keeps the keyboard.
      act(() => {
        box.scrollTop = 200;
        fireEvent.scroll(box);
      });
      expect(box).toHaveAttribute("data-more-above");
      expect(box).not.toHaveAttribute("data-more-below");
      expect(box).toHaveAttribute("tabindex", "0");
    } finally {
      for (const name of ["scrollHeight", "clientHeight"] as const) delete (HTMLElement.prototype as Partial<Record<typeof name, number>>)[name];
    }
  });

  it("suggests headphones once, announced and saved as shown once drawn, until OK; a practice shows none of these lines", () => {
    const a = actions();
    const { unmount } = draw(look, play([STARTED, READY, { type: "headphones" }]), a);
    const tip = screen.getByTestId("assist-headphones");
    expect(tip).toHaveTextContent("Your microphone hears the other person through your speakers. Headphones stop that.");
    expect(said()).toHaveTextContent("Your microphone hears the other person through your speakers. Headphones stop that.");
    expect(a.onHeadphonesShown).toHaveBeenCalledTimes(1);
    fireEvent.click(within(tip).getByRole("button", { name: "OK" }));
    expect(a.onHeadphonesOk).toHaveBeenCalledTimes(1);
    unmount();
    const practice = play([{ ...STARTED, practice: true } as AssistMessage, notes, { ...READY, practice: true }, { type: "other_silent", on: true }, { type: "offline", on: true }, { type: "headphones" }]);
    draw(look, practice);
    for (const id of ["assist-other-silent", "assist-offline", "assist-headphones"]) expect(screen.queryByTestId(id)).toBeNull();
  });

  it("in Urdu", async () => {
    resetLanguageForTests(ur as Record<string, string>);
    await act(() => setLanguage("ur", { root: false }));
    const silent = play([STARTED, notes, READY, SILENT_MAC, { type: "offline", on: true }]);
    const { rerender } = draw(look, silent);
    const line = () => stripIsolates(screen.getByTestId("assist-other-silent").textContent ?? "");
    expect(line()).toContain("مجھے ابھی دوسرے شخص کی آواز نہیں آ رہی۔");
    expect(screen.getByRole("button", { name: "ٹھیک کریں" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "آپ کے نوٹس" }));
    expect(screen.getByRole("heading", { name: "پوچھنے کے سوالات" })).toBeInTheDocument();
    const words = ur as Record<string, string>;
    rerender(card(look, play([{ type: "audio_fix", step: "opened" }], silent), actions()));
    expect(line()).toContain(words[MAC_ALLOW]);
    expect(screen.getByRole("button", { name: "دوبارہ کوشش کریں" })).toBeInTheDocument();
    rerender(card(look, play([{ type: "audio_fix", step: "failed" }], silent), actions()));
    expect(line()).toContain(words[MAC_FAILED]);
    rerender(card(look, play([SILENT_WINDOWS, { type: "audio_fix", step: "opened" }], silent), actions()));
    expect(line()).toContain(words[WINDOWS_SPEAKERS]);
    for (const key of [MAC_ALLOW, MAC_RETRIED, MAC_FAILED, WINDOWS_SPEAKERS]) expect(words[key], key).toBeTruthy();
  });
});

describe("the card window's Fix it and headphones", () => {
  beforeEach(() => {
    respond("assist_state", null);
    respond("set_hit_regions", null);
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    respond("open_privacy_settings", null);
    respond("capture_retry_system", true);
    respond("assist_headphones_shown", null);
  });

  const silentCard = async (silent: AssistMessage) => {
    render(<AssistApp />);
    await act(flushAsync);
    for (const m of [STARTED, READY, silent]) await act(() => emitEvent("assist:message", m));
    return within(await screen.findByTestId("assist-other-silent"));
  };

  it("on a Mac, Fix it opens System Audio Recording (the core's call_audio), then Try again opens the call's sound again and says so", async () => {
    const line = await silentCard(SILENT_MAC);
    fireEvent.click(line.getByRole("button", { name: "Fix it" }));
    await act(flushAsync);
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "call_audio" }]);
    expect(callsOf("capture_retry_system"), "nothing retried until Try again").toEqual([]);
    expect(screen.getByTestId("assist-other-silent")).toHaveTextContent(MAC_ALLOW);
    fireEvent.click(line.getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(callsOf("capture_retry_system")).toHaveLength(1);
    expect(screen.getByTestId("assist-other-silent")).toHaveTextContent(MAC_RETRIED);
  });

  it("says so when Try again couldn't open the call's sound again (capture_retry_system false), with nothing left to press", async () => {
    respond("capture_retry_system", false);
    const line = await silentCard(SILENT_MAC);
    fireEvent.click(line.getByRole("button", { name: "Fix it" }));
    await act(flushAsync);
    fireEvent.click(line.getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(callsOf("capture_retry_system")).toHaveLength(1);
    expect(screen.getByTestId("assist-other-silent")).toHaveTextContent(MAC_FAILED);
    expect(screen.getByTestId("assist-call-lines-said")).toHaveTextContent(MAC_FAILED);
    expect(line.queryByRole("button")).toBeNull();
  });

  it("on Windows, Fix it opens the sound output and says to choose the call's speakers; nothing is retried", async () => {
    const line = await silentCard(SILENT_WINDOWS);
    fireEvent.click(line.getByRole("button", { name: "Fix it" }));
    await act(flushAsync);
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "call_audio" }]);
    expect(screen.getByTestId("assist-other-silent")).toHaveTextContent(WINDOWS_SPEAKERS);
    expect(line.queryByRole("button", { name: "Try again" })).toBeNull();
    expect(callsOf("capture_retry_system")).toEqual([]);
  });

  it("keeps Fix it's step and a headphones OK while the card is hidden and shown again", async () => {
    await silentCard(SILENT_MAC);
    await act(() => emitEvent("assist:message", { type: "headphones" } as AssistMessage));
    fireEvent.click(screen.getByRole("button", { name: "Fix it" }));
    fireEvent.click(within(screen.getByTestId("assist-headphones")).getByRole("button", { name: "OK" }));
    await act(flushAsync);
    await act(() => emitEvent("assist:visibility", false));
    expect(screen.queryByTestId("assist-other-silent")).toBeNull();
    await act(() => emitEvent("assist:visibility", true));
    expect(screen.getByTestId("assist-other-silent")).toHaveTextContent(MAC_ALLOW);
    expect(within(screen.getByTestId("assist-other-silent")).getByRole("button", { name: "Try again" })).toBeInTheDocument();
    expect(screen.queryByTestId("assist-headphones")).toBeNull();
  });

  it("saves headphones as shown once the card drew them, never before", async () => {
    render(<AssistApp />);
    await act(flushAsync);
    for (const m of [STARTED, READY]) await act(() => emitEvent("assist:message", m));
    expect(callsOf("assist_headphones_shown")).toEqual([]);
    await act(() => emitEvent("assist:message", { type: "headphones" } as AssistMessage));
    await act(flushAsync);
    expect(screen.getByTestId("assist-headphones")).toBeInTheDocument();
    expect(callsOf("assist_headphones_shown")).toHaveLength(1);
  });
});

describe("Your notes' box in the card's scroll area", () => {
  const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
  const rule = (selector: string) => {
    const at = css.indexOf(`${selector} {`);
    return at < 0 ? "" : css.slice(at, css.indexOf("}", at));
  };

  it("gives way to the answer and scrolls inside its box, never less than a heading and a line, in English and Urdu", () => {
    const box = rule(".el-assist__scroll > .el-assist__notes");
    expect(box).toMatch(/flex-shrink: 1;/);
    expect(box).toMatch(/overflow-y: auto;/);
    expect(box).toMatch(/min-block-size: calc\(.*var\(--el-text-caption-line\) \+ var\(--el-text-body-line\)\);/);
    expect(rule(":lang(ur) .el-assist__scroll > .el-assist__notes")).toMatch(/var\(--el-text-urdu-caption-line\) \+ var\(--el-text-urdu-body-line\)/);
  });

  it("shades the edge with more as the side bar's and a dialog's scroll edges do", () => {
    expect(rule(".el-assist__notes[data-more-below]")).toMatch(/box-shadow: var\(--el-edge-below\);/);
    expect(rule(".el-assist__notes[data-more-above]")).toMatch(/box-shadow: var\(--el-edge-above\);/);
    expect(rule(".el-assist__notes[data-more-above][data-more-below]")).toMatch(/box-shadow: var\(--el-edge-above\), var\(--el-edge-below\);/);
    expect(rule(".el-sidebar__middle, .el-dialog__body, .el-assist__notes")).toMatch(/--el-edge-below:/);
  });
});
