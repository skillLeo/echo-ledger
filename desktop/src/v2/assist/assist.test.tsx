import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import type { AssistMessage } from "./adapter";
import { FIXTURE_SESSION, fixtureStream } from "./fixture";
import { EMPTY_CARD, cardReducer, errorText, errorWords, isSessionActive, modeNote, offerQuestion, parseSuggestion, sessionActiveWords, shown, type CardState } from "./card";
import { AssistCard, CONSENT_LINE } from "./AssistCard";
import { AssistCardV2 } from "./AssistCardV2";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import ur from "../../i18n/ur.json";
import AssistApp, { reduce } from "./AssistApp";
import { EDGES } from "../../components/ResizeHandles";
import { OFF_STATE, consentLine } from "./screenHelp/screenHelp";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { sampleEntitlements } from "../../test/fixtures";
import { keepsFlagsAsSet, oldNameNow, runHas } from "../../test/caFlags";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const catalogue = ur as Record<string, string>;
const play = (messages: readonly AssistMessage[], from: CardState = EMPTY_CARD) => messages.reduce(cardReducer, from);
/** A relay before 1.9.0-s: its ready has no `thinking`. */
const OLD_READY = { ...FIXTURE_SESSION[0], thinking: undefined } as AssistMessage;
const READY: AssistMessage = { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced", "fast"], resumed: false, practice: false, meeting_type: "existing_client" };
const start = (id: string, over: Partial<Extract<AssistMessage, { type: "suggestion_start" }>> = {}): AssistMessage =>
  ({ type: "suggestion_start", suggestion_id: id, turn_id: "t1", kind: "answer", speculative: false, replaces: null, mode: "balanced", model: "haiku", draft: false, ...over });
const token = (id: string, text: string): AssistMessage => ({ type: "token", suggestion_id: id, text });
/** The core's: the session is registered on this computer, before the relay's `ready`. */
const STARTED = { type: "started", session_id: "as-1", practice: false, mode: "balanced", meeting_type: null } as unknown as AssistMessage;

describe("the card's rules (1.9.0-f)", () => {
  it("streams token by token onto the card", () => {
    const s = play([READY, start("s1"), token("s1", "Offer the "), token("s1", "40% advance.")]);
    expect(shown(s)).toMatchObject({ id: "s1", text: "Offer the 40% advance.", status: "streaming" });
    expect(shown(play([{ type: "suggestion_end", suggestion_id: "s1", status: "done" }], s))!.status).toBe("done");
  });

  it("a refusal after words were shown: the text goes at once, before the fallback's first token", () => {
    const refused = play([READY, start("s1"), token("s1", "I can't help with"), { type: "suggestion_end", suggestion_id: "s1", status: "superseded" }]);
    expect(shown(refused)).toMatchObject({ id: "s1", text: "", status: "superseded" });
    const fallback = play([start("s2", { replaces: "s1" })], refused);
    expect(shown(fallback)).toMatchObject({ id: "s2", text: "" });
    expect(fallback.suggestions.find((x) => x.id === "s1")!.text).toBe("");
    expect(shown(play([token("s2", "Say you will confirm by evening.")], fallback))!.text).toBe("Say you will confirm by evening.");
  });

  it("late tokens of a superseded or cancelled suggestion are dropped", () => {
    const s = play([READY, start("s1"), token("s1", "Draft"), { type: "suggestion_end", suggestion_id: "s1", status: "superseded" }, token("s1", " more")]);
    expect(s.suggestions[0].text).toBe("");
  });

  it("cancelled (they kept talking) puts back what was on the card", () => {
    const s = play([READY, start("s1"), token("s1", "Answer one."), { type: "suggestion_end", suggestion_id: "s1", status: "done" },
      start("s2", { turn_id: "t2", speculative: true }), { type: "suggestion_end", suggestion_id: "s2", status: "cancelled" }]);
    expect(shown(s)!.id).toBe("s1");
  });

  it("on the card before card v2 (no Show) a new question's answer takes the card as it starts", () => {
    const reading = play([READY, start("s1"), token("s1", "Our team is five people."), { type: "suggestion_end", suggestion_id: "s1", status: "done" }]);
    const asked = play([{ type: "new_question", suggestion_id: "s2", turn_id: "t2" }, start("s2", { turn_id: "t2" }), token("s2", "Yes, from March.")], reading);
    expect(shown(asked)).toMatchObject({ id: "s2", text: "Yes, from March." });
    expect(asked.waitingId).toBeNull();
  });

  it("a message the card doesn't know changes nothing (better_ready is offered, never swapped in)", () => {
    const s = play([READY, start("s1"), token("s1", "Draft answer.")]);
    const better = { type: "better_ready", suggestion_id: "s2", for_suggestion: "s1", text: "Yes, it holds for sixty days." } as unknown as AssistMessage;
    expect(cardReducer(s, better)).toBe(s);
    expect(cardReducer(s, { type: "something_new" } as unknown as AssistMessage)).toBe(s);
  });

  it("a failure ends with an error naming the suggestion: its text goes and the card says so", () => {
    const s = play([READY, start("s1"), token("s1", "Half"),
      { type: "error", code: "provider_error", message: "That suggestion didn't come through.", retry: true, suggestion_id: "s1", in_reply_to: null, fatal: false }]);
    expect(shown(s)).toMatchObject({ text: "", status: "failed" });
    // The state keeps the code; the card words it when drawn.
    expect(s.error).toEqual({ code: "provider_error", retry: true, fatal: false, suggestionId: "s1" });
    expect(errorText(s.error!)).toBe("Something went wrong with Live Assist.");
  });

  it("mode_changed says why, in words; requested says nothing; captions only says captions go on", () => {
    expect(modeNote("fast", "budget")).toBe(oldNameNow("Switched to Fast to stay within your assist hours."));
    expect(modeNote("balanced", "requested")).toBeNull();
    expect(modeNote("captions_only", "budget")).toBe(oldNameNow("This month's assist hours are used. Assist is paused; captions go on."));
    const s = play([READY, { type: "mode_changed", from: "balanced", to: "fast", reason: "budget", requested: "balanced" }]);
    expect(s.mode).toBe("fast");
    expect(s.requestedMode).toBe("balanced");
  });

  it("keeps the other side's turns for the question line and the last two caption lines", () => {
    const s = play([
      { type: "turn", turn_id: "t1", channel: "other", text: "When can you deliver?", final: false },
      { type: "turn", turn_id: "t1", channel: "other", text: "When can you deliver the order?", final: true },
      { type: "turn", turn_id: "t2", channel: "me", text: "By the 15th.", final: true },
      { type: "turn", turn_id: "t3", channel: "other", text: "And the price?", final: false },
    ]);
    expect(s.turns.t1).toBe("When can you deliver the order?");
    expect(s.captions.map((c) => c.text)).toEqual(["By the 15th.", "And the price?"]);
  });

  it("reads the output contract: first line, up to three bullets, Say next, the language line", () => {
    expect(parseSuggestion("First line here.\n- **One** a\n- Two\n- Three\n- Four\nSay next: Ask about delivery.\nUrdu: وہ ترسیل کا پوچھ رہے ہیں۔")).toEqual({
      first: "First line here.", bullets: ["**One** a", "Two", "Three"], sayNext: "Ask about delivery.", language: { label: "Urdu", text: "وہ ترسیل کا پوچھ رہے ہیں۔" },
    });
  });

  it("the fixture session ends on the upgrade's answer with the draft cleared", () => {
    const s = play(FIXTURE_SESSION);
    expect(shown(s)!.id).toBe("s2");
    expect(s.suggestions.find((x) => x.id === "s1")!.text).toBe("");
    const seen: AssistMessage[] = [];
    fixtureStream((m) => seen.push(m), FIXTURE_SESSION, 0);
    expect(seen).toHaveLength(FIXTURE_SESSION.length);
  });
});

describe("the card", () => {
  const actions = () => ({ onSend: vi.fn(), onMode: vi.fn(), onHint: vi.fn(), onThinking: vi.fn(), onMute: vi.fn(), onHide: vi.fn(), onCopyConsent: vi.fn(), onStartOffer: vi.fn(), onDismissOffer: vi.fn(), onEndAndStart: vi.fn(), onKeepRunning: vi.fn() });

  it("shows the question small, the first line, bullets, Say next and the language line, and the captions", () => {
    render(<AssistCard state={play(FIXTURE_SESSION)} hint="outline" muted={false} actions={actions()} />);
    const card = screen.getByRole("region", { name: "Live Assist" });
    expect(card.querySelector(".el-assist__question")).toHaveTextContent("Tell me about a time you handled a difficult client.");
    expect(within(card).getByText(/Talk about the Qureshi Textiles payment dispute/)).toBeInTheDocument();
    expect(within(card).getByText("Listened first").tagName).toBe("STRONG");
    expect(within(card).getAllByRole("listitem").length).toBeGreaterThanOrEqual(3);
    expect(within(card).getByText(/Would you like the numbers/)).toBeInTheDocument();
    expect(within(card).getByText(/Woh poochh rahe hain/).closest("p")).toHaveAttribute("dir", "ltr");
    expect(within(screen.getByRole("list", { name: "Captions" })).getAllByRole("listitem").map((l) => l.textContent)).toEqual([
      "Them Tell me about a time you handled a difficult client.", "Me Sure, it was with a textile exporter in Faisalabad.",
    ]);
    expect(within(card).queryByRole("note"), "an interview has no warning line (decision D9)").toBeNull();
    expect(card.textContent).not.toMatch(/Some interviews don't allow/);
  });

  it("a press on its bar tells the core a drag starts; a press on a button does not (PILL-06)", () => {
    const a = { ...actions(), onDragStart: vi.fn() };
    const { container } = render(<AssistCard state={play(FIXTURE_SESSION)} hint="outline" muted={false} actions={a} />);
    const bar = container.querySelector(".el-assist__bar")!;
    expect(container.querySelector("[data-tauri-drag-region]"), "the core's drag, never the webview's").toBeNull();
    fireEvent.pointerDown(screen.getByRole("button", { name: "Hide the card" }), { button: 0 });
    fireEvent.pointerDown(bar, { button: 2 });
    expect(a.onDragStart).not.toHaveBeenCalled();
    fireEvent.pointerDown(bar, { button: 0 });
    expect(a.onDragStart).toHaveBeenCalledTimes(1);
  });

  it("resizes from whichever edge or corner of the card is pressed", () => {
    const onResize = vi.fn();
    const { container } = render(<AssistCard state={play(FIXTURE_SESSION)} hint="outline" muted={false} actions={{ ...actions(), onResize }} />);
    for (const edge of EDGES) {
      fireEvent.pointerDown(container.querySelector(`.el-assist .resize-handle[data-edge='${edge}']`)!, { button: 0 });
      expect(onResize, edge).toHaveBeenLastCalledWith(edge);
      fireEvent.pointerUp(window);
    }
    expect(onResize).toHaveBeenCalledTimes(EDGES.length);
    fireEvent.pointerDown(container.querySelector(".el-assist .resize-handle[data-edge='nw']")!, { button: 2 });
    expect(onResize, "a right-click resizes nothing").toHaveBeenCalledTimes(EDGES.length);
  });

  it("scrolls under its bar when small: the answer gives way to its question and one line first, the actions and Thinking stay in reach", () => {
    const { container } = render(<AssistCard state={play(FIXTURE_SESSION)} hint="outline" muted={false} actions={{ ...actions(), onResetPlace: vi.fn(), onResize: vi.fn() }} />);
    const scroll = container.querySelector(".el-assist__scroll");
    expect(scroll, "one scrolling part under the bar").not.toBeNull();
    expect(scroll!.contains(container.querySelector(".el-assist__bar")), "the bar stays put").toBe(false);
    expect(scroll!.contains(container.querySelector(".resize-handle")), "so do the edges").toBe(false);
    for (const part of [".el-assist__body", ".el-assist__actions", ".el-assist__thinking", ".el-assist__captions"]) {
      expect(scroll!.contains(container.querySelector(part)), part).toBe(true);
    }
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../styles/v2.css"), "utf8");
    const rule = (selector: string) => new RegExp(`^${selector.replace(/[.>*():]/g, "\\$&")} \\{([^}]*)\\}`, "m").exec(css)?.[1] ?? "";
    expect(rule(".el-assist__scroll")).toMatch(/overflow-y: auto/);
    expect(rule(".el-assist__scroll"), "it may shrink below its content").toMatch(/min-block-size: 0/);
    expect(rule(".el-assist__scroll > *"), "its other parts keep their size").toMatch(/flex-shrink: 0/);
    expect(rule(".el-assist__scroll > .el-assist__body"), "the answer gives way, down to its question and one line").toMatch(/flex: 1 1 auto; min-block-size: calc\(var\(--el-text-caption-line\) \+ var\(--el-space-8\) \+ var\(--el-text-title-s-line\) \+ var\(--el-space-4\) \+ var\(--el-border-hairline\)\)/);
    expect(rule(":lang(ur) .el-assist__scroll > .el-assist__body"), "the Urdu question's taller line").toMatch(/min-block-size: calc\(var\(--el-text-urdu-caption-line\) \+ var\(--el-space-8\) \+ var\(--el-text-title-s-line\) \+ var\(--el-space-4\) \+ var\(--el-border-hairline\)\)/);
    expect(rule(".el-assist__body > *"), "the question never shrinks away").toMatch(/flex-shrink: 0/);
  });

  it("tells the bar's More menu and the rewrites' More rewrites apart, each doing only its own thing", () => {
    render(<AssistCard state={play(FIXTURE_SESSION)} hint="outline" muted={false} actions={{ ...actions(), onResetPlace: vi.fn() }} />);
    const menuButton = screen.getByRole("button", { name: "More" });
    const rewrites = screen.getByRole("button", { name: "More rewrites" });
    expect(menuButton).not.toBe(rewrites);
    fireEvent.click(rewrites);
    expect(screen.queryByRole("menu", { name: "Live Assist" }), "More rewrites opens no menu").toBeNull();
    expect(screen.getByRole("button", { name: "Fewer rewrites" })).toBeInTheDocument();
    fireEvent.click(menuButton);
    const menu = screen.getByRole("menu", { name: "Live Assist" });
    expect(within(menu).getAllByRole("menuitem").map((m) => m.textContent), "the menu holds no rewrite").toEqual(["Reset position"]);
  });

  it("the in-call controls: help now and the rewrites in one row, the rest behind More; mode, hints, mute, hide", () => {
    const a = actions();
    render(<AssistCard state={play(FIXTURE_SESSION)} hint="outline" muted={false} actions={a} />);
    expect(screen.queryByRole("button", { name: "Professional" })).toBeNull();
    const more = screen.getByRole("button", { name: "More rewrites" });
    expect(more).toHaveAttribute("aria-expanded", "false");
    fireEvent.click(more);
    expect(screen.getByRole("button", { name: "Fewer rewrites" })).toHaveAttribute("aria-expanded", "true");
    for (const name of ["Help me now", "Regenerate", "Shorter", "Detailed", "Professional", "Humanize", "Explain in Urdu"]) fireEvent.click(screen.getByRole("button", { name }));
    expect(a.onSend.mock.calls.map((c) => c[0])).toEqual(["help_now", "regenerate", "shorter", "detailed", "formal", "humanize", "translate"]);
    // All of it inside the card's clickable area: no floating menu outside it.
    expect(screen.getByRole("button", { name: "Humanize" }).closest("[data-hit]")).toBe(screen.getByTestId("assist-card"));
    fireEvent.click(screen.getByRole("button", { name: "Mode: Balanced. Change to Fast" }));
    expect(a.onMode).toHaveBeenCalledWith("fast");
    fireEvent.click(screen.getByRole("button", { name: "Hints: Outline. Change to Full answer" }));
    expect(a.onHint).toHaveBeenCalledWith("full");
    fireEvent.click(screen.getByRole("button", { name: "Mute 60 s" }));
    fireEvent.click(screen.getByRole("button", { name: "Hide the card" }));
    expect(a.onMute).toHaveBeenCalled();
    expect(a.onHide).toHaveBeenCalled();
  });

  it("the style cycles through Humanize answers, and thinking is Less, Medium or More with each level's wait", () => {
    const a = actions();
    const view = render(<AssistCard state={play(FIXTURE_SESSION)} hint="full" muted={false} actions={a} />);
    fireEvent.click(screen.getByRole("button", { name: "Hints: Full answer. Change to Humanize answers" }));
    expect(a.onHint).toHaveBeenCalledWith("natural");
    view.rerender(<AssistCard state={play(FIXTURE_SESSION)} hint="natural" muted={false} actions={a} />);
    expect(screen.getByRole("button", { name: "Hints: Humanize answers. Change to Keywords" })).toHaveTextContent("Humanize answers");
    // The relay's estimates, before it has measured.
    const thinking = screen.getByRole("radiogroup", { name: "Thinking" });
    expect(within(thinking).getAllByRole("radio").map((r) => r.textContent)).toEqual(["Less ~0.8 s", "Medium ~1.5 s", "More ~10+ s"]);
    expect(within(thinking).getByRole("radio", { name: "Less ~0.8 s" })).toHaveAttribute("aria-checked", "true");
    fireEvent.click(within(thinking).getByRole("radio", { name: "More ~10+ s" }));
    expect(a.onThinking).toHaveBeenCalledWith("more");
    // The relay's measured medians, and the level it answers at.
    const waits = { less: 420, medium: 1260, more: 12_400, measured: true };
    // Past 10 s the card says "10+", never a long precise-looking number.
    const told = play([...FIXTURE_SESSION, { type: "thinking", level: "medium", model: "claude-haiku-5-5", first_words_ms: waits }]);
    view.rerender(<AssistCard state={told} hint="natural" muted={false} actions={a} />);
    const now = screen.getByRole("radiogroup", { name: "Thinking" });
    expect(within(now).getAllByRole("radio").map((r) => r.textContent)).toEqual(["Less ~0.4 s", "Medium ~1.3 s", "More ~10+ s"]);
    expect(within(now).getByRole("radio", { name: "Medium ~1.3 s" })).toHaveAttribute("aria-checked", "true");
  });

  it("a ready with thinking sets the level and waits; captions only has no rewrites and no thinking", () => {
    const ready = { ...FIXTURE_SESSION[0], thinking: { level: "more", model: "claude-sonnet-5-5", first_words_ms: { less: 800, medium: 1500, more: 3000, measured: false } } } as AssistMessage;
    expect(play([ready]).thinking).toEqual({ level: "more", waits: { less: 800, medium: 1500, more: 3000, measured: false } });
    expect(play([OLD_READY]).thinking).toEqual({ level: "less", waits: null });
    const captions = play([FIXTURE_SESSION[0], { type: "mode_changed", from: "balanced", to: "captions_only", reason: "budget" }]);
    render(<AssistCard state={captions} hint="outline" muted={false} actions={actions()} />);
    expect(screen.queryByRole("radiogroup", { name: "Thinking" })).toBeNull();
    expect(screen.queryByRole("button", { name: "More rewrites" })).toBeNull();
  });

  it("with a relay before 1.9.0-s (no ready.thinking): no Thinking, Detailed, Humanize or natural style, the old row", () => {
    const a = actions();
    const old = play([OLD_READY, ...FIXTURE_SESSION.slice(1)]);
    render(<AssistCard state={old} hint="natural" muted={false} actions={a} />);
    expect(screen.queryByRole("radiogroup", { name: "Thinking" })).toBeNull();
    expect(screen.queryByRole("button", { name: "More rewrites" })).toBeNull();
    for (const gone of ["Detailed", "Humanize"]) expect(screen.queryByRole("button", { name: gone })).toBeNull();
    for (const name of ["Regenerate", "Shorter", "Professional", "Explain in Urdu"]) fireEvent.click(screen.getByRole("button", { name }));
    expect(a.onSend.mock.calls.map((c) => c[0])).toEqual(["regenerate", "shorter", "formal", "translate"]);
    // The core sends such a relay `full` for the natural style: the card says so, and cycles without natural.
    fireEvent.click(screen.getByRole("button", { name: "Hints: Full answer. Change to Keywords" }));
    expect(a.onHint).toHaveBeenCalledWith("keywords");
  });

  it("the rewrites wait while the card's suggestion is still being written", () => {
    const streaming = play([FIXTURE_SESSION[0], FIXTURE_SESSION[1], FIXTURE_SESSION[2], FIXTURE_SESSION[3]]);
    const view = render(<AssistCard state={streaming} hint="outline" muted={false} actions={actions()} />);
    for (const name of ["Regenerate", "Shorter", "Detailed"]) expect(screen.getByRole("button", { name })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Help me now" })).toBeEnabled();
    view.rerender(<AssistCard state={play(FIXTURE_SESSION)} hint="outline" muted={false} actions={actions()} />);
    for (const name of ["Regenerate", "Shorter", "Detailed"]) expect(screen.getByRole("button", { name })).toBeEnabled();
  });

  it("client meetings remind of the consent line, with Copy", () => {
    const a = actions();
    render(<AssistCard state={play([READY])} hint="full" muted={false} actions={a} />);
    expect(screen.getByRole("note")).toHaveTextContent(CONSENT_LINE);
    fireEvent.click(within(screen.getByRole("note")).getByRole("button", { name: "Copy" }));
    expect(a.onCopyConsent).toHaveBeenCalled();
    fireEvent.click(within(screen.getByRole("note")).getByRole("button", { name: "OK" }));
    expect(screen.queryByRole("note")).toBeNull();
  });

  it("captions only: no suggestion controls, the reason said, captions go on", () => {
    const s = play([READY, { type: "mode_changed", from: "fast", to: "captions_only", reason: "budget" }, { type: "turn", turn_id: "t1", channel: "other", text: "Hello?", final: true }]);
    render(<AssistCard state={s} hint="full" muted={false} actions={actions()} />);
    expect(screen.queryByRole("button", { name: "Help me now" })).toBeNull();
    expect(screen.getByText(oldNameNow("This month's assist hours are used. Assist is paused; captions go on."))).toBeInTheDocument();
    expect(screen.getByRole("list", { name: "Captions" })).toHaveTextContent("Hello?");
  });
});

describe("the assist window", () => {
  // Says the card before v2 (ca_card_v2 off): it stays as set in the flag runs (src/test/caFlags.ts).
  keepsFlagsAsSet(["ca_card_v2"]);
  beforeEach(() => {
    resetTauriMock();
    respond("assist_state", null);
    respond("set_hit_regions", null);
  });

  it("draws nothing without live_assist; with it, the card shows in classic too (no ui_v2 flag)", async () => {
    respond("ui_flags", { ui_flags: { "ui_v2.live": true } });
    const first = render(<AssistApp />);
    await act(flushAsync);
    await act(() => emitEvent("assist:message", READY));
    await act(() => emitEvent("assist:message", start("s1")));
    expect(screen.queryByTestId("assist-card")).toBeNull();
    first.unmount();
    // Classic: live_assist on, no new-design flag at all.
    respond("ui_flags", { ui_flags: { live_assist: true }, ui_classic: true });
    render(<AssistApp />);
    await act(flushAsync);
    for (const m of [READY, start("s1"), token("s1", "Confirm the March date.")]) await act(() => emitEvent("assist:message", m));
    expect(await screen.findByText("Confirm the March date.")).toBeInTheDocument();
  });

  it("follows the core's messages and sends the person's actions", async () => {
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    respond("assist_send", null);
    render(<AssistApp />);
    await act(flushAsync);
    for (const m of [READY, start("s1"), token("s1", "Confirm the March date.")]) await act(() => emitEvent("assist:message", m));
    expect(await screen.findByText("Confirm the March date.")).toBeInTheDocument();
    await act(() => emitEvent("assist:message", { type: "suggestion_end", suggestion_id: "s1", status: "superseded" }));
    expect(screen.queryByText("Confirm the March date.")).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Help me now" }));
    await act(flushAsync);
    expect(callsOf("assist_send")).toEqual([{ kind: "help_now" }]);
  });

  it("a window opened mid-session starts from the core's snapshot", async () => {
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    respond("assist_state", { messages: [READY, start("s1"), token("s1", "Ask for the LC copy.")], hint_level: "keywords", paused: false, muted_until: null });
    render(<AssistApp />);
    await act(flushAsync);
    expect(await screen.findByText("Ask for the LC copy.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /^Hints: Keywords/ })).toBeInTheDocument();
  });

  it("a press anywhere on the card's bar but its buttons drags the card (the core's drag, as the pill's)", async () => {
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    respond("assist_state", { messages: [READY, start("s1"), token("s1", "Ask for the LC copy.")], hint_level: "keywords", paused: false, muted_until: null });
    respond("overlay_drag", null);
    const { container } = render(<AssistApp />);
    await act(flushAsync);
    await screen.findByText("Ask for the LC copy.");
    const bar = container.querySelector<HTMLElement>(".el-assist__bar")!;
    expect(bar.hasAttribute("data-tauri-drag-region"), "never the webview's own drag: it does nothing on a Mac, and a double click zoomed").toBe(false);
    expect(callsOf("overlay_drag")).toHaveLength(0);
    fireEvent.pointerDown(bar, { button: 0 });
    await act(flushAsync);
    expect(callsOf("overlay_drag")).toHaveLength(1);
    // Its empty middle (the budget's room) drags too; its buttons stay buttons, a right press is not a drag.
    fireEvent.pointerDown(bar.querySelector(".el-assist__budget")!, { button: 0 });
    fireEvent.pointerDown(within(bar).getByRole("button", { name: "Hide the card" }), { button: 0 });
    fireEvent.pointerDown(bar, { button: 2 });
    await act(flushAsync);
    expect(callsOf("overlay_drag")).toHaveLength(2);
  });

  it("comes on within a second of Live Assist turning on, with nothing heard and the relay not ready yet: it says so, and Help me now works", async () => {
    // Owner report: "Live Assist is on for this call" for about five minutes with no card (it waited for the relay's
    // ready), the other side not heard at all. Never a silent wait: the core's `started` puts the card on at once.
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    respond("assist_send", null);
    render(<AssistApp />);
    await act(flushAsync);
    expect(screen.queryByTestId("assist-card")).toBeNull();
    const turnedOn = performance.now();
    await act(() => emitEvent("assist:message", STARTED));
    const card = screen.getByTestId("assist-card");
    expect(performance.now() - turnedOn, "on screen within a second").toBeLessThan(1000);
    expect(within(card).getByText("Listening…")).toBeInTheDocument();
    expect(within(card).getByText(oldNameNow("Connecting to Live Assist…"))).toBeInTheDocument();
    expect(within(card).queryByRole("list", { name: "Captions" }), "no transcript yet").toBeNull();
    fireEvent.click(within(card).getByRole("button", { name: "Help me now" }));
    await act(flushAsync);
    expect(callsOf("assist_send")).toEqual([{ kind: "help_now" }]);
    // One waits for the connection: the card says so, and another press queues nothing more.
    expect(within(card).getByText("Will ask once connected")).toBeInTheDocument();
    expect(within(card).getByRole("button", { name: "Help me now" })).toBeDisabled();
    fireEvent.click(within(card).getByRole("button", { name: "Help me now" }));
    await act(flushAsync);
    expect(callsOf("assist_send")).toHaveLength(1);
    // The relay is ready: it listens; once the call says something, the captions say what it heard.
    await act(() => emitEvent("assist:message", READY));
    expect(within(card).getByText("Listening…")).toBeInTheDocument();
    expect(within(card).queryByText(oldNameNow("Connecting to Live Assist…"))).toBeNull();
    expect(within(card).queryByText("Will ask once connected")).toBeNull();
    fireEvent.click(within(card).getByRole("button", { name: "Help me now" }));
    await act(flushAsync);
    expect(callsOf("assist_send"), "ready: every press goes").toHaveLength(2);
    await act(() => emitEvent("assist:message", { type: "turn", turn_id: "o-1", channel: "other", text: "Hello?", final: true }));
    expect(within(card).queryByText("Listening…")).toBeNull();
    expect(within(card).getByText("Suggestions appear here when they ask you something.")).toBeInTheDocument();
  });

  it("a Help me now waiting for one session never carries over to the next", async () => {
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    respond("assist_send", null);
    render(<AssistApp />);
    await act(flushAsync);
    await act(() => emitEvent("assist:message", STARTED));
    fireEvent.click(screen.getByRole("button", { name: "Help me now" }));
    await act(flushAsync);
    expect(screen.getByText("Will ask once connected")).toBeInTheDocument();
    await act(() => emitEvent("assist:message", { type: "ended", reason: "closed", message: null }));
    await act(() => emitEvent("assist:message", { ...STARTED, session_id: "as-2" } as unknown as AssistMessage));
    expect(screen.queryByText("Will ask once connected")).toBeNull();
    expect(screen.getByRole("button", { name: "Help me now" })).toBeEnabled();
  });

  it("says the mode the server chose from the start: Free's Fast, or Captions only when the month's time is used", async () => {
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    render(<AssistApp />);
    await act(flushAsync);
    await act(() => emitEvent("assist:message", { ...STARTED, mode: "fast", allowed_modes: ["fast"] } as unknown as AssistMessage));
    expect(screen.getByRole("button", { name: "Mode: Fast" })).toBeDisabled();
    await act(() => emitEvent("assist:message", { type: "ended", reason: "closed", message: null }));
    await act(() => emitEvent("assist:message", { ...STARTED, session_id: "as-3", mode: "captions_only", allowed_modes: [] } as unknown as AssistMessage));
    expect(screen.getByRole("button", { name: "Mode: Captions only" })).toBeDisabled();
    expect(screen.queryByRole("button", { name: "Help me now" }), "no suggestions in Captions only").toBeNull();
  });

  it("a window opened before the relay is ready reads the started session back, and the next call's session shows after one ended", async () => {
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    respond("assist_state", { messages: [STARTED, { type: "budget", seconds_left: 3600, seconds_total: 7200 }], hint_level: "outline", paused: false, muted_until: null });
    render(<AssistApp />);
    await act(flushAsync);
    expect(await screen.findByText("Listening…")).toBeInTheDocument();
    await act(() => emitEvent("assist:message", { type: "ended", reason: "closed", message: null }));
    expect(screen.queryByTestId("assist-card")).toBeNull();
    await act(() => emitEvent("assist:message", { ...STARTED, session_id: "as-2" }));
    expect(screen.getByTestId("assist-card")).toBeInTheDocument();
    expect(screen.getByText("Listening…")).toBeInTheDocument();
  });

  it("asked for again (the pill's or the captions' Live Assist button), a minimised card opens up", async () => {
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    respond("assist_state", { messages: [READY, start("s1"), token("s1", "Ask for the LC copy.")], hint_level: "keywords", paused: false, muted_until: null });
    render(<AssistApp />);
    await act(flushAsync);
    await screen.findByText("Ask for the LC copy.");
    fireEvent.click(screen.getByRole("button", { name: "Minimize the card" }));
    expect(screen.queryByText("Ask for the LC copy.")).toBeNull();
    await act(async () => emitEvent("assist:visibility", true));
    await act(async () => emitEvent("assist:reveal", true));
    expect(screen.getByText("Ask for the LC copy.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Minimize the card" })).toBeInTheDocument();
  });

  it("its × takes the card off the screen at once, and the core showing it again brings it back", async () => {
    // Owner report: the × did nothing (the window only went after the lifecycle's 30 s grace).
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    respond("assist_state", { messages: [READY, start("s1"), token("s1", "Ask for the LC copy.")], hint_level: "keywords", paused: false, muted_until: null });
    respond("assist_card_hide", null);
    render(<AssistApp />);
    await act(flushAsync);
    await screen.findByText("Ask for the LC copy.");
    fireEvent.click(screen.getByRole("button", { name: "Hide the card" }));
    await act(flushAsync);
    expect(callsOf("assist_card_hide")).toHaveLength(1);
    expect(screen.queryByTestId("assist-card"), "gone at once").toBeNull();
    await act(async () => emitEvent("assist:visibility", true));
    expect(screen.getByTestId("assist-card")).toBeInTheDocument();
    await act(async () => emitEvent("assist:visibility", false));
    expect(screen.queryByTestId("assist-card"), "the core hid it").toBeNull();
  });

  it("Reset position in its menu puts the card back in its own place and size, as the captions' does", async () => {
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    respond("assist_state", { messages: [READY, start("s1"), token("s1", "Ask for the LC copy.")], hint_level: "keywords", paused: false, muted_until: null });
    respond("overlay_reset_place", null);
    respond("overlay_drag", null);
    render(<AssistApp />);
    await act(flushAsync);
    await screen.findByText("Ask for the LC copy.");
    const more = screen.getByRole("button", { name: "More" });
    expect(more).toHaveAttribute("aria-expanded", "false");
    fireEvent.pointerDown(more, { button: 0 });
    fireEvent.click(more);
    expect(more).toHaveAttribute("aria-expanded", "true");
    const menu = screen.getByRole("menu", { name: oldNameNow("Live Assist") });
    expect(menu.closest("[data-hit]"), "inside what takes clicks").not.toBeNull();
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Reset position" }));
    await act(flushAsync);
    expect(callsOf("overlay_reset_place")).toHaveLength(1);
    expect(screen.queryByRole("menu", { name: oldNameNow("Live Assist") }), "the menu closes").toBeNull();
    expect(callsOf("overlay_drag"), "a press on More is not a drag").toHaveLength(0);
  });

  it("minimises to its bar and back, and resizes from its edges while whole", async () => {
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    respond("assist_state", { messages: [READY, start("s1"), token("s1", "Ask for the LC copy.")], hint_level: "keywords", paused: false, muted_until: null });
    respond("overlay_resize", null);
    const { container } = render(<AssistApp />);
    await act(flushAsync);
    await screen.findByText("Ask for the LC copy.");
    const handles = container.querySelectorAll<HTMLElement>(".el-assist .resize-handle[data-hit]");
    expect(handles).toHaveLength(8);
    for (const edge of EDGES) {
      fireEvent.pointerDown(container.querySelector(`.resize-handle[data-edge='${edge}']`)!, { button: 0 });
      fireEvent.pointerUp(window);
    }
    await act(flushAsync);
    expect(callsOf("overlay_resize"), "the core follows the pointer from that edge").toEqual(EDGES.map((edge) => ({ edge })));
    const minimise = screen.getByRole("button", { name: "Minimize the card" });
    expect(minimise).toHaveAttribute("aria-expanded", "true");
    fireEvent.click(minimise);
    expect(screen.queryByText("Ask for the LC copy."), "only its bar").toBeNull();
    expect(screen.getByTestId("assist-card")).toHaveClass("el-assist--minimised");
    expect(container.querySelectorAll(".resize-handle"), "a bar is not resized").toHaveLength(0);
    const whole = screen.getByRole("button", { name: "Show the whole card" });
    expect(whole).toHaveAttribute("aria-expanded", "false");
    expect(screen.getByRole("button", { name: "Hide the card" }), "the × still there").toBeInTheDocument();
    fireEvent.click(whole);
    expect(screen.getByText("Ask for the LC copy.")).toBeInTheDocument();
  });
});

describe("contract 1.9.0-n on the card", () => {
  const err = (code: string, retry: boolean, suggestion_id: string | null = null): AssistMessage =>
    ({ type: "error", code, message: "relay text", retry, suggestion_id, in_reply_to: null, fatal: false });

  it("reads the new mode from `to`", () => {
    const s = play([READY, { type: "mode_changed", from: "balanced", to: "fast", reason: "budget" }]);
    expect(s.mode).toBe("fast");
    expect(s.modeChange).toEqual({ mode: "fast", reason: "budget" });
    expect(modeNote(s.modeChange!.mode, s.modeChange!.reason)).toBe(oldNameNow("Switched to Fast to stay within your assist hours."));
  });

  it("a skip naming a suggestion ends it, without words", () => {
    const s = play([READY, start("s1"), { type: "skip", suggestion_id: "s1", turn_id: "t1" }]);
    expect(s.suggestions[0]).toMatchObject({ status: "skipped", text: "" });
    expect(shown(s)).toBeNull();
    expect(s.skipped).toBe(true);
    expect(play([token("s1", "late")], s).suggestions[0].text).toBe("");
  });

  it("ready with resumed: true clears a card still streaming; a finished one stays", () => {
    const streaming = play([READY, start("s1"), token("s1", "Half an ans")]);
    const resumed = play([{ ...READY, resumed: true } as AssistMessage], streaming);
    expect(shown(resumed)).toBeNull();
    expect(resumed.suggestions[0]).toMatchObject({ text: "", status: "cancelled" });
    const done = play([READY, start("s1"), token("s1", "Whole."), { type: "suggestion_end", suggestion_id: "s1", status: "done" }, { ...READY, resumed: true } as AssistMessage]);
    expect(shown(done)!.text).toBe("Whole.");
  });

  it("budget_exhausted: off for this call when it won't retry, try again in a moment when it will", () => {
    expect(errorText(play([READY, err("budget_exhausted", false)]).error!)).toBe("Suggestions are off for this call.");
    expect(errorText(play([READY, err("budget_exhausted", true)]).error!)).toBe("Try again in a moment.");
  });

  it("every code gets a plain sentence; bad_message says nothing; never the code itself", () => {
    for (const code of ["provider_unavailable", "provider_timeout", "model_declined", "nothing_to_rewrite", "documents_too_large", "rate_limited"]) {
      const words = errorWords(code, true, "relay text")!;
      expect(words).not.toContain(code);
      expect(words).not.toBe("relay text");
    }
    expect(errorWords("provider_not_configured", false, "Groq key missing")).toBe(oldNameNow("Live Assist isn't set up on this server yet."));
    expect(errorWords("something_new", true, "raw relay text")).toBe(oldNameNow("Something went wrong with Live Assist."));
    expect(play([READY, err("bad_message", false)]).error).toBeNull();
  });

  it("a stream that can't reach Live Assist says why on the card, in the app's words", () => {
    expect(errorWords("captions_budget", false, "Monthly limit reached")).toBe(oldNameNow("This month's live captions time is used up, so Live Assist can't hear the call."));
    expect(errorWords("captions_off", false, "server words")).toBe(oldNameNow("Live captions are off on this server, so Live Assist can't hear the call."));
    expect(errorWords("captions_unavailable", false, "provider words")).toBe(oldNameNow("Live Assist can't hear the call right now. Your recording is safe."));
    expect(errorText(play([READY, err("captions_off", false)]).error!)).toBe(oldNameNow("Live captions are off on this server, so Live Assist can't hear the call."));
  });

  it("the stream live again takes the can't-hear line off the card, and nothing else", () => {
    const hearing: AssistMessage = { type: "hearing" };
    for (const code of ["captions_budget", "captions_off", "captions_unavailable"]) {
      expect(play([READY, err(code, false), hearing]).error, code).toBeNull();
    }
    expect(play([READY, err("rate_limited", true), hearing]).error?.code).toBe("rate_limited");
    expect(play([READY, hearing]).error).toBeNull();
  });

  it("a busy speech engine at the start says Starting… on the card until the call is heard, never a failure (CA-A9)", () => {
    const starting: AssistMessage = { type: "stream_starting" };
    const hearing: AssistMessage = { type: "hearing" };
    const busy = play([READY, starting]);
    expect(busy.starting).toBe(true);
    expect(busy.error).toBeNull();
    expect(play([READY, starting, hearing]).starting).toBe(false);
    expect(play([READY, starting, { type: "turn", turn_id: "o-1", channel: "other", text: "Hello?", final: true }]).starting).toBe(false);
    expect(play([READY, starting, { type: "ended" }]).starting).toBe(false);
    expect(play([READY, starting, err("rate_limited", true)]).starting, "another error: it still starts").toBe(true);
    // Only after its minute of tries: the calm line, no longer that it starts.
    const gaveUp = play([READY, starting, err("captions_unavailable", false)]);
    expect(gaveUp.starting).toBe(false);
    expect(errorText(gaveUp.error!)).toBe(oldNameNow("Live Assist can't hear the call right now. Your recording is safe."));
    const actions = { onSend: vi.fn(), onMode: vi.fn(), onHint: vi.fn(), onThinking: vi.fn(), onMute: vi.fn(), onHide: vi.fn(), onCopyConsent: vi.fn(), onStartOffer: vi.fn(), onDismissOffer: vi.fn(), onEndAndStart: vi.fn(), onKeepRunning: vi.fn() };
    const { rerender } = render(<AssistCard state={busy} hint="outline" muted={false} actions={actions} />);
    const card = screen.getByTestId("assist-card");
    expect(within(card).getByText("Starting…").closest("[role=status]")).not.toBeNull();
    expect(within(card).queryByText("Listening…")).toBeNull();
    expect(card.textContent).not.toMatch(/fail|didn't start/i);
    rerender(<AssistCard state={play([hearing], busy)} hint="outline" muted={false} actions={actions} />);
    expect(within(card).getByText("Listening…")).toBeInTheDocument();
    expect(within(card).queryByText("Starting…")).toBeNull();
  });

  it("Starting… stays when the stream is busy as the session starts, and comes before any session or after one ended (CA-A9)", () => {
    const starting: AssistMessage = { type: "stream_starting" };
    const budget: AssistMessage = { type: "budget", seconds_left: 300, seconds_total: 900 };
    // The core sends the card's started first, then what the stream says as it is wanted: it stays.
    expect(play([STARTED, starting, budget]).starting).toBe(true);
    // The other way round `started` would set the card afresh: why the core never sends it so.
    expect(play([starting, STARTED]).starting).toBe(false);
    // The server's busy minute before any session: a card that says it is starting.
    const before = play([starting]);
    expect(before.sessionId).toBeNull();
    expect(before.starting && !before.ended).toBe(true);
    // After a session ended, a new start's busy minute: a fresh card, starting, not ended.
    const after = play([STARTED, READY, { type: "ended" }, starting]);
    expect(after.ended).toBe(false);
    expect(after.starting).toBe(true);
    expect(after.sessionId).toBeNull();
    // Then its session's card.
    expect(play([STARTED, READY, { type: "ended" }, starting, { ...STARTED, session_id: "as-2" } as AssistMessage]).sessionId).toBe("as-2");
  });

  it("a start the server holds back before any session: the card says Starting…, with nothing to help with or change yet (CA-A9)", () => {
    const actions = { onSend: vi.fn(), onMode: vi.fn(), onHint: vi.fn(), onThinking: vi.fn(), onMute: vi.fn(), onHide: vi.fn(), onCopyConsent: vi.fn(), onStartOffer: vi.fn(), onDismissOffer: vi.fn(), onEndAndStart: vi.fn(), onKeepRunning: vi.fn(), onStopStart: vi.fn() };
    render(<AssistCard state={play([{ type: "stream_starting" }])} hint="outline" muted={false} actions={actions} />);
    const card = screen.getByTestId("assist-card");
    expect(within(card).getByText("Starting…").closest("[role=status]")).not.toBeNull();
    // No session yet: Help me now and the modes would only say Live Assist isn't running. One way out: Stop ends the
    // start (the menus' word, the old name without ca_names); no × beside it.
    expect(within(card).getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent)).toEqual(["Stop Live Assist"]);
    fireEvent.click(within(card).getByRole("button", { name: "Stop Live Assist" }));
    expect(actions.onStopStart).toHaveBeenCalledOnce();
    expect(actions.onHide).not.toHaveBeenCalled();
    expect(card.textContent).not.toMatch(/fail|didn't start/i);
    cleanup();
    // A window that can't stop a start still has ×.
    const { onStopStart: _, ...withoutStop } = actions;
    render(<AssistCard state={play([{ type: "stream_starting" }])} hint="outline" muted={false} actions={withoutStop} />);
    expect(within(screen.getByTestId("assist-card")).getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent)).toEqual(["Hide the card"]);
  });

  it("before a session × sits in the first row when the bar has nothing else to say: no empty band above a banner", () => {
    const a = { onSend: vi.fn(), onMode: vi.fn(), onHint: vi.fn(), onThinking: vi.fn(), onMute: vi.fn(), onHide: vi.fn(), onCopyConsent: vi.fn(), onStartOffer: vi.fn(), onDismissOffer: vi.fn(), onEndAndStart: vi.fn(), onKeepRunning: vi.fn() };
    const active = play([
      { type: "session_active", session_id: "as-0", practice: true, text: "A practice is already running for you on this computer.", action: "End it and start this one" },
    ]);
    const view = render(<AssistCard state={{ ...active, pendingStart: { prepId: null, clientRef: null } }} hint="outline" muted={false} actions={a} />);
    const shown = screen.getByTestId("assist-card");
    expect(shown.querySelector(".el-assist__bar")).toBeNull();
    const banner = within(shown).getByRole("alert");
    expect(within(banner).getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent)).toEqual(["End it and start this one", "Keep running", "Hide the card"]);
    fireEvent.click(within(banner).getByRole("button", { name: "Hide the card" }));
    expect(a.onHide).toHaveBeenCalledOnce();
    // An offer with the privacy badge keeps its bar: × stays there.
    const offerMessage = { type: "offer", prep_id: "p1", title: "Mehran Foods call", client_ref: "rec-1" } as AssistMessage;
    view.rerender(<AssistCard state={play([offerMessage])} hint="outline" muted={false} actions={a} badge={<span>badge</span>} offerBadge />);
    const offer = screen.getByTestId("assist-card");
    expect(within(offer.querySelector<HTMLElement>(".el-assist__bar")!).getByRole("button", { name: "Hide the card" })).toBeInTheDocument();
    // Without it, × is at the end of the offer's question, and that row drags the card.
    view.rerender(<AssistCard state={play([offerMessage])} hint="outline" muted={false} actions={a} />);
    const plain = screen.getByTestId("assist-card");
    expect(plain.querySelector(".el-assist__bar")).toBeNull();
    const lead = plain.querySelector<HTMLElement>(".el-assist__lead")!;
    expect(lead.querySelector(".el-assist__first")).not.toBeNull();
    expect(within(lead).getByRole("button", { name: "Hide the card" })).toBeInTheDocument();
    // An error alone: × at the end of its line.
    view.rerender(<AssistCard state={play([{ type: "error", code: "provider_not_configured", message: "x", retry: false, suggestion_id: null, in_reply_to: null, fatal: true }])} hint="outline" muted={false} actions={a} />);
    const failed = screen.getByTestId("assist-card");
    expect(failed.querySelector(".el-assist__bar")).toBeNull();
    expect(within(failed.querySelector<HTMLElement>(".el-assist__lead")!).getByRole("button", { name: "Hide the card" })).toBeInTheDocument();
  });

  it("another session's question comes after a card that said Starting… or ended, and it no longer starts", () => {
    const starting: AssistMessage = { type: "stream_starting" };
    const ended: AssistMessage = { type: "ended", reason: "closed" } as AssistMessage;
    const active: AssistMessage = { type: "session_active", session_id: "as-0", practice: false, text: "Another Live Assist session is running.", action: "End it and start this one" };
    const refused: AssistMessage = { type: "error", code: "session_active", message: "x", retry: false, suggestion_id: null, in_reply_to: null, fatal: false };
    for (const before of [[starting], [starting, ended], [STARTED, READY, ended]]) {
      for (const question of [active, refused]) {
        const s = play([...before, question]);
        expect(s.sessionActive, JSON.stringify(before)).not.toBeNull();
        expect(s.ended, JSON.stringify(before)).toBe(false);
        expect(s.starting, JSON.stringify(before)).toBe(false);
      }
    }
  });

  it("the core's offer asks for the prepared meeting, with the caller when known", () => {
    const offer: AssistMessage = { type: "offer", prep_id: "pr1", title: "Interview at Kestrel Foods", client_ref: "rec-7", caller: "Ayesha Siddiqui" };
    const s = play([offer]);
    expect(s.offer).toEqual({ prepId: "pr1", title: "Interview at Kestrel Foods", clientRef: "rec-7", caller: "Ayesha Siddiqui" });
    expect(offerQuestion(s.offer!)).toBe(oldNameNow("Start Live Assist for Interview at Kestrel Foods with Ayesha Siddiqui?"));
    expect(offerQuestion({ title: "March order", caller: null })).toBe(oldNameNow("Start Live Assist for March order?"));
  });

  it("session_active is recognised from an error message or a rejection", () => {
    // Without the core's own words the state keeps none; the app's are found when the card is drawn.
    const plain = play([READY, err("session_active", false)]).sessionActive!;
    expect(plain).toEqual({ session_id: null, practice: false, text: null, action: null });
    expect(sessionActiveWords(plain)).toEqual({ text: oldNameNow("Another Live Assist session is running."), action: "End it and start this one" });
    const fromCore = play([{ type: "session_active", session_id: "as-0", practice: true, text: "Your practice session is still running.", action: "End practice and start" }]);
    expect(fromCore.sessionActive).toEqual({ session_id: "as-0", practice: true, text: "Your practice session is still running.", action: "End practice and start" });
    expect(sessionActiveWords(fromCore.sessionActive!)).toEqual({ text: "Your practice session is still running.", action: "End practice and start" });
    // The core's words are English: an Urdu window says the app's own (the catalogue gives them their Urdu).
    expect(sessionActiveWords(fromCore.sessionActive!, "ur")).toEqual({ text: "A practice session is running.", action: "End it and start this one" });
    expect(isSessionActive({ code: "session_active", message: "x" })).toBe(true);
    expect(isSessionActive("Another session: session_active")).toBe(true);
    expect(isSessionActive({ code: "budget_exhausted" })).toBe(false);
  });
});

describe("session_active only after a start from the card", () => {
  it("a session_active error without a start from the card asks nothing", () => {
    const a = { onSend: vi.fn(), onMode: vi.fn(), onHint: vi.fn(), onThinking: vi.fn(), onMute: vi.fn(), onHide: vi.fn(), onCopyConsent: vi.fn(), onStartOffer: vi.fn(), onDismissOffer: vi.fn(), onEndAndStart: vi.fn(), onKeepRunning: vi.fn() };
    const err: AssistMessage = { type: "error", code: "session_active", message: "x", retry: false, suggestion_id: null, in_reply_to: null, fatal: false };
    const { container } = render(<AssistCard state={play([err])} hint="full" muted={false} actions={a} />);
    expect(container).toBeEmptyDOMElement();
    render(<AssistCard state={{ ...play([err]), pendingStart: { prepId: "pr1", clientRef: "rec-7" } }} hint="full" muted={false} actions={a} />);
    expect(screen.getByRole("button", { name: "End it and start this one" })).toBeInTheDocument();
  });
});

describe("the offer and session_active in the assist window", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("assist_state", null);
    respond("set_hit_regions", null);
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
  });
  const offer: AssistMessage = { type: "offer", prep_id: "pr1", title: "Interview at Kestrel Foods", client_ref: "rec-7", caller: "Ayesha Siddiqui" };

  it("Start passes the prep and the call's client_ref to assist_start; Not now closes it", async () => {
    respond("assist_start", { session_id: "as-1", auto_saved: true, mode: "balanced", allowed_modes: ["balanced"], seconds_left: 3600, practice: false });
    render(<AssistApp />);
    await act(flushAsync);
    await act(() => emitEvent("assist:message", offer));
    expect(await screen.findByText(oldNameNow("Start Live Assist for Interview at Kestrel Foods with Ayesha Siddiqui?"))).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Start" }));
    await act(flushAsync);
    expect(callsOf("assist_start")).toEqual([{ prepId: "pr1", mode: null, practice: false, clientRef: "rec-7" }]);
    await act(() => emitEvent("assist:message", { ...offer, prep_id: "pr2" }));
    fireEvent.click(screen.getByRole("button", { name: "Not now" }));
    expect(screen.queryByText(/Start Live Assist for/)).toBeNull();
  });

  it("409 session_active: the core's words and button; it ends the running session and starts this one in one step", async () => {
    respondWith("assist_start", () => {
      throw { code: "session_active", session_id: "as-0", practice: false, text: "Another Live Assist session is running.", action: "End it and start this one" };
    });
    respond("assist_start_replacing", { session_id: "as-2", auto_saved: true, mode: "balanced", allowed_modes: ["balanced"], seconds_left: 3600, practice: false });
    render(<AssistApp />);
    await act(flushAsync);
    await act(() => emitEvent("assist:message", offer));
    fireEvent.click(await screen.findByRole("button", { name: "Start" }));
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("Another Live Assist session is running.");
    fireEvent.click(screen.getByRole("button", { name: "End it and start this one" }));
    await act(flushAsync);
    expect(callsOf("assist_start")).toEqual([{ prepId: "pr1", mode: null, practice: false, clientRef: "rec-7" }]);
    expect(callsOf("assist_start_replacing")).toEqual([{ sessionId: "as-0", prepId: "pr1", mode: null, practice: false, clientRef: "rec-7" }]);
  });
});

