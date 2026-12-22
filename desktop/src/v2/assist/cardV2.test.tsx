// CA-A2 (PLAN_CALL_ASSISTANT, wireframe 7.3): the Call Assistant's card v2 behind `ca_card_v2`. One row, Shorter · More
// detail · Go deeper with Help me now on the right; the rest in ⋯; the answer large with its key words tinted (never
// bracketed, never bold); nothing cut with "…"; the newest answer on top, older ones folded; the transcript hidden until
// asked for; Tab from the header to the answer, the chips and Help me now; English and Urdu, right to left.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { setNewNames } from "../../i18n/names";
import ur from "../../i18n/ur.json";
import type { AssistMessage } from "./adapter";
import AssistApp from "./AssistApp";
import { AssistCardV2, answerLines, chipsShown, groupByTurn, keyParts, modelLine, plainAnswer } from "./AssistCardV2";
import { EMPTY_CARD, cardReducer, type CardState } from "./card";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const catalogue = ur as Record<string, string>;
const play = (messages: readonly AssistMessage[], from: CardState = EMPTY_CARD) => messages.reduce(cardReducer, from);
const STARTED = { type: "started", session_id: "as-1", practice: false, mode: "balanced", allowed_modes: ["balanced", "fast"], meeting_type: "existing_client",
  title: "Mehran Foods call", source_app: "google_meet", started_at: new Date(Date.now() - 355_000).toISOString() } as unknown as AssistMessage;
const READY = { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced", "fast"], resumed: false, practice: false,
  meeting_type: "existing_client", thinking: { level: "less", model: "claude-haiku-5-5", first_words_ms: { less: 800, medium: 1500, more: 3000, measured: false } },
  rewrites: ["regenerate", "shorter", "detailed", "deeper", "translate"] } as AssistMessage;
const QUESTION: AssistMessage = { type: "turn", turn_id: "t1", channel: "other", text: "Why is the payment page still not done?", final: true };
const ANSWER = "You're right, I said last week. The payment company changed their API, so I rebuilt the ⟦checkout⟧ part. It's about 70% done, and it'll be ready by ⟦Thursday⟧ once I get the ⟦API keys⟧.";
const answered = (id: string, text: string, turn = "t1"): AssistMessage[] => [
  { type: "suggestion_start", suggestion_id: id, turn_id: turn, kind: "answer", speculative: false, replaces: null, mode: "balanced", model: "claude-haiku-5-5", draft: false },
  { type: "token", suggestion_id: id, text },
  { type: "suggestion_end", suggestion_id: id, status: "done" },
];
const SESSION = [STARTED, READY, QUESTION, ...answered("s1", ANSWER)];
const actions = () => ({ onSend: vi.fn(), onMode: vi.fn(), onHint: vi.fn(), onThinking: vi.fn(), onMute: vi.fn(), onHide: vi.fn(), onCopyConsent: vi.fn(),
  onStartOffer: vi.fn(), onDismissOffer: vi.fn(), onEndAndStart: vi.fn(), onKeepRunning: vi.fn(), onCopy: vi.fn(), onResetPlace: vi.fn() });
const card = (state: CardState = play(SESSION), a = actions(), hint: "natural" | "keywords" | "full" | "outline" = "natural") =>
  render(<AssistCardV2 state={state} hint={hint} muted={false} actions={a} />);
const row = () => screen.getByTestId("assist-card").querySelector(".el-assist__chips")!;
const openMenu = () => fireEvent.click(screen.getByRole("button", { name: "More" }));
const items = () => [...screen.getByRole("menu").querySelectorAll("[role^=menuitem]")].map((i) => i.textContent?.trim());

beforeEach(() => resetTauriMock());

