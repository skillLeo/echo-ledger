// V23-33 (API_ASSIST 1.10.4), Show on my phone behind `ca_phone_view`: in the card's ⋯ only while the session's relay
// takes it (`ready.features` has `companion`); a press offers the session to the phone (assist_phone_view), and the
// relay's `companion {offered, connected}` makes the card's one line: "Open EchoLedger on your phone" until the phone
// follows the call, "Showing on your phone" while it does. The line sits above the answer, so the chips never move.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { keepsFlagsAsSet } from "../../test/caFlags";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import ur from "../../i18n/ur.json";
import type { AssistMessage } from "./adapter";
import AssistApp, { reduce } from "./AssistApp";
import { AssistCardV2 } from "./AssistCardV2";
import { AssistCard } from "./AssistCard";
import { EMPTY_CARD, cardReducer, type CardState } from "./card";
import { phoneLineWords } from "./phoneView";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const catalogue = ur as Record<string, string>;
const play = (messages: readonly AssistMessage[], from: CardState = EMPTY_CARD) => messages.reduce(cardReducer, from);
const STARTED = { type: "started", session_id: "as-1", practice: false, mode: "balanced", allowed_modes: ["balanced"], title: "Kestrel Foods call",
  started_at: new Date(Date.now() - 65_000).toISOString() } as unknown as AssistMessage;
const ready = (features: string[] | null, resumed = false) => ({ type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced",
  allowed_modes: ["balanced"], resumed, practice: false, rewrites: ["shorter", "detailed"], features }) as AssistMessage;
const companion = (offered: boolean, connected: boolean): AssistMessage => ({ type: "companion", offered, connected });
const ANSWER: AssistMessage[] = [
  { type: "turn", turn_id: "t1", channel: "other", text: "When is the payment page done?", final: true },
  { type: "suggestion_start", suggestion_id: "s1", turn_id: "t1", kind: "answer", speculative: false, replaces: null, mode: "balanced", model: "claude-haiku-5-5", draft: false },
  { type: "token", suggestion_id: "s1", text: "By ⟦Thursday⟧, once I get the API keys." },
  { type: "suggestion_end", suggestion_id: "s1", status: "done" },
];
const actions = () => ({ onSend: vi.fn(), onMode: vi.fn(), onHint: vi.fn(), onThinking: vi.fn(), onMute: vi.fn(), onHide: vi.fn(), onCopyConsent: vi.fn(),
  onStartOffer: vi.fn(), onDismissOffer: vi.fn(), onEndAndStart: vi.fn(), onKeepRunning: vi.fn(), onCopy: vi.fn(), onResetPlace: vi.fn() });
const items = () => [...screen.getByRole("menu").querySelectorAll("[role^=menuitem]")].map((i) => i.textContent?.trim());

beforeEach(() => resetTauriMock());

describe("the card's state for Show on my phone", () => {
  it("takes it only from a relay whose ready lists companion; the relay's companion says offered and connected", () => {
    expect(play([STARTED, ready(["me_speaking"])]).phoneTakes).toBe(false);
    expect(play([STARTED, ready(null)]).phoneTakes).toBe(false);
    const takes = play([STARTED, ready(["me_speaking", "companion"])]);
    expect([takes.phoneTakes, takes.phone]).toEqual([true, null]);
    expect(play([companion(true, false)], takes).phone).toEqual({ offered: true, connected: false });
    expect(play([companion(true, true)], takes).phone).toEqual({ offered: true, connected: true });
    expect(play([companion(true, true), companion(false, false)], takes).phone, "turned off").toBeNull();
  });

  it("a relay that restarted keeps the line (the core offers again); one that no longer takes it, or the end, clears it", () => {
    const following = play([STARTED, ready(["companion"]), companion(true, true)]);
    expect(play([ready(["companion"], false)], following).phone, "still offered, the phone to open again").toEqual({ offered: true, connected: false });
    expect(play([ready(["companion"], true)], following).phone).toEqual({ offered: true, connected: true });
    expect(play([ready(["me_speaking"], false)], following).phone).toBeNull();
    expect(play([{ type: "ended", reason: "closed" }], following).phone).toBeNull();
    // A new session starts on a fresh card.
    const next = play([{ ...STARTED, session_id: "as-2" } as unknown as AssistMessage], play([{ type: "ended" }], following));
    expect([next.phoneTakes, next.phone]).toEqual([false, null]);
  });

  it("a press shows at once (the phone still to open); turned off, the line goes; the relay's word follows", () => {
    const takes = play([STARTED, ready(["companion"])]);
    const pressed = reduce(takes, { type: "phone_chosen", on: true });
    expect(pressed.phone).toEqual({ offered: true, connected: false });
    expect(reduce(play([companion(true, true)], pressed), { type: "phone_chosen", on: false }).phone).toBeNull();
    expect(phoneLineWords(null)).toBeNull();
    expect(phoneLineWords({ offered: true, connected: false })).toBe("Open EchoLedger on your phone");
    expect(phoneLineWords({ offered: true, connected: true })).toBe("Showing on your phone");
    // Turned off during the call (the core's companion_off): the line goes, and the relay's later word brings nothing back.
    const off = play([{ type: "companion_off" }], play([companion(true, true)], takes));
    expect([off.phone, off.phoneOff]).toEqual([null, true]);
    expect(play([ready(["companion"], false), companion(true, false)], off).phone).toBeNull();
  });
});