describe("session_active for a start made elsewhere (the pill, the Live page)", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("assist_state", null);
    respond("set_hit_regions", null);
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
  });

  it("the core's refusal says what to start again: the card offers it and starts that one", async () => {
    // A Practice left running refused the pill's Assist now: the card said nothing it could act on.
    respond("assist_start_replacing", { session_id: "as-2", auto_saved: false, mode: "fast", allowed_modes: ["fast"], seconds_left: 3600, practice: false });
    render(<AssistApp />);
    await act(flushAsync);
    await act(() => emitEvent("assist:message", { type: "session_active", session_id: "as-0", practice: true, text: "A Live Assist practice is already running for you on this computer.", action: "End it and start this one",
      again: { prep_id: null, client_ref: "rec-9", mode: "fast", practice: false } }));
    expect(screen.getByRole("alert")).toHaveTextContent("A Live Assist practice is already running for you on this computer.");
    fireEvent.click(screen.getByRole("button", { name: "End it and start this one" }));
    await act(flushAsync);
    expect(callsOf("assist_start_replacing")).toEqual([{ sessionId: "as-0", prepId: null, mode: "fast", practice: false, clientRef: "rec-9" }]);
  });

  it("the card that said Starting… stays for the question, even after one ended", async () => {
    render(<AssistApp />);
    await act(flushAsync);
    await act(() => emitEvent("assist:message", { type: "stream_starting" }));
    expect(screen.getByText("Starting…")).toBeInTheDocument();
    await act(() => emitEvent("assist:message", { type: "ended", reason: "closed" }));
    await act(() => emitEvent("assist:message", { type: "session_active", session_id: "as-0", practice: false, text: "Another Live Assist session is running.", action: "End it and start this one",
      again: { prep_id: null, client_ref: "rec-9", mode: null, practice: false } }));
    expect(screen.getByRole("button", { name: "End it and start this one" })).toBeInTheDocument();
    expect(screen.queryByText("Starting…")).toBeNull();
  });

  it("the Starting… card's Stop ends the start as the pill's End does, and the card goes with it", async () => {
    respond("assist_end", null);
    render(<AssistApp />);
    await act(flushAsync);
    await act(() => emitEvent("assist:message", { type: "stream_starting" }));
    fireEvent.click(screen.getByRole("button", { name: oldNameNow("Stop Live Assist") }));
    await act(flushAsync);
    expect(callsOf("assist_end")).toHaveLength(1);
    // The core says it is over (StartingCard::hide): nothing is left on the card.
    await act(() => emitEvent("assist:message", { type: "ended", reason: "closed" }));
    expect(screen.queryByTestId("assist-card")).toBeNull();
  });
});