describe("card v2's row and header", () => {
  it("one row: Shorter, More detail and Go deeper, Help me now on the right; no Thinking, rewrites switch, mode or hints label", () => {
    const a = actions();
    card(play(SESSION), a);
    const buttons = within(row()).getAllByRole("button");
    expect(buttons.map((b) => b.textContent)).toEqual(["Shorter", "More detail", "Go deeper", "Help me now"]);
    expect(buttons[3]).toHaveClass("el-assist__help");
    for (const b of buttons) fireEvent.click(b);
    expect(a.onSend.mock.calls.map((c) => c[0])).toEqual(["shorter", "detailed", "deeper", "help_now"]);
    // What leaves the card (D3): never in view.
    for (const gone of ["More rewrites", "Fewer rewrites", "Regenerate", "Professional", "Humanize", "Explain in Urdu", "Detailed"]) {
      expect(screen.queryByRole("button", { name: gone }), gone).toBeNull();
    }
    expect(screen.queryByRole("radiogroup", { name: "Thinking" })).toBeNull();
    expect(screen.queryByRole("button", { name: /^Mode:/ })).toBeNull();
    expect(screen.queryByRole("button", { name: /^Hints:/ })).toBeNull();
    expect(screen.getByTestId("assist-card").textContent).not.toMatch(/Balanced|Outline/);
    // At most four controls and ⋯ in the card's body; the header has its window's own (⋯, minimise, hide).
    const header = screen.getByTestId("assist-card").querySelector(".el-assist__bar")!;
    expect(within(header).getAllByRole("button").map((b) => b.getAttribute("aria-label"))).toEqual(["More", "Minimize the card", "Hide the card"]);
  });

  it("the header says the session: a live dot, its time and its name; the call's app when it has no name", () => {
    card();
    const session = screen.getByTestId("assist-session");
    expect(session.textContent).toMatch(/^5:5\d · Mehran Foods call$/);
    cleanup();
    const unnamed = play([{ ...STARTED, title: null } as unknown as AssistMessage, READY]);
    render(<AssistCardV2 state={unnamed} hint="natural" muted={false} actions={actions()} />);
    expect(screen.getByTestId("assist-session")).toHaveTextContent("Google Meet");
  });

  it("only the chips the relay takes (ready.rewrites), hidden otherwise; each waits for an answer; Captions only has no row", () => {
    const view = card(play([STARTED, READY]));
    for (const name of ["Shorter", "More detail", "Go deeper"]) expect(within(row()).getByRole("button", { name })).toBeDisabled();
    expect(within(row()).getByRole("button", { name: "Help me now" })).toBeEnabled();
    view.unmount();
    // Free or a practice: its relay leaves Go deeper out, so it never shows.
    const free = { ...READY, rewrites: ["regenerate", "shorter", "detailed"] } as AssistMessage;
    const freeView = card(play([STARTED, free, QUESTION, ...answered("s1", ANSWER)]));
    expect(within(row()).getAllByRole("button").map((b) => b.textContent)).toEqual(["Shorter", "More detail", "Help me now"]);
    freeView.unmount();
    // A relay before 1.9.0-t (no rewrites): Shorter, More detail with the answer controls, never Go deeper.
    const older = { ...READY, rewrites: undefined } as AssistMessage;
    const olderView = card(play([STARTED, older, QUESTION, ...answered("s1", ANSWER)]));
    expect(within(row()).getAllByRole("button").map((b) => b.textContent)).toEqual(["Shorter", "More detail", "Help me now"]);
    olderView.unmount();
    const oldest = { ...READY, rewrites: undefined, thinking: undefined } as AssistMessage;
    const oldestView = card(play([STARTED, oldest, QUESTION, ...answered("s1", ANSWER)]));
    expect(within(row()).getAllByRole("button").map((b) => b.textContent)).toEqual(["Shorter", "Help me now"]);
    oldestView.unmount();
    expect(chipsShown(["deeper"], false)).toEqual({ shorter: false, detailed: false, deeper: true });
    const captions = play([...SESSION, { type: "mode_changed", from: "balanced", to: "captions_only", reason: "budget" }]);
    render(<AssistCardV2 state={captions} hint="natural" muted={false} actions={actions()} />);
    expect(document.querySelector(".el-assist__chips")).toBeNull();
  });

  it("a busy speech engine says Starting… in the answer's place until the call is heard (CA-A9)", () => {
    card(play([STARTED, READY, { type: "stream_starting" }]));
    const body = screen.getByTestId("assist-answer");
    expect(within(body).getByText("Starting…")).toBeInTheDocument();
    expect(within(body).queryByText("Listening…")).toBeNull();
    expect(body.textContent).not.toMatch(/fail/i);
  });

  it("a start the server holds back before any session: Starting… and one way out, Stop; no Help me now or modes yet (CA-A9)", () => {
    const a = { ...actions(), onStopStart: vi.fn() };
    const view = render(<AssistCardV2 state={play([{ type: "stream_starting" }])} hint="natural" muted={false} actions={a} names />);
    const shown = screen.getByTestId("assist-card");
    expect(within(shown).getByText("Starting…").closest("[role=status]")).not.toBeNull();
    // One close control: Stop ends the start; no × beside it.
    expect(within(shown).getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent)).toEqual(["Stop Call Assistant"]);
    expect(shown.querySelector(".el-assist__chips")).toBeNull();
    expect(shown.textContent).not.toMatch(/fail|didn't start|Help me now/i);
    fireEvent.click(within(shown).getByRole("button", { name: "Stop Call Assistant" }));
    expect(a.onStopStart).toHaveBeenCalledOnce();
    expect(a.onHide).not.toHaveBeenCalled();
    // Without ca_names, the menus' old word.
    view.rerender(<AssistCardV2 state={play([{ type: "stream_starting" }])} hint="natural" muted={false} actions={a} />);
    expect(within(screen.getByTestId("assist-card")).getByRole("button", { name: "Stop Live Assist" })).toBeInTheDocument();
    // A window that can't stop a start still has ×.
    view.rerender(<AssistCardV2 state={play([{ type: "stream_starting" }])} hint="natural" muted={false} actions={actions()} names />);
    expect(within(screen.getByTestId("assist-card")).getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent)).toEqual(["Hide the card"]);
  });

  it("before a session × sits in the first row when the bar has nothing else to say: no empty band above a banner", () => {
    const a = actions();
    const active = play([
      { type: "session_active", session_id: "as-0", practice: true, text: "A practice is already running for you on this computer.", action: "End it and start this one" },
    ]);
    const view = render(<AssistCardV2 state={{ ...active, pendingStart: { prepId: null, clientRef: null } }} hint="natural" muted={false} actions={a} names />);
    const shown = screen.getByTestId("assist-card");
    expect(shown.querySelector(".el-assist__bar")).toBeNull();
    const banner = within(shown).getByRole("alert");
    expect(within(banner).getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent)).toEqual(["End it and start this one", "Keep running", "Hide the card"]);
    fireEvent.click(within(banner).getByRole("button", { name: "Hide the card" }));
    expect(a.onHide).toHaveBeenCalledOnce();
    // An offer with the privacy badge keeps its bar: × stays there.
    view.rerender(<AssistCardV2 state={play([{ type: "offer", prep_id: "p1", title: "Mehran Foods call", client_ref: "rec-1" } as AssistMessage])} hint="natural" muted={false} actions={a} badge={<span>badge</span>} offerBadge names />);
    const offer = screen.getByTestId("assist-card");
    expect(within(offer.querySelector<HTMLElement>(".el-assist__bar")!).getByRole("button", { name: "Hide the card" })).toBeInTheDocument();
    // Without it, × is at the end of the offer's question.
    view.rerender(<AssistCardV2 state={play([{ type: "offer", prep_id: "p1", title: "Mehran Foods call", client_ref: "rec-1" } as AssistMessage])} hint="natural" muted={false} actions={a} names />);
    const plain = screen.getByTestId("assist-card");
    expect(plain.querySelector(".el-assist__bar")).toBeNull();
    expect(within(plain.querySelector<HTMLElement>(".el-assist__lead")!).getByRole("button", { name: "Hide the card" })).toBeInTheDocument();
  });

  it("Tab goes from the header to the answer, then the chips and Help me now", () => {
    card();
    const order = [...screen.getByTestId("assist-card").querySelectorAll<HTMLElement>("button:not([disabled]), [tabindex='0']")]
      .map((el) => el.getAttribute("aria-label") ?? el.textContent?.trim() ?? "");
    const at = (name: string) => order.indexOf(name);
    expect(at("Hide the card")).toBeLessThan(at("Answer"));
    expect(at("Answer")).toBeLessThan(at("Shorter"));
    expect(at("Shorter")).toBeLessThan(at("More detail"));
    expect(at("Go deeper")).toBeLessThan(at("Help me now"));
  });
});

