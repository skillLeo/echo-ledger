// Screen help on the Call Assistant card (CA-C1, CA-C2, CA-C4; PROTOCOL.md "Screen help"): the answers the card
// keeps, the ⟦key word⟧ marks, each edit as a diff, and the panel in each of its states, in English and in Urdu.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { resetLanguageForTests, setLanguage, t } from "../../../i18n";
import { formatTime } from "../../../lib/format";
import { SCREEN_CODES, screenCode } from "../hintCodes";
import { ScreenHelpSheet } from "./ScreenHelpSheet";
import { NO_CHANGES, type ChangePreview, type ProjectChanges } from "./ProjectChange";
import { findSetting } from "../../../lib/settingsRegistry";
import ur from "../../../i18n/ur.json";
import { EMPTY_CARD, cardReducer } from "../card";
import { AssistCard } from "../AssistCard";
import { AssistCardV2 } from "../AssistCardV2";
import { shortCardQuery } from "../cardSize";
import type { AssistMessage } from "../adapter";
import { ScreenHelpPanel, panelChips, type ScreenHelpActions, type ScreenHelpPanelProps } from "./ScreenHelpPanel";
import { screenChipsFor } from "./useScreenHelp";
import {
  CODE_LINES, CONFIRM_LINE, CONSENT_SCREEN, HELP_KEYS_TAKEN, NO_ANSWERS, OFF_STATE, ONE_LINE, QUICK_LOOK, SECRET_QUESTION, SHEET_LINES, SWITCH_LINE, UNREAD_QUESTION,
  answersReducer, stamped, blockTitle, changeWords, changesData, codeLines, consentLine, copyAllText, keyWordParts, stripMarks, windowWords,
  type ScreenAnswer, type ScreenHelpState,
} from "./screenHelp";
import { CONSENT_LINE } from "../adapter";

vi.mock("@tauri-apps/api/core", async () => (await import("../../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../../test/tauri")).eventModule);

const ON: ScreenHelpState = {
  ...OFF_STATE, session_id: "as-1", on: true, supported: true, window: { kind: "window", title: "UserController.php — acme-api", app: "Visual Studio Code" }, hotkey: "⌃⌥⌘L",
  // The answers about the look still held (the fixtures' own): their chips can ask again.
  asks_again: ["1f3a-1", "1f3a-2", "1f3a-4", "s"],
};
const BASE = { where: null, plan: [], code: [], open_next: null, scroll_down: false, estimate: null, looks_left: null };
const EXPLAIN: ScreenAnswer = {
  ...BASE,
  suggestion_id: "1f3a-1",
  intent: "explain",
  say: "This is the ⟦order page⟧. First it checks that the user is logged in. Then it loads the ⟦orders⟧, newest first.",
  code: [{ language: "php", code: "public function index()\n{\n    return view('orders');\n}", file_hint: "app/Http/Controllers/OrderController.php", note: "Loads the orders, newest first." }],
};
const CHANGE: ScreenAnswer = {
  ...BASE,
  suggestion_id: "1f3a-2",
  intent: "change",
  say: "I'd add an optional ⟦phone⟧ rule and a small ⟦migration⟧. The logic is right. To make it exact and tested, I'd need about 30 to 60 minutes after the call.",
  where: "In app/Http/Controllers/UserController.php, in the store method.",
  plan: [{ file: "app/Http/Controllers/UserController.php", change: "+2 lines" }, { file: "database/migrations/add_phone.php", change: "new" }],
  code: [
    { language: "php", code: "'phone' => ['nullable', 'string', 'max:20'],", file_hint: "app/Http/Controllers/UserController.php", note: "Validate the phone." },
    { language: "php", code: "<?php // add phone", file_hint: "database/migrations/add_phone.php", note: null },
  ],
  estimate: { min_minutes: 30, max_minutes: 60 },
};

const SQL: ScreenAnswer = {
  ...BASE,
  suggestion_id: "1f3a-4",
  intent: "write",
  say: "This ⟦deletes⟧ carts nobody touched for 30 days.",
  code: [{ language: "sql", code: "-- old carts\nDELETE FROM carts WHERE updated_at < NOW() - INTERVAL 30 DAY;", file_hint: null, note: null }],
};
const ZOOM = { kind: "meeting" as const, title: "Zoom Meeting", app: "Zoom" };

function actions(): ScreenHelpActions {
  return {
    onTurnOff: vi.fn(), onSheetDone: vi.fn(), onOpenWindows: vi.fn(), onPick: vi.fn(), onPickSystem: vi.fn(), onLook: vi.fn(), onLookCloser: vi.fn(),
    onAgain: vi.fn(), onKeep: vi.fn(), onAllowCapture: vi.fn(), onConnectFolder: vi.fn(), onForgetFolder: vi.fn(), onSearch: vi.fn(), onPin: vi.fn(),
    onCopy: vi.fn(), onApply: vi.fn(), onUndo: vi.fn(), onPlans: vi.fn(), onKeyboard: vi.fn(), onSendAnyway: vi.fn(), onDropLook: vi.fn(),
  };
}

function panel(over: Partial<ScreenHelpPanelProps> = {}) {
  const props: ScreenHelpPanelProps = {
    state: ON, answers: NO_ANSWERS, locked: null, folderShown: false, folderLocked: null, sheet: false, windows: null, hits: null, actions: actions(), ...over,
  };
  const view = render(<ScreenHelpPanel {...props} />);
  return Object.assign(props.actions, { view, props });
}

const answered = (...list: ScreenAnswer[]) => list.reduce((s, a) => answersReducer(s, { type: "screen_answer", ...a } as never), NO_ANSWERS);

beforeEach(() => resetLanguageForTests());
afterEach(() => resetLanguageForTests());