describe("what the card starts again, and its × on a practice", () => {
  const refused = (prep: string): AssistMessage => ({ type: "session_active", session_id: "as-0", practice: true, text: "x", action: "y",
    again: { prep_id: prep, client_ref: null, mode: "fast", practice: false } });

  it("the latest refused start is the one started again; a failure forgets it", () => {
    const first = reduce(EMPTY_CARD, { type: "starting", prepId: "old", clientRef: null });
    expect(reduce(first, refused("new")).pendingStart).toEqual({ prepId: "new", clientRef: null, mode: "fast", practice: false });
    const kept = reduce(first, { type: "session_active", session_id: "as-0", practice: true, text: "x", action: "y" });
    expect(kept.pendingStart?.prepId).toBe("old", "no again: the card's own start");
    expect(reduce(first, { type: "local_error", text: "Offline" }).pendingStart).toBeNull();
  });

  it("closing a practice's card ends it, and says so; a call's card only hides", () => {
    const a = { onSend: vi.fn(), onMode: vi.fn(), onHint: vi.fn(), onThinking: vi.fn(), onMute: vi.fn(), onHide: vi.fn(), onCopyConsent: vi.fn(), onStartOffer: vi.fn(), onDismissOffer: vi.fn(), onEndAndStart: vi.fn(), onKeepRunning: vi.fn() };
    const { unmount } = render(<AssistCard state={play([{ ...READY, practice: true }])} hint="full" muted={false} actions={a} />);
    fireEvent.click(screen.getByRole("button", { name: "End practice" }));
    expect(a.onHide).toHaveBeenCalledTimes(1);
    unmount();
    render(<AssistCard state={play([READY])} hint="full" muted={false} actions={a} />);
    expect(screen.getByRole("button", { name: "Hide the card" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "End practice" })).toBeNull();
  });
});