describe("card v2's answer", () => {
  it("the question in one small grey line, the answer large, its key words tinted and never bracketed or bold", () => {
    card();
    const answer = screen.getByTestId("assist-answer");
    expect(answer.querySelector(".el-assist__question")).toHaveTextContent("Why is the payment page still not done?");
    expect(answer.querySelector(".el-assist__answer")).toBeInTheDocument();
    expect([...answer.querySelectorAll("mark.el-assist__key")].map((m) => m.textContent)).toEqual(["checkout", "Thursday", "API keys"]);
    expect(answer.textContent).not.toMatch(/[⟦⟧]|\*\*/);
    expect(answer.querySelector("strong, b"), "tinted, not bold").toBeNull();
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    expect(css).toMatch(/\.el-assist__key \{ background: color-mix\(in srgb, var\(--el-role-accent-default\) 22%, var\(--el-role-bg-overlay\)\); color: inherit;/);
    expect(css, "never cut with an ellipsis").toMatch(/\.el-assist--v2 \.el-assist__question \{ margin: 0; white-space: normal; overflow: visible; \}/);
  });

  it("fills its window, which follows it (no empty band under a short answer); filled while pulled; ⋯ placed in the window and its own hit region; Urdu chips on their caption line; Earlier answers with the chevron; Report at caption weight", () => {
    card({ ...play(SESSION), suggestions: [...play(SESSION).suggestions, { id: "s0", turnId: "t0", kind: "answer", replaces: null, draft: false, speculative: false, text: "Earlier.", status: "done" }] });
    const shown = screen.getByTestId("assist-card");
    expect(shown).not.toHaveClass("el-assist--fit");
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    expect(css).toContain(".el-assist:not(.el-assist--offer, .el-assist--minimised) { block-size: 100%; }");
    expect(css).toContain(".el-assist-root[data-pulled] > .el-assist { block-size: 100%; }");
    expect(css).toMatch(/\.el-assist__menu--v2 \{\n  position: fixed;/);
    expect(css).toContain(".el-assist__chips:lang(ur) .el-button { min-block-size: calc(var(--el-text-urdu-caption-line) + var(--el-space-8)); padding-block: 0; line-height: var(--el-text-urdu-caption-line); }");
    expect(css).toContain(".el-feedback--compact .el-feedback__report-word { font-weight: var(--el-text-caption-weight); }");
    openMenu();
    expect(screen.getByRole("menu")).toHaveAttribute("data-hit");
    const earlier = screen.getByRole("button", { name: /Earlier answers/ });
    expect(earlier.textContent).not.toMatch(/[▾▸◂]/);
    expect(earlier.querySelector(".el-icon--directional svg")).not.toBeNull();
    expect(within(shown).getByRole("button", { name: "Report this answer" })).toHaveClass("el-feedback__report-word");
  });

  it("keyParts and plainAnswer: marks tinted while they stream in, and Copy answer has none", () => {
    expect(keyParts("ready by ⟦Thurs")).toEqual([{ text: "ready by Thurs", key: false }]);
    expect(keyParts("the **checkout** part")).toEqual([{ text: "the ", key: false }, { text: "checkout", key: true }, { text: " part", key: false }]);
    expect(plainAnswer("I rebuilt the ⟦checkout⟧ part.\nSay next: **Thursday**")).toBe("I rebuilt the checkout part.\nSay next: Thursday");
    expect(answerLines("One.\nTwo.\n- a\nSay next: b\nRoman Urdu: c").map((l) => l.kind)).toEqual(["said", "said", "bullet", "next", "language"]);
  });

  it("earlier answers to the same question stay together under it", () => {
    const s = (id: string, turnId: string | null) => ({ id, turnId, kind: "answer", replaces: null, draft: false, speculative: false, text: id, status: "done" }) as never;
    expect(groupByTurn([s("a", "t2"), s("b", "t1"), s("c", "t2"), s("d", null)]).map((g) => [g.turnId, g.answers.map((a: { id: string }) => a.id)]))
      .toEqual([["t2", ["a", "c"]], ["t1", ["b"]], [null, ["d"]]]);
  });

  it("the newest answer on top; older ones folded under Earlier answers (n), newest first", () => {
    const later: AssistMessage = { type: "turn", turn_id: "t2", channel: "other", text: "And the dashboard?", final: true };
    const third: AssistMessage = { type: "turn", turn_id: "t3", channel: "other", text: "Who tested it?", final: true };
    card(play([...SESSION, later, ...answered("s2", "The ⟦dashboard⟧ is done."), third, ...answered("s3", "I tested it with ⟦Bilal⟧.")]));
    expect(screen.getByTestId("assist-answer")).toHaveTextContent("I tested it with Bilal.");
    const fold = screen.getByRole("button", { name: /Earlier answers \(2\)/ });
    expect(fold).toHaveAttribute("aria-expanded", "false");
    expect(screen.queryByText("The dashboard is done.")).toBeNull();
    fireEvent.click(fold);
    const older = screen.getByTestId("assist-card").querySelectorAll(".el-assist__older-text");
    expect([...older].map((o) => o.textContent)).toEqual(["The dashboard is done.", ANSWER.replace(/[⟦⟧]/g, "")]);
  });

  it("the transcript is hidden until ⋯ › Show transcript", () => {
    card(play([...SESSION, { type: "turn", turn_id: "m1", channel: "me", text: "Sure.", final: true }]));
    expect(screen.queryByRole("list", { name: "Captions" })).toBeNull();
    openMenu();
    fireEvent.click(screen.getByRole("menuitemcheckbox", { name: "Show transcript" }));
    expect(within(screen.getByRole("list", { name: "Captions" })).getAllByRole("listitem").map((l) => l.textContent)).toEqual(["Them Why is the payment page still not done?", "Me Sure."]);
  });
});

describe("card v2's ⋯", () => {
  it("holds New answer, Style, Explain the question, Copy answer, the transcript, Mute, the recording notice, Reset position, and the model as information", () => {
    const a = actions();
    card(play(SESSION), a);
    openMenu();
    // The recording notice has one name everywhere: "Say this at the start" (the prep page's).
    expect(items()).toEqual(["New answer", "Style ›", "Explain the question in ›", "Copy answer", "Show transcript", "Mute 60 s", "Copy “Say this at the start”", "Reset position"]);
    expect(screen.getByTestId("assist-model")).toHaveTextContent("Model: Light");
    expect(screen.getByTestId("assist-model").closest("button"), "information only").toBeNull();
    fireEvent.click(screen.getByRole("menuitem", { name: "New answer" }));
    expect(a.onSend).toHaveBeenCalledWith("regenerate");
    openMenu();
    fireEvent.click(screen.getByRole("menuitem", { name: "Copy answer" }));
    expect(a.onCopy).toHaveBeenCalledWith(ANSWER.replace(/[⟦⟧]/g, ""));
    openMenu();
    fireEvent.click(screen.getByRole("menuitemcheckbox", { name: "Mute 60 s" }));
    expect(a.onMute).toHaveBeenCalled();
    openMenu();
    fireEvent.click(screen.getByRole("menuitem", { name: "Copy “Say this at the start”" }));
    expect(a.onCopyConsent).toHaveBeenCalled();
  });

  it("puts the model and the minutes left first, as information, so a short window never cuts them; its rows at the floating menus' height, Urdu's on its own line", () => {
    render(<AssistCardV2 state={{ ...play(SESSION), budget: { left: 240 * 60, total: 300 * 60 } }} hint="natural" muted={false} actions={actions()} />);
    openMenu();
    const kids = [...screen.getByRole("menu").children];
    expect(kids.slice(0, 3).map((k) => k.getAttribute("data-testid") ?? k.getAttribute("role"))).toEqual(["assist-model", "assist-minutes", "separator"]);
    expect(kids[3]).toHaveAccessibleName("New answer");
    expect(screen.getByTestId("assist-minutes")).toHaveTextContent("240 Live Assist minutes left this month");
    expect(screen.getByRole("menuitem", { name: "New answer" }), "the keyboard goes to the first item, past the information").toHaveFocus();
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    expect(css).toContain(".el-assist__menu--v2 > .el-assist__item { min-block-size: var(--el-component-pill-menu-item-height); }");
    expect(css).toContain(".el-assist__menu--v2:lang(ur) > .el-assist__item { line-height: var(--el-text-urdu-body-line); }");
    expect(css).toContain(".el-assist__menu--v2 > * { flex: none; }");
    expect(css, "lifted over the header in a short window").toContain("- var(--el-assist-menu-lift, var(--el-space-0)));");
  });

  it("says the minutes left by the assistant's name: 240 Call Assistant minutes left this month", () => {
    const left = { ...play(SESSION), budget: { left: 240 * 60, total: 300 * 60 } };
    setNewNames(true);
    try {
      render(<AssistCardV2 state={left} hint="natural" muted={false} actions={actions()} names />);
      openMenu();
      expect(screen.getByRole("menu")).toHaveTextContent("240 Call Assistant minutes left this month");
    } finally {
      setNewNames(false);
    }
    cleanup();
    render(<AssistCardV2 state={{ ...left, budget: { left: 60, total: 300 * 60 } }} hint="natural" muted={false} actions={actions()} />);
    openMenu();
    expect(screen.getByRole("menu")).toHaveTextContent("1 Live Assist minute left this month");
  });

  it("Style: Natural ✓, Key words only, Professional (the full answer); Explain the question in Urdu, Roman Urdu or Arabic", () => {
    const a = actions();
    card(play(SESSION), a);
    openMenu();
    fireEvent.click(screen.getByRole("menuitem", { name: /^Style/ }));
    const styles = within(screen.getByRole("menu")).getAllByRole("menuitemradio");
    expect(styles.map((s) => [s.textContent, s.getAttribute("aria-checked")])).toEqual([["Natural", "true"], ["Key words only", "false"], ["Professional", "false"]]);
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Professional" }));
    expect(a.onHint).toHaveBeenCalledWith("full");
    openMenu();
    fireEvent.click(screen.getByRole("menuitem", { name: /^Explain the question in/ }));
    for (const name of ["Urdu", "Roman Urdu", "Arabic"]) {
      fireEvent.click(screen.getByRole("menuitem", { name }));
      openMenu();
      fireEvent.click(screen.getByRole("menuitem", { name: /^Explain the question in/ }));
    }
    expect(a.onSend.mock.calls.map((c) => c[0])).toEqual(["translate", "translate_roman_urdu", "translate_arabic"]);
  });

  it("the model as the plan's choice names it", () => {
    expect([modelLine("claude-haiku-5-5"), modelLine("claude-sonnet-5-5"), modelLine("claude-opus-5-5"), modelLine("gpt-oss-120b"), modelLine(null)])
      .toEqual(["Model: Light", "Model: Standard", "Model: Best", "Model: Light", null]);
  });

  it("no warning line about interviews, on any meeting (decision D9)", () => {
    card(play([{ ...STARTED, meeting_type: "interview" } as unknown as AssistMessage, READY, QUESTION, ...answered("s1", ANSWER)]));
    expect(screen.queryByRole("note")).toBeNull();
    expect(screen.getByTestId("assist-card").textContent).not.toMatch(/interviews don't allow/);
  });
});

describe("card v2's ⋯ by keyboard and pointer", () => {
  it("opens with its first item focused, moves with the arrow keys, closes on a press outside, and gives the keyboard back to ⋯", () => {
    card();
    const more = screen.getByRole("button", { name: "More" });
    fireEvent.click(more);
    const menu = screen.getByRole("menu");
    expect(document.activeElement).toBe(within(menu).getByRole("menuitem", { name: "New answer" }));
    fireEvent.keyDown(menu, { key: "ArrowDown" });
    expect(document.activeElement).toHaveTextContent(/^Style/);
    fireEvent.keyDown(menu, { key: "End" });
    expect(document.activeElement).toHaveTextContent("Reset position");
    fireEvent.keyDown(menu, { key: "ArrowDown" });
    expect(document.activeElement, "round to the first").toHaveTextContent("New answer");
    fireEvent.pointerDown(screen.getByTestId("assist-answer"));
    expect(screen.queryByRole("menu")).toBeNull();
    expect(document.activeElement).toBe(more);
  });

  it("shows a style kept from the card before (Outline) ticked; Explain the question once a question was asked", () => {
    card(play([STARTED, READY, QUESTION]), actions(), "outline");
    openMenu();
    expect(screen.getByRole("menuitem", { name: /^Explain the question in/ }), "a question, no answer yet").toBeEnabled();
    fireEvent.click(screen.getByRole("menuitem", { name: /^Style/ }));
    const styles = [...screen.getByRole("menu").querySelectorAll("[role=menuitemradio]")].map((s) => [s.textContent, s.getAttribute("aria-checked")]);
    expect(styles).toEqual([["Natural", "false"], ["Key words only", "false"], ["Professional", "false"], ["Outline", "true"]]);
    cleanup();
    card(play([STARTED, READY]));
    openMenu();
    expect(screen.getByRole("menuitem", { name: /^Explain the question in/ }), "nothing asked yet").toBeDisabled();
  });
});

describe("card v2's key words in the dark", () => {
  it("their tint shows on the card in both themes, and the words on it read at 4.5:1 or more", () => {
    const tokens = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "..", "tokens.css"), "utf8");
    const dark = tokens.slice(tokens.indexOf(":root[data-theme=\"dark\"]"));
    const hex = (css: string, name: string) => /#([0-9a-f]{6})/i.exec(css.slice(css.indexOf(`${name}:`)))![1];
    const rgb = (h: string) => [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16));
    const lum = (c: number[]) => {
      const [r, g, b] = c.map((v) => { const s = v / 255; return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4; });
      return 0.2126 * r + 0.7152 * g + 0.0722 * b;
    };
    const ratio = (a: number[], b: number[]) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
    for (const [theme, css] of [["light", tokens], ["dark", dark]] as const) {
      const accent = rgb(hex(css, "--el-role-accent-default"));
      const card = rgb(hex(css, "--el-role-bg-overlay"));
      const text = rgb(hex(css, "--el-role-text-primary"));
      const tint = accent.map((a, i) => Math.round(a * 0.22 + card[i] * 0.78));
      expect(ratio(text, tint), `${theme}: the words on the tint`).toBeGreaterThanOrEqual(4.5);
      expect(ratio(tint, card), `${theme}: the tint shows on the card`).toBeGreaterThan(1.25);
    }
  });
});

