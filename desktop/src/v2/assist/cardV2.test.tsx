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
import ur from "../../i18n/ur.json";
import type { AssistMessage } from "./adapter";
import AssistApp from "./AssistApp";
import { AssistCardV2, answerLines, chipsShown, groupByTurn, keyParts, modelLine, plainAnswer } from "./AssistCardV2";
import { EMPTY_CARD, PLAN_LINE_MS, cardReducer, planLineWords, tierPlans, type CardState } from "./card";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import type { Entitlements } from "../../lib/ipc";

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
    // A relay that leaves Go deeper out without saying the plan's limits (before 1.10.1): it never shows (Free on a
    // 1.10.1 relay keeps it, below).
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

  it("a start the server holds back before any session: Starting…, Stop and Hide; no Help me now or modes yet (CA-A9)", () => {
    const a = { ...actions(), onStopStart: vi.fn() };
    const view = render(<AssistCardV2 state={play([{ type: "stream_starting" }])} hint="natural" muted={false} actions={a} names />);
    const shown = screen.getByTestId("assist-card");
    expect(within(shown).getByText("Starting…").closest("[role=status]")).not.toBeNull();
    expect(within(shown).getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent)).toEqual(["Stop Call Assistant", "Hide the card"]);
    expect(shown.querySelector(".el-assist__chips")).toBeNull();
    expect(shown.textContent).not.toMatch(/fail|didn't start|Help me now/i);
    // Stop ends the start; × only hides the card.
    fireEvent.click(within(shown).getByRole("button", { name: "Stop Call Assistant" }));
    expect(a.onStopStart).toHaveBeenCalledOnce();
    expect(a.onHide).not.toHaveBeenCalled();
    fireEvent.click(within(shown).getByRole("button", { name: "Hide the card" }));
    expect(a.onHide).toHaveBeenCalledOnce();
    // Without ca_names, the menus' old word.
    view.rerender(<AssistCardV2 state={play([{ type: "stream_starting" }])} hint="natural" muted={false} actions={a} />);
    expect(within(screen.getByTestId("assist-card")).getByRole("button", { name: "Stop Live Assist" })).toBeInTheDocument();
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
    expect(items()).toEqual(["New answer", "Style ›", "Explain the question in ›", "Copy answer", "Show transcript", "Mute for 60 s", "Copy recording notice", "Reset position"]);
    expect(screen.getByTestId("assist-model")).toHaveTextContent("Model: Light");
    expect(screen.getByTestId("assist-model").closest("button"), "information only").toBeNull();
    fireEvent.click(screen.getByRole("menuitem", { name: "New answer" }));
    expect(a.onSend).toHaveBeenCalledWith("regenerate");
    openMenu();
    fireEvent.click(screen.getByRole("menuitem", { name: "Copy answer" }));
    expect(a.onCopy).toHaveBeenCalledWith(ANSWER.replace(/[⟦⟧]/g, ""));
    openMenu();
    fireEvent.click(screen.getByRole("menuitemcheckbox", { name: "Mute for 60 s" }));
    expect(a.onMute).toHaveBeenCalled();
    openMenu();
    fireEvent.click(screen.getByRole("menuitem", { name: "Copy recording notice" }));
    expect(a.onCopyConsent).toHaveBeenCalled();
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

// V23-21: Free's card shows Go deeper on a 1.10.1 relay (which leaves `deeper` out of its rewrites on Free); its press sends
// the `deeper` rewrite, as on the phone, and the relay's `upgrade_hint` is one quiet line by the chips (never in the
// answer, never an error, nothing writing), which goes after 8 s or with Keep fast answers.
const FREE_READY = { ...READY, rewrites: ["regenerate", "shorter", "detailed", "translate"], features: ["go_deeper", "plan_limits", "prep"] } as AssistMessage;
const FREE = [STARTED, FREE_READY, QUESTION, ...answered("s1", ANSWER)];
const HINT: AssistMessage = { type: "upgrade_hint", code: "tier_locked", tier: "standard" };
const offered = (key: string, name: string, tiers: string[]) => ({ key, name, badge: null, color: null, price: null, description: null, features: [], limits: {}, call_assistant: { tiers, features: [] } });
const PLANS = [offered("free", "Free", ["light"]), offered("pro", "Pro", ["light", "standard"]), offered("business", "Business", ["light", "standard", "best"])];
const ENTITLEMENTS = { plan: null, features: {}, limits: {}, engines: [], transcription_key: null, upgrade_request: null, plans: PLANS } as unknown as Entitlements;
const planLine = () => screen.queryByTestId("assist-plan-line");

describe("the plan's line for Go deeper (V23-21)", () => {
  it("Free on a relay that says the plan's limits shows Go deeper, and its press sends the deeper rewrite, as Pro's does", () => {
    const a = actions();
    const view = card(play(FREE), a);
    expect(within(row()).getAllByRole("button").map((b) => b.textContent)).toEqual(["Shorter", "More detail", "Go deeper", "Help me now"]);
    fireEvent.click(within(row()).getByRole("button", { name: "Go deeper" }));
    expect(a.onSend.mock.calls.map((c) => c[0])).toEqual(["deeper"]);
    view.unmount();
    // Without an answer it waits, as every chip does (the relay has nothing to go deeper on).
    const waiting = card(play([STARTED, FREE_READY]));
    expect(within(row()).getByRole("button", { name: "Go deeper" })).toBeDisabled();
    waiting.unmount();
    // A practice, and a relay before 1.10.1, still leave it out.
    expect(chipsShown(["shorter"], true, ["go_deeper", "plan_limits"], true).deeper).toBe(false);
    expect(chipsShown(["shorter"], true, ["go_deeper"], false).deeper).toBe(false);
    expect(chipsShown(["shorter"], true, null, false).deeper).toBe(false);
    expect(chipsShown(null, true, ["go_deeper", "plan_limits"], false).deeper).toBe(false);
    expect(chipsShown(["shorter"], true, ["go_deeper", "plan_limits"], false)).toEqual({ shorter: true, detailed: false, deeper: true });
    expect(chipsShown(["shorter", "deeper"], true, ["go_deeper", "plan_limits"], false)).toEqual({ shorter: true, detailed: false, deeper: true });
    // The chip is one button whatever the plan: the same rewrite, the relay decides.
    const source = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "AssistCardV2.tsx"), "utf8");
    expect(source).not.toContain("go_deeper");
  });

  it("the line says the tier and the plan it comes with, and offers See plans and Keep fast answers; nothing writes meanwhile", () => {
    const a = { ...actions(), onPlans: vi.fn(), onKeepFast: vi.fn() };
    const state = play([...FREE, HINT]);
    render(<AssistCardV2 state={state} hint="natural" muted={false} actions={a} tierPlans={tierPlans(PLANS)} />);
    const line = planLine()!;
    // Read out from the card's own status box, there before the line came; the line itself is not a second one.
    expect(screen.getByTestId("assist-plan-status")).toHaveTextContent("Go deeper uses the Standard model, which comes with Pro.");
    expect(line).not.toHaveAttribute("role");
    expect(line).not.toHaveClass("el-field__error");
    expect(line.querySelector("span")).toHaveTextContent("Go deeper uses the Standard model, which comes with Pro.");
    fireEvent.click(within(line).getByRole("button", { name: "See plans" }));
    fireEvent.click(within(line).getByRole("button", { name: "Keep fast answers" }));
    expect([a.onPlans.mock.calls.length, a.onKeepFast.mock.calls.length]).toEqual([1, 1]);
    // The answer stays as it was, the chips open; no "writing", no error.
    expect(screen.getByTestId("assist-answer")).toHaveTextContent("You're right, I said last week.");
    expect(screen.queryByText("Writing a suggestion")).toBeNull();
    expect(screen.queryByRole("alert")).toBeNull();
    expect(within(row()).getByRole("button", { name: "Shorter" })).toBeEnabled();
    expect(state.suggestions.map((x) => x.status)).toEqual(["done"]);
  });

  it("says each code in its own words, used up without Keep fast answers; screen help's own and unknown codes say nothing", () => {
    const plans = tierPlans(PLANS);
    expect(plans).toEqual({ standard: "Pro", best: "Business" });
    expect(planLineWords({ code: "tier_locked", tier: "best" }, plans).text).toBe("Go deeper uses the Best model, which comes with Business.");
    expect(planLineWords({ code: "deeper_used_up", tier: "standard" }, plans)).toEqual({ text: "Go deeper is used up for now. Fast answers continue.", keepFast: false });
    // No plan on offer is known: the line still says what isn't in the plan.
    expect(planLineWords({ code: "tier_locked", tier: "standard" }, {}).text).toBe("Go deeper isn't in your plan.");
    expect(planLineWords({ code: "tier_locked", tier: "best" }, {}).text).toBe("The Best model isn't in your plan.");
    expect(play([...FREE, { type: "upgrade_hint", code: "tier_locked", tier: "standard", feature: "screen_help" }]).planLine).toBeNull();
    expect(play([...FREE, { type: "upgrade_hint", code: "something_new" }]).planLine).toBeNull();
    const two = play([...FREE, HINT, { type: "upgrade_hint", code: "deeper_used_up", tier: "best" }]).planLine;
    expect(two).toEqual({ code: "deeper_used_up", tier: "best", n: 2 });
    expect(play([...FREE, HINT, { ...STARTED, session_id: "as-2" } as AssistMessage]).planLine, "a new session starts without it").toBeNull();
    // Every line has its Urdu.
    for (const words of ["Go deeper uses the Standard model, which comes with :plan.", "Go deeper uses the Best model, which comes with :plan.", "Go deeper isn't in your plan.",
      "The Best model isn't in your plan.", "Go deeper is used up for now. Fast answers continue.", "Keep fast answers", "See plans"]) {
      expect(catalogue[words], words).toBeTruthy();
      expect(catalogue[words].replace(":plan", "")).not.toMatch(/[A-Za-z]/);
    }
  });

  it("is read out from a status box the card always has, which holds the line's words only while it shows", () => {
    const view = render(<AssistCardV2 state={play(FREE)} hint="natural" muted={false} actions={actions()} tierPlans={{ standard: "Pro" }} />);
    const status = screen.getByTestId("assist-plan-status");
    expect(status).toHaveAttribute("role", "status");
    expect(status).toHaveClass("el-visually-hidden");
    expect(status).toHaveTextContent(/^$/);
    view.rerender(<AssistCardV2 state={play([...FREE, HINT])} hint="natural" muted={false} actions={actions()} tierPlans={{ standard: "Pro" }} />);
    expect(screen.getByTestId("assist-plan-status"), "the same box, so its change is read out").toBe(status);
    expect(status).toHaveTextContent("Go deeper uses the Standard model, which comes with Pro.");
    view.rerender(<AssistCardV2 state={play(FREE)} hint="natural" muted={false} actions={actions()} tierPlans={{ standard: "Pro" }} />);
    expect(screen.getByTestId("assist-plan-status")).toBe(status);
    expect(status).toHaveTextContent(/^$/);
    // Minimised, the box stays (the line comes all the same).
    fireEvent.click(screen.getByRole("button", { name: "Minimize the card" }));
    view.rerender(<AssistCardV2 state={play([...FREE, HINT])} hint="natural" muted={false} actions={actions()} tierPlans={{ standard: "Pro" }} />);
    expect(screen.getByTestId("assist-plan-status")).toHaveTextContent("Go deeper uses the Standard model, which comes with Pro.");
  });

  it("says when the pointer or focus is in the line; Keep fast answers, or the line going with focus in it, moves focus to Go deeper", () => {
    const a = { ...actions(), onPlans: vi.fn(), onKeepFast: vi.fn(), onPlanLineHold: vi.fn() };
    const shown = (s: CardState) => <AssistCardV2 state={s} hint="natural" muted={false} actions={a} tierPlans={{ standard: "Pro" }} />;
    const view = render(shown(play([...FREE, HINT])));
    const held = () => a.onPlanLineHold.mock.calls.map((c) => c[0]);
    fireEvent.pointerEnter(planLine()!);
    fireEvent.pointerLeave(planLine()!);
    expect(held()).toEqual([true, false]);
    a.onPlanLineHold.mockClear();
    const plans = within(planLine()!).getByRole("button", { name: "See plans" });
    const keep = within(planLine()!).getByRole("button", { name: "Keep fast answers" });
    act(() => plans.focus());
    act(() => keep.focus());
    expect(held(), "moving between its buttons keeps it held").toEqual([true]);
    const shorter = within(row()).getByRole("button", { name: "Shorter" });
    act(() => shorter.focus());
    expect(held()).toEqual([true, false]);
    // The line goes with focus elsewhere: focus stays where it is.
    view.rerender(shown(play(FREE)));
    expect(document.activeElement).toBe(shorter);
    // The line goes with focus in it: focus goes to Go deeper, never to the page.
    view.rerender(shown(play([...FREE, HINT])));
    act(() => within(planLine()!).getByRole("button", { name: "See plans" }).focus());
    view.rerender(shown(play(FREE)));
    expect(planLine()).toBeNull();
    expect(document.activeElement).toBe(within(row()).getByRole("button", { name: "Go deeper" }));
    expect(held().at(-1), "a line that goes is no longer held").toBe(false);
    // Keep fast answers puts focus on Go deeper too, pressed with the pointer (the button never took focus).
    view.rerender(shown(play([...FREE, HINT])));
    act(() => shorter.focus());
    fireEvent.click(within(planLine()!).getByRole("button", { name: "Keep fast answers" }));
    expect(a.onKeepFast).toHaveBeenCalledTimes(1);
    expect(document.activeElement).toBe(within(row()).getByRole("button", { name: "Go deeper" }));
  });

  it("sits just above the chips, taking the answer's room; with screen help's panel open, under them, taking the panel's", () => {
    const state = play([...FREE, HINT]);
    const follows = (a: Element, b: Element) => (a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;
    const view = render(<AssistCardV2 state={state} hint="natural" muted={false} actions={actions()} tierPlans={{ standard: "Pro" }} />);
    expect(follows(planLine()!, row()), "above the chips").toBe(true);
    expect(follows(screen.getByTestId("assist-answer"), planLine()!), "under the answer").toBe(true);
    view.unmount();
    const panel = <section className="el-sh" aria-label="Screen help"><button type="button">Look at screen</button></section>;
    render(<AssistCardV2 state={state} hint="natural" muted={false} actions={actions()} tierPlans={{ standard: "Pro" }} screenHelp={panel} />);
    const sh = screen.getByRole("region", { name: "Screen help" });
    expect(follows(row(), planLine()!), "under the chips").toBe(true);
    expect(follows(planLine()!, sh), "above the panel").toBe(true);
    // A panel that renders nothing (screen help off for the call) is not open.
    cleanup();
    render(<AssistCardV2 state={state} hint="natural" muted={false} actions={actions()} tierPlans={{ standard: "Pro" }} screenHelp={<>{null}</>} />);
    expect(follows(planLine()!, row())).toBe(true);
  });

  it("in the window: the press goes as the deeper rewrite, the line comes once (no error, nothing writing), names the plan on offer, See plans opens them, and it goes after 8 s", async () => {
    vi.useFakeTimers();
    try {
      resetEntitlementsForTests(ENTITLEMENTS);
      respond("entitlements_get", ENTITLEMENTS);
      respond("assist_state", null);
      respond("set_hit_regions", null);
      respond("ui_flags", { ui_flags: { live_assist: true, ca_card_v2: true, ca_names: true } });
      respond("assist_send", null);
      respond("screen_help_plans", null);
      render(<AssistApp />);
      await flushAsync();
      for (const m of FREE) await act(() => emitEvent("assist:message", m));
      fireEvent.click(within(row()).getByRole("button", { name: "Go deeper" }));
      await flushAsync();
      expect(callsOf("assist_send")).toEqual([{ kind: "deeper" }]);
      await act(() => emitEvent("assist:message", HINT));
      await flushAsync();
      expect(planLine()).toHaveTextContent("Go deeper uses the Standard model, which comes with Pro.");
      // One line, the answer as it was: nothing writing, no error, the chips open (an error tier_locked after it, as
      // screen help gets, says nothing more).
      await act(() => emitEvent("assist:message", { type: "error", code: "tier_locked", message: "", retry: false, suggestion_id: null, in_reply_to: null, fatal: false }));
      await flushAsync();
      expect(screen.getAllByTestId("assist-plan-line")).toHaveLength(1);
      expect(screen.queryByText("Writing a suggestion")).toBeNull();
      expect(screen.queryByText("Something went wrong with Live Assist.")).toBeNull();
      expect(screen.queryByRole("alert")).toBeNull();
      expect(within(row()).getByRole("button", { name: "Go deeper" })).toBeEnabled();
      fireEvent.click(within(planLine()!).getByRole("button", { name: "See plans" }));
      await flushAsync();
      expect(callsOf("screen_help_plans")).toHaveLength(1);
      act(() => void vi.advanceTimersByTime(PLAN_LINE_MS - 100));
      expect(planLine()).not.toBeNull();
      act(() => void vi.advanceTimersByTime(100));
      expect(planLine()).toBeNull();
      // The pointer in the line stops its time; it goes on from where it stopped when the pointer leaves.
      await act(() => emitEvent("assist:message", { type: "upgrade_hint", code: "tier_locked", tier: "standard" }));
      await flushAsync();
      act(() => void vi.advanceTimersByTime(3_000));
      fireEvent.pointerEnter(planLine()!);
      act(() => void vi.advanceTimersByTime(30_000));
      expect(planLine(), "held by the pointer").not.toBeNull();
      fireEvent.pointerLeave(planLine()!);
      act(() => void vi.advanceTimersByTime(PLAN_LINE_MS - 3_000 - 100));
      expect(planLine()).not.toBeNull();
      act(() => void vi.advanceTimersByTime(100));
      expect(planLine()).toBeNull();
      // Focus in it holds it too; Keep fast answers puts it away at once and focus goes to Go deeper.
      await act(() => emitEvent("assist:message", { type: "upgrade_hint", code: "tier_locked", tier: "best" }));
      await flushAsync();
      expect(planLine()).toHaveTextContent("Go deeper uses the Best model, which comes with Business.");
      act(() => within(planLine()!).getByRole("button", { name: "See plans" }).focus());
      act(() => void vi.advanceTimersByTime(30_000));
      expect(planLine(), "held by focus").not.toBeNull();
      fireEvent.click(within(planLine()!).getByRole("button", { name: "Keep fast answers" }));
      expect(planLine()).toBeNull();
      expect(document.activeElement).toBe(within(row()).getByRole("button", { name: "Go deeper" }));
      // The next line has its own 8 s, held or not before.
      await act(() => emitEvent("assist:message", HINT));
      await flushAsync();
      act(() => void vi.advanceTimersByTime(PLAN_LINE_MS));
      expect(planLine()).toBeNull();
    } finally {
      vi.useRealTimers();
      resetEntitlementsForTests();
    }
  });

  it("in Urdu: the line and its buttons", async () => {
    resetLanguageForTests(catalogue);
    try {
      await act(() => setLanguage("ur", { root: false }));
      render(<AssistCardV2 state={play([...FREE, HINT])} hint="natural" muted={false} actions={{ ...actions(), onPlans: vi.fn(), onKeepFast: vi.fn() }} tierPlans={{ standard: "Pro" }} />);
      const line = planLine()!;
      expect(stripIsolates(line.querySelector("span")!.textContent!)).toBe(catalogue["Go deeper uses the Standard model, which comes with :plan."].replace(":plan", "Pro"));
      expect(line.querySelector("span")).toHaveAttribute("dir", "rtl");
      expect(within(line).getAllByRole("button").map((b) => stripIsolates(b.textContent!))).toEqual([catalogue["See plans"], catalogue["Keep fast answers"]]);
    } finally {
      resetLanguageForTests();
    }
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