describe("a replacement hands over the card (both apps)", () => {
  const base = play([READY, start("s1"), token("s1", "Offer the 40% advance."), { type: "suggestion_end", suggestion_id: "s1", status: "done" }]);

  it("the replaced suggestion stays until the replacement's first token", () => {
    const waiting = play([start("s2", { kind: "upgrade", replaces: "s1" })], base);
    expect(shown(waiting)!.id).toBe("s1");
    expect(shown(waiting)!.text).toBe("Offer the 40% advance.");
    const handed = play([token("s2", "Offer 40% in advance, the rest against the bill of lading.")], waiting);
    expect(shown(handed)!.id).toBe("s2");
  });

  it("or until its own superseded end, whichever comes first, and the card is never blank", () => {
    const streaming = play([READY, start("s1"), token("s1", "Draft")]);
    const waiting = play([start("s2", { replaces: "s1" })], streaming);
    expect(shown(waiting)!.text).toBe("Draft");
    const ended = play([{ type: "suggestion_end", suggestion_id: "s1", status: "superseded" }], waiting);
    expect(shown(ended)!.id).toBe("s2");
    expect(shown(ended)!.status).toBe("streaming");
    render(<AssistCard state={ended} hint="full" muted={false} actions={{ onSend: vi.fn(), onMode: vi.fn(), onHint: vi.fn(), onThinking: vi.fn(), onMute: vi.fn(), onHide: vi.fn(), onCopyConsent: vi.fn(), onStartOffer: vi.fn(), onDismissOffer: vi.fn(), onEndAndStart: vi.fn(), onKeepRunning: vi.fn() }} />);
    expect(screen.getByText("Writing a suggestion")).toBeInTheDocument();
  });

  it("a new question's suggestion (replaces: null) takes the card at once; resumed clears it", () => {
    const next = play([start("s3", { turn_id: "t2" })], base);
    expect(shown(next)!.id).toBe("s3");
    expect(shown(play([{ ...READY, resumed: true } as AssistMessage], next))).toBeNull();
  });
});