describe("card v2 in Urdu", () => {
  it("its header, row and ⋯ in Urdu, right to left; the session's name and the answer as they are", async () => {
    resetLanguageForTests(catalogue);
    try {
      await act(() => setLanguage("ur", { root: false }));
      card();
      const words = within(row()).getAllByRole("button").map((b) => b.textContent);
      expect(words).toEqual([catalogue["Shorter"], catalogue["More detail"], catalogue["Go deeper"], catalogue["Help me now"]]);
      expect(words).toEqual(["مختصر", "مزید تفصیل", "گہرائی میں", "ابھی مدد کریں"]);
      fireEvent.click(screen.getByRole("button", { name: catalogue["More"] }));
      for (const item of items()) expect(stripIsolates(item ?? "").replace("›", ""), item).not.toMatch(/[A-Za-z]/);
      expect(stripIsolates(screen.getByTestId("assist-model").textContent ?? "")).toBe("ماڈل: ہلکا");
      expect(screen.getByTestId("assist-session")).toHaveTextContent("Mehran Foods call");
      expect([...screen.getByTestId("assist-answer").querySelectorAll("mark")].map((m) => m.textContent)).toEqual(["checkout", "Thursday", "API keys"]);
    } finally {
      resetLanguageForTests();
    }
  });
});

