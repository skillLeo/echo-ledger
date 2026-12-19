// CA-A2 (PLAN_CALL_ASSISTANT, wireframe 7.3): the Call Assistant's card v2 behind `ca_card_v2`. One row, Shorter · More
// detail · Go deeper with Help me now on the right; the rest in ⋯; the answer large with its key words tinted (never
// bracketed, never bold); nothing cut with "…"; the newest answer on top, older ones folded; the transcript hidden until
// asked for; Tab from the header to the answer, the chips and Help me now; English and Urdu, right to left.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import ur from "../../i18n/ur.json";
import type { AssistMessage } from "./adapter";
import AssistApp from "./AssistApp";
import { AssistCardV2, answerLines, keyParts, modelLine, plainAnswer } from "./AssistCardV2";
import { EMPTY_CARD, cardReducer, type CardState } from "./card";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const catalogue = ur as Record<string, string>;
const play = (messages: readonly AssistMessage[], from: CardState = EMPTY_CARD) => messages.reduce(cardReducer, from);
const STARTED = { type: "started", session_id: "as-1", practice: false, mode: "balanced", allowed_modes: ["balanced", "fast"], meeting_type: "existing_client",
  title: "Mehran Foods call", source_app: "google_meet", started_at: new Date(Date.now() - 355_000).toISOString() } as unknown as AssistMessage;
const READY = { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced", "fast"], resumed: false, practice: false,
  meeting_type: "existing_client", thinking: { level: "less", model: "claude-haiku-5-5", first_words_ms: { less: 800, medium: 1500, more: 3000, measured: false } } } as AssistMessage;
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
    const unnamed = play([{ ...STARTED, title: null } as unknown as AssistMessage, READY]);
    const view = render(<AssistCardV2 state={unnamed} hint="natural" muted={false} actions={actions()} />);
    expect(within(view.container).getByTestId("assist-session")).toHaveTextContent("Google Meet");
  });

  it("chips wait for an answer; More detail and Go deeper need a relay with the answer controls; Captions only has no row", () => {
    card(play([STARTED, READY]));
    for (const name of ["Shorter", "More detail", "Go deeper"]) expect(within(row()).getByRole("button", { name })).toBeDisabled();
    expect(within(row()).getByRole("button", { name: "Help me now" })).toBeEnabled();
    const old = { ...READY, thinking: undefined } as AssistMessage;
    const view = render(<AssistCardV2 state={play([STARTED, old, QUESTION, ...answered("s1", ANSWER)])} hint="natural" muted={false} actions={actions()} />);
    const oldRow = view.container.querySelector(".el-assist__chips")!;
    expect(within(oldRow as HTMLElement).getByRole("button", { name: "Shorter" })).toBeEnabled();
    expect(within(oldRow as HTMLElement).getByRole("button", { name: "More detail" })).toBeDisabled();
    expect(within(oldRow as HTMLElement).getByRole("button", { name: "Go deeper" })).toBeDisabled();
    view.unmount();
    const captions = play([...SESSION, { type: "mode_changed", from: "balanced", to: "captions_only", reason: "budget" }]);
    render(<AssistCardV2 state={captions} hint="natural" muted={false} actions={actions()} />);
    expect(document.querySelectorAll(".el-assist__chips")).toHaveLength(1);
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
    expect(css).toMatch(/\.el-assist__key \{ background: var\(--el-role-accent-soft\); color: inherit;/);
    expect(css, "never cut with an ellipsis").toMatch(/\.el-assist--v2 \.el-assist__question \{ margin: 0; white-space: normal; overflow: visible; \}/);
  });

  it("keyParts and plainAnswer: marks tinted while they stream in, and Copy answer has none", () => {
    expect(keyParts("ready by ⟦Thurs")).toEqual([{ text: "ready by Thurs", key: false }]);
    expect(keyParts("the **checkout** part")).toEqual([{ text: "the ", key: false }, { text: "checkout", key: true }, { text: " part", key: false }]);
    expect(plainAnswer("I rebuilt the ⟦checkout⟧ part.\nSay next: **Thursday**")).toBe("I rebuilt the checkout part.\nSay next: Thursday");
    expect(answerLines("One.\nTwo.\n- a\nSay next: b\nRoman Urdu: c").map((l) => l.kind)).toEqual(["said", "said", "bullet", "next", "language"]);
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

describe("the assist window with ca_card_v2", () => {
  it("shows card v2 while the flag is on, and the card before it while off", async () => {
    respond("assist_state", null);
    respond("set_hit_regions", null);
    respond("ui_flags", { ui_flags: { live_assist: true, ca_card_v2: true } });
    respond("assist_send", null);
    const view = render(<AssistApp />);
    await act(flushAsync);
    for (const m of SESSION) await act(() => emitEvent("assist:message", m));
    expect(screen.getByRole("region", { name: "Call Assistant" })).toBeInTheDocument();
    fireEvent.click(within(row()).getByRole("button", { name: "Go deeper" }));
    await act(flushAsync);
    expect(callsOf("assist_send")).toEqual([{ kind: "deeper" }]);
    view.unmount();
    respond("ui_flags", { ui_flags: { live_assist: true } });
    render(<AssistApp />);
    await act(flushAsync);
    for (const m of SESSION) await act(() => emitEvent("assist:message", m));
    expect(screen.getByRole("region", { name: "Live Assist" })).toBeInTheDocument();
  });
});
