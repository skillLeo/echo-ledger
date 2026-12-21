// Screen help on the Call Assistant card (CA-C1, CA-C2, CA-C4; PROTOCOL.md "Screen help"): the answers the card
// keeps, the ⟦key word⟧ marks, each edit as a diff, and the panel in each of its states, in English and in Urdu.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { resetLanguageForTests, setLanguage } from "../../../i18n";
import ur from "../../../i18n/ur.json";
import { EMPTY_CARD, cardReducer } from "../card";
import { AssistCard } from "../AssistCard";
import { AssistCardV2 } from "../AssistCardV2";
import type { AssistMessage } from "../adapter";
import { ScreenHelpPanel, type ScreenHelpActions, type ScreenHelpPanelProps } from "./ScreenHelpPanel";
import {
  CONFIRM_LINE, HELP_KEYS_TAKEN, NO_ANSWERS, OFF_STATE, SECRET_QUESTION, SWITCH_LINE, UNREAD_QUESTION, answersReducer, blockTitle, changeWords, keyWordParts, stripMarks,
  type ScreenAnswer, type ScreenHelpState,
} from "./screenHelp";

vi.mock("@tauri-apps/api/core", async () => (await import("../../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../../test/tauri")).eventModule);

const ON: ScreenHelpState = { ...OFF_STATE, session_id: "as-1", on: true, supported: true, window: { kind: "window", title: "UserController.php — acme-api", app: "Visual Studio Code" }, hotkey: "⌃⌥⌘L" };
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

function actions(): ScreenHelpActions {
  return {
    onTurnOn: vi.fn(), onTurnOff: vi.fn(), onIntroDone: vi.fn(), onOpenWindows: vi.fn(), onPick: vi.fn(), onPickSystem: vi.fn(), onLook: vi.fn(),
    onAllowCapture: vi.fn(), onConnectFolder: vi.fn(), onForgetFolder: vi.fn(), onSearch: vi.fn(), onPin: vi.fn(), onCopy: vi.fn(), onApply: vi.fn(),
    onUndo: vi.fn(), onPlans: vi.fn(), onSendAnyway: vi.fn(), onDropLook: vi.fn(),
  };
}

function panel(over: Partial<ScreenHelpPanelProps> = {}) {
  const props: ScreenHelpPanelProps = {
    state: ON, answers: NO_ANSWERS, locked: null, folderShown: false, folderLocked: null, intro: false, windows: null, checks: {}, hits: null, actions: actions(), ...over,
  };
  render(<ScreenHelpPanel {...props} />);
  return props.actions;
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

  it("the card's own reducer leaves screen help's messages to its panel", () => {
    const before = { ...EMPTY_CARD, sessionId: "as-1" };
    expect(cardReducer(before, { type: "screen_answer", ...EXPLAIN } as AssistMessage)).toBe(before);
    expect(cardReducer(before, { type: "screen_error", code: "x", message: "y", retry: false, suggestion_id: null } as AssistMessage)).toBe(before);
    expect(cardReducer(before, { type: "say_delta", suggestion_id: "s", text: "x" } as AssistMessage)).toBe(before);
  });

  it("tints the ⟦key words⟧ and Copy strips their marks", () => {
    expect(keyWordParts("Use ⟦queues⟧ for ⟦slow calls⟧.")).toEqual([
      { text: "Use ", key: false }, { text: "queues", key: true }, { text: " for ", key: false }, { text: "slow calls", key: true }, { text: ".", key: false },
    ]);
    expect(stripMarks("Use ⟦queues⟧.")).toBe("Use queues.");
    expect(keyWordParts("")).toEqual([{ text: "", key: false }]);
  });

  it("names each file of a plan and each code block plainly", () => {
    const t = (k: string) => k;
    expect([changeWords("new", t), changeWords("edit", t), changeWords("+2 lines", t), changeWords("+1 line", t)]).toEqual(["(new)", "(edit)", "+2", "+1"]);
    expect(blockTitle(EXPLAIN.code[0])).toBe("app/Http/Controllers/OrderController.php");
    expect(blockTitle({ language: "sql", code: "", file_hint: null, note: null })).toBe("sql");
  });
});