describe("the shown report", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("assist_state", null);
    respond("set_hit_regions", null);
    respond("assist_shown", null);
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
  });

  it("reports a suggestion once, when its first text is drawn, with the time since its start", async () => {
    render(<AssistApp />);
    await act(flushAsync);
    for (const m of [READY, start("s1")]) await act(() => emitEvent("assist:message", m));
    expect(callsOf("assist_shown")).toHaveLength(0);
    await act(() => emitEvent("assist:message", token("s1", "Ask for ")));
    await act(() => emitEvent("assist:message", token("s1", "the LC copy.")));
    await act(flushAsync);
    const calls = callsOf("assist_shown");
    expect(calls).toHaveLength(1);
    expect(calls[0].suggestionId).toBe("s1");
    expect(typeof calls[0].renderMs).toBe("number");
    expect(calls[0].renderMs as number).toBeGreaterThanOrEqual(0);
    // V23-25: the paint's wall-clock moment, for the core's end-to-end time.
    expect(Math.abs((calls[0].paintedAtMs as number) - Date.now())).toBeLessThan(5_000);
  });

  it("a practice's answer held back is reported only once it shows", async () => {
    render(<AssistApp />);
    await act(flushAsync);
    const messages: AssistMessage[] = [
      { type: "started", session_id: "as-p", practice: true, mode: "fast", allowed_modes: ["fast"], meeting_type: "interview", prep_id: null } as unknown as AssistMessage,
      { ...READY, session_id: "as-p", practice: true } as AssistMessage,
      { type: "practice_question", question_id: "pq-1", turn_id: "q-1", index: 1, total: 8, text: "Why this role?" },
      start("h1", { turn_id: "q-1" }), token("h1", "Say what you like about the team."),
    ];
    for (const m of messages) await act(() => emitEvent("assist:message", m));
    await act(flushAsync);
    expect(callsOf("assist_shown")).toHaveLength(0);
    await act(() => emitEvent("assist:message", { type: "turn", turn_id: "m-1", channel: "me", text: "I like the team.", final: true }));
    await act(flushAsync);
    expect(callsOf("assist_shown").map((c) => c.suggestionId)).toEqual(["h1"]);
  });
});

describe("Keep running", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("assist_state", null);
    respond("set_hit_regions", null);
    respond("assist_keep_running", null);
    respond("assist_card_hide", null);
    respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    respondWith("assist_start", () => {
      throw { code: "session_active", session_id: "as-0", practice: false, text: "Another Live Assist session is running.", action: "End it and start this one" };
    });
  });
  const offer: AssistMessage = { type: "offer", prep_id: "pr1", title: "Interview at Kestrel Foods", client_ref: "rec-7", caller: null };
  const ask = async () => {
    render(<AssistApp />);
    await act(flushAsync);
    await act(() => emitEvent("assist:message", offer));
    fireEvent.click(await screen.findByRole("button", { name: "Start" }));
    await act(flushAsync);
  };

  it("sits next to End it and start this one and keeps the running session", async () => {
    await ask();
    const buttons = (root: HTMLElement) => within(root).getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent);
    const bar = screen.getByTestId("assist-card").querySelector<HTMLElement>(".el-assist__bar");
    if (runHas("ca_privacy_v2")) {
      // The card's screen-share switch keeps the bar above the banner, and × sits there beside it.
      expect(buttons(screen.getByRole("alert"))).toEqual(["End it and start this one", "Keep running"]);
      expect(within(bar!).getByRole("switch", { name: "Hide this window from screen shares" })).toBeInTheDocument();
      expect(buttons(bar!)).toEqual(["Hide the card"]);
    } else {
      // Nothing above the banner: its × is at the banner's end.
      expect(bar).toBeNull();
      expect(buttons(screen.getByRole("alert"))).toEqual(["End it and start this one", "Keep running", "Hide the card"]);
    }
    fireEvent.click(screen.getByRole("button", { name: "Keep running" }));
    await act(flushAsync);
    expect(callsOf("assist_keep_running")).toHaveLength(1);
    expect(screen.queryByRole("button", { name: "End it and start this one" })).toBeNull();
  });

  it("Esc over the card hides it, as its × does: the core reads the key for a window that never takes it (PILL-06)", async () => {
    await ask();
    await act(() => emitEvent("window:escape", null));
    await act(flushAsync);
    expect(callsOf("assist_card_hide")).toHaveLength(1);
    expect(callsOf("assist_keep_running")).toHaveLength(1);
  });

  it("closing the card while it asks counts as Keep running", async () => {
    await ask();
    fireEvent.click(screen.getByRole("button", { name: "Hide the card" }));
    await act(flushAsync);
    expect(callsOf("assist_keep_running")).toHaveLength(1);
    expect(callsOf("assist_card_hide")).toHaveLength(1);
  });
});