describe("what the card keeps of screen help", () => {
  it("keeps the newest answers once each and the last error; a new session starts with none", () => {
    let s = answered(EXPLAIN, CHANGE, { ...EXPLAIN, say: "again" });
    expect(s.list.map((a) => a.suggestion_id)).toEqual(["1f3a-2", "1f3a-1"]);
    s = answersReducer(s, { type: "screen_error", code: "screen_help_limit", message: "No screen looks are left on your plan. Questions without the screen still work.", retry: false, suggestion_id: null } as never);
    expect(s.error?.code).toBe("screen_help_limit");
    expect(answersReducer(s, { type: "turn" })).toBe(s);
    expect(answersReducer(s, { type: "ready", resumed: false } as never)).toEqual(NO_ANSWERS);
    expect(answersReducer(s, { type: "ready", resumed: true } as never)).toBe(s);
  });

  it("shows a Say's first words at once, then the whole answer in their place", () => {
    let s = answersReducer(NO_ANSWERS, { type: "say_delta", suggestion_id: "1f3a-3", text: "This is the ⟦orders page⟧.", n: 1 } as never);
    s = answersReducer(s, { type: "say_delta", suggestion_id: "1f3a-3", text: "It loads the newest first.", n: 2 } as never);
    expect(s.list).toEqual([expect.objectContaining({ suggestion_id: "1f3a-3", say: "This is the ⟦orders page⟧. It loads the newest first.", partial: true })]);
    // The same sentence heard twice (read back, then live) is kept once.
    expect(answersReducer(s, { type: "say_delta", suggestion_id: "1f3a-3", text: "It loads the newest first.", n: 2 } as never)).toBe(s);
    s = answersReducer(s, { type: "screen_answer", ...EXPLAIN, suggestion_id: "1f3a-3" } as never);
    expect(s.list[0].partial).toBeUndefined();
    expect(answersReducer(s, { type: "say_delta", suggestion_id: "1f3a-3", text: "late" } as never)).toBe(s);
    // A reset starts the Say again: the earlier attempt's words are gone at once.
    let again = answersReducer(NO_ANSWERS, { type: "say_delta", suggestion_id: "r", text: "First try, wrong.", n: 1 } as never);
    again = answersReducer(again, { type: "say_delta", suggestion_id: "r", text: "Second try.", reset: true, n: 2 } as never);
    expect(again.list[0].say).toBe("Second try.");
    const failed = answersReducer(answersReducer(NO_ANSWERS, { type: "say_delta", suggestion_id: "x", text: "Th" } as never), { type: "screen_error", code: "provider_timeout", message: "m", retry: true, suggestion_id: "x" } as never);
    expect(failed.list).toEqual([]);
  });

  it("the card's own reducer leaves screen help's messages to its panel: it only knows its answer came last (D3)", () => {
    const before = { ...EMPTY_CARD, sessionId: "as-1" };
    expect(cardReducer(before, { type: "screen_answer", ...EXPLAIN } as AssistMessage)).toEqual({ ...before, screenLast: true });
    expect(cardReducer(before, { type: "screen_error", code: "x", message: "y", retry: false, suggestion_id: null } as AssistMessage)).toBe(before);
    expect(cardReducer(before, { type: "say_delta", suggestion_id: "s", text: "x" } as AssistMessage)).toEqual({ ...before, screenLast: true });
    const last = { ...before, screenLast: true };
    expect(cardReducer(last, { type: "say_delta", suggestion_id: "s", text: "x" } as AssistMessage)).toBe(last);
    // A suggestion that starts after it and takes the card is the latest again.
    const start = (id: string, replaces: string | null = null) => ({ type: "suggestion_start", suggestion_id: id, turn_id: "t1", kind: "answer", replaces, draft: false, speculative: false, model: "" }) as AssistMessage;
    const started = cardReducer(last, start("s1"));
    expect(started.screenLast).toBe(false);
    // One that waits off the card (a replacement of the answer being read) leaves screen help's answer the latest, until
    // its first words take the card.
    const reading = { ...[start("s1"), { type: "token", suggestion_id: "s1", text: "Thursday." }, { type: "suggestion_end", suggestion_id: "s1", status: "done" }].reduce(cardReducer, before), screenLast: true } as typeof before;
    const waits = cardReducer(reading, start("s2", "s1"));
    expect([waits.shownId, waits.screenLast]).toEqual(["s1", true]);
    expect(cardReducer(waits, { type: "token", suggestion_id: "s2", text: "Thu." } as AssistMessage).screenLast).toBe(false);
    // A new question's answer waiting for Show: still screen help's, until Show.
    const asked = [{ type: "new_question", suggestion_id: "s3", turn_id: "t3" }, start("s3")].reduce(cardReducer, { ...reading, offersShow: true }) as typeof before;
    expect([asked.shownId, asked.waitingId, asked.screenLast]).toEqual(["s1", "s3", true]);
    expect(cardReducer(asked, { type: "show_waiting" }).screenLast).toBe(false);
    expect(cardReducer({ ...reading, offersShow: true, waitingId: "s9" }, { type: "show_waiting" }).screenLast, "Show with the answer not started yet").toBe(false);
  });

  it("card v2's three chips about the latest answer: while the panel shows it, ready while its look is held and nothing runs", () => {
    const again = () => undefined;
    const on = { ...OFF_STATE, on: true, asks_again: ["sh-1"] };
    const answer = { ...EXPLAIN, suggestion_id: "sh-1" } as ScreenAnswer;
    expect(screenChipsFor(true, on, answer, again)).toEqual({ ready: true, again });
    expect(screenChipsFor(true, { ...on, asks_again: [] }, answer, again), "the hold ended: greyed").toEqual({ ready: false, again });
    expect(screenChipsFor(true, { ...on, busy: true }, answer, again)?.ready).toBe(false);
    expect(screenChipsFor(true, on, { ...answer, partial: true }, again)?.ready).toBe(false);
    expect(screenChipsFor(false, on, answer, again), "no panel").toBeNull();
    expect(screenChipsFor(true, { ...on, on: false }, answer, again)).toBeNull();
    expect(screenChipsFor(true, on, undefined, again)).toBeNull();
    expect([panelChips(false, true), panelChips(true, true), panelChips(true, false)]).toEqual(["own", "here", "card"]);
  });

  it("tints the ⟦key words⟧ and Copy strips their marks", () => {
    expect(keyWordParts("Use ⟦queues⟧ for ⟦slow calls⟧.")).toEqual([
      { text: "Use ", key: false }, { text: "queues", key: true }, { text: " for ", key: false }, { text: "slow calls", key: true }, { text: ".", key: false },
    ]);
    expect(stripMarks("Use ⟦queues⟧.")).toBe("Use queues.");
    expect(keyWordParts("")).toEqual([{ text: "", key: false }]);
  });

  it("a mark without its pair is never shown: its words read as plain text", () => {
    expect(keyWordParts("Use ⟦queues for slow calls.")).toEqual([{ text: "Use queues for slow calls.", key: false }]);
    expect(keyWordParts("a ⟧b⟦ c ⟦d⟧")).toEqual([{ text: "a b c ", key: false }, { text: "d", key: true }]);
    expect(keyWordParts("⟦⟧")).toEqual([{ text: "", key: false }]);
    expect(stripMarks("Use ⟦queues for slow calls.")).toBe("Use queues for slow calls.");
  });

  it("a chip's answer takes the place of the one it rewrites, keeping its code and plan; its first words show with that code", () => {
    let s = answered(EXPLAIN, CHANGE);
    s = answersReducer(s, { type: "say_delta", suggestion_id: "r1", text: "Shorter: a ⟦phone⟧ rule.", n: 1, rewrite_of: "1f3a-2", rewrite: "shorter" } as never);
    expect(s.list.map((a) => a.suggestion_id)).toEqual(["1f3a-1", "1f3a-2", "r1"]);
    expect(s.list[2]).toMatchObject({ partial: true, say: "Shorter: a ⟦phone⟧ rule.", code: CHANGE.code, plan: CHANGE.plan, rewrite: "shorter" });
    s = answersReducer(s, { type: "screen_answer", ...BASE, suggestion_id: "r1", intent: "change", say: "Shorter: a ⟦phone⟧ rule and a migration.", rewrite_of: "1f3a-2", rewrite: "shorter" } as never);
    expect(s.list.map((a) => a.suggestion_id)).toEqual(["1f3a-1", "r1"]);
    expect(s.list[1]).toMatchObject({ say: "Shorter: a ⟦phone⟧ rule and a migration.", code: CHANGE.code, plan: CHANGE.plan, where: CHANGE.where, rewrite: "shorter" });
    expect(s.list[1].partial).toBeUndefined();
    // Its change stays the one of the answer it rewrote, by that answer's id, through a second chip too.
    expect(s.list[1].edits_of).toBe("1f3a-2");
    s = answersReducer(s, { type: "screen_answer", ...BASE, suggestion_id: "r3", intent: "change", say: "More detail.", rewrite_of: "r1", rewrite: "detailed" } as never);
    expect(s.list.map((a) => [a.suggestion_id, a.edits_of])).toEqual([["1f3a-1", undefined], ["r3", "1f3a-2"]]);
    // Go deeper is a new answer of its own: nothing is taken away.
    s = answersReducer(s, { type: "screen_answer", ...CHANGE, suggestion_id: "d1" } as never);
    expect(s.list.map((a) => a.suggestion_id)).toEqual(["1f3a-1", "r3", "d1"]);
  });

  it("keeps when each answer came and what it looked at, for the list after the call", () => {
    const s = answersReducer(NO_ANSWERS, { type: "screen_answer", ...EXPLAIN, at: 1_700_000_000_000, source: "Zoom meeting window" } as never);
    expect(s.list[0]).toMatchObject({ at: 1_700_000_000_000, source: "Zoom meeting window" });
    const r = answersReducer(s, { type: "screen_answer", ...BASE, suggestion_id: "r2", intent: "explain", say: "In Urdu.", rewrite_of: EXPLAIN.suggestion_id, at: 1_700_000_060_000 } as never);
    expect(r.list[0]).toMatchObject({ at: 1_700_000_060_000, source: "Zoom meeting window" });
    expect(answersReducer(r, { type: "forget" })).toEqual(NO_ANSWERS);
  });

  it("the recording notice adds what screen help reads only while it is on", () => {
    expect(consentLine(CONSENT_LINE, false)).toBe(CONSENT_LINE);
    expect(consentLine(CONSENT_LINE, true)).toBe(
      "Just so you know: I record this call and use an AI assistant that takes notes and suggests points to me, and can read what's shared on screen when I ask. Is that okay with you?");
    expect(consentLine("I record this call.", true)).toBe(`I record this call. (${CONSENT_SCREEN})`);
  });

  it("code that changes stored data is told apart from code that only reads", () => {
    expect(changesData(SQL.code[0].code)).toBe(true);
    for (const write of ["update users set name = 'x'", "DROP TABLE carts;", "alter table t add c int", "TRUNCATE logs"]) expect(changesData(write), write).toBe(true);
    for (const read of ["SELECT * FROM orders -- then delete nothing", "select updated_at from carts", "// drop it later\nconst x = 1;", "SELECT deleted_at FROM t"]) expect(changesData(read), read).toBe(false);
  });

  it("long code shows its first lines, then all of them", () => {
    const code = Array.from({ length: 20 }, (_, i) => `line ${i + 1}`).join("\n") + "\n";
    expect(codeLines(code, false)).toEqual({ shown: Array.from({ length: CODE_LINES }, (_, i) => `line ${i + 1}`).join("\n"), total: 20, hidden: 6 });
    expect(codeLines(code, true).hidden).toBe(0);
    expect(codeLines("one line", false)).toEqual({ shown: "one line", total: 1, hidden: 0 });
  });

  it("names what a look was of, and Copy all is every answer's words and code without marks", () => {
    const t = (k: string, a?: Record<string, string | number>) => k.replace(":app", String(a?.app ?? ""));
    expect(windowWords(ZOOM, t)).toBe("Zoom meeting window");
    expect(windowWords(ON.window, t)).toBe("Visual Studio Code");
    expect(windowWords(null, t)).toBe("the screen");
    const partial = answersReducer(NO_ANSWERS, { type: "say_delta", suggestion_id: "p", text: "half" } as never).list[0];
    expect(copyAllText([EXPLAIN, SQL, partial])).toBe([stripMarks(EXPLAIN.say), EXPLAIN.code[0].code, "---", stripMarks(SQL.say), SQL.code[0].code].join("\n\n"));
    expect(copyAllText([EXPLAIN])).not.toMatch(/[⟦⟧]/);
  });

  it("each answer says what its own request looked at, as the core says it; a question alone names no window", () => {
    const t = (k: string, a?: Record<string, string | number>) => k.replace(":app", String(a?.app ?? ""));
    const of = (looked_at: unknown) => stamped({ type: "screen_answer", ...EXPLAIN, looked_at } as never, 1000, t) as unknown as ScreenAnswer;
    expect(of(ZOOM)).toMatchObject({ at: 1000, source: "Zoom meeting window" });
    expect(of(ON.window)).toMatchObject({ source: "Visual Studio Code" });
    expect(of(null).source).toBeUndefined();
    // A card opened mid-call reads the answers back without a time of its own.
    expect((stamped({ type: "screen_answer", ...SQL, looked_at: ZOOM } as never, null, t) as unknown as ScreenAnswer).at).toBeUndefined();
    const turn = { type: "turn", text: "hi" };
    expect(stamped(turn, 1000, t)).toBe(turn);
    // Through the reducer: two answers, two windows, each its own (never the window picked when it arrived).
    let s = answersReducer(NO_ANSWERS, of(ZOOM) as never);
    s = answersReducer(s, stamped({ type: "screen_answer", ...SQL, looked_at: ON.window } as never, 2000, t) as never);
    expect(s.list.map((a) => a.source)).toEqual(["Zoom meeting window", "Visual Studio Code"]);
    const hook = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "useScreenHelp.tsx"), "utf8");
    expect(hook).toContain("dispatch(stamped(m, Date.now(), t))");
    expect(hook).not.toMatch(/looking\.current|now\.looked/);
  });

  it("each screen code has one sentence, the core's own, in English and Urdu, and what it offers", () => {
    const here = dirname(fileURLToPath(import.meta.url));
    const rust = readFileSync(join(here, "../../../../src-tauri/src/assist/card.rs"), "utf8");
    const body = rust.slice(rust.indexOf("pub fn screen_error_sentence"), rust.indexOf("pub fn screen_error_message"));
    const core = new Map<string, string>();
    for (const arm of body.matchAll(/^\s*((?:"[a-z_]+"\s*\|?\s*)+)(?:if retry )?=> "([^"]+)",/gm)) {
      for (const code of arm[1].match(/"([a-z_]+)"/g) ?? []) if (!core.has(code.slice(1, -1))) core.set(code.slice(1, -1), arm[2]);
    }
    const catalogue = ur as Record<string, string>;
    for (const [code, entry] of Object.entries(SCREEN_CODES)) {
      expect(core.get(code), code).toBe(entry.line);
      expect(catalogue[entry.line], entry.line).toBeTruthy();
    }
    for (const code of ["screen_help_limit", "screen_help_not_in_plan", "tier_locked", "deeper_locked", "frame_invalid", "screen_help_unavailable", "screen_http_unavailable"]) {
      expect(SCREEN_CODES[code], code).toBeDefined();
    }
    expect(SCREEN_CODES.screen_help_limit).toEqual({ line: "You've used this month's screen looks.", plans: true });
    expect(SCREEN_CODES.screen_help_unavailable.hide && SCREEN_CODES.screen_http_unavailable.hide).toBe(true);
    expect(screenCode("model_overloaded", "Screen help couldn't answer this time. Try again.")).toEqual({ line: "Screen help couldn't answer this time. Try again." });
  });

  it("names each file of a plan and each code block plainly", () => {
    // Words beside each file, never a bare "+1": New, or Changed however many lines.
    expect([changeWords("new", t), changeWords("edit", t), changeWords("+2 lines", t), changeWords("+1 line", t), changeWords("moved", t)]).toEqual(["New", "Changed", "Changed", "Changed", "moved"]);
    expect(blockTitle(EXPLAIN.code[0])).toBe("app/Http/Controllers/OrderController.php");
    expect(blockTitle({ language: "sql", code: "", file_hint: null, note: null })).toBe("sql");
  });
});