describe("a new question while I speak (1.10.0 new_question)", () => {
  const V2 = { ...EMPTY_CARD, offersShow: true };
  const ASKED: AssistMessage[] = [
    { type: "turn", turn_id: "t2", channel: "other", text: "And the price for the second phase?", final: true },
    { type: "new_question", suggestion_id: "s2", turn_id: "t2" },
    { type: "suggestion_start", suggestion_id: "s2", turn_id: "t2", kind: "answer", speculative: false, replaces: null, mode: "balanced", model: "m", draft: false },
    { type: "token", suggestion_id: "s2", text: "The second phase is 40,000 rupees." },
  ];
  const reading = play(SESSION, V2);
  const asked = play(ASKED, reading);
  const textOf = (state: CardState) => state.suggestions.find((x) => x.id === state.shownId)?.text;

  it("waits off the card while I read, and takes it when I stop speaking", () => {
    expect(asked.shownId, "what I'm reading stays").toBe("s1");
    expect(asked.waitingId).toBe("s2");
    const stopped = play([{ type: "me_stopped" }], asked);
    expect(stopped.shownId).toBe("s2");
    expect(textOf(stopped)).toBe("The second phase is 40,000 rupees.");
    expect(stopped.waitingId).toBeNull();
    // A stop with nothing waiting changes nothing.
    expect(cardReducer(reading, { type: "me_stopped" })).toBe(reading);
  });

  it("one waits at a time: a newer question's answer takes the card and its place; it goes with its answer", () => {
    const newer = play([{ type: "suggestion_start", suggestion_id: "s3", turn_id: "t3", kind: "answer", speculative: false, replaces: null, mode: "balanced", model: "m", draft: false }], asked);
    expect([newer.shownId, newer.waitingId]).toEqual(["s3", null]);
    const swapped = play([{ type: "new_question", suggestion_id: "s4", turn_id: "t4" }], asked);
    expect(swapped.waitingId, "the newest question waits").toBe("s4");
    for (const [name, end] of [
      ["skip", { type: "skip", suggestion_id: "s2", turn_id: "t2" }],
      ["failure", { type: "error", code: "provider_timeout", message: "", retry: true, suggestion_id: "s2", in_reply_to: null, fatal: false }],
      ["cancelled", { type: "suggestion_end", suggestion_id: "s2", status: "cancelled" }],
      ["superseded", { type: "suggestion_end", suggestion_id: "s2", status: "superseded" }],
      ["lost stream", { ...READY, resumed: true }],
    ] as [string, AssistMessage][]) {
      const gone = play([end], asked);
      expect([gone.waitingId, gone.shownId], name).toEqual([null, "s1"]);
    }
    // Done, it still waits for me.
    expect(play([{ type: "suggestion_end", suggestion_id: "s2", status: "done" }], asked).waitingId).toBe("s2");
    // With nothing on the card to read, it takes the card as it starts.
    expect(play(ASKED, play([STARTED, READY], V2)).shownId).toBe("s2");
  });

  it("a later session in the same window still waits: a new start after an ended one keeps Show", () => {
    const ended = play([{ type: "ended", reason: "closed", message: null }], asked);
    for (const [name, start] of [
      ["its busy start first", [{ type: "stream_starting" }, { ...STARTED, session_id: "as-2" }]],
      ["started at once", [{ ...STARTED, session_id: "as-2" }]],
    ] as [string, AssistMessage[]][]) {
      const next = play([...start, { ...READY, session_id: "as-2" }, QUESTION, ...answered("s1", ANSWER)], ended);
      expect(next.offersShow, name).toBe(true);
      const waits = play(ASKED, next);
      expect([waits.shownId, waits.waitingId], name).toEqual(["s1", "s2"]);
    }
    expect(play([{ type: "stream_starting" }], ended).offersShow).toBe(true);
  });

  it("the bar says the question once, Show brings the answer, and it is no earlier answer", () => {
    const a = { ...actions(), onShowWaiting: vi.fn() };
    // An earlier answer (s0), the one I'm reading (s1), and the new question's (s2), finished, waiting beside.
    const before = play([STARTED, READY, ...answered("s0", "An older answer.", "t0"), QUESTION, ...answered("s1", ANSWER)], V2);
    const waiting = play([...ASKED, { type: "suggestion_end", suggestion_id: "s2", status: "done" }], before);
    expect([waiting.shownId, waiting.waitingId]).toEqual(["s1", "s2"]);
    const view = card(waiting, a);
    const bar = screen.getByTestId("assist-new-question");
    expect(within(bar).getByRole("status")).toHaveTextContent("New question: And the price for the second phase?");
    // Said once: the question's caption changing afterwards doesn't make the bar say it again.
    view.rerender(<AssistCardV2 state={{ ...waiting, turns: { ...waiting.turns, t2: "And the price for the second phase, roughly?" } }} hint="natural" muted={false} actions={a} />);
    expect(within(screen.getByTestId("assist-new-question")).getByRole("status")).toHaveTextContent(/^New question: And the price for the second phase\?$/);
    fireEvent.click(within(bar).getByRole("button", { name: "Show" }));
    expect(a.onShowWaiting).toHaveBeenCalledTimes(1);
    expect(document.activeElement, "the focus goes to the answer, not lost with the bar").toBe(screen.getByTestId("assist-answer"));
    expect(screen.getByRole("button", { name: /Earlier answers \(1\)/ }), "the waiting answer is not counted").toBeInTheDocument();
    expect(play([{ type: "show_waiting" }], waiting).shownId).toBe("s2");
  });

  it("the bar going by itself while the keyboard is on Show puts the focus on the answer; on anything else it stays there", () => {
    const a = { ...actions(), onShowWaiting: vi.fn() };
    const before = play([STARTED, READY, QUESTION, ...answered("s1", ANSWER)], V2);
    const waiting = play([...ASKED, { type: "suggestion_end", suggestion_id: "s2", status: "done" }], before);
    const shownByItself = play([{ type: "show_waiting" }], waiting);
    const view = card(waiting, a);
    within(screen.getByTestId("assist-new-question")).getByRole("button", { name: "Show" }).focus();
    // I stopped speaking: the answer shows without Show, and the bar with its button goes.
    view.rerender(<AssistCardV2 state={shownByItself} hint="natural" muted={false} actions={a} />);
    expect(screen.queryByTestId("assist-new-question")).toBeNull();
    expect(document.activeElement, "never lost to the page").toBe(screen.getByTestId("assist-answer"));
    // The keyboard elsewhere (⋯): it stays there.
    view.rerender(<AssistCardV2 state={waiting} hint="natural" muted={false} actions={a} />);
    const more = screen.getByRole("button", { name: "More" });
    within(screen.getByTestId("assist-new-question")).getByRole("button", { name: "Show" }).focus();
    more.focus();
    view.rerender(<AssistCardV2 state={shownByItself} hint="natural" muted={false} actions={a} />);
    expect(document.activeElement).toBe(more);
  });

  it("the bar comes under the answer and its feedback row, in the scroll area: nothing being read moves for it", () => {
    const before = play([STARTED, READY, ...answered("s0", "An older answer.", "t0"), QUESTION, ...answered("s1", ANSWER)], V2);
    card(play([...ASKED, { type: "suggestion_end", suggestion_id: "s2", status: "done" }], before));
    const bar = screen.getByTestId("assist-new-question");
    const answer = screen.getByTestId("assist-answer");
    const feedback = within(answer).getByRole("group", { name: "How was this answer?" });
    for (const above of [answer, feedback]) expect(above.compareDocumentPosition(bar) & Node.DOCUMENT_POSITION_FOLLOWING, "after the answer").toBeTruthy();
    expect(answer.contains(bar), "never inside the answer's own scroll, where a long answer hides it").toBe(false);
    expect(bar.parentElement).toHaveClass("el-assist__scroll");
    expect(bar.parentElement?.lastElementChild).toBe(bar);
  });

  it("the bar in Urdu", async () => {
    const before = play([STARTED, READY, ...answered("s0", "An older answer.", "t0"), QUESTION, ...answered("s1", ANSWER)], V2);
    resetLanguageForTests(catalogue);
    try {
      await act(() => setLanguage("ur", { root: false }));
      card(play(ASKED, before));
      const bar = screen.getByTestId("assist-new-question");
      expect(stripIsolates(within(bar).getByRole("status").textContent ?? "")).toBe(catalogue["New question: :question"].replace(":question", "And the price for the second phase?"));
      expect(within(bar).getByRole("button", { name: catalogue["Show"] })).toBeInTheDocument();
    } finally {
      resetLanguageForTests();
    }
  });

  it("in the window: Show and stopping speaking bring the answer in; with the flag off it shows at once", async () => {
    respond("assist_state", null);
    respond("set_hit_regions", null);
    respond("ui_flags", { ui_flags: { live_assist: true, ca_card_v2: true } });
    const view = render(<AssistApp />);
    await act(flushAsync);
    for (const m of [...SESSION, ...ASKED]) await act(() => emitEvent("assist:message", m));
    expect(screen.getByTestId("assist-answer")).toHaveTextContent("70% done");
    fireEvent.click(within(screen.getByTestId("assist-new-question")).getByRole("button", { name: "Show" }));
    expect(screen.getByTestId("assist-answer")).toHaveTextContent("The second phase is 40,000 rupees.");
    expect(screen.queryByTestId("assist-new-question")).toBeNull();
    expect(document.activeElement).toBe(screen.getByTestId("assist-answer"));
    view.unmount();
    const again = render(<AssistApp />);
    await act(flushAsync);
    for (const m of [...SESSION, ...ASKED]) await act(() => emitEvent("assist:message", m));
    expect(screen.getByTestId("assist-new-question")).toBeInTheDocument();
    await act(() => emitEvent("assist:message", { type: "me_stopped" }));
    expect(screen.getByTestId("assist-answer")).toHaveTextContent("The second phase is 40,000 rupees.");
    again.unmount();
    respond("ui_flags", { ui_flags: { live_assist: true } });
    render(<AssistApp />);
    await act(flushAsync);
    for (const m of [...SESSION, ...ASKED]) await act(() => emitEvent("assist:message", m));
    const old = screen.getByTestId("assist-card");
    expect(old, "the old card shows it as it starts").toHaveTextContent("The second phase is 40,000 rupees.");
    expect(old).not.toHaveTextContent("70% done");
    expect(screen.queryByTestId("assist-new-question")).toBeNull();
  });
});