describe("screen help on the card's window (V23-18)", () => {
  const FLAGS = { live_assist: true, "ui_v2.live": true, ca_card_v2: true, ca_screen_help: true, ca_names: true };
  const ANSWER = {
    type: "screen_answer", suggestion_id: "sh-1", intent: "explain", say: "This is the ⟦order page⟧.", where: null, plan: [],
    code: [{ language: "sql", code: "SELECT * FROM orders;", file_hint: null, note: null }], open_next: null, scroll_down: false, estimate: null, looks_left: null,
    // What its own request looked at, as the core adds it (the window picked now may be another).
    looked_at: { kind: "meeting", title: "Zoom Meeting", app: "Zoom" },
  } as unknown as AssistMessage;
  let writeText: ReturnType<typeof vi.fn>;
  beforeEach(() => {
    resetTauriMock();
    respond("assist_state", null);
    respond("set_hit_regions", null);
    respond("assist_card_hide", null);
    respond("ui_flags", { ui_flags: FLAGS });
    writeText = vi.fn(async () => undefined);
    Object.assign(navigator, { clipboard: { writeText } });
  });
  const open = async (on: boolean) => {
    respond("screen_help_state", { ...OFF_STATE, session_id: "as-1", on, supported: true, window: on ? { kind: "meeting", title: "Zoom Meeting", app: "Zoom" } : null });
    render(<AssistApp />);
    await act(flushAsync);
    await act(() => emitEvent("assist:message", READY));
    await act(flushAsync);
  };

  it("Esc in the Ask field leaves the field and gives the keyboard back; the card stays (it is no Esc of the card's)", async () => {
    respond("assist_keyboard", null);
    await open(true);
    const field = screen.getByLabelText("Ask about this window");
    fireEvent.pointerDown(field);
    field.focus();
    await act(flushAsync);
    expect(callsOf("assist_keyboard")).toEqual([{ on: true }]);
    fireEvent.keyDown(field, { key: "Escape" });
    await act(flushAsync);
    expect(callsOf("assist_keyboard")).toEqual([{ on: true }, { on: false }]);
    expect(callsOf("assist_card_hide")).toHaveLength(0);
    expect(screen.getByTestId("assist-card")).toBeInTheDocument();
    // An Esc already taken, or one typed in any text field, is never the card's either.
    const taken = new KeyboardEvent("keydown", { key: "Escape", cancelable: true, bubbles: true });
    taken.preventDefault();
    window.dispatchEvent(taken);
    const note = document.body.appendChild(document.createElement("textarea"));
    fireEvent.keyDown(note, { key: "Escape" });
    note.remove();
    await act(flushAsync);
    expect(callsOf("assist_card_hide")).toHaveLength(0);
    // Esc anywhere else on the card still hides it, as its × does.
    fireEvent.keyDown(window, { key: "Escape" });
    await act(flushAsync);
    expect(callsOf("assist_card_hide")).toHaveLength(1);
  });

  it("the recording notice adds what screen help reads only while it is on for the call", async () => {
    await open(true);
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    expect(screen.getByRole("menuitemcheckbox", { name: "Screen help: On for this call" })).toHaveAttribute("aria-checked", "true");
    fireEvent.click(screen.getByRole("menuitem", { name: "Copy “Say this at the start”" }));
    await act(flushAsync);
    expect(writeText).toHaveBeenLastCalledWith(consentLine(CONSENT_LINE, true));
    expect(writeText.mock.lastCall![0]).toContain("and can read what's shared on screen when I ask");
  });

  it("off for the call: nothing of screen help on the card but its ⋯ item, and the notice as before", async () => {
    await open(false);
    expect(screen.queryByRole("button", { name: "Look at screen" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    expect(screen.getByRole("menuitemcheckbox", { name: "Screen help: Off" })).toHaveAttribute("aria-checked", "false");
    fireEvent.click(screen.getByRole("menuitem", { name: "Copy “Say this at the start”" }));
    await act(flushAsync);
    expect(writeText).toHaveBeenLastCalledWith(CONSENT_LINE);
  });

  it("after the call the card stays for this call's screen help answers, with Copy all; closing it forgets them", async () => {
    await open(true);
    await act(() => emitEvent("assist:message", ANSWER));
    await act(() => emitEvent("assist:message", { type: "ended" } as AssistMessage));
    await act(flushAsync);
    const list = screen.getByRole("region", { name: "Screen help answers from this call (1)" });
    expect(list).toHaveTextContent("This is the order page.");
    expect(list).toHaveTextContent("Zoom meeting window");
    expect(screen.queryByRole("button", { name: "Help me now" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Look at screen" })).toBeNull();
    fireEvent.click(within(list).getByRole("button", { name: "Copy all" }));
    expect(writeText).toHaveBeenLastCalledWith("This is the order page.\n\nSELECT * FROM orders;");
    fireEvent.click(screen.getByRole("button", { name: "Hide the card" }));
    await act(flushAsync);
    expect(callsOf("assist_card_hide")).toHaveLength(1);
    // Shown again by the core (another card): this call's answers are gone, so there is nothing to show.
    await act(() => emitEvent("assist:reveal", null));
    await act(flushAsync);
    expect(screen.queryByRole("region", { name: /Screen help answers/ })).toBeNull();
    expect(screen.queryByTestId("assist-card")).toBeNull();
  });

  it("the month's looks used up, then the plan raised from See plans: read again as the pointer comes onto the card and every 10 s (never on a focus the card doesn't get), Look at screen is back in its place", async () => {
    resetEntitlementsForTests(sampleEntitlements("free"));
    respond("entitlements_get", sampleEntitlements("free"));
    respond("screen_help_plans", null);
    respond("screen_help_state", { ...OFF_STATE, session_id: "as-1", on: true, supported: true, permission: true, looks_left: 0, window: { kind: "meeting", title: "Zoom Meeting", app: "Zoom" } });
    render(<AssistApp />);
    await act(flushAsync);
    await act(() => emitEvent("assist:message", READY));
    await act(() => emitEvent("assist:message", { type: "screen_error", code: "screen_help_limit", message: "", retry: false, suggestion_id: null } as unknown as AssistMessage));
    await act(flushAsync);
    const button = screen.getByRole("button", { name: "See plans" });
    expect(button).toHaveClass("el-button--secondary");
    expect(screen.getByText("You've used this month's screen looks.")).toBeInTheDocument();
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval", "setTimeout", "clearTimeout", "Date"] });
    try {
      // The card's window never takes focus: a focus before or after See plans asks for nothing.
      let asked = callsOf("entitlements_get").length;
      await act(async () => void window.dispatchEvent(new Event("focus")));
      await act(flushAsync);
      expect(callsOf("entitlements_get").length).toBe(asked);
      fireEvent.click(button);
      await act(flushAsync);
      expect(callsOf("screen_help_plans")).toHaveLength(1);
      await act(async () => void window.dispatchEvent(new Event("focus")));
      await act(flushAsync);
      expect(callsOf("entitlements_get").length).toBe(asked);
      // The pointer back on the card before the plan changed: read again, still See plans.
      fireEvent.pointerEnter(document.documentElement);
      await act(flushAsync);
      expect(callsOf("entitlements_get").length).toBe(asked + 1);
      expect(screen.getByRole("button", { name: "See plans" })).toBe(button);
      // Raised in the browser, the pointer elsewhere: within 10 s the limit and See plans go.
      respond("entitlements_get", sampleEntitlements("pro"));
      await act(async () => void vi.advanceTimersByTime(10_000));
      await act(flushAsync);
      expect(screen.getByRole("button", { name: "Look at screen" })).toBe(button);
      // Plain, as always: Help me now is the card's one teal button.
      expect(button).toHaveClass("el-button--secondary");
      expect(screen.queryByText("You've used this month's screen looks.")).toBeNull();
      // The plan changed: no more reads, on the timer or the pointer.
      asked = callsOf("entitlements_get").length;
      await act(async () => void vi.advanceTimersByTime(30_000));
      fireEvent.pointerEnter(document.documentElement);
      await act(flushAsync);
      expect(callsOf("entitlements_get").length).toBe(asked);
    } finally {
      vi.useRealTimers();
    }
  });

  it("one chip row (D3): under screen help's answer while that came last, Help me now staying; Screen answer in Urdu in ⋯", async () => {
    await open(true);
    const HELD = { ...OFF_STATE, session_id: "as-1", on: true, supported: true, asks_again: ["sh-1"] };
    respond("screen_help_state", HELD);
    respond("screen_help_again", { ...HELD, busy: true });
    respond("assist_send", null);
    await act(() => emitEvent("screen_help:state", HELD));
    await act(() => emitEvent("assist:message", ANSWER));
    await act(flushAsync);
    const card = screen.getByTestId("assist-card");
    // One row of the three, under the screen answer where the panel's row was; Help me now stays in the card's row.
    const rows = within(card).getAllByRole("group", { name: "Change this answer" });
    expect(rows).toHaveLength(1);
    const row = rows[0];
    expect(row).toHaveAttribute("data-testid", "screen-help-chips");
    expect(within(row).getAllByRole("button").map((b) => b.textContent)).toEqual(["Shorter", "More detail", "Go deeper"]);
    const said = screen.getByText("order page").closest("p")!;
    expect(said.compareDocumentPosition(row) & Node.DOCUMENT_POSITION_FOLLOWING, "after the screen answer").toBeTruthy();
    expect(within(screen.getByTestId("assist-chips")).getAllByRole("button").map((b) => b.textContent)).toEqual(["Help me now"]);
    expect(within(card).getAllByRole("button", { name: "Shorter" })).toHaveLength(1);
    expect(screen.getByTestId("assist-chips-moved")).toHaveTextContent("Shorter, More detail and Go deeper are now under the screen help answer.");
    fireEvent.click(within(row).getByRole("button", { name: "Shorter" }));
    await act(flushAsync);
    expect(callsOf("screen_help_again").at(-1)).toEqual({ kind: "shorter", of: "sh-1" });
    // The answer it asks about stays while the better one comes.
    expect(screen.getByText("Working on a better answer…")).toBeInTheDocument();
    expect(screen.getByTestId("assist-card")).toHaveTextContent("This is the order page.");
    await act(() => emitEvent("screen_help:state", HELD));
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    expect(screen.queryByRole("menuitem", { name: "Explain in Urdu" })).toBeNull();
    fireEvent.click(screen.getByRole("menuitem", { name: "Screen answer in Urdu" }));
    await act(flushAsync);
    expect(callsOf("screen_help_again").at(-1)).toEqual({ kind: "urdu", of: "sh-1" });
    await act(() => emitEvent("screen_help:state", HELD));
    // Its look no longer held (five minutes on): the three stay under it, greyed, never back on the call's answer.
    await act(() => emitEvent("screen_help:state", { ...HELD, asks_again: [] }));
    await act(flushAsync);
    const greyed = screen.getByTestId("screen-help-chips");
    expect(within(greyed).getAllByRole("button").every((b) => (b as HTMLButtonElement).disabled)).toBe(true);
    // What brings them back, said under them and with each.
    expect(screen.getByTestId("screen-help-chips-note")).toHaveTextContent("Look again to change this answer");
    expect(greyed).toHaveAccessibleDescription("Look again to change this answer");
    for (const chip of within(greyed).getAllByRole("button")) expect(chip).toHaveAccessibleDescription("Look again to change this answer");
    expect(within(screen.getByTestId("assist-chips")).getAllByRole("button").map((b) => b.textContent)).toEqual(["Help me now"]);
    await act(() => emitEvent("screen_help:state", HELD));
    expect(screen.queryByTestId("screen-help-chips-note"), "held again: ready, no note").toBeNull();
    expect(screen.getByTestId("screen-help-chips")).not.toHaveAttribute("aria-describedby");
    // A suggestion that starts after it takes the card: the three are the call's answer's again, and ⋯ has no Screen answer in Urdu.
    await act(() => emitEvent("assist:message", { type: "suggestion_start", suggestion_id: "s1", turn_id: "t1", kind: "answer", replaces: null, draft: false, speculative: false, model: "" } as AssistMessage));
    await act(() => emitEvent("assist:message", { type: "token", suggestion_id: "s1", text: "Thursday works." } as AssistMessage));
    await act(() => emitEvent("assist:message", { type: "suggestion_end", suggestion_id: "s1", status: "done" } as AssistMessage));
    await act(flushAsync);
    expect(screen.queryByTestId("screen-help-chips")).toBeNull();
    expect(screen.getByTestId("assist-chips-moved")).toHaveTextContent("Shorter, More detail and Go deeper are back under the answer.");
    const back = within(screen.getByTestId("assist-chips")).getByRole("group", { name: "Change this answer" });
    const again = callsOf("screen_help_again").length;
    fireEvent.click(within(back).getByRole("button", { name: "Shorter" }));
    await act(flushAsync);
    expect(callsOf("screen_help_again")).toHaveLength(again);
    expect(callsOf("assist_send").at(-1)).toMatchObject({ kind: "shorter" });
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    expect(screen.queryByRole("menuitem", { name: "Screen answer in Urdu" })).toBeNull();
  });

  it("a new question's answer waiting off the card leaves the three under screen help's answer until Show", async () => {
    await open(true);
    const HELD = { ...OFF_STATE, session_id: "as-1", on: true, supported: true, asks_again: ["sh-1"] };
    respond("screen_help_state", HELD);
    await act(() => emitEvent("screen_help:state", HELD));
    for (const m of [
      { type: "turn", turn_id: "t1", channel: "other", text: "When is it ready?", final: true },
      { type: "suggestion_start", suggestion_id: "s1", turn_id: "t1", kind: "answer", replaces: null, draft: false, speculative: false, model: "" },
      { type: "token", suggestion_id: "s1", text: "Thursday works." },
      { type: "suggestion_end", suggestion_id: "s1", status: "done" },
      ANSWER,
      { type: "turn", turn_id: "t2", channel: "other", text: "And the price?", final: true },
      { type: "new_question", suggestion_id: "s2", turn_id: "t2" },
      { type: "suggestion_start", suggestion_id: "s2", turn_id: "t2", kind: "answer", replaces: null, draft: false, speculative: false, model: "" },
      { type: "token", suggestion_id: "s2", text: "40,000 rupees." },
    ] as AssistMessage[]) await act(() => emitEvent("assist:message", m));
    await act(flushAsync);
    expect(screen.getByTestId("assist-new-question")).toBeInTheDocument();
    expect(screen.getByTestId("screen-help-chips"), "the waiting answer is not on the card yet").toBeInTheDocument();
    fireEvent.click(within(screen.getByTestId("assist-new-question")).getByRole("button", { name: "Show" }));
    await act(flushAsync);
    expect(screen.queryByTestId("screen-help-chips")).toBeNull();
    expect(within(screen.getByTestId("assist-chips")).getByRole("group", { name: "Change this answer" })).toBeInTheDocument();
  });

  it("a chip whose ask failed leaves no running ask behind: the next look shows its line to say", async () => {
    await open(true);
    const HELD = { ...OFF_STATE, session_id: "as-1", on: true, supported: true, window: { kind: "meeting", title: "Zoom Meeting", app: "Zoom" }, asks_again: ["sh-1"] };
    respond("screen_help_state", HELD);
    fail("screen_help_again", "offline");
    respond("screen_help_look", { ...HELD, busy: true });
    await act(() => emitEvent("screen_help:state", HELD));
    await act(() => emitEvent("assist:message", ANSWER));
    await act(flushAsync);
    fireEvent.click(within(screen.getByTestId("screen-help-chips")).getByRole("button", { name: "Shorter" }));
    await act(flushAsync);
    // The core says it looks now (a look by its keys): a look, never "a better answer" for the failed chip.
    await act(() => emitEvent("screen_help:state", { ...HELD, busy: true }));
    await act(flushAsync);
    expect(screen.queryByText("Working on a better answer…")).toBeNull();
    expect(screen.getByText("Let me take a quick look at this.")).toBeInTheDocument();
  });

  it("a state the card can't read (none, or parts missing) never blanks the card: screen help reads as off, then as sent", async () => {
    // Every Call Assistant flag on in the screens' fixture once drew no card at all: its core answered nothing here.
    respond("screen_help_state", null);
    render(<AssistApp />);
    await act(flushAsync);
    await act(() => emitEvent("assist:message", READY));
    await act(flushAsync);
    expect(screen.getByTestId("assist-card")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Look at screen" })).toBeNull();
    // An event with only some of its parts: the rest as off, never undefined.
    await act(() => emitEvent("screen_help:state", { session_id: "as-1", on: true, supported: true, window: { kind: "meeting", title: "Zoom Meeting", app: "Zoom" } }));
    await act(flushAsync);
    expect(screen.getByTestId("assist-card")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Look at screen" })).toBeInTheDocument();
  });

  it("a call with no screen help answers ends as before: the card goes", async () => {
    await open(true);
    await act(() => emitEvent("assist:message", { type: "ended" } as AssistMessage));
    await act(flushAsync);
    expect(screen.queryByTestId("assist-card")).toBeNull();
  });
});

describe("the project folder on the card (V23-29)", () => {
  const FLAGS = { live_assist: true, "ui_v2.live": true, ca_card_v2: true, ca_screen_help: true, ca_project_folder: true, ca_names: true };
  const FOLDER_STATE = { ...OFF_STATE, session_id: "as-1", on: true, supported: true, window: { kind: "editor", title: "UserController.php — acme-api", app: "Code" },
    folder: { name: "acme-api", files: 214, capped: false }, appliable: ["sh-7"] };
  const CHANGE = {
    type: "screen_answer", suggestion_id: "sh-7", intent: "change", say: "I'd add an optional ⟦phone⟧ rule. To make it exact and tested, I'd need about 30 to 60 minutes after the call.",
    where: null, plan: [{ file: "app/Http/Controllers/UserController.php", change: "+1 line" }], code: [], open_next: null, scroll_down: false,
    estimate: { min_minutes: 30, max_minutes: 60 }, looks_left: null, looked_at: { kind: "editor", title: "UserController.php — acme-api", app: "Code" },
    edits: [{ path: "app/Http/Controllers/UserController.php", find: "'email' => 1,", replace: "'email' => 1,\n'phone' => 2," }],
  } as unknown as AssistMessage;
  const PREVIEW = { hash: "h1", reason: null, files: [{ path: "app/Http/Controllers/UserController.php", new: false, added: 1, removed: 0,
    lines: [{ kind: "same", line: 12, text: "'email' => 1," }, { kind: "added", line: 13, text: "'phone' => 2," }] }] };
  beforeEach(() => {
    resetTauriMock();
    respond("assist_state", null);
    respond("set_hit_regions", null);
    respond("assist_card_hide", null);
    respond("ui_flags", { ui_flags: FLAGS });
    respond("screen_help_state", FOLDER_STATE);
    respond("screen_help_preview", PREVIEW);
    respond("screen_help_apply", ["app/Http/Controllers/UserController.php"]);
    respond("screen_help_undo", null);
  });

  it("a change answer: its diff read from the folder, Apply names that diff, then Undo where Apply was", async () => {
    render(<AssistApp />);
    await act(flushAsync);
    await act(() => emitEvent("assist:message", READY));
    await act(flushAsync);
    await act(() => emitEvent("assist:message", CHANGE));
    await act(flushAsync);
    // The time line reaches the card as the relay wrote it.
    expect(screen.getByText(/I'd need about 30 to 60 minutes after the call\./)).toBeInTheDocument();
    expect(callsOf("screen_help_preview")).toEqual([{ requestId: "sh-7" }]);
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByRole("figure", { name: "Change to app/Http/Controllers/UserController.php" })).toHaveTextContent("'phone' => 2,");
    fireEvent.click(screen.getByRole("button", { name: "Apply to my project" }));
    await act(flushAsync);
    expect(callsOf("screen_help_apply")).toEqual([{ requestId: "sh-7", shown: "h1", confirmed: false }]);
    await act(() => emitEvent("screen_help:state", { ...FOLDER_STATE, applied: ["sh-7"] }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Undo" }));
    await act(flushAsync);
    expect(callsOf("screen_help_undo")).toEqual([{ requestId: "sh-7" }]);
  });
});

describe("practice on the card (V23-08)", () => {
  const PRACTICE_STARTED = { type: "started", session_id: "as-p", practice: true, mode: "fast", allowed_modes: ["fast"], meeting_type: "interview", prep_id: "pr1" } as unknown as AssistMessage;
  const PRACTICE_READY: AssistMessage = { type: "ready", session_id: "as-p", mode: "fast", requested_mode: "fast", allowed_modes: ["fast"], resumed: false, practice: true, meeting_type: "interview" };
  const question = (index: number, text: string): AssistMessage => ({ type: "practice_question", question_id: `pq-${index}`, turn_id: `q-${index}`, index, total: 8, text });
  const DONE: AssistMessage = { type: "practice_done", asked: 8 };
  const end = (id: string): AssistMessage => ({ type: "suggestion_end", suggestion_id: id, status: "done" });
  const cardActions = () => ({ onSend: vi.fn(), onMode: vi.fn(), onHint: vi.fn(), onThinking: vi.fn(), onMute: vi.fn(), onHide: vi.fn(), onCopyConsent: vi.fn(), onStartOffer: vi.fn(),
    onDismissOffer: vi.fn(), onEndAndStart: vi.fn(), onKeepRunning: vi.fn(), onPracticeNext: vi.fn(), onPracticeAgain: vi.fn() });

  it("the reducer keeps the question, the prep, Next's wait and Practice done", () => {
    const waiting = play([PRACTICE_STARTED, PRACTICE_READY]);
    expect(waiting).toMatchObject({ practice: true, prepId: "pr1", practiceQuestion: null, practiceDone: null, practiceAsking: false });
    const one = play([question(1, "Tell me about yourself?")], waiting);
    expect(one.practiceQuestion).toEqual({ id: "pq-1", turnId: "q-1", index: 1, total: 8, text: "Tell me about yourself?" });
    expect(one.turns["q-1"]).toBe("Tell me about yourself?");
    // Next pressed: it waits for the relay; its answer (a question, an error that answers it, done) lets it be pressed again.
    const asking = reduce(one, { type: "practice_asked" });
    expect(asking.practiceAsking).toBe(true);
    expect(play([question(2, "Why this role?")], asking)).toMatchObject({ practiceAsking: false, practiceQuestion: { index: 2 } });
    const answering = { type: "error", code: "practice_busy", message: "x", retry: true, suggestion_id: null, in_reply_to: 9, fatal: false, answers: "practice_next" } as AssistMessage;
    expect(play([answering], asking)).toMatchObject({ practiceAsking: false, practiceStuck: true });
    // Any other error (a suggestion's, a turn's) leaves it waiting.
    expect(play([{ type: "error", code: "provider_timeout", message: "x", retry: true, suggestion_id: "h1", in_reply_to: null, fatal: false }], asking).practiceAsking).toBe(true);
    expect(play([{ type: "error", code: "rate_limited", message: "x", retry: true, suggestion_id: null, in_reply_to: 4, fatal: false }], asking).practiceAsking).toBe(true);
    // No answer at all for a long while (a lost connection): it may be pressed again.
    expect(reduce(asking, { type: "practice_wait_over" })).toMatchObject({ practiceAsking: false, practiceStuck: true });
    expect(reduce(one, { type: "practice_wait_over" })).toBe(one);
    expect(reduce(asking, { type: "local_error", text: "Live Assist isn't running." }).practiceAsking).toBe(false);
    const done = play([DONE, { type: "ended", reason: "practice_done" }], asking);
    expect(done).toMatchObject({ practiceQuestion: null, practiceDone: { asked: 8 }, practiceAsking: false, ended: true });
    // Practice again: a fresh card for the new session.
    expect(play([{ ...PRACTICE_STARTED, session_id: "as-q" } as AssistMessage], done)).toMatchObject({ sessionId: "as-q", practiceDone: null, ended: false, prepId: "pr1" });
  });

  for (const v2 of [false, true]) {
    const Card = v2 ? AssistCardV2 : AssistCard;
    it(`${v2 ? "card v2" : "the card"}: Your turn, the question once, Next question; then Practice done alone`, () => {
      const a = cardActions();
      const state = play([PRACTICE_STARTED, PRACTICE_READY, question(2, "Why do you want this role?"), start("h1", { turn_id: "q-2" }), token("h1", "Say what you like about the team.")]);
      const { rerender } = render(<Card state={state} hint="full" muted={false} actions={a} />);
      const area = screen.getByTestId("practice-question");
      expect(area).toHaveTextContent("Your turn · Question 2 of 8");
      expect(area).toHaveTextContent("Why do you want this role?");
      expect(screen.getAllByText("Why do you want this role?")).toHaveLength(1);
      fireEvent.click(within(area).getByRole("button", { name: "Next question" }));
      expect(a.onPracticeNext).toHaveBeenCalledTimes(1);
      // Waiting for the next one: the button stays where it is, busy.
      rerender(<Card state={{ ...state, practiceAsking: true }} hint="full" muted={false} actions={a} />);
      const busy = within(screen.getByTestId("practice-question")).getByRole("button", { name: "Next question" });
      expect(busy).toHaveAttribute("aria-busy", "true");
      fireEvent.click(busy);
      expect(a.onPracticeNext).toHaveBeenCalledTimes(1);

      rerender(<Card state={play([DONE, { type: "ended", reason: "practice_done" }], state)} hint="full" muted={false} actions={a} />);
      const done = screen.getByTestId("practice-done");
      expect(done).toHaveTextContent("Practice done");
      // The practice card's summary: questions (and minutes once the session said when it started).
      expect(done).toHaveTextContent("8 questions");
      expect(done).not.toHaveTextContent("Practice these again");
      expect(screen.queryByRole("button", { name: "Help me now" })).toBeNull();
      expect(screen.queryByText("Say what you like about the team.")).toBeNull();
      // Card v2: the practice card's end across the card, its buttons at the card's foot (never a small box).
      const buttons = v2 ? screen.getByTestId("practice-done-actions") : done;
      if (v2) {
        expect(done.closest(".el-assist__practice")).toBeNull();
        expect(done.closest(".el-assist__practice-end")).not.toBeNull();
        expect(buttons.closest(".el-assist__scroll")).toBeNull();
        expect(within(buttons).getAllByRole("button").map((b) => b.textContent)).toEqual(["Practice again", "Close"]);
      }
      fireEvent.click(within(buttons).getByRole("button", { name: "Practice again" }));
      expect(a.onPracticeAgain).toHaveBeenCalledTimes(1);
      fireEvent.click(within(buttons).getByRole("button", { name: "Close" }));
      expect(a.onHide).toHaveBeenCalledTimes(1);
      if (v2) {
        // The header names the practice alone: its minutes are in the summary, never a stopped clock and a grey dot.
        const session = screen.getByTestId("assist-session");
        expect(session.querySelector(".el-assist__live, .el-assist__time")).toBeNull();
        expect(session).toHaveTextContent(/^[^0-9]*$/);
        // While it runs, the dot and the clock are there.
        rerender(<Card state={{ ...state, startedAt: Date.now() - 65_000 }} hint="full" muted={false} actions={a} />);
        expect(screen.getByTestId("assist-session").querySelector(".el-assist__live:not(.el-assist__live--off)")).not.toBeNull();
        expect(screen.getByTestId("assist-session").querySelector(".el-assist__time")).toHaveTextContent("1:05");
        const ended = play([DONE, { type: "ended", reason: "practice_done" }], { ...state, startedAt: Date.now() - 65_000 });
        rerender(<Card state={ended} hint="full" muted={false} actions={a} />);
        expect(screen.getByTestId("assist-session").querySelector(".el-assist__live, .el-assist__time")).toBeNull();
        expect(screen.getByTestId("practice-done")).toHaveTextContent("8 questions · 1 minute");
        // Its minutes stand at when it ended: ten minutes on, drawn again, still 1.
        const later = vi.spyOn(Date, "now").mockReturnValue(Date.now() + 10 * 60_000);
        rerender(<Card state={{ ...ended }} hint="full" muted={false} actions={a} />);
        expect(screen.getByTestId("practice-done")).toHaveTextContent("8 questions · 1 minute");
        later.mockRestore();
      }
    });
  }

  for (const v2 of [false, true]) {
    const Card = v2 ? AssistCardV2 : AssistCard;
    it(`${v2 ? "card v2" : "the card"}: the answer to the question waits until the person has said theirs`, () => {
      const a = cardActions();
      const asked = play([PRACTICE_STARTED, PRACTICE_READY, question(2, "Why do you want this role?"), start("h1", { turn_id: "q-2" }), token("h1", "Say what you like about the team."), end("h1")]);
      const { rerender } = render(<Card state={asked} hint="full" muted={false} actions={a} />);
      // Hidden before: no answer, no rewrite of it, Help me now waits; the card says why.
      expect(screen.queryByText("Say what you like about the team.")).toBeNull();
      expect(screen.getByText("Answer out loud first. A suggestion shows after you've answered.")).toBeInTheDocument();
      expect(screen.getByRole("button", { name: "Help me now" })).toBeDisabled();
      // Their own partial words, or the other side's, aren't an answer yet.
      const partial = play([{ type: "turn", turn_id: "m-1", channel: "me", text: "I like", final: false }], asked);
      rerender(<Card state={partial} hint="full" muted={false} actions={a} />);
      expect(screen.queryByText("Say what you like about the team.")).toBeNull();
      // Shown after their final turn.
      const answered = play([{ type: "turn", turn_id: "m-1", channel: "me", text: "I like building payments.", final: true }], partial);
      rerender(<Card state={answered} hint="full" muted={false} actions={a} />);
      expect(screen.getByText("Say what you like about the team.")).toBeInTheDocument();
      expect(screen.queryByText("Answer out loud first. A suggestion shows after you've answered.")).toBeNull();
      expect(screen.getByRole("button", { name: "Help me now" })).toBeEnabled();
      // The next question holds its answer back again.
      const next = play([question(3, "Where do you see yourself?"), start("h2", { turn_id: "q-3" }), token("h2", "Talk about growing as a lead."), end("h2")], answered);
      rerender(<Card state={next} hint="full" muted={false} actions={a} />);
      expect(screen.queryByText("Talk about growing as a lead.")).toBeNull();
      expect(screen.getByText("Answer out loud first. A suggestion shows after you've answered.")).toBeInTheDocument();
      // A call's card never holds anything back.
      cleanup();
      render(<Card state={play([STARTED, READY, start("h1", { turn_id: "t-1" }), token("h1", "Say what you like about the team."), end("h1")])} hint="full" muted={false} actions={cardActions()} />);
      expect(screen.getByText("Say what you like about the team.")).toBeInTheDocument();
    });

    it(`${v2 ? "card v2" : "the card"}: Next question sits at the end of the Your turn line, whatever the question's length`, () => {
      for (const text of ["Why?", "Tell me about a time you disagreed with a decision your manager made, what you did about it, and what happened after that."]) {
        render(<Card state={play([PRACTICE_STARTED, PRACTICE_READY, question(2, text)])} hint="full" muted={false} actions={cardActions()} />);
        const area = screen.getByTestId("practice-question");
        const next = within(area).getByRole("button", { name: "Next question" });
        const head = next.parentElement!;
        expect(head).toHaveClass("el-assist__practice-head");
        expect(head).toHaveTextContent("Your turn · Question 2 of 8");
        expect(head).not.toHaveTextContent(text);
        // The question comes after the line, so its length never moves the button.
        expect(head.compareDocumentPosition(within(area).getByText(text)) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        cleanup();
      }
    });
  }

  for (const v2 of [false, true]) {
    const Card = v2 ? AssistCardV2 : AssistCard;
    it(`${v2 ? "card v2" : "the card"}: Starting… shows beside the hold; a stream that gave up shows the answer and Help me now`, () => {
      const a = cardActions();
      const asked = play([PRACTICE_STARTED, PRACTICE_READY, question(2, "Why do you want this role?"), start("h1", { turn_id: "q-2" }), token("h1", "Say what you like about the team."), end("h1")]);
      const starting = play([{ type: "stream_starting" }], asked);
      const { rerender } = render(<Card state={starting} hint="full" muted={false} actions={a} />);
      // Both lines while the speech engine is busy.
      expect(screen.getByText("Starting…")).toBeInTheDocument();
      expect(screen.getByText("Answer out loud first. A suggestion shows after you've answered.")).toBeInTheDocument();
      expect(screen.queryByText("Say what you like about the team.")).toBeNull();
      // The stream gave up: nothing the person says can arrive, so the answer and Help me now are theirs again, in
      // practice's own words (never the call, the recording or captions time).
      const gaveUp = play([{ type: "error", code: "captions_unavailable", message: "", retry: false, suggestion_id: null, in_reply_to: null, fatal: false }], starting);
      rerender(<Card state={gaveUp} hint="full" muted={false} actions={a} />);
      expect(screen.getByText("Say what you like about the team.")).toBeInTheDocument();
      expect(screen.getByRole("button", { name: "Help me now" })).toBeEnabled();
      expect(screen.queryByText("Starting…")).toBeNull();
      expect(screen.getByRole("alert")).toHaveTextContent("Can't hear you right now. Try again in a moment.");
      expect(document.body.textContent).not.toMatch(/the call|recording|captions/i);
    });

    it(`${v2 ? "card v2" : "the card"}: muted or paused, the hold says the microphone is muted and offers Unmute`, () => {
      const asked = play([PRACTICE_STARTED, PRACTICE_READY, question(2, "Why do you want this role?")]);
      for (const quiet of [{ muted: true, paused: false }, { muted: false, paused: true }]) {
        const a = cardActions();
        render(<Card state={asked} hint="full" {...quiet} actions={{ ...a, onUnmute: vi.fn() }} />);
        expect(screen.getByText("Your microphone is muted, so practice can't hear you.")).toBeInTheDocument();
        expect(screen.queryByText("Answer out loud first. A suggestion shows after you've answered.")).toBeNull();
        fireEvent.click(screen.getByRole("button", { name: "Unmute" }));
        cleanup();
      }
      const onUnmute = vi.fn();
      render(<Card state={asked} hint="full" muted actions={{ ...cardActions(), onUnmute }} />);
      fireEvent.click(screen.getByRole("button", { name: "Unmute" }));
      expect(onUnmute).toHaveBeenCalledTimes(1);
    });
  }

  it("only the person's turn begun after the question reveals its answer", () => {
    // A sentence of theirs already under way when the question came: its end is not an answer to it.
    const before = play([PRACTICE_STARTED, PRACTICE_READY, question(1, "Hi?"), { type: "turn", turn_id: "m-1", channel: "me", text: "Thanks", final: true },
      { type: "turn", turn_id: "m-2", channel: "me", text: "So I", final: false }]);
    const asked = play([question(2, "Why this role?")], before);
    expect(asked.practiceSpoke).toBe(false);
    expect(play([{ type: "turn", turn_id: "m-2", channel: "me", text: "So I was saying.", final: true }], asked).practiceSpoke).toBe(false);
    // The other side's words or an empty final don't either; a new turn of theirs does.
    expect(play([{ type: "turn", turn_id: "o-1", channel: "other", text: "Right.", final: true }], asked).practiceSpoke).toBe(false);
    expect(play([{ type: "turn", turn_id: "m-3", channel: "me", text: " ", final: true }], asked).practiceSpoke).toBe(false);
    expect(play([{ type: "turn", turn_id: "m-3", channel: "me", text: "I like the team.", final: true }], asked).practiceSpoke).toBe(true);
    // A practice's stream trouble lines, in Urdu too.
    for (const code of ["captions_budget", "captions_off", "captions_unavailable"]) {
      const line = errorWords(code, false, "", undefined, true)!;
      expect(line).not.toMatch(/the call|recording|captions/i);
      expect(catalogue[line], line).toBeTruthy();
    }
  });

  it("the card's Practice done leaves nothing to tune: no mode, hints, mute or minutes", () => {
    const state = play([PRACTICE_STARTED, PRACTICE_READY, { type: "budget", seconds_left: 1200, seconds_total: 1800 }, question(1, "Why?")]);
    const { rerender } = render(<AssistCard state={state} hint="full" muted={false} actions={cardActions()} />);
    expect(screen.getByRole("button", { name: /Mute 60 s/ })).toBeInTheDocument();
    expect(screen.getByRole("progressbar")).toBeInTheDocument();
    rerender(<AssistCard state={play([DONE, { type: "ended", reason: "practice_done" }], state)} hint="full" muted={false} actions={cardActions()} />);
    expect(screen.getByTestId("practice-done")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Mute 60 s|Muted for 60 s/ })).toBeNull();
    expect(screen.queryByRole("button", { name: /^Mode:/ })).toBeNull();
    expect(screen.queryByRole("button", { name: /^Hints:/ })).toBeNull();
    expect(screen.queryByRole("progressbar")).toBeNull();
    // Its × and Minimize stay where they were; at the end the × says Close, the same word as the button under it.
    expect(screen.queryByRole("button", { name: "End practice" })).toBeNull();
    expect(screen.getAllByRole("button", { name: "Close" })).toHaveLength(2);
  });

  it("before question 1 it says it is coming; a call's card has no practice area", () => {
    render(<AssistCard state={play([PRACTICE_STARTED, PRACTICE_READY])} hint="full" muted={false} actions={cardActions()} />);
    expect(screen.getByTestId("practice-waiting")).toHaveTextContent("Getting your first question…");
    cleanup();
    render(<AssistCard state={play([PRACTICE_STARTED])} hint="full" muted={false} actions={cardActions()} />);
    expect(screen.getByTestId("practice-waiting")).toHaveTextContent("Connecting…");
    cleanup();
    // An error that answers question 1 (the relay couldn't write it): the person can ask again.
    const a = cardActions();
    const failed = { type: "error", code: "provider_unavailable", message: "x", retry: true, suggestion_id: null, in_reply_to: null, fatal: false };
    render(<AssistCard state={play([PRACTICE_STARTED, PRACTICE_READY, { ...failed, answers: "practice_next" } as AssistMessage])} hint="full" muted={false} actions={a} />);
    fireEvent.click(within(screen.getByTestId("practice-waiting")).getByRole("button", { name: "Next question" }));
    expect(a.onPracticeNext).toHaveBeenCalledTimes(1);
    cleanup();
    // Any other error: still waiting for question 1, no Next question.
    render(<AssistCard state={play([PRACTICE_STARTED, PRACTICE_READY, failed as AssistMessage])} hint="full" muted={false} actions={cardActions()} />);
    expect(within(screen.getByTestId("practice-waiting")).queryByRole("button", { name: "Next question" })).toBeNull();
    cleanup();
    render(<AssistCard state={play([STARTED, READY])} hint="full" muted={false} actions={cardActions()} />);
    expect(screen.queryByTestId("practice-waiting")).toBeNull();
    expect(screen.queryByTestId("practice-question")).toBeNull();
  });

  it("in Urdu: آپ کی باری · سوال 2 از 8, اگلا سوال, مشق مکمل, دوبارہ مشق کریں", async () => {
    resetLanguageForTests(catalogue);
    try {
      await act(() => setLanguage("ur", { root: false }));
      const state = play([PRACTICE_STARTED, PRACTICE_READY, question(2, "Why do you want this role?")]);
      const { rerender } = render(<AssistCardV2 state={state} hint="full" muted={false} actions={cardActions()} />);
      const area = screen.getByTestId("practice-question");
      expect(stripIsolates(area.textContent ?? "")).toContain("آپ کی باری · سوال 2 از 8");
      expect(within(area).getByRole("button", { name: "اگلا سوال" })).toBeInTheDocument();
      rerender(<AssistCardV2 state={play([DONE], state)} hint="full" muted={false} actions={cardActions()} />);
      const done = screen.getByTestId("practice-done");
      expect(done).toHaveTextContent("مشق مکمل");
      expect(stripIsolates(done.textContent ?? "")).toContain("8 سوال");
      const foot = screen.getByTestId("practice-done-actions");
      expect(within(foot).getByRole("button", { name: "دوبارہ مشق کریں" })).toBeInTheDocument();
      expect(within(foot).getByRole("button", { name: "بند کریں" })).toBeInTheDocument();
    } finally {
      resetLanguageForTests();
    }
  });

  // API 2.0.0-ax: the core stops a practice whose speech token the server refused for good (`402`: Practice time used
  // up; `409`: the practice ended on the server, parked) and says so in `ended`'s reason.
  const BUDGET: AssistMessage = { type: "ended", reason: "practice_budget", message: null };
  const PARKED: AssistMessage = { type: "ended", reason: "practice_parked", message: null };
  const PLAN_LINE = "This month's Practice time is used up. It starts again next month.";
  const PARKED_LINE = "This practice has ended. You can start a new one.";

  it("the reducer keeps a practice the server stopped on the card, stopped, with why and how many were asked", () => {
    const two = play([PRACTICE_STARTED, PRACTICE_READY, question(1, "Tell me about yourself?"), question(2, "Why this role?")]);
    const asking = reduce(two, { type: "practice_asked" });
    expect(play([BUDGET], asking)).toMatchObject({ ended: true, practiceQuestion: null, practiceAsking: false, practiceDone: { asked: 2, stopped: "budget" } });
    // When it ended is kept as it came: a stop after Practice done keeps the end's time, never a later one.
    expect(play([BUDGET], asking).practiceDone?.endedAt).toEqual(expect.any(Number));
    const doneAt = { ...two, practiceDone: { asked: 2, endedAt: 1_000 } };
    expect(play([BUDGET], doneAt).practiceDone).toEqual({ asked: 2, stopped: "budget", endedAt: 1_000 });
    expect(play([PARKED], two)).toMatchObject({ ended: true, practiceDone: { asked: 2, stopped: "ended" } });
    // A call's session never reads them as a practice's; any other end stays as it was.
    const call = play([{ ...PRACTICE_STARTED, practice: false } as AssistMessage, { ...PRACTICE_READY, practice: false }]);
    expect(play([BUDGET], call).practiceDone).toBeNull();
    expect(play([{ type: "ended", reason: "closed" }], two).practiceDone).toBeNull();
  });

  for (const v2 of [false, true]) {
    const Card = v2 ? AssistCardV2 : AssistCard;
    it(`${v2 ? "card v2" : "the card"}: out of Practice time it stops with the plan's line and Close; an ended practice is parked with Practice again`, () => {
      const a = cardActions();
      const asked = play([PRACTICE_STARTED, PRACTICE_READY, question(2, "Why do you want this role?")]);
      const { rerender } = render(<Card state={play([BUDGET], asked)} hint="full" muted={false} actions={a} />);
      const stopped = screen.getByTestId("practice-done");
      expect(stopped).toHaveTextContent("Practice stopped");
      expect(screen.getByTestId("practice-stopped")).toHaveTextContent(PLAN_LINE);
      expect(screen.queryByTestId("practice-question")).toBeNull();
      const buttonsOf = (end: HTMLElement) => (v2 ? screen.getByTestId("practice-done-actions") : end);
      expect(within(buttonsOf(stopped)).queryByRole("button", { name: "Practice again" }), "nothing to practise again this month").toBeNull();
      fireEvent.click(within(buttonsOf(stopped)).getByRole("button", { name: "Close" }));
      expect(a.onHide).toHaveBeenCalledTimes(1);
      rerender(<Card state={play([PARKED], asked)} hint="full" muted={false} actions={a} />);
      const parked = screen.getByTestId("practice-done");
      expect(screen.getByTestId("practice-stopped")).toHaveTextContent(PARKED_LINE);
      fireEvent.click(within(buttonsOf(parked)).getByRole("button", { name: "Practice again" }));
      expect(a.onPracticeAgain).toHaveBeenCalledTimes(1);
    });
  }

  it("in Urdu: the plan's line and the parked line", async () => {
    resetLanguageForTests(catalogue);
    try {
      await act(() => setLanguage("ur", { root: false }));
      const asked = play([PRACTICE_STARTED, PRACTICE_READY, question(1, "Tell me about yourself?")]);
      const { rerender } = render(<AssistCardV2 state={play([BUDGET], asked)} hint="full" muted={false} actions={cardActions()} />);
      expect(screen.getByTestId("practice-done")).toHaveTextContent(catalogue["Practice stopped"]);
      expect(stripIsolates(screen.getByTestId("practice-stopped").textContent ?? "")).toBe(catalogue[PLAN_LINE]);
      rerender(<AssistCard state={play([PARKED], asked)} hint="full" muted={false} actions={cardActions()} />);
      expect(stripIsolates(screen.getByTestId("practice-stopped").textContent ?? "")).toBe(catalogue[PARKED_LINE]);
      for (const key of ["Practice stopped", PLAN_LINE, PARKED_LINE]) expect(catalogue[key], key).toBeTruthy();
    } finally {
      resetLanguageForTests();
    }
  });

  describe("in the assist window", () => {
    beforeEach(() => {
      resetTauriMock();
      respond("assist_state", null);
      respond("set_hit_regions", null);
      respond("assist_send", null);
      respond("ui_flags", { ui_flags: { live_assist: true, "ui_v2.live": true } });
    });

    it("a practice out of Practice time stays on the card, stopped, until closed; nothing starts again by itself", async () => {
      respond("assist_start", { session_id: "as-q", auto_saved: true, mode: "fast", allowed_modes: ["fast"], seconds_left: 1800, practice: true });
      render(<AssistApp />);
      await act(flushAsync);
      for (const m of [PRACTICE_STARTED, PRACTICE_READY, question(1, "Tell me about yourself?"), BUDGET]) await act(() => emitEvent("assist:message", m));
      const stopped = await screen.findByTestId("practice-done");
      expect(screen.getByTestId("practice-stopped")).toHaveTextContent(PLAN_LINE);
      await act(flushAsync);
      expect(callsOf("assist_start")).toEqual([]);
      expect(callsOf("assist_send")).toEqual([]);
      expect(within(stopped).queryByRole("button", { name: "Practice again" })).toBeNull();
    });

    it("Next question sends practice_next once; Practice done stays until closed; Practice again starts the same prep", async () => {
      respond("assist_start", { session_id: "as-q", auto_saved: true, mode: "fast", allowed_modes: ["fast"], seconds_left: 1800, practice: true });
      render(<AssistApp />);
      await act(flushAsync);
      for (const m of [PRACTICE_STARTED, PRACTICE_READY, question(1, "Tell me about yourself?")]) await act(() => emitEvent("assist:message", m));
      const next = within(await screen.findByTestId("practice-question")).getByRole("button", { name: "Next question" });
      fireEvent.click(next);
      fireEvent.click(next);
      await act(flushAsync);
      expect(callsOf("assist_send")).toEqual([{ kind: "practice_next" }]);
      await act(() => emitEvent("assist:message", DONE));
      await act(() => emitEvent("assist:message", { type: "ended", reason: "practice_done", message: null }));
      // The session ended (its report is on the way); the card stays on Practice done, Practice again on it (card v2 has it
      // in the card's row under the summary, the card before it in the summary).
      await screen.findByTestId("practice-done");
      fireEvent.click(within(screen.getByTestId("assist-card")).getByRole("button", { name: "Practice again" }));
      await act(flushAsync);
      expect(callsOf("assist_start")).toEqual([{ prepId: "pr1", mode: null, practice: true, clientRef: null }]);
    });
  });
});