describe("card v2's ⋯ and its line", () => {
  it("Show on my phone after the screen-help item and before Reset position, only when offered by the window", () => {
    const state = play([STARTED, ready(["companion"]), ...ANSWER]);
    const onToggle = vi.fn();
    const view = render(<AssistCardV2 state={state} hint="natural" muted={false} actions={actions()} phoneMenu={{ on: false, onToggle }} />);
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    expect(items()).toEqual(["New answer", "Style ›", "Explain the question in ›", "Copy answer", "Show transcript", "Mute 60 s", "Copy “Say this at the start”",
      "Show on my phone", "Reset position"]);
    const item = screen.getByRole("menuitemcheckbox", { name: "Show on my phone" });
    expect(item).toHaveAttribute("aria-checked", "false");
    fireEvent.click(item);
    expect(onToggle).toHaveBeenCalledOnce();
    expect(screen.queryByRole("menu"), "a pick closes ⋯").toBeNull();
    view.unmount();
    render(<AssistCardV2 state={state} hint="natural" muted={false} actions={actions()} phoneMenu={null} />);
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    expect(items()).not.toContain("Show on my phone");
  });

  it("the line sits above the answer, in the answer's scroll: the chips and Help me now never move for it", () => {
    const offered = play([STARTED, ready(["companion"]), companion(true, false), ...ANSWER]);
    const view = render(<AssistCardV2 state={offered} hint="natural" muted={false} actions={actions()} phoneMenu={{ on: true, onToggle: vi.fn() }} />);
    const line = screen.getByTestId("assist-phone");
    expect(line).toHaveTextContent("Open EchoLedger on your phone");
    expect(line).toHaveAttribute("role", "status");
    expect(line).not.toHaveClass("el-assist__phone--on");
    expect(line.querySelector("svg")).toHaveAttribute("aria-hidden", "true");
    const scroll = screen.getByTestId("assist-card").querySelector(".el-assist__scroll")!;
    expect(scroll.contains(line)).toBe(true);
    expect(line.compareDocumentPosition(screen.getByTestId("assist-answer")) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    // The same words, checked (its tick at the end), as the transcript's item says its state.
    const checked = screen.getByRole("menuitemcheckbox", { name: "Show on my phone" });
    expect(checked).toHaveAttribute("aria-checked", "true");
    expect(checked.querySelector(".el-assist__tick svg")).not.toBeNull();
    view.rerender(<AssistCardV2 state={play([companion(true, true)], offered)} hint="natural" muted={false} actions={actions()} phoneMenu={{ on: true, onToggle: vi.fn() }} />);
    expect(screen.getByTestId("assist-phone")).toHaveTextContent("Showing on your phone");
    expect(screen.getByTestId("assist-phone")).toHaveClass("el-assist__phone--on");
    view.rerender(<AssistCardV2 state={play([{ type: "ended", reason: "closed" }], offered)} hint="natural" muted={false} actions={actions()} phoneMenu={null} />);
    expect(screen.queryByTestId("assist-phone")).toBeNull();
  });

  it("the card before v2 has the same item and line", () => {
    const offered = play([STARTED, ready(["companion"]), companion(true, true), ...ANSWER]);
    const onToggle = vi.fn();
    render(<AssistCard state={offered} hint="outline" muted={false} actions={actions()} phoneMenu={{ on: true, onToggle }} />);
    expect(screen.getByTestId("assist-phone")).toHaveTextContent("Showing on your phone");
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    const item = screen.getByRole("menuitemcheckbox", { name: "Show on my phone" });
    expect(item).toHaveAttribute("aria-checked", "true");
    fireEvent.click(item);
    expect(onToggle).toHaveBeenCalledOnce();
  });

  it("in Urdu: the item and both lines, with no Latin but the app's name", async () => {
    resetLanguageForTests(catalogue);
    try {
      await act(() => setLanguage("ur", { root: false }));
      expect(phoneLineWords({ offered: true, connected: true })).toBe("آپ کے فون پر دکھ رہا ہے");
      expect(phoneLineWords({ offered: true, connected: false })).toBe("اپنے فون پر EchoLedger کھولیں");
      const state = play([STARTED, ready(["companion"]), companion(true, false), ...ANSWER]);
      render(<AssistCardV2 state={state} hint="natural" muted={false} actions={actions()} phoneMenu={{ on: true, onToggle: vi.fn() }} />);
      expect(stripIsolates(screen.getByTestId("assist-phone").textContent ?? "").replace("EchoLedger", "")).not.toMatch(/[A-Za-z]/);
      fireEvent.click(screen.getByRole("button", { name: catalogue["More"] }));
      expect(screen.getByRole("menuitemcheckbox", { name: "میرے فون پر دکھائیں" })).toHaveAttribute("aria-checked", "true");
    } finally {
      resetLanguageForTests();
    }
  });
});

describe("the assist window with ca_phone_view", () => {
  // Its own flag as each test sets it, also in the every-flag-on run (the item without it is one of the tests).
  keepsFlagsAsSet(["ca_phone_view"]);
  const open = async (flags: Record<string, boolean>, features: string[]) => {
    respond("assist_state", null);
    respond("set_hit_regions", null);
    respond("ui_flags", { ui_flags: { live_assist: true, ca_card_v2: true, ca_names: true, ...flags } });
    const view = render(<AssistApp />);
    await act(flushAsync);
    for (const m of [STARTED, ready(features), ...ANSWER]) await act(() => emitEvent("assist:message", m));
    return view;
  };
  const menuHas = (name: string) => {
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    const has = within(screen.getByRole("menu")).queryByRole("menuitemcheckbox", { name }) !== null;
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    return has;
  };

  it("offers the session to the phone and stops it; the relay's companion makes the line", async () => {
    respondWith("assist_phone_view", () => null);
    await open({ ca_phone_view: true }, ["me_speaking", "companion"]);
    expect(screen.queryByTestId("assist-phone")).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    fireEvent.click(screen.getByRole("menuitemcheckbox", { name: "Show on my phone" }));
    await act(flushAsync);
    expect(callsOf("assist_phone_view")).toEqual([{ on: true }]);
    expect(screen.getByTestId("assist-phone"), "at once, before the relay says").toHaveTextContent("Open EchoLedger on your phone");
    await act(() => emitEvent("assist:message", companion(true, false)));
    await act(() => emitEvent("assist:message", companion(true, true)));
    expect(screen.getByTestId("assist-phone")).toHaveTextContent("Showing on your phone");
    // The phone left: the card says to open it again.
    await act(() => emitEvent("assist:message", companion(true, false)));
    expect(screen.getByTestId("assist-phone")).toHaveTextContent("Open EchoLedger on your phone");
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    fireEvent.click(screen.getByRole("menuitemcheckbox", { name: "Show on my phone", checked: true }));
    await act(flushAsync);
    expect(callsOf("assist_phone_view")).toEqual([{ on: true }, { on: false }]);
    expect(screen.queryByTestId("assist-phone")).toBeNull();
    await act(() => emitEvent("assist:message", { type: "ended", reason: "closed" }));
    expect(!!screen.queryByRole("button", { name: "More" }) && menuHas("Show on my phone"), "not after the call").toBe(false);
  });

  it("a refusal takes the line back and says why", async () => {
    respondWith("assist_phone_view", () => { throw new Error("That isn't something Call Assistant can do."); });
    await open({ ca_phone_view: true }, ["companion"]);
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    fireEvent.click(screen.getByRole("menuitemcheckbox", { name: "Show on my phone" }));
    await act(flushAsync);
    expect(screen.queryByTestId("assist-phone")).toBeNull();
    expect(screen.getByRole("alert")).toHaveTextContent("That isn't something Call Assistant can do.");
  });

  it("turned off during the call: the item and the line go together, and stay gone after a relay restart", async () => {
    respondWith("assist_phone_view", () => null);
    await open({ ca_phone_view: true }, ["companion"]);
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    fireEvent.click(screen.getByRole("menuitemcheckbox", { name: "Show on my phone" }));
    await act(flushAsync);
    await act(() => emitEvent("assist:message", companion(true, true)));
    expect(screen.getByTestId("assist-phone")).toHaveTextContent("Showing on your phone");
    // The core closed the phone's view (companion_off); the relay's own word follows.
    await act(() => emitEvent("assist:message", { type: "companion_off" }));
    expect(screen.queryByTestId("assist-phone")).toBeNull();
    expect(menuHas("Show on my phone")).toBe(false);
    await act(() => emitEvent("assist:message", companion(false, false)));
    await act(() => emitEvent("assist:message", ready(["companion"], false)));
    await act(() => emitEvent("assist:message", companion(true, false)));
    expect(screen.queryByTestId("assist-phone")).toBeNull();
    expect(menuHas("Show on my phone")).toBe(false);
    expect(callsOf("assist_phone_view")).toEqual([{ on: true }]);
  });

  it("not in ⋯ without the flag, or with a relay that doesn't take it", async () => {
    const off = await open({}, ["companion"]);
    expect(menuHas("Show on my phone")).toBe(false);
    off.unmount();
    cleanup();
    await open({ ca_phone_view: true }, ["me_speaking"]);
    expect(menuHas("Show on my phone")).toBe(false);
    expect(callsOf("assist_phone_view")).toEqual([]);
  });
});