describe("the screen help panel", () => {
  it("off for this call: nothing of screen help is on the card", () => {
    for (const state of [{ ...OFF_STATE, session_id: "as-1" }, { ...OFF_STATE, session_id: "as-1", supported: false }, { ...OFF_STATE, session_id: "as-1", looked: { window: ZOOM, at_ms: 1, thumb: null, kept: false, keep: false } }]) {
      const { view } = panel({ state, answers: answered(EXPLAIN) });
      expect(view.container).toBeEmptyDOMElement();
      cleanup();
    }
  });

  it("the first-time sheet: three lines and Turn on or Not now, with no warning line", () => {
    const a = panel({ state: { ...OFF_STATE, session_id: "as-1" }, sheet: true });
    const sheet = screen.getByRole("group", { name: "Turn on screen help?" });
    expect(within(sheet).getAllByRole("listitem").map((l) => l.textContent)).toEqual([...SHEET_LINES]);
    expect(sheet.textContent).not.toMatch(/interview|rules|allow AI/i);
    // Its lines start where its title starts: no list indent.
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "screenHelp.css"), "utf8");
    expect(css).toContain(".el-sh__sheet-lines { margin: 0; padding: 0; list-style: none;");
    fireEvent.click(within(sheet).getByRole("button", { name: "Turn on" }));
    expect(a.onSheetDone).toHaveBeenCalledWith(true);
    fireEvent.click(within(sheet).getByRole("button", { name: "Not now" }));
    expect(a.onSheetDone).toHaveBeenCalledWith(false);
  });

  it("the sheet in Settings is a dialog with the same lines and buttons", () => {
    const done = vi.fn();
    render(<ScreenHelpSheet dialog open onDone={done} />);
    const dialog = screen.getByRole("dialog", { name: "Turn on screen help?" });
    expect(within(dialog).getAllByRole("listitem").map((l) => l.textContent)).toEqual([...SHEET_LINES]);
    fireEvent.click(within(dialog).getByRole("button", { name: "Turn on" }));
    expect(done).toHaveBeenCalledWith(true);
  });

  it("on: Look at screen with its shortcut, and under it what it looks at with Change", () => {
    const a = panel();
    expect(screen.queryByText("Screen help on")).toBeNull();
    const look = screen.getByRole("button", { name: "Look at screen" });
    // The shortcut once, beside the button; what it does in the button's tip, never as a standing line (D9: that line
    // is the turn-on sheet's).
    expect(look).toHaveAttribute("title", ONE_LINE.replace(":name", "Call Assistant"));
    expect(screen.getAllByText("⌃⌥⌘L", { exact: false })).toHaveLength(1);
    expect(document.querySelector(".el-sh__looks")).toHaveTextContent("Looks at: Visual Studio Code · Change");
    expect(screen.queryByText(ONE_LINE.replace(":name", "Call Assistant"))).toBeNull();
    expect(document.querySelector(".el-sh__one-line")).toBeNull();
    fireEvent.change(screen.getByLabelText("Ask about this window"), { target: { value: "What does index return?" } });
    fireEvent.click(look);
    expect(a.onLook).toHaveBeenCalledWith("What does index return?");
    fireEvent.click(screen.getByRole("button", { name: "Change what screen help looks at" }));
    expect(a.onOpenWindows).toHaveBeenCalled();
    fireEvent.click(screen.getByRole("menuitem", { name: "Turn off screen help" }));
    expect(a.onTurnOff).toHaveBeenCalled();
  });

  it("the meeting window reads as the meeting app's", () => {
    panel({ state: { ...ON, window: ZOOM } });
    expect(document.querySelector(".el-sh__looks")).toHaveTextContent("Looks at: Zoom meeting window · Change");
  });

  it("Change lists the windows, the meeting first, the system's picker and Turn off", () => {
    const a = panel({ state: { ...ON, system_picker: true }, windows: [{ id: 3, app: "Zoom", title: "Zoom Meeting", meeting: true }, { id: 1, app: "Code", title: "routes/web.php", meeting: false }] });
    fireEvent.click(screen.getByRole("button", { name: "Change what screen help looks at" }));
    const items = screen.getAllByRole("menuitem").map((b) => b.textContent);
    expect(items).toEqual(["Meeting window · Zoom", "Code · routes/web.php", "Choose another window", "Turn off screen help"]);
    fireEvent.click(screen.getByRole("menuitem", { name: "Meeting window · Zoom" }));
    expect(a.onPick).toHaveBeenCalledWith(3);
  });

  it("with no window picked, Ask sends the question alone (code, SQL or logic)", () => {
    const a = panel({ state: { ...ON, window: null } });
    expect(screen.getByRole("button", { name: "Pick a window" })).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Ask for code, SQL or logic"), { target: { value: "Top 5 customers by revenue in SQL" } });
    fireEvent.submit(screen.getByLabelText("Ask for code, SQL or logic").closest("form")!);
    expect(a.onLook).toHaveBeenCalledWith("Top 5 customers by revenue in SQL");
  });

  it("a relay without screen help says so and offers no button that does nothing", () => {
    panel({ state: { ...ON, supported: false } });
    expect(screen.getByRole("status")).toHaveTextContent("Screen help isn't available yet.");
    expect(screen.queryByRole("button", { name: "Look at screen" })).toBeNull();
  });

  it("each error says its code's line; a limit or a plan's refusal offers See plans; can't-look codes take the row away", () => {
    const error = (code: string) => ({ list: [EXPLAIN], error: { code, message: "the core's sentence" } });
    let a = panel({ answers: error("screen_help_limit") });
    // The month's looks used up: a limit, not an error. The line in the caption's colour, and See plans in Look at
    // screen's place (a look can't go).
    const limit = screen.getByText("You've used this month's screen looks.").closest("p")!;
    expect(limit).toHaveClass("el-caption");
    expect(limit).not.toHaveClass("el-field__error");
    expect(screen.queryByRole("alert")).toBeNull();
    expect(screen.queryByRole("button", { name: "Look at screen" })).toBeNull();
    const plans = screen.getByRole("button", { name: "See plans" });
    expect(plans).toHaveClass("el-sh__look", "el-button--secondary");
    fireEvent.click(plans);
    expect(a.onPlans).toHaveBeenCalledTimes(1);
    expect(a.onLook).not.toHaveBeenCalled();
    expect(screen.queryByText("⌃⌥⌘L")).toBeNull();
    cleanup();
    // Known from the looks left too, after an answer cleared the error; with no window, questions still go (Ask) and
    // See plans is in the line.
    a = panel({ state: { ...ON, window: null, looks_left: 0 } });
    expect(screen.getByRole("button", { name: "Ask" })).toBeInTheDocument();
    expect(screen.queryByText("0 screen looks left")).toBeNull();
    fireEvent.click(within(screen.getByText("You've used this month's screen looks.").closest("p")!).getByRole("button", { name: "See plans" }));
    expect(a.onPlans).toHaveBeenCalledTimes(1);
    cleanup();
    panel({ answers: error("deeper_locked") });
    expect(screen.getByRole("alert")).toHaveTextContent("Go deeper on the screen isn't in your plan.");
    // See plans in a line reads as a link.
    expect(within(screen.getByRole("alert")).getByRole("button", { name: "See plans" })).toHaveClass("el-sh__plans");
    cleanup();
    panel({ answers: error("deeper_used_up") });
    expect(screen.getByRole("alert")).toHaveTextContent("Go deeper is used up for now. Plain looks still work.");
    expect(screen.queryByRole("button", { name: "See plans" })).toBeNull();
    expect(screen.getByRole("button", { name: "Look at screen" })).toBeInTheDocument();
    cleanup();
    panel({ answers: error("frame_invalid") });
    expect(screen.getByRole("alert")).toHaveTextContent("That picture couldn't be read. Press Look at screen to take a new one.");
    cleanup();
    a = panel({ answers: error("screen_http_unavailable") });
    expect(screen.getByRole("status")).toHaveTextContent("Screen help can't look at your screen on this connection.");
    expect(screen.queryByRole("button", { name: "Look at screen" })).toBeNull();
    cleanup();
    panel({ answers: error("model_overloaded") });
    expect(screen.getByRole("alert")).toHaveTextContent("the core's sentence");
  });

  it("a plan without screen help shows its upgrade line, never a dead switch", () => {
    const a = panel({ locked: { plan: "Pro" }, state: { ...OFF_STATE, session_id: "as-1" } });
    expect(screen.getByText("Screen help comes with Pro.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Look at screen" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "See plans" }));
    expect(a.onPlans).toHaveBeenCalled();
  });

  it("the relay's screen_help_not_in_plan shows the upgrade line too", () => {
    panel({ answers: { list: [], error: { code: "screen_help_not_in_plan", message: "Screen help isn't in your plan." } } });
    expect(screen.getByText("Screen help isn't in your plan.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "See plans" })).toBeInTheDocument();
  });

  it("macOS without screen capture: the line and the way to System Settings", () => {
    const a = panel({ state: { ...ON, permission: false } });
    expect(screen.queryByRole("button", { name: "Look at screen" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Open System Settings" }));
    expect(a.onAllowCapture).toHaveBeenCalled();
  });

  it("an answer: Say with its key words tinted, Code in a monospace block with its file, note and Copy", () => {
    const a = panel({ answers: answered(EXPLAIN) });
    const say = document.querySelector(".el-sh__say")!;
    expect(say).toHaveTextContent("This is the order page. First it checks that the user is logged in.");
    expect([...say.querySelectorAll("mark")].map((m) => m.textContent)).toEqual(["order page", "orders"]);
    // Beside Say and Code nothing else: no unlabelled copy icon (each code block has its own Copy).
    expect(screen.queryByRole("button", { name: "Copy what to say" })).toBeNull();
    expect([...document.querySelector(".el-sh__tabs")!.querySelectorAll("button")].filter((b) => b.getAttribute("role") !== "radio")).toEqual([]);
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByText("app/Http/Controllers/OrderController.php")).toBeInTheDocument();
    expect(screen.getByText("Loads the orders, newest first.")).toBeInTheDocument();
    const code = document.querySelector("pre.el-sh__code")!;
    expect(code.getAttribute("dir")).toBe("ltr");
    expect(code).toHaveTextContent("return view('orders');");
    // The code's header reads left to right in every language: the path at the left, Copy at the right.
    expect(document.querySelector(".el-sh__file-head")).toHaveAttribute("dir", "ltr");
    fireEvent.click(within(document.querySelector(".el-sh__file") as HTMLElement).getByRole("button", { name: "Copy" }));
    expect(a.onCopy).toHaveBeenCalledWith(EXPLAIN.code[0].code);
  });

  it("the Say's first words show while the rest is written, with nothing to copy yet", () => {
    panel({ answers: answersReducer(NO_ANSWERS, { type: "say_delta", suggestion_id: "s", text: "This is the ⟦orders⟧ page" } as never) });
    expect(document.querySelector(".el-sh__say")).toHaveTextContent("This is the orders page");
    expect(screen.queryByRole("radio", { name: "Code" })).toBeNull();
    expect(document.querySelector(".el-sh__tabs"), "no Say/Code row without code").toBeNull();
  });

  it("a change: where it goes, its files and code, what to say with the honest time line", () => {
    panel({ answers: answered(CHANGE) });
    expect(document.querySelector(".el-sh__say")).toHaveTextContent("I'd need about 30 to 60 minutes after the call.");
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    const steps = screen.getByRole("list", { name: "Steps (for you, not to read out)" });
    expect(screen.getByText("Steps (for you, not to read out)")).toBeInTheDocument();
    expect([...steps.querySelectorAll("h3")].map((h) => h.textContent)).toEqual(["Where it goes", "The change"]);
    expect(screen.getByRole("heading", { name: "What to say" }).closest("ol")).toBeNull();
    expect(steps).toHaveTextContent("In app/Http/Controllers/UserController.php, in the store method.");
    expect(within(screen.getByRole("list", { name: "Files to change" })).getAllByRole("listitem").map((l) => l.textContent)).toEqual(["app/Http/Controllers/UserController.php Changed", "database/migrations/add_phone.php New"]);
    expect(document.querySelectorAll("pre.el-sh__code")).toHaveLength(2);
    expect(screen.getByText("Connect your project folder to add the new files.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Apply to my project" })).toBeNull();
  });

  it("an answer cut at its longest says the code may be cut off", () => {
    panel({ answers: answered({ ...EXPLAIN, truncated: true }) });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByText("The code may be cut off: ask again for the rest")).toBeInTheDocument();
  });

  it("they asked about the screen: a soft highlight on Look at screen and a line; nothing is sent by itself", () => {
    const a = panel({ state: { ...ON, nudge: true } });
    // The shortcut is beside the button: the line doesn't say it again.
    expect(screen.getByText("They asked about the screen. Press Look at screen.")).toBeInTheDocument();
    expect(screen.getAllByText("⌃⌥⌘L", { exact: false })).toHaveLength(1);
    expect(screen.getByRole("button", { name: "Look at screen" })).toHaveClass("el-sh__look--nudge");
    expect(a.onLook).not.toHaveBeenCalled();
    cleanup();
    panel();
    expect(screen.getByRole("button", { name: "Look at screen" })).not.toHaveClass("el-sh__look--nudge");
    // The month's looks used up: See plans takes the button's place, so no line asks for a press it can't do.
    cleanup();
    panel({ state: { ...ON, nudge: true, looks_left: 0 } });
    expect(screen.getByRole("button", { name: "See plans" })).not.toHaveClass("el-sh__look--nudge");
    expect(screen.queryByText(/They asked about the screen/)).toBeNull();
  });

  it("a press: the line to say at once, then the answer in its place", () => {
    const a = panel({ state: { ...ON, busy: true }, answers: answered(EXPLAIN) });
    expect(document.querySelector(".el-sh__say")).toHaveTextContent(QUICK_LOOK);
    expect(screen.queryByText(/order page/)).toBeNull();
    a.view.rerender(<ScreenHelpPanel {...a.props} state={{ ...ON, busy: true }} answers={answered(EXPLAIN, SQL)} />);
    expect(document.querySelector(".el-sh__say")).toHaveTextContent("This deletes carts nobody touched for 30 days.");
    a.view.rerender(<ScreenHelpPanel {...a.props} state={ON} answers={answered(EXPLAIN, SQL)} />);
    expect(screen.queryByText(QUICK_LOOK)).toBeNull();
  });

  it("the last look: its small picture, what and when, Not saved, Keep (only when it can) and Look closer", () => {
    const at = Date.UTC(2026, 11, 22, 10, 42);
    const looked = { window: ZOOM, at_ms: at, thumb: "data:image/jpeg;base64,/9j/AA==", kept: false, keep: true };
    const a = panel({ state: { ...ON, window: ZOOM, looked }, answers: answered(EXPLAIN) });
    const line = document.querySelector(".el-sh__looked")!;
    expect(line).toHaveTextContent(`Looked at: Zoom meeting window · ${formatTime(new Date(at))} · Not saved`);
    // "Not saved" is never broken across two lines.
    expect(screen.getByText("Not saved")).toHaveClass("el-sh__nowrap");
    fireEvent.click(within(line as HTMLElement).getByRole("button", { name: "Keep" }));
    expect(a.onKeep).toHaveBeenCalled();
    fireEvent.click(within(line as HTMLElement).getByRole("button", { name: "Look closer" }));
    expect(a.onLookCloser).toHaveBeenCalled();
    const thumb = within(line as HTMLElement).getByRole("button", { name: "Show the picture larger" });
    expect(thumb).toHaveAttribute("aria-expanded", "false");
    fireEvent.click(thumb);
    expect(thumb).toHaveAttribute("aria-expanded", "true");
    expect(document.querySelector("img.el-sh__picture")).toHaveAttribute("src", looked.thumb);
    cleanup();
    panel({ state: { ...ON, looked: { ...looked, keep: false } } });
    expect(screen.queryByRole("button", { name: "Keep" })).toBeNull();
    cleanup();
    panel({ state: { ...ON, looked: { ...looked, kept: true, keep: false } } });
    expect(document.querySelector(".el-sh__looked")).toHaveTextContent(`Looked at: Zoom meeting window · ${formatTime(new Date(at))}Kept in screen moments`);
    expect(document.querySelector(".el-sh__looked")).not.toHaveTextContent("Not saved");
  });

  it("nothing moves under the pointer: Keep stays in place until Kept takes it, Look closer stays last and greys while a look runs", () => {
    const at = Date.UTC(2026, 11, 22, 10, 42);
    const looked = { window: ZOOM, at_ms: at, thumb: null, kept: false, keep: true };
    const order = () => [...document.querySelector(".el-sh__looked")!.children].map((c) => c.textContent);
    const a = panel({ state: { ...ON, window: ZOOM, looked } });
    expect(order().slice(1)).toEqual(["Keep", "Look closer"]);
    // Pressed: the recording stores it at its next look. Keep stays, busy; nothing is said kept yet.
    a.view.rerender(<ScreenHelpPanel {...a.props} state={{ ...ON, window: ZOOM, busy: true, looked: { ...looked, keep: false, keeping: true } }} />);
    expect(order().slice(1)).toEqual(["Keep", "Look closer"]);
    const keep = screen.getByRole("button", { name: "Keep" });
    expect(keep).toHaveAttribute("aria-busy", "true");
    fireEvent.click(keep);
    expect(a.onKeep).not.toHaveBeenCalled();
    expect(screen.getByRole("button", { name: "Look closer" })).toBeDisabled();
    // Greyed, still seen in dark: the secondary text colour, never the disabled one.
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "screenHelp.css"), "utf8");
    expect(css).toContain(".el-sh__looked .el-button:disabled { color: var(--el-role-text-secondary); }");
    expect(css).toContain(".el-sh__nowrap { white-space: nowrap; }");
    expect(document.querySelector(".el-sh__looked")).toHaveTextContent("Not saved");
    // Stored: Kept in Keep's place.
    a.view.rerender(<ScreenHelpPanel {...a.props} state={{ ...ON, window: ZOOM, looked: { ...looked, keep: false, kept: true } }} />);
    expect(order().slice(1)).toEqual(["Kept in screen moments", "Look closer"]);
    expect(document.querySelector(".el-sh__kept")).toHaveAttribute("role", "status");
    expect(screen.getByRole("button", { name: "Look closer" })).toBeEnabled();
  });

  it("Look at screen keeps its width: every label in one place, only the one it says shown and read", () => {
    const a = panel();
    const button = screen.getByRole("button", { name: "Look at screen" });
    const labels = () => [...button.querySelectorAll(".el-sh__look-label > span")].map((s) => [s.textContent, s.getAttribute("aria-hidden"), s.hasAttribute("data-shown")]);
    expect(labels()).toEqual([["Look at screen", null, true], ["Ask", "true", false], ["Looking", "true", false], ["See plans", "true", false]]);
    a.view.rerender(<ScreenHelpPanel {...a.props} state={{ ...ON, busy: true }} />);
    const busy = screen.getByRole("button", { name: "Looking" });
    expect(busy).toBe(button);
    expect(labels()).toEqual([["Look at screen", "true", false], ["Ask", "true", false], ["Looking", null, true], ["See plans", "true", false]]);
    // The month's looks used up: See plans in the same button, the same width.
    a.view.rerender(<ScreenHelpPanel {...a.props} state={{ ...ON, looks_left: 0 }} />);
    expect(screen.getByRole("button", { name: "See plans" })).toBe(button);
    expect(labels()).toEqual([["Look at screen", "true", false], ["Ask", "true", false], ["Looking", "true", false], ["See plans", null, true]]);
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "screenHelp.css"), "utf8");
    expect(css).toContain(".el-sh__look-label > * { grid-area: 1 / 1;");
    expect(css).toContain(".el-sh__look-label > :not([data-shown]) { visibility: hidden; }");
  });

  it("code: monospace, left to right, its language and Copy, never wrapped, 14 lines then Show all", () => {
    const long = Array.from({ length: 20 }, (_, i) => `SELECT ${i + 1};`).join("\n");
    const a = panel({ answers: answered({ ...SQL, code: [{ language: "sql", code: long, file_hint: null, note: null }] }) });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    const pre = document.querySelector("pre.el-sh__code")!;
    expect(pre.getAttribute("dir")).toBe("ltr");
    expect(pre).toHaveClass("el-sh__code--nowrap");
    expect(pre.textContent!.split("\n")).toHaveLength(14);
    expect(screen.getByText("sql")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Show all (20 lines)" }));
    expect(document.querySelector("pre.el-sh__code")!.textContent!.split("\n")).toHaveLength(20);
    // Every line shows, none cut off in a box of its own (the panel scrolls); a long line's scrollbar always shows.
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "screenHelp.css"), "utf8");
    expect(css).toMatch(/\.el-sh__code--nowrap \{[^}]*max-block-size: none;/);
    expect(css).toContain(".el-sh__code::-webkit-scrollbar { height: var(--el-space-8);");
    expect(css).toContain(".el-sh__code::-webkit-scrollbar-thumb { background: var(--el-role-border-strong);");
    expect(css).not.toMatch(/\.el-sh__code \{[^}]*scrollbar-(width|color): (?!auto)/);
    expect(css).toContain(".el-sh__code { scrollbar-width: auto; scrollbar-color: auto; }");
    fireEvent.click(within(document.querySelector(".el-sh__file") as HTMLElement).getByRole("button", { name: "Copy" }));
    expect(a.onCopy).toHaveBeenCalledWith(long);
  });

  it("code that changes data says so in amber; any other code says to check it, in grey", () => {
    panel({ answers: answered(SQL) });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByText("This changes data. Check it before you run it.")).toHaveClass("el-sh__check--data");
    expect(screen.queryByText("Check before you run it.")).toBeNull();
    cleanup();
    panel({ answers: answered(EXPLAIN) });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByText("Check before you run it.")).not.toHaveClass("el-sh__check--data");
  });

  it("chips on an answer: Shorter, More detail, Explain in Urdu and Go deeper ask again about the same picture", () => {
    const a = panel({ answers: answered(EXPLAIN, CHANGE) });
    const chips = screen.getByRole("group", { name: "Change this answer" });
    expect(within(chips).getAllByRole("button").map((b) => b.textContent)).toEqual(["Shorter", "More detail", "Explain in Urdu", "Go deeper"]);
    fireEvent.click(within(chips).getByRole("button", { name: "Shorter" }));
    fireEvent.click(within(chips).getByRole("button", { name: "More detail" }));
    fireEvent.click(within(chips).getByRole("button", { name: "Explain in Urdu" }));
    fireEvent.click(within(chips).getByRole("button", { name: "Go deeper" }));
    expect((a.onAgain as ReturnType<typeof vi.fn>).mock.calls).toEqual([["shorter", "1f3a-2"], ["detailed", "1f3a-2"], ["urdu", "1f3a-2"], ["deeper", "1f3a-2"]]);
    cleanup();
    // While a Say is still coming, or another look runs, they wait.
    panel({ answers: answersReducer(NO_ANSWERS, { type: "say_delta", suggestion_id: "s", text: "This is" } as never) });
    for (const chip of within(screen.getByRole("group", { name: "Change this answer" })).getAllByRole("button")) expect(chip).toBeDisabled();
    cleanup();
    // The look it answered is gone (five minutes on, or a newer one): no chips that would do nothing. A question alone
    // is held too, so its chips show.
    panel({ state: { ...ON, asks_again: [] }, answers: answered(CHANGE) });
    expect(screen.queryByRole("group", { name: "Change this answer" })).toBeNull();
    expect(document.querySelector(".el-sh__say")).toHaveTextContent("I'd add an optional phone rule");
  });

  it("asking again keeps the answer on the card and says a better one is coming", () => {
    const a = panel({ answers: answered(CHANGE) });
    fireEvent.click(screen.getByRole("button", { name: "Go deeper" }));
    a.view.rerender(<ScreenHelpPanel {...a.props} state={{ ...ON, busy: true }} answers={answered(CHANGE)} />);
    const working = screen.getByText("Working on a better answer…");
    // Under the chips: nothing above them moves while it comes.
    const chips = screen.getByRole("group", { name: "Change this answer" });
    expect(chips.compareDocumentPosition(working) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(working.closest(".el-sh__answer")).toBe(chips.closest(".el-sh__answer"));
    expect(document.querySelector(".el-sh__say")).toHaveTextContent("I'd add an optional phone rule");
    expect(screen.queryByText(QUICK_LOOK)).toBeNull();
  });

  it("after the call: the answers from this call with Copy all, kept on this computer until the card closes", () => {
    const at = Date.UTC(2026, 11, 22, 10, 42);
    const a = panel({ ended: true, state: { ...OFF_STATE, session_id: "as-1" }, answers: answered({ ...EXPLAIN, at, source: "Zoom meeting window" }, SQL) });
    const list = screen.getByRole("region", { name: "Screen help answers from this call (2)" });
    expect(within(list).getAllByRole("listitem")).toHaveLength(2);
    expect(within(list).getAllByRole("listitem")[0]).toHaveTextContent(`${formatTime(new Date(at))} · Zoom meeting window`);
    expect(list).toHaveTextContent("This is the order page.");
    expect(list).not.toHaveTextContent("⟦");
    fireEvent.click(within(list).getByRole("button", { name: "Copy all" }));
    expect(a.onCopy).toHaveBeenCalledWith(copyAllText(answered(EXPLAIN, SQL).list));
    expect(screen.getByText("We don't save these answers. They stay here until you close the card.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Look at screen" })).toBeNull();
    cleanup();
    const none = panel({ ended: true, state: { ...OFF_STATE, session_id: "as-1" } });
    expect(none.view.container).toBeEmptyDOMElement();
  });

  it("a screen that seems to show a secret: the question, Send anyway and Don't send, the panel's focused button (the card never takes the keyboard for it)", () => {
    const a = panel({ state: { ...ON, secret_pending: true } });
    expect(screen.getByRole("alert")).toHaveTextContent(SECRET_QUESTION);
    // The safe answer is the default: the main button, the only teal one in the panel, and the page's focused element
    // (where a screen reader starts); the card's window takes no keyboard for it.
    expect(screen.getByRole("button", { name: "Don't send" })).toHaveClass("el-button--primary");
    expect(document.activeElement).toBe(screen.getByRole("button", { name: "Don't send" }));
    expect(screen.getByRole("button", { name: "Send anyway" })).toHaveClass("el-button--secondary");
    expect(screen.getByRole("button", { name: "Look at screen" })).not.toHaveClass("el-button--primary");
    expect(document.querySelectorAll(".el-sh .el-button--primary")).toHaveLength(1);
    fireEvent.click(screen.getByRole("button", { name: "Send anyway" }));
    expect(a.onSendAnyway).toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "Don't send" }));
    expect(a.onDropLook).toHaveBeenCalled();
    expect(a.onKeyboard).not.toHaveBeenCalled();
  });

  it("the Ask field takes the keyboard only while in use: a press on it asks once; Esc, sending, leaving it or the field going gives it back", () => {
    const a = panel({ state: ON });
    const field = screen.getByLabelText("Ask about this window");
    // Nothing before a press on it.
    expect(a.onKeyboard).not.toHaveBeenCalled();
    fireEvent.pointerDown(field);
    field.focus();
    fireEvent.pointerDown(field);
    expect(a.onKeyboard).toHaveBeenCalledTimes(1);
    expect(a.onKeyboard).toHaveBeenLastCalledWith(true);
    // Esc: the field's, back to the app in front (once, though it also leaves the field).
    fireEvent.keyDown(field, { key: "Escape" });
    expect(a.onKeyboard).toHaveBeenCalledTimes(2);
    expect(a.onKeyboard).toHaveBeenLastCalledWith(false);
    expect(document.activeElement).not.toBe(field);
    // Typed and sent with Enter: the look goes with the question, and the keyboard goes back.
    fireEvent.pointerDown(field);
    field.focus();
    fireEvent.change(field, { target: { value: "why is this slow" } });
    fireEvent.submit(field.closest("form")!);
    expect(a.onLook).toHaveBeenCalledWith("why is this slow");
    expect(a.onKeyboard).toHaveBeenCalledTimes(4);
    expect(a.onKeyboard).toHaveBeenLastCalledWith(false);
    // Left for another place (a press elsewhere, another app): given back.
    fireEvent.pointerDown(field);
    field.focus();
    field.blur();
    expect(a.onKeyboard).toHaveBeenCalledTimes(6);
    expect(a.onKeyboard).toHaveBeenLastCalledWith(false);
    // The field goes (the card closes) while it has the keyboard: given back.
    fireEvent.pointerDown(field);
    cleanup();
    expect(a.onKeyboard).toHaveBeenCalledTimes(8);
    expect(a.onKeyboard).toHaveBeenLastCalledWith(false);
  });

  it("a screen reader's focus on the Ask field takes the keyboard as a press does (VoiceOver, Narrator)", () => {
    const a = panel({ state: ON });
    const field = screen.getByLabelText("Ask about this window");
    field.focus();
    expect(a.onKeyboard).toHaveBeenCalledTimes(1);
    expect(a.onKeyboard).toHaveBeenLastCalledWith(true);
    fireEvent.pointerDown(field);
    expect(a.onKeyboard, "once").toHaveBeenCalledTimes(1);
    field.blur();
    expect(a.onKeyboard).toHaveBeenLastCalledWith(false);
  });

  it("Esc in the Ask field stops there: nothing outside the field hears it", () => {
    panel({ state: ON });
    const field = screen.getByLabelText("Ask about this window");
    const outside = vi.fn();
    window.addEventListener("keydown", outside);
    try {
      field.focus();
      fireEvent.keyDown(field, { key: "Escape" });
      expect(outside).not.toHaveBeenCalled();
      fireEvent.keyDown(field, { key: "a" });
      expect(outside).toHaveBeenCalledTimes(1);
    } finally {
      window.removeEventListener("keydown", outside);
    }
  });

  it("the middle is watched by one observer for as long as it shows, never one more for each streamed word", () => {
    const made: string[] = [];
    vi.stubGlobal("ResizeObserver", class { constructor() { made.push("resize"); } observe() {} unobserve() {} disconnect() {} });
    const watched = vi.spyOn(MutationObserver.prototype, "observe");
    try {
      const looked = { window: ON.window!, at_ms: 0, thumb: null, kept: false, keep: false };
      const streamed = (say: string) => answered({ ...EXPLAIN, say, partial: true });
      const a = panel({ state: { ...ON, looked }, answers: streamed("This") });
      for (const say of ["This is", "This is the", "This is the order page.", "This is the order page. First it checks"]) {
        a.view.rerender(<ScreenHelpPanel {...a.props} answers={streamed(say)} />);
      }
      a.view.rerender(<ScreenHelpPanel {...a.props} answers={answered(EXPLAIN)} />);
      expect(made).toEqual(["resize"]);
      expect(watched.mock.calls.filter(([el]) => (el as Element).classList?.contains("el-sh__scroll"))).toHaveLength(1);
    } finally {
      watched.mockRestore();
      vi.unstubAllGlobals();
    }
  });

  it("a look starting and its first words bring the looked line to the top of what scrolls; a chip's answer stays put", () => {
    const frames: FrameRequestCallback[] = [];
    const raf = vi.spyOn(window, "requestAnimationFrame").mockImplementation((f) => frames.push(f));
    vi.stubGlobal("matchMedia", (query: string) => ({
      matches: query.includes("prefers-reduced-motion"), media: query, onchange: null,
      addEventListener: () => undefined, removeEventListener: () => undefined, addListener: () => undefined, removeListener: () => undefined, dispatchEvent: () => false,
    }));
    const rect = (top: number) => ({ top, bottom: top, left: 0, right: 0, width: 0, height: 0, x: 0, y: top, toJSON: () => null }) as DOMRect;
    const at = vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
      return rect(this.classList.contains("el-sh__looked-block") ? 260 : this.classList.contains("el-sh__scroll") ? 120 : this.classList.contains("el-sh") ? 40 : 0);
    });
    // `el` scrolls (more than it shows, overflow auto); its scrollTo is recorded.
    const scrolling = (el: HTMLElement, yes: boolean) => {
      Object.defineProperty(el, "scrollHeight", { configurable: true, value: yes ? 900 : 100 });
      Object.defineProperty(el, "clientHeight", { configurable: true, value: 100 });
      el.style.overflowY = yes ? "auto" : "visible";
      const to = vi.fn();
      el.scrollTo = to as never;
      return to;
    };
    const run = () => act(() => {
      for (let i = 0; i < 3; i++) frames.splice(0).forEach((f) => f(0));
    });
    try {
      const looked = { window: ON.window!, at_ms: 0, thumb: null, kept: false, keep: false };
      const a = panel({ state: { ...ON, looked }, answers: answered(EXPLAIN) });
      const middle = document.querySelector<HTMLElement>(".el-sh__scroll")!;
      const toMiddle = scrolling(middle, true);
      run();
      expect(toMiddle, "as it first draws: where it is").not.toHaveBeenCalled();
      // A look starts: the looked line to the middle's top, at once (reduced motion).
      a.view.rerender(<ScreenHelpPanel {...a.props} state={{ ...ON, busy: true, looked }} />);
      run();
      expect(toMiddle).toHaveBeenLastCalledWith({ top: 140, behavior: "auto" });
      // Its first words: again (the answer under the looked line comes into sight).
      const next = { ...EXPLAIN, suggestion_id: "1f3a-2", partial: true };
      a.view.rerender(<ScreenHelpPanel {...a.props} state={{ ...ON, busy: true, looked }} answers={answered(EXPLAIN, next)} />);
      run();
      expect(toMiddle).toHaveBeenCalledTimes(2);
      a.view.rerender(<ScreenHelpPanel {...a.props} state={{ ...ON, looked }} answers={answered(EXPLAIN, { ...next, partial: false })} />);
      run();
      expect(toMiddle, "a finished answer is not a new one").toHaveBeenCalledTimes(2);
      // The smallest card: the panel scrolls as a whole, so the panel is brought there.
      scrolling(middle, false);
      const toPanel = scrolling(document.querySelector<HTMLElement>(".el-sh")!, true);
      a.view.rerender(<ScreenHelpPanel {...a.props} state={{ ...ON, busy: true, looked }} answers={answered(EXPLAIN, { ...next, partial: false })} />);
      run();
      expect(toPanel).toHaveBeenLastCalledWith({ top: 220, behavior: "auto" });
    } finally {
      at.mockRestore();
      vi.unstubAllGlobals();
      raf.mockRestore();
    }
  });

  it("a screen whose text couldn't be read to check it asks first too", () => {
    panel({ state: { ...ON, secret_pending: true, unread: true } });
    expect(screen.getByRole("alert")).toHaveTextContent(UNREAD_QUESTION);
    expect(screen.getByRole("alert")).not.toHaveTextContent(SECRET_QUESTION);
  });

  it("Help me now's keys taken: one plain line, pointing at Settings", () => {
    panel({ state: { ...ON, help_keys_taken: true } });
    expect(screen.getByText(HELP_KEYS_TAKEN)).toBeInTheDocument();
    cleanup();
    panel({ state: ON });
    expect(screen.queryByText(HELP_KEYS_TAKEN)).not.toBeInTheDocument();
  });

  it("few screen looks left: said quietly", () => {
    panel({ state: { ...ON, looks_left: 3 } });
    expect(screen.getByText("3 screen looks left")).toBeInTheDocument();
  });

  const FOLDER = { name: "acme-api", files: 214, capped: false };
  const PHONE_EDITS = [
    { path: "app/Http/Controllers/UserController.php", find: "'email' => 1,", replace: "'email' => 1,\n'phone' => 2," },
    { path: "database/migrations/add_phone.php", find: "", replace: "<?php // add phone" },
  ];
  const PHONE_PREVIEW: ChangePreview = {
    hash: "h1",
    reason: null,
    files: [
      { path: "app/Http/Controllers/UserController.php", new: false, added: 1, removed: 0, lines: [
        { kind: "same", line: 12, text: "'email' => 1," }, { kind: "added", line: 13, text: "'phone' => 2," },
      ] },
      { path: "database/migrations/add_phone.php", new: true, added: 1, removed: 0, lines: [{ kind: "added", line: 1, text: "<?php // add phone" }] },
    ],
  };
  const EXPLAIN_NEXT: ScreenAnswer = { ...CHANGE, suggestion_id: "1f3a-9", intent: "explain", say: "This is the orders page.", plan: [], code: [], where: null, estimate: null, edits: [] };
  const changes = (over: Partial<ProjectChanges> = {}): ProjectChanges => ({ ...NO_CHANGES, previews: { "1f3a-2": PHONE_PREVIEW }, ...over });

  it("with a folder connected: the change as a diff first, Apply names that diff, and no Copy-only edit", () => {
    const a = panel({ answers: answered({ ...CHANGE, edits: PHONE_EDITS }), state: { ...ON, folder: FOLDER, appliable: ["1f3a-2"] }, changes: changes(), folderShown: true });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByRole("figure", { name: "Change to app/Http/Controllers/UserController.php" })).toHaveTextContent("'phone' => 2,");
    expect(screen.getByRole("figure", { name: "Change to database/migrations/add_phone.php" })).toHaveTextContent("(new)");
    expect(screen.queryByText("A change to a file you have. Copy it into your editor.")).toBeNull();
    expect(screen.getByText("Writes only these files in acme-api. Undo puts them back.")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Apply to my project" }));
    expect(a.onApply).toHaveBeenCalledWith("1f3a-2", "h1", undefined);
  });

  it("while the change is read, it says so; Apply waits for the diff", () => {
    panel({ answers: answered({ ...CHANGE, edits: PHONE_EDITS }), state: { ...ON, folder: FOLDER, appliable: ["1f3a-2"] }, changes: changes({ previews: { "1f3a-2": null } }) });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByText("Reading your files…")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Apply to my project" })).toBeNull();
  });

  it("a file other tools can run asks for a second click: the warning, then Apply anyway", () => {
    const a = panel({ answers: answered({ ...CHANGE, edits: PHONE_EDITS }), state: { ...ON, folder: FOLDER, appliable: ["1f3a-2"] }, changes: changes({ confirming: "1f3a-2" }) });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByRole("alert")).toHaveTextContent(CONFIRM_LINE);
    expect(screen.queryByRole("button", { name: "Apply to my project" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Apply anyway" }));
    expect(a.onApply).toHaveBeenCalledWith("1f3a-2", "h1", true);
  });

  it("an applied change offers Undo where Apply was", () => {
    const a = panel({ answers: answered({ ...CHANGE, edits: PHONE_EDITS }), state: { ...ON, folder: FOLDER, appliable: ["1f3a-2"], applied: ["1f3a-2"] } });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByText("Applied to your project")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Undo" }));
    expect(a.onUndo).toHaveBeenCalledWith("1f3a-2");
  });

  it("a change that can't be applied as the files are now says why, with Copy only", () => {
    const reason = "A new file already exists, so nothing was written.";
    panel({ answers: answered({ ...CHANGE, edits: PHONE_EDITS }), state: { ...ON, folder: FOLDER, appliable: ["1f3a-2"] }, changes: changes({ previews: { "1f3a-2": { hash: "", files: [], reason } } }) });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByText(new RegExp(reason))).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Apply to my project" })).toBeNull();
    expect(screen.getAllByRole("button", { name: "Copy" }).length).toBeGreaterThan(0);
  });

  it("without a folder now, an answer's edits are Copy only", () => {
    panel({ answers: answered({ ...CHANGE, edits: PHONE_EDITS }), state: { ...ON, appliable: [] }, folderShown: true });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByText("A change to a file you have. Copy it into your editor.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Apply to my project" })).toBeNull();
  });

  it("a chip's answer keeps the change it rewrote: its diff, Apply and Undo go by that answer's id", () => {
    const rewritten = answersReducer(answered({ ...CHANGE, edits: PHONE_EDITS }), {
      type: "screen_answer", ...BASE, suggestion_id: "r1", intent: "change", say: "Shorter.", rewrite_of: "1f3a-2", rewrite: "shorter",
    } as never);
    const a = panel({ answers: rewritten, state: { ...ON, folder: FOLDER, appliable: ["1f3a-2"] }, changes: changes() });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByRole("figure", { name: "Change to database/migrations/add_phone.php" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Apply to my project" }));
    expect(a.onApply).toHaveBeenCalledWith("1f3a-2", "h1", undefined);
    cleanup();
    const b = panel({ answers: rewritten, state: { ...ON, folder: FOLDER, appliable: ["1f3a-2"], applied: ["1f3a-2"], applied_changes: [{ id: "1f3a-2", files: ["app/Http/Controllers/UserController.php"] }] } });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    fireEvent.click(screen.getByRole("button", { name: "Undo" }));
    expect(b.onUndo).toHaveBeenCalledWith("1f3a-2");
  });

  it("an applied change keeps its Undo under the folder after the next look, until it is undone", () => {
    const applied = { applied: ["1f3a-2"], applied_changes: [{ id: "1f3a-2", files: ["app/Http/Controllers/UserController.php", "database/migrations/add_phone.php"] }] };
    // The next look's answer shows now: the change before it is still there, with its Undo.
    const a = panel({ answers: answered({ ...CHANGE, edits: PHONE_EDITS }, EXPLAIN_NEXT), folderShown: true, state: { ...ON, folder: FOLDER, appliable: ["1f3a-2"], ...applied } });
    const list = screen.getByRole("list", { name: "Applied changes" });
    expect(list).toHaveTextContent("Applied to your project: app/Http/Controllers/UserController.php, database/migrations/add_phone.php");
    fireEvent.click(within(list).getByRole("button", { name: "Undo" }));
    expect(a.onUndo).toHaveBeenCalledWith("1f3a-2");
    cleanup();
    // Undone (or the call ended): the row goes.
    panel({ answers: answered({ ...CHANGE, edits: PHONE_EDITS }, EXPLAIN_NEXT), folderShown: true, state: { ...ON, folder: FOLDER, appliable: ["1f3a-2"] } });
    expect(screen.queryByRole("list", { name: "Applied changes" })).toBeNull();
  });

  it("with the folder connected, a file the change writes shows as its diff only, never as a code block as well", () => {
    const code = [
      { language: "php", code: "'phone' => 2,", file_hint: "./app/Http/Controllers/UserController.php", note: null },
      { language: "bash", code: "php artisan migrate", file_hint: null, note: "Then run the migration." },
    ];
    panel({ answers: answered({ ...CHANGE, code, edits: PHONE_EDITS }), state: { ...ON, folder: FOLDER, appliable: ["1f3a-2"] }, changes: changes() });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByRole("figure", { name: "Change to app/Http/Controllers/UserController.php" })).toBeInTheDocument();
    expect(screen.queryByText("'phone' => 2,", { selector: "code, code *" })).toBeNull();
    expect(screen.getByText("php artisan migrate")).toBeInTheDocument();
    cleanup();
    // Without the folder: the code blocks as before.
    panel({ answers: answered({ ...CHANGE, code, edits: PHONE_EDITS }), state: ON });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getAllByText(/'phone' => 2,/).length).toBeGreaterThan(0);
  });

  it("the folder row says a look with files uses one Go deeper, and when none is left that looks go without files", () => {
    panel({ folderShown: true, state: { ...ON, folder: FOLDER } });
    expect(screen.getByText("When a look sends your files, it uses one Go deeper.")).toBeInTheDocument();
    cleanup();
    panel({ folderShown: true, state: { ...ON, folder: FOLDER, files_off: true } });
    expect(screen.getByText("No Go deeper left: looks go without your files.")).toBeInTheDocument();
    expect(screen.queryByText("When a look sends your files, it uses one Go deeper.")).toBeNull();
  });

  it("a plan without the project folder: its line with See plans, said once, never \"No Go deeper left\"", () => {
    const refused = answersReducer(NO_ANSWERS, { type: "screen_error", code: "folder_locked", message: "Connect project folder isn't in your plan.", retry: false, suggestion_id: null } as never);
    // The look's own error says it, with See plans: the folder row doesn't say it again.
    let a = panel({ folderShown: true, answers: refused, state: { ...ON, folder: FOLDER, files_off: true, folder_locked: true } });
    expect(screen.getAllByText("Connect project folder isn't in your plan.")).toHaveLength(1);
    expect(screen.queryByText("No Go deeper left: looks go without your files.")).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "See plans" }));
    expect(a.onPlans).toHaveBeenCalledTimes(1);
    cleanup();
    // Later looks: the folder row keeps the plan's line.
    a = panel({ folderShown: true, state: { ...ON, folder: FOLDER, files_off: true, folder_locked: true } });
    expect(screen.getAllByText("Connect project folder isn't in your plan.")).toHaveLength(1);
    expect(screen.queryByText("No Go deeper left: looks go without your files.")).toBeNull();
    expect(screen.queryByText("When a look sends your files, it uses one Go deeper.")).toBeNull();
    // See plans in the line reads as a link, as in every other line.
    expect(screen.getByRole("button", { name: "See plans" })).toHaveClass("el-sh__plans");
    fireEvent.click(screen.getByRole("button", { name: "See plans" }));
    expect(a.onPlans).toHaveBeenCalledTimes(1);
  });

  it("the project folder: connect, search, pin a file for the next question; Business only", () => {
    let a = panel({ folderShown: true });
    fireEvent.click(screen.getByRole("button", { name: "Connect project folder" }));
    expect(a.onConnectFolder).toHaveBeenCalled();
    cleanup();
    a = panel({ folderShown: true, state: { ...ON, folder: { name: "acme-api", files: 214, capped: false }, pinned: ["routes/web.php"] }, hits: [{ path: "routes/web.php", line: 2, text: "Route::get('/dashboard')" }] });
    expect(screen.getByText("214 files")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Search files" }));
    fireEvent.change(screen.getByLabelText("Search files"), { target: { value: "Route" } });
    expect(a.onSearch).toHaveBeenCalledWith("Route");
    const hit = screen.getByRole("button", { name: /routes\/web.php:2/ });
    expect(hit).toHaveAttribute("aria-pressed", "true");
    fireEvent.click(hit);
    expect(a.onPin).toHaveBeenCalledWith("routes/web.php", false);
    cleanup();
    panel({ folderShown: true, folderLocked: { plan: "Business" } });
    expect(screen.getByText("Connect project folder comes with Business.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Connect project folder" })).toBeNull();
  });

  it("speaks Urdu in an Urdu window; code, paths and the shortcut stay left to right", async () => {
    await act(() => setLanguage("ur", { root: false }));
    panel({ answers: answered(EXPLAIN) });
    expect(screen.getByRole("button", { name: (ur as Record<string, string>)["Look at screen"] })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: (ur as Record<string, string>)["Go deeper"] })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("radio", { name: (ur as Record<string, string>)["Code"] }));
    expect(document.querySelector("pre.el-sh__code")!.getAttribute("dir")).toBe("ltr");
  });

  it("every word the panel and the core's sentences show has its Urdu", () => {
    const catalogue = ur as Record<string, string>;
    const core = [
      "Screen help isn't available yet.", "Pick a window first.", "Still looking at the last one.", "That window closed. Pick it again.",
      "Couldn't capture that window. Try again.", "Screen help didn't answer. Try again.", "That window was too large to send. Try again.",
      "Screen help couldn't answer this time. Try again.", "Screen help couldn't help with this one.", "Screen help isn't in your plan.",
      "That app is kept out of screens, so screen help can't look at it.", "Screen help can't use that window. Pick another one.",
      "A file has changed since, so nothing was written.", "The text to change is in a file more than once, so nothing was written.",
      "A file is read-only, so nothing was written.", "Some new files couldn't be removed: :files. Remove these if you don't want them.",
      "That picture couldn't be read. Press Look at screen to take a new one.", "Press Look at screen to send the window.",
      "You've used this month's screen looks.", "Ask a question or pick a window first.", ...Object.values(SCREEN_CODES).map((c) => c.line),
      ...SHEET_LINES, ONE_LINE, "Turn on screen help?", "Looks at: :window", "Change", "Change what screen help looks at", "Pick a window", "Looked at: :window",
      "Not saved", "Kept in screen moments", "Keep", "Look closer", "Show the picture larger", "Show all (:count lines)", "This changes data. Check it before you run it.", "Check before you run it.",
      "Steps (for you, not to read out)", "Change this answer", "Shorter", "More detail", "Explain in Urdu", "Go deeper", "Working on a better answer…",
      "Screen help answers from this call (:count)", "Copy all", "We don't save these answers. They stay here until you close the card.", ":app meeting window", "the screen",
      "Screen help: On for this call", "Screen help: Off", "Keep works while a recording keeps screen moments.", "The picture wasn't kept in screen moments.", "Screens are paused. Turn them on to capture this screen.", "Resume the recording to capture the screen.", "An app you keep out of screens is showing, so nothing was captured.", "Screens are still starting. Try again in a moment.", "There's no picture to keep.", "Press Look at screen first.",
      "Screen help can't look at your screen on this connection.", "Call Assistant sends a picture of a window only when you press Look at screen, Look closer, Help me now or a button under its answer. It is saved only if you press Keep.", "Looks at",
      "The meeting window", "My screen", "Ask me each call", "Apps never captured", "Only on this computer. Another computer starts with screen help off.",
      "The code may be cut off: ask again for the rest", CONFIRM_LINE, "Apply anyway", "They asked about the screen. Press Look at screen (:keys).",
      "They asked about the screen. Press Look at screen.", "Live Assist is reconnecting. Try again in a moment.", "A file can't be read, so nothing was written.", "You've used this call's Go deeper looks. Plain looks still work.",
      "The pinned files are too large. Unpin some, then try again.", "Goes with your next question and uses one Go deeper", SECRET_QUESTION, "Send anyway", UNREAD_QUESTION, HELP_KEYS_TAKEN, "Don't send",
      "Screen help is off on test and exam pages.", "Couldn't check the meeting window. Try again.", "A new file already exists, so nothing was written.",
      "A file has changed since, so nothing was undone.", "Allow screen capture for EchoLedger in System Settings.", SWITCH_LINE,
    ];
    expect(core.filter((line) => !catalogue[line])).toEqual([]);
  });
  it("says what is true of a picture: who deletes it and when, and that only Keep saves it; in Urdu a button's name stands in quotation marks", () => {
    const catalogue = ur as Record<string, string>;
    const about = [SWITCH_LINE, ONE_LINE, SHEET_LINES[1], findSetting("assistant.screen_help")!.description!];
    for (const line of about) {
      expect(line).toMatch(/ saved (with your recording )?only if you press Keep\.$/);
      expect(line).not.toMatch(/nothing is (kept|saved)/i);
      expect(catalogue[line]).toContain("“رکھیں” دبائیں");
    }
    expect(SHEET_LINES[1]).toContain("through our server to the company that writes the answer, which deletes it within 30 days, or later if its safety check flags it.");
    // Help me now sends the picture too while screen help is on, and Go deeper and the chips send the last one again.
    for (const line of [ONE_LINE, about[3]]) expect(line).toContain("only when you press Look at screen, Look closer, Help me now or a button under its answer.");

    // Urdu has no capital letters: a button inside a sentence is quoted, in the words the button itself shows.
    const quoted = { "Look at screen": /Look at screen/, "Look closer": /Look closer/, "Help me now": /^Help me now keys|, Help me now or a button/, "Apply anyway": /press Apply anyway/, Undo: /^(Adds|Writes) only .*Undo/, Keep: /press Keep|^Keep works/ };
    for (const [name, says] of Object.entries(quoted)) {
      const lines = Object.keys(catalogue).filter((key) => key !== name && says.test(key));
      expect(lines.length, name).toBeGreaterThan(0);
      expect(lines.filter((key) => !catalogue[key].includes(`“${catalogue[name]}”`)), name).toEqual([]);
    }
  });
  it("in Urdu every line that names Go deeper says the chip's own words, never Go deeper in Latin", () => {
    const catalogue = ur as Record<string, string>;
    const named = Object.keys(catalogue).filter((key) => key.includes("Go deeper"));
    expect(named.length).toBeGreaterThan(5);
    expect(named.filter((key) => catalogue[key].includes("Go deeper") || !catalogue[key].includes(catalogue["Go deeper"]))).toEqual([]);
    // Where the name sits inside a sentence that reads on without it, it is quoted as the chip's name.
    expect(catalogue["You've used this call's Go deeper looks. Plain looks still work."]).toContain("اس کال کے 'گہرائی میں' جواب استعمال کر چکے ہیں۔");
    expect(catalogue["Goes with your next question and uses one Go deeper"]).toBe("آپ کے اگلے سوال کے ساتھ جائے گی اور ایک 'گہرائی میں' جواب استعمال کرے گی");
  });

  it("no teal button in the panel (Help me now is the card's own), only the secret question's Don't send; Look at screen, Ask and Apply are plain", () => {
    const change = { answers: answered({ ...CHANGE, edits: PHONE_EDITS }), state: { ...ON, folder: FOLDER, appliable: ["1f3a-2"] } };
    // Each teal button by the words it shows (Look at screen holds all its labels, one shown).
    const teal = () => [...document.querySelectorAll(".el-sh .el-button--primary")].map((b) => (b.querySelector("[data-shown]") ?? b).textContent);
    for (const [over, want, apply] of [
      [{ ...change, changes: changes() }, null, "Apply to my project"],
      [{ ...change, changes: changes({ confirming: "1f3a-2" }) }, null, "Apply anyway"],
      [{ state: { ...ON, secret_pending: true } }, "Don't send", null],
      [{ state: { ...ON, looks_left: 0 } }, null, null],
      [{ state: { ...ON, window: null } }, null, null],
      [{ state: { ...ON, nudge: true } }, null, null],
    ] as const) {
      cleanup();
      panel(over as Partial<ScreenHelpPanelProps>);
      const code = screen.queryByRole("radio", { name: "Code" });
      if (code) fireEvent.click(code);
      expect(teal()).toEqual(want ? [want] : []);
      if (apply) expect(screen.getByRole("button", { name: apply })).toHaveClass("el-button--secondary");
    }
    // On the card: Help me now is the one teal button.
    cleanup();
    const state = cardReducer({ ...EMPTY_CARD }, { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced"], resumed: false, practice: false });
    const props: ScreenHelpPanelProps = { state: ON, answers: answered(EXPLAIN), locked: null, folderShown: true, folderLocked: null, sheet: false, windows: null, hits: null, actions: actions() };
    render(<AssistCardV2 state={state} hint="natural" muted={false} screenHelp={<ScreenHelpPanel {...props} />} actions={new Proxy({}, { get: () => () => undefined }) as never} />);
    expect([...document.querySelectorAll(".el-assist .el-button--primary")].map((b) => b.textContent)).toEqual(["Help me now"]);
  });
});