describe("the screen help panel", () => {
  it("off: one quiet chip; the first time it says what screen help does before turning on", () => {
    const off = panel({ state: { ...OFF_STATE, session_id: "as-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Screen help: Off" }));
    expect(off.onTurnOn).toHaveBeenCalled();
  });

  it("the first-time line is the plan's exact words, with Turn on and Not now", () => {
    const a = panel({ state: { ...OFF_STATE, session_id: "as-1" }, intro: true });
    expect(screen.getByRole("note")).toHaveTextContent(SWITCH_LINE);
    fireEvent.click(screen.getByRole("button", { name: "Turn on" }));
    expect(a.onIntroDone).toHaveBeenCalledWith(true);
    fireEvent.click(screen.getByRole("button", { name: "Not now" }));
    expect(a.onIntroDone).toHaveBeenCalledWith(false);
  });

  it("on: the Screen help on badge, the window's chip and Look at screen with its shortcut", () => {
    const a = panel();
    expect(screen.getByText("Screen help on")).toBeInTheDocument();
    const chip = screen.getByRole("button", { name: "Screen help: Visual Studio Code. Change the window or turn it off" });
    expect(screen.getByText("⌃⌥⌘L")).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Ask about this window"), { target: { value: "What does index return?" } });
    fireEvent.click(screen.getByRole("button", { name: "Look at screen" }));
    expect(a.onLook).toHaveBeenCalledWith("What does index return?");
    fireEvent.click(chip);
    expect(a.onOpenWindows).toHaveBeenCalled();
    fireEvent.click(screen.getByRole("menuitem", { name: "Turn off screen help" }));
    expect(a.onTurnOff).toHaveBeenCalled();
  });

  it("the chip's menu lists the windows, the meeting first, and the system's picker", () => {
    const a = panel({ state: { ...ON, system_picker: true }, windows: [{ id: 3, app: "Zoom", title: "Zoom Meeting", meeting: true }, { id: 1, app: "Code", title: "routes/web.php", meeting: false }] });
    fireEvent.click(screen.getByRole("button", { name: /Screen help: Visual Studio Code/ }));
    const items = screen.getAllByRole("menuitem").map((b) => b.textContent);
    expect(items).toEqual(["Meeting window · Zoom", "Code · routes/web.php", "Choose another window", "Turn off screen help"]);
    fireEvent.click(screen.getByRole("menuitem", { name: "Meeting window · Zoom" }));
    expect(a.onPick).toHaveBeenCalledWith(3);
  });

  it("with no window picked, Ask sends the question alone (code, SQL or logic)", () => {
    const a = panel({ state: { ...ON, window: null } });
    expect(screen.getByRole("button", { name: "Pick a window. Change the window or turn it off".replace("Pick a window", "Screen help: Pick a window") })).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Ask for code, SQL or logic"), { target: { value: "Top 5 customers by revenue in SQL" } });
    fireEvent.submit(screen.getByLabelText("Ask for code, SQL or logic").closest("form")!);
    expect(a.onLook).toHaveBeenCalledWith("Top 5 customers by revenue in SQL");
  });

  it("a relay without screen help says so and offers no button that does nothing", () => {
    panel({ state: { ...ON, supported: false } });
    expect(screen.getByRole("status")).toHaveTextContent("Screen help isn't available yet.");
    expect(screen.queryByRole("button", { name: "Look at screen" })).toBeNull();
  });

  it("a plan without screen help shows its upgrade line, never a dead switch", () => {
    const a = panel({ locked: { plan: "Pro" }, state: { ...OFF_STATE, session_id: "as-1" } });
    expect(screen.getByText("Screen help comes with Pro.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Screen help: Off" })).toBeNull();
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
    fireEvent.click(screen.getByRole("button", { name: "Copy what to say" }));
    expect(a.onCopy).toHaveBeenCalledWith(stripMarks(EXPLAIN.say));
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByText("app/Http/Controllers/OrderController.php")).toBeInTheDocument();
    expect(screen.getByText("Loads the orders, newest first.")).toBeInTheDocument();
    const code = document.querySelector("pre.el-sh__code")!;
    expect(code.getAttribute("dir")).toBe("ltr");
    expect(code).toHaveTextContent("return view('orders');");
    fireEvent.click(within(document.querySelector(".el-sh__file") as HTMLElement).getByRole("button", { name: "Copy" }));
    expect(a.onCopy).toHaveBeenCalledWith(EXPLAIN.code[0].code);
  });

  it("the Say's first words show while the rest is written, with nothing to copy yet", () => {
    panel({ answers: answersReducer(NO_ANSWERS, { type: "say_delta", suggestion_id: "s", text: "This is the ⟦orders⟧ page" } as never) });
    expect(document.querySelector(".el-sh__say")).toHaveTextContent("This is the orders page");
    expect(screen.getByRole("button", { name: "Copy what to say" })).toBeDisabled();
    expect(screen.queryByRole("radio", { name: "Code" })).toBeNull();
  });

  it("a change: where it goes, its files and code, what to say with the honest time line", () => {
    panel({ answers: answered(CHANGE) });
    expect(document.querySelector(".el-sh__say")).toHaveTextContent("I'd need about 30 to 60 minutes after the call.");
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    const steps = document.querySelector(".el-sh__steps")!;
    expect([...steps.querySelectorAll("h3")].map((h) => h.textContent)).toEqual(["Where it goes", "The change", "What to say"]);
    expect(steps).toHaveTextContent("In app/Http/Controllers/UserController.php, in the store method.");
    expect(within(screen.getByRole("list", { name: "Files to change" })).getAllByRole("listitem").map((l) => l.textContent)).toEqual(["app/Http/Controllers/UserController.php +2", "database/migrations/add_phone.php (new)"]);
    expect(document.querySelectorAll("pre.el-sh__code")).toHaveLength(2);
    expect(screen.getByText("Connect your project folder to add the new files.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Apply to my project" })).toBeNull();
  });

  it("an answer cut at its longest says the code may be cut off", () => {
    panel({ answers: answered({ ...EXPLAIN, truncated: true }) });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByText("The code may be cut off: ask again for the rest")).toBeInTheDocument();
  });

  it("they asked about the screen: a line asks for a press of Look at screen; nothing is sent by itself", () => {
    const a = panel({ state: { ...ON, nudge: true } });
    expect(screen.getByText("They asked about the screen. Press Look at screen (⌃⌥⌘L).")).toBeInTheDocument();
    expect(a.onLook).not.toHaveBeenCalled();
  });

  it("a screen that seems to show a secret: the question, Send anyway and Don't send", () => {
    const a = panel({ state: { ...ON, secret_pending: true } });
    expect(screen.getByRole("alert")).toHaveTextContent(SECRET_QUESTION);
    fireEvent.click(screen.getByRole("button", { name: "Send anyway" }));
    expect(a.onSendAnyway).toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "Don't send" }));
    expect(a.onDropLook).toHaveBeenCalled();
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

  it("a relay with no screen help yet: the switch stays off and says so", () => {
    panel({ state: { ...OFF_STATE, session_id: "as-1", supported: false } });
    expect(screen.getByRole("button", { name: "Screen help: Off" })).toBeDisabled();
    expect(screen.getByRole("status")).toHaveTextContent("Screen help isn't available yet.");
  });

  it("with a folder connected: Apply to my project adds the new files, then Undo", () => {
    const folder = { name: "acme-api", files: 214, capped: false };
    const shown = { id: "1f3a-2", hash: "h1", files: [{ path: "database/migrations/add_phone.php", text: "<?php // add phone" }] };
    const a = panel({ answers: answered({ ...CHANGE, edits: [{ path: "app/Http/Controllers/UserController.php", find: "'email' => 1,", replace: "'email' => 1,\n'phone' => 2," }] }),
      state: { ...ON, folder, appliable: ["1f3a-2"], apply_files: [shown] }, checks: { "1f3a-2": null }, folderShown: true });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    // Exactly what Apply writes is shown first; a change to an existing file is Copy only.
    expect(screen.getByRole("figure", { name: "Apply adds these files" })).toHaveTextContent("database/migrations/add_phone.php");
    expect(screen.getByText("A change to a file you have. Copy it into your editor.")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Apply to my project" }));
    expect(a.onApply).toHaveBeenCalledWith("1f3a-2", "h1");
  });

  it("a file other tools can run asks for a second click: the warning, then Apply anyway", () => {
    const folder = { name: "acme-api", files: 214, capped: false };
    const a = panel({ answers: answered(CHANGE), state: { ...ON, folder, appliable: ["1f3a-2"], apply_files: [{ id: "1f3a-2", hash: "h1", files: [{ path: "package.json", text: "{}" }] }] }, checks: { "1f3a-2": null }, confirming: "1f3a-2" });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByRole("alert")).toHaveTextContent(CONFIRM_LINE);
    expect(screen.queryByRole("button", { name: "Apply to my project" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Apply anyway" }));
    expect(a.onApply).toHaveBeenCalledWith("1f3a-2", "h1", true);
  });

  it("an applied change offers Undo", () => {
    const folder = { name: "acme-api", files: 214, capped: false };
    const a = panel({ answers: answered(CHANGE), state: { ...ON, folder, appliable: ["1f3a-2"], applied: ["1f3a-2"] }, checks: { "1f3a-2": null } });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByText("Applied to your project")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Undo" }));
    expect(a.onUndo).toHaveBeenCalledWith("1f3a-2");
  });

  it("new files that can't be added any more say why instead of Apply", () => {
    const folder = { name: "acme-api", files: 214, capped: false };
    panel({ answers: answered(CHANGE), state: { ...ON, folder, appliable: ["1f3a-2"], apply_files: [{ id: "1f3a-2", hash: "h1", files: [{ path: "x.php", text: "x" }] }] }, checks: { "1f3a-2": "A new file already exists, so nothing was written." } });
    fireEvent.click(screen.getByRole("radio", { name: "Code" }));
    expect(screen.getByText("A new file already exists, so nothing was written.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Apply to my project" })).toBeNull();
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
    expect(screen.getByText((ur as Record<string, string>)["Screen help on"])).toBeInTheDocument();
    expect(screen.getByRole("button", { name: (ur as Record<string, string>)["Look at screen"] })).toBeInTheDocument();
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
      "That picture couldn't be read. Press Look at screen to take a new one.", "Press Look at screen to send the window.",
      "No screen looks are left on your plan. Questions without the screen still work.", "Ask a question or pick a window first.",
      "The code may be cut off: ask again for the rest", CONFIRM_LINE, "Apply anyway", "They asked about the screen. Press Look at screen (:keys).",
      "They asked about the screen. Press Look at screen.", "Live Assist is reconnecting. Try again in a moment.", "A file can't be read, so nothing was written.", "You've used this call's Go deeper looks. Plain looks still work.",
      "The pinned files are too large. Unpin some, then try again.", "Goes with your next question and uses one Go deeper", SECRET_QUESTION, "Send anyway", UNREAD_QUESTION, HELP_KEYS_TAKEN, "Don't send",
      "Screen help is off on test and exam pages.", "Couldn't check the meeting window. Try again.", "The change differs from the one shown. Look at it again, then apply.", "A new file already exists, so nothing was written.",
      "A file has changed since, so nothing was undone.", "Allow screen capture for EchoLedger in System Settings.", SWITCH_LINE,
    ];
    expect(core.filter((line) => !catalogue[line])).toEqual([]);
  });
});

describe("the card carries screen help", () => {
  it("draws the panel under the answer's actions and adds Screen help to More", () => {
    const state = cardReducer({ ...EMPTY_CARD }, { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced"], resumed: false, practice: false });
    const noop = () => undefined;
    const toggle = vi.fn();
    render(<AssistCard state={state} hint="natural" muted={false} screenHelp={<p>PANEL</p>} screenHelpMenu={{ on: false, onToggle: toggle }}
      actions={{ onSend: noop, onMode: noop, onHint: noop, onThinking: noop, onMute: noop, onHide: noop, onCopyConsent: noop, onStartOffer: noop, onDismissOffer: noop, onEndAndStart: noop, onKeepRunning: noop }} />);
    expect(screen.getByText("PANEL")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    fireEvent.click(screen.getByRole("menuitemcheckbox", { name: "Turn on screen help" }));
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
    fireEvent.click(screen.getByRole("menuitemcheckbox", { name: "Turn off screen help" }));
    expect(toggle).toHaveBeenCalled();
  });
});