describe("the assist window with ca_card_v2", () => {
  it("shows card v2 while the flag is on, and the card before it while off", async () => {
    respond("assist_state", null);
    respond("set_hit_regions", null);
    respond("ui_flags", { ui_flags: { live_assist: true, ca_card_v2: true, ca_names: true } });
    respond("assist_send", null);
    const view = render(<AssistApp />);
    await act(flushAsync);
    for (const m of SESSION) await act(() => emitEvent("assist:message", m));
    expect(screen.getByRole("region", { name: "Call Assistant" })).toBeInTheDocument();
    // ⋯'s Esc closes ⋯ first, never the card; the next Esc hides the card.
    respond("assist_card_hide", null);
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    fireEvent.keyDown(window, { key: "Escape" });
    await act(flushAsync);
    expect(screen.queryByRole("menu")).toBeNull();
    expect(callsOf("assist_card_hide"), "the card stays").toHaveLength(0);
    fireEvent.click(within(row()).getByRole("button", { name: "Go deeper" }));
    await act(flushAsync);
    expect(callsOf("assist_send")).toEqual([{ kind: "deeper" }]);
    view.unmount();
    respond("ui_flags", { ui_flags: { live_assist: true, ca_card_v2: true } });
    const unnamed = render(<AssistApp />);
    await act(flushAsync);
    for (const m of SESSION) await act(() => emitEvent("assist:message", m));
    expect(screen.getByRole("region", { name: "Live Assist" }), "the name is ca_names', not the card's").toBeInTheDocument();
    unnamed.unmount();
    respond("ui_flags", { ui_flags: { live_assist: true } });
    render(<AssistApp />);
    await act(flushAsync);
    for (const m of SESSION) await act(() => emitEvent("assist:message", m));
    expect(screen.getByRole("region", { name: "Live Assist" })).toBeInTheDocument();
  });
});