describe("the card carries screen help", () => {
  it("the look's answer keeps the looked line and two lines; the card's answer gives way first, down to its question and first line; the smallest card's panel is one scroll", () => {
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "screenHelp.css"), "utf8");
    // The answer: its whole height up to half the card (beside the list after the call, which scrolls, it never shrinks).
    expect(css).toContain(".el-assist:has(> .el-sh) > .el-assist__scroll { flex: 0 0 auto; max-block-size: 50%; }");
    expect(css).toMatch(/\.el-assist > \.el-sh \{ flex: 1 1 auto; min-block-size: 0; overflow-y: auto;/);
    // Beside the call's panel it takes the whole shortfall first (its weight), never below its question (as measured)
    // and its first line.
    expect(css).toContain(".el-assist:has(> .el-sh--call) > .el-assist__scroll {\n  flex-shrink: 1000000;\n  min-block-size: calc(var(--el-assist-question-block, var(--el-text-caption-line)) + var(--el-space-8) + var(--el-text-title-s-line)");
    // The middle scrolls between the controls and the foot, never less than the looked line (as measured) and two
    // lines of the answer, Urdu's taller lines too.
    expect(css).toMatch(/\.el-assist > \.el-sh > \.el-sh__scroll \{ flex: 1 1 0; min-block-size: 0; contain: size; overflow-y: auto;/);
    expect(css).toContain(".el-assist > .el-sh > .el-sh__scroll:has(.el-sh__say, .el-sh__answer) { min-block-size: calc(var(--el-sh-head, calc(var(--el-space-32) + var(--el-sh-gap))) + 2 * var(--el-sh-say-line)); }");
    expect(css).toContain(".el-sh--call:lang(ur), :lang(ur) .el-sh--call { --el-sh-say-line: var(--el-text-urdu-body-line); }");
    // A short card halves the gaps, makes the question box a small button's height and drops the looked line's picture;
    // the smallest is one scroll, never a scroll inside a scroll.
    const short = css.slice(css.indexOf("@container assist-card (max-height: 400px) {"));
    expect(short).toContain(".el-sh--call { --el-sh-gap: var(--el-space-4); }");
    expect(short).toContain(".el-sh--call .el-sh__looked > .el-sh__thumb { display: none; }");
    const smallest = css.slice(css.indexOf("@container assist-card (max-height: 400px) and (max-width: 400px) {"));
    expect(smallest).toContain("{ flex: none; min-block-size: auto; contain: none; overflow: visible; }");
    expect(css).not.toContain(".el-assist > .el-sh--call { min-block-size: auto; overflow: visible; }");
    expect(css).not.toContain("position: sticky");
  });

  it("the panel measures the looked line above the answer for the middle's minimum, and the card its question", async () => {
    const frames: FrameRequestCallback[] = [];
    const raf = vi.spyOn(window, "requestAnimationFrame").mockImplementation((f) => frames.push(f));
    try {
      const rect = (top: number) => ({ top, bottom: top, left: 0, right: 0, width: 0, height: 0, x: 0, y: top, toJSON: () => null }) as DOMRect;
      const at = vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
        return rect(this.classList.contains("el-sh__answer") ? 162 : this.classList.contains("el-sh__scroll") ? 120 : 0);
      });
      panel({ state: { ...ON, looked: { window: ON.window!, at_ms: 0, thumb: null, kept: false, keep: false } }, answers: answered(EXPLAIN) });
      const middle = document.querySelector<HTMLElement>(".el-sh__scroll")!;
      // Written on the next frame (never inside a resize observer's callback), and only when it changed.
      expect(middle.style.getPropertyValue("--el-sh-head")).toBe("");
      act(() => frames.splice(0).forEach((f) => f(0)));
      expect(middle.style.getPropertyValue("--el-sh-head")).toBe("42px");
      at.mockRestore();
    } finally {
      raf.mockRestore();
    }
    const card = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "AssistCardV2.tsx"), "utf8");
    expect(card).toContain('setHeightVar(el.parentElement, "--el-assist-question-block", question?.offsetHeight ?? 0)');
    expect(card).toContain("new ResizeObserver(later)");
  });

  it("on a short card (its default 360 too) Connect project folder scrolls at the end of the look's answer; on a taller one it is the foot", () => {
    const media = (short: boolean) => vi.spyOn(window, "matchMedia").mockImplementation((query) => ({
      matches: short && query.startsWith("(max-height:"), media: query, onchange: null,
      addEventListener: () => undefined, removeEventListener: () => undefined, addListener: () => undefined, removeListener: () => undefined, dispatchEvent: () => false,
    }) as MediaQueryList);
    const looked = { window: ON.window!, at_ms: 0, thumb: null, kept: false, keep: false };
    window.matchMedia ??= (() => null) as never;
    const root = document.documentElement.style;
    root.setProperty("--el-breakpoint-short", "400px");
    root.setProperty("--el-space-8", "8px");
    let spy = media(true);
    panel({ state: { ...ON, looked }, answers: answered(EXPLAIN), folderShown: true });
    expect([...document.querySelector(".el-sh")!.children].map((c) => c.className)).toEqual(["el-sh__controls", "el-sh__scroll"]);
    expect(within(document.querySelector(".el-sh__scroll") as HTMLElement).getByRole("button", { name: "Connect project folder" })).toBeInTheDocument();
    // Nothing to scroll (no look yet): it stays the foot.
    cleanup();
    panel({ state: ON, folderShown: true });
    expect([...document.querySelector(".el-sh")!.children].map((c) => c.className)).toEqual(["el-sh__controls", "el-sh__row el-sh__foot"]);
    cleanup();
    spy.mockRestore();
    spy = media(false);
    panel({ state: { ...ON, looked }, answers: answered(EXPLAIN), folderShown: true });
    expect([...document.querySelector(".el-sh")!.children].map((c) => c.className)).toEqual(["el-sh__controls", "el-sh__scroll", "el-sh__row el-sh__foot"]);
    spy.mockRestore();
    root.removeProperty("--el-breakpoint-short");
    root.removeProperty("--el-space-8");
    // The short card's query is the card's own breakpoint and padding, read from the tokens.
    expect(shortCardQuery("400px", "8px")).toBe("(max-height: 416px)");
  });

  it("in the panel: the row, what it asks and the question box on top; the look and its answer in the middle; Connect project folder at the foot, outside what scrolls", () => {
    panel({ state: { ...ON, looked: { window: ON.window!, at_ms: 0, thumb: null, kept: false, keep: false } }, answers: answered(EXPLAIN), folderShown: true });
    const parts = [...document.querySelector(".el-sh")!.children].map((c) => c.className);
    expect(parts).toEqual(["el-sh__controls", "el-sh__scroll", "el-sh__row el-sh__foot"]);
    const controls = document.querySelector(".el-sh__controls")!;
    expect(within(controls as HTMLElement).getByRole("button", { name: "Look at screen" })).toBeInTheDocument();
    expect(within(controls as HTMLElement).getByLabelText("Ask about this window")).toBeInTheDocument();
    expect(document.querySelector(".el-sh__scroll .el-sh__answer")).not.toBeNull();
    expect(within(document.querySelector(".el-sh__foot") as HTMLElement).getByRole("button", { name: "Connect project folder" })).toBeInTheDocument();
    cleanup();
    // Not in the plan: its line is the foot. Connected: the folder scrolls with the answer. Nothing to show: no middle.
    panel({ folderShown: true, folderLocked: { plan: "Business" } });
    expect([...document.querySelector(".el-sh")!.children].map((c) => c.className)).toEqual(["el-sh__controls", "el-sh__upgrade el-sh__foot"]);
    cleanup();
    panel({ state: { ...ON, folder: { name: "acme-api", files: 214, capped: false } }, folderShown: true });
    expect([...document.querySelector(".el-sh")!.children].map((c) => c.className)).toEqual(["el-sh__controls", "el-sh__scroll"]);
    expect(document.querySelector(".el-sh__scroll .el-sh__folder")).not.toBeNull();
  });

  it("Earlier answers open on the card: the panel folds to its one row, and comes back whole when they close; a password seen still asks", () => {
    let state = cardReducer({ ...EMPTY_CARD }, { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced"], resumed: false, practice: false });
    for (const [id, text] of [["s0", "First answer."], ["s1", "Second answer."]]) {
      for (const m of [
        { type: "suggestion_start", suggestion_id: id, turn_id: null, kind: "answer", speculative: false, replaces: null, mode: "balanced", model: "haiku", draft: false },
        { type: "token", suggestion_id: id, text },
        { type: "suggestion_end", suggestion_id: id, status: "done" },
      ]) state = cardReducer(state, m as AssistMessage);
    }
    const props = (over: Partial<ScreenHelpState> = {}): ScreenHelpPanelProps => ({
      state: { ...ON, ...over, looked: { window: ON.window!, at_ms: 0, thumb: null, kept: false, keep: false } }, answers: answered(EXPLAIN), locked: null,
      folderShown: true, folderLocked: null, sheet: false, windows: null, hits: null, actions: actions(),
    });
    const card = (over: Partial<ScreenHelpState> = {}) => <AssistCardV2 state={state} hint="natural" muted={false} screenHelp={<ScreenHelpPanel {...props(over)} />}
      actions={new Proxy({}, { get: () => () => undefined }) as never} />;
    const view = render(card());
    const whole = () => [!!screen.queryByLabelText("Ask about this window"), !!document.querySelector(".el-sh__answer"), !!screen.queryByRole("button", { name: "Connect project folder" })];
    expect(whole()).toEqual([true, true, true]);
    fireEvent.click(screen.getByRole("button", { name: "Earlier answers (1)" }));
    expect(screen.getByTestId("assist-card")).toHaveClass("el-assist--earlier");
    expect(document.querySelector(".el-sh")).toHaveClass("el-sh--folded");
    expect(screen.getByRole("button", { name: "Look at screen" })).toBeInTheDocument();
    expect(whole(), "only the row").toEqual([false, false, false]);
    view.rerender(card({ secret_pending: true }));
    expect(screen.getByRole("alert")).toHaveTextContent(SECRET_QUESTION);
    fireEvent.click(screen.getByRole("button", { name: "Earlier answers (1)" }));
    expect(screen.getByTestId("assist-card")).not.toHaveClass("el-assist--earlier");
    expect(whole()).toEqual([true, true, true]);
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "screenHelp.css"), "utf8");
    expect(css).toContain(".el-assist--earlier:has(> .el-sh) > .el-assist__scroll { flex: 1 1 auto; max-block-size: none; }");
    expect(css).toContain(".el-assist--earlier > .el-sh { flex: 0 0 auto; }");
  });

  it("a look started while Earlier answers is open (its button or its keys) closes the list, so the look shows; opened during a look, the list stays", () => {
    let state = cardReducer({ ...EMPTY_CARD }, { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced"], resumed: false, practice: false });
    for (const [id, text] of [["s0", "First answer."], ["s1", "Second answer."]]) {
      for (const m of [
        { type: "suggestion_start", suggestion_id: id, turn_id: null, kind: "answer", speculative: false, replaces: null, mode: "balanced", model: "haiku", draft: false },
        { type: "token", suggestion_id: id, text },
        { type: "suggestion_end", suggestion_id: id, status: "done" },
      ]) state = cardReducer(state, m as AssistMessage);
    }
    const a = actions();
    const card = (over: Partial<ScreenHelpState> = {}) => <AssistCardV2 state={state} hint="natural" muted={false}
      screenHelp={<ScreenHelpPanel state={{ ...ON, ...over }} answers={answered(EXPLAIN)} locked={null} folderShown={false} folderLocked={null} sheet={false}
        windows={null} hits={null} actions={a} />}
      actions={new Proxy({}, { get: () => () => undefined }) as never} />;
    const listOpen = () => screen.getByRole("button", { name: "Earlier answers (1)" }).getAttribute("aria-expanded");
    const view = render(card());
    // Look at screen in the folded row: the press, then the core's busy state, closes the list.
    fireEvent.click(screen.getByRole("button", { name: "Earlier answers (1)" }));
    expect(listOpen()).toBe("true");
    fireEvent.click(screen.getByRole("button", { name: "Look at screen" }));
    expect(a.onLook).toHaveBeenCalled();
    view.rerender(card({ busy: true }));
    expect(listOpen()).toBe("false");
    expect(screen.getByTestId("assist-card")).not.toHaveClass("el-assist--earlier");
    expect(document.querySelector(".el-sh")).not.toHaveClass("el-sh--folded");
    // Opened while that look runs: it stays open, through the answer.
    fireEvent.click(screen.getByRole("button", { name: "Earlier answers (1)" }));
    expect(listOpen()).toBe("true");
    view.rerender(card({ busy: true }));
    expect(listOpen()).toBe("true");
    view.rerender(card());
    expect(listOpen()).toBe("true");
    // A look by its keys (the core's busy state alone) closes it too.
    view.rerender(card({ busy: true }));
    expect(listOpen()).toBe("false");
  });

  it("draws the panel under the answer's actions and adds Screen help to More", () => {
    const state = cardReducer({ ...EMPTY_CARD }, { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced"], resumed: false, practice: false });
    const noop = () => undefined;
    const toggle = vi.fn();
    render(<AssistCard state={state} hint="natural" muted={false} screenHelp={<p>PANEL</p>} screenHelpMenu={{ on: false, onToggle: toggle }}
      actions={{ onSend: noop, onMode: noop, onHint: noop, onThinking: noop, onMute: noop, onHide: noop, onCopyConsent: noop, onStartOffer: noop, onDismissOffer: noop, onEndAndStart: noop, onKeepRunning: noop }} />);
    expect(screen.getByText("PANEL")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    const item = screen.getByRole("menuitemcheckbox", { name: "Screen help: Off" });
    expect(item).toHaveAttribute("aria-checked", "false");
    fireEvent.click(item);
    expect(toggle).toHaveBeenCalled();
  });

  it("card v2 carries it too: the row under the chips and Screen help in the menu", () => {
    const state = cardReducer({ ...EMPTY_CARD }, { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced"], resumed: false, practice: false });
    const toggle = vi.fn();
    const noop = () => undefined;
    const v2Actions = new Proxy({}, { get: () => noop }) as never;
    render(<AssistCardV2 state={state} hint="natural" muted={false} screenHelp={<p>PANEL V2</p>} screenHelpMenu={{ on: true, onToggle: toggle }} actions={v2Actions} />);
    expect(screen.getByText("PANEL V2")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    const item = screen.getByRole("menuitemcheckbox", { name: "Screen help: On for this call" });
    expect(item).toHaveAttribute("aria-checked", "true");
    fireEvent.click(item);
    expect(toggle).toHaveBeenCalled();
  });

  it("card v2 after the call: no chips or Help me now, only what stays (the screen help list)", () => {
    let state = cardReducer({ ...EMPTY_CARD }, { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced"], resumed: false, practice: false });
    state = cardReducer(state, { type: "ended" } as AssistMessage);
    const noop = () => undefined;
    render(<AssistCardV2 state={state} hint="natural" muted={false} screenHelp={<p>LIST</p>} actions={new Proxy({}, { get: () => noop }) as never} />);
    expect(screen.getByText("LIST")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Help me now" })).toBeNull();
    expect(screen.queryByText("Suggestions appear here when they ask you something.")).toBeNull();
  });
});
