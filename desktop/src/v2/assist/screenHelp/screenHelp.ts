// Screen help on the Call Assistant card (plan CA-C1, CA-C2, CA-C4; services/assist-relay/PROTOCOL.md "Screen help"):
// the assistant looks at one window the person picked and explains it, answers about the codebase or writes code. The
// core owns the window, the frames (memory only), the relay and the project folder; this file is the card's typed seam
// to it and the pure parts the panel draws with: the answers kept from `screen_answer` and `screen_error`, the ⟦key
// word⟧ marks in Say, and each edit as a diff.
import { listen } from "@tauri-apps/api/event";
import { api } from "../../../lib/ipc";

export type WindowKind = "window" | "meeting";
export type ScreenWindow = { kind: WindowKind; title: string; app: string };
export type Pickable = { id: number; app: string; title: string; meeting: boolean };
export type ScreenHelpState = {
  session_id: string | null;
  on: boolean;
  /** The relay takes screen help (its `ready`); null before its `ready`. */
  supported: boolean | null;
  window: ScreenWindow | null;
  busy: boolean;
  folder: { name: string; files: number; capped: boolean } | null;
  pinned: string[];
  applied: string[];
  /** Every change applied this call, oldest first, with the files it wrote: each keeps its Undo until it is undone or
   * the call ends, whatever answer shows now. */
  applied_changes?: AppliedChange[];
  /** The answers whose edits can be applied to the connected folder (their diff shows first: ProjectChange). */
  appliable: string[];
  /** They asked about the screen: the panel asks for a press of Look at screen (never sent on its own). */
  nudge: boolean;
  /** The system's own window picker is offered (macOS). */
  system_picker: boolean;
  /** The last look stopped to ask first (Send anyway sends exactly that look; Don't send drops it): a password or key on
   * the screen, or (`unread`) text that couldn't be read to check it. */
  secret_pending: boolean;
  unread: boolean;
  /** Looks go without the connected folder's files: no Go deeper is left for them this call. */
  files_off?: boolean;
  /** Looks go without the folder's files because the plan has no project folder: the panel says so, with See plans. */
  folder_locked?: boolean;
  /** Help me now's keys couldn't be held: another app or action has them. */
  help_keys_taken: boolean;
  /** Screen looks left, only when few. */
  looks_left: number | null;
  notice: string | null;
  hotkey: string | null;
  permission: boolean;
  /** The last look (memory only, five minutes): its window, when, its small picture, and Keep. */
  looked?: Looked | null;
  /** The answers the chips and Go deeper can ask about again: those about the last request, while it is held. */
  asks_again?: string[];
};
/** The card's line about the last look: "Looked at: Zoom meeting window · 10:42 · Not saved [Keep] [Look closer]". */
export type Looked = { window: ScreenWindow | null; at_ms: number; thumb: string | null; kept: boolean; keep: boolean; /** Keep was pressed; the recording stores it at its next look. */ keeping?: boolean };
/** Asking again about the last look: Go deeper, or a chip that changes only what is said. */
export type Again = "deeper" | "shorter" | "detailed" | "urdu";
/** One block of the Code view, with Copy: its file (`file_hint`) and a short note when the relay gives them. */
export type CodeBlock = { language: string; code: string; file_hint: string | null; note: string | null };
export type PlanItem = { file: string; change: string };
export type Edit = { path: string; find: string; replace: string };
/** The relay's `screen_answer` (services/assist-relay/PROTOCOL.md); `partial` while only its Say's first words came. */
export type ScreenAnswer = {
  suggestion_id: string;
  intent: "explain" | "change" | "write" | string;
  say: string;
  where: string | null;
  plan: PlanItem[];
  code: CodeBlock[];
  open_next: string | null;
  scroll_down: boolean;
  estimate: { min_minutes: number; max_minutes: number } | null;
  looks_left: number | null;
  /** The relay's edits for the connected folder, shown as a diff before Apply (Copy only without the folder). */
  edits?: Edit[];
  /** A chip's answer: the answer its edits belong to (the core keeps them, applies them and undoes them by that id). */
  edits_of?: string;
  truncated?: boolean;
  partial?: boolean;
  /** The number of the last Say sentence taken (the core numbers them). */
  lastN?: number;
  /** A chip's answer: how it changed the answer it took the place of. */
  rewrite?: Again;
  /** When it came and what it looked at ("Zoom meeting window"), for the list after the call (the card stamps them). */
  at?: number;
  source?: string;
};
export type FileHit = { path: string; line: number | null; text: string | null };
export type AppliedChange = { id: string; files: string[] };
/** The id an answer's edits are kept by: a chip's answer carries the one it rewrote. */
export const editsId = (answer: ScreenAnswer): string => answer.edits_of ?? answer.suggestion_id;

/** What the card hears about screen help on `assist:message`. */
export type ScreenMessage =
  | ({ type: "screen_answer"; rewrite_of?: string; /** The window its own request looked at (none: a question alone). */ looked_at?: ScreenWindow | null } & ScreenAnswer)
  | { type: "forget" }
  | { type: "say_delta"; suggestion_id: string; text: string; reset?: boolean; n?: number; rewrite_of?: string; rewrite?: Again }
  | { type: "screen_error"; code: string; message: string; retry: boolean; suggestion_id: string | null };

export const OFF_STATE: ScreenHelpState = {
  session_id: null, on: false, supported: null, window: null, busy: false, folder: null, pinned: [], applied: [], applied_changes: [], appliable: [], files_off: false, folder_locked: false, nudge: false, system_picker: false, secret_pending: false, unread: false, help_keys_taken: false, looks_left: null, notice: null, hotkey: null, permission: true,
};

/** The core's line when Apply needs the second click (screen_help.rs CONFIRM). */
export const CONFIRM_LINE = "This adds a file other tools can run on their own. Check the code, then press Apply anyway.";

/** The core's question when the window seems to show a secret (screen_help.rs SECRET_QUESTION). */
export const SECRET_QUESTION = "This screen seems to show a password or key. Send it anyway?";
/** The core's question when the window's text couldn't be read to check it (screen_help.rs UNREAD_QUESTION). */
export const UNREAD_QUESTION = "Couldn't check this screen for passwords or keys. Send it anyway?";
/** Help me now's keys couldn't be held (screen_help.rs HELP_KEYS_TAKEN). */
export const HELP_KEYS_TAKEN = "Help me now keys are taken. Pick others in Settings.";

/** The switch's line in the prep (CA-C1). */
export const SWITCH_LINE = "Let the Assistant look at one window (your code, or the screen someone shares) and explain it or write code for you. The picture is saved only if you press Keep.";

/** The one line wherever screen help appears (V23-18). */
export const ONE_LINE = ":name sends a picture of the window only when you press Look at screen, Look closer, Help me now or a button under its answer. It is saved only if you press Keep.";
/** The first-time sheet's three lines (the owner's plan D9: no warning line, in interviews too). */
export const SHEET_LINES = [
  "Press Look at screen and EchoLedger takes one picture of the window you choose, then helps you explain it.",
  "The picture goes through our server to the company that writes the answer, which deletes it within 30 days, or later if its safety check flags it. It's saved with your recording only if you press Keep.",
  "Password managers and apps you exclude are never captured.",
] as const;
/** Said to the other side at once on a press (English, like the recording notice: the person says it). */
export const QUICK_LOOK = "Let me take a quick look at this.";
/** The recording notice's addition while screen help is on in the call. */
export const CONSENT_SCREEN = "and can read what's shared on screen when I ask";
/** Code over this many lines shows them, then "Show all". */
export const CODE_LINES = 14;

/** The recording notice, with what screen help adds while it is on (pure). */
export function consentLine(base: string, screenHelpOn: boolean): string {
  if (!screenHelpOn) return base;
  const at = base.lastIndexOf(". Is that okay");
  return at < 0 ? `${base} (${CONSENT_SCREEN})` : `${base.slice(0, at)}, ${CONSENT_SCREEN}${base.slice(at)}`;
}

/** Code that changes stored data (UPDATE, DELETE, DROP, ALTER, TRUNCATE): its check line is amber, else grey (pure). */
export function changesData(code: string): boolean {
  return /\b(update|delete|drop|alter|truncate)\b/i.test(code.replace(/(--|#|\/\/)[^\n]*/g, ""));
}

/** A code block's lines, cut to the first `CODE_LINES` until Show all (pure). */
export function codeLines(code: string, all: boolean): { shown: string; total: number; hidden: number } {
  const lines = code.replace(/\n+$/, "").split("\n");
  const shown = all ? lines : lines.slice(0, CODE_LINES);
  return { shown: shown.join("\n"), total: lines.length, hidden: lines.length - shown.length };
}

/** The meeting window or the app a look was of, as the card says it (pure). */
export function windowWords(w: ScreenWindow | null, t: (key: string, args?: Record<string, string | number>) => string): string {
  if (!w) return t("the screen");
  return w.kind === "meeting" ? t(":app meeting window", { app: w.app }) : (w.app || w.title);
}

/**
 * A screen answer as the card keeps it (pure): when it came (`at`, for the list after the call) and what its own request
 * looked at, from the core (`looked_at`); a question alone looked at nothing, so it names no window. Anything else as
 * it is.
 */
export function stamped<M extends { type: string }>(m: M, at: number | null, words: (key: string, args?: Record<string, string | number>) => string): M {
  if (m.type !== "screen_answer") return m;
  const looked = (m as { looked_at?: ScreenWindow | null }).looked_at;
  return { ...m, ...(at != null ? { at } : {}), ...(looked ? { source: windowWords(looked, words) } : {}) };
}

/** Copy all: every screen answer of the call, what to say and its code, as plain text (pure). */
export function copyAllText(list: ScreenAnswer[]): string {
  return list.filter((a) => !a.partial).map((a) => [stripMarks(a.say), ...a.code.map((c) => c.code)].filter(Boolean).join("\n\n")).join("\n\n---\n\n");
}

/** The features and flags (the server decides both). */
export const FEATURE = "screen_help";
export const FOLDER_FEATURE = "project_folder";
export const FLAG = "ca_screen_help";
export const FOLDER_FLAG = "ca_project_folder";

/** The answers of this call, newest last, and the last error about a request. */
export type Answers = { list: ScreenAnswer[]; error: { code: string; message: string } | null };
export const NO_ANSWERS: Answers = { list: [], error: null };
const KEPT = 10;

const EMPTY_ANSWER: Omit<ScreenAnswer, "suggestion_id"> = {
  intent: "explain", say: "", where: null, plan: [], code: [], open_next: null, scroll_down: false, estimate: null, looks_left: null,
};

/**
 * The answers after one more message (pure): a Say's first words (`say_delta`) show at once and grow, its
 * `screen_answer` takes their place; an error ends a Say still coming. Anything else leaves them as they were.
 */
export function answersReducer(state: Answers, m: { type: string }): Answers {
  const keep = (list: ScreenAnswer[]) => list.slice(-KEPT);
  if (m.type === "say_delta") {
    const d = m as Extract<ScreenMessage, { type: "say_delta" }>;
    const at = state.list.find((a) => a.suggestion_id === d.suggestion_id);
    if (at && !at.partial) return state;
    // `reset`: a new attempt; the words of the one before are never shown, copied or read out again.
    // Each delta is a whole sentence: joined with a space. A number at or below the last one taken is a repeat (a
    // window reading the session back while it hears it live).
    if (at && d.n != null && at.lastN != null && d.n <= at.lastN) return state;
    const joined = at && !d.reset && at.say ? `${at.say} ${d.text.trimStart()}` : d.text;
    // A chip's first words show with the code of the answer it rewrites.
    const base = !at && d.rewrite_of ? state.list.find((x) => x.suggestion_id === d.rewrite_of && !x.partial) : undefined;
    const grown: ScreenAnswer = at ? { ...at, say: joined, lastN: d.n ?? at.lastN }
      : base ? { ...base, suggestion_id: d.suggestion_id, edits_of: editsId(base), say: d.text, partial: true, lastN: d.n, rewrite: d.rewrite }
        : { ...EMPTY_ANSWER, suggestion_id: d.suggestion_id, say: d.text, partial: true, lastN: d.n };
    return { list: keep([...state.list.filter((a) => a.suggestion_id !== d.suggestion_id), grown]), error: null };
  }
  if (m.type === "screen_answer") {
    const a = m as Extract<ScreenMessage, { type: "screen_answer" }>;
    let answer: ScreenAnswer = {
      suggestion_id: a.suggestion_id, intent: a.intent ?? "explain", say: a.say ?? "", where: a.where ?? null, plan: a.plan ?? [], code: a.code ?? [],
      open_next: a.open_next ?? null, scroll_down: !!a.scroll_down, estimate: a.estimate ?? null, looks_left: a.looks_left ?? null, truncated: !!a.truncated,
      edits: a.edits ?? [],
      ...(a.at != null ? { at: a.at } : {}), ...(a.source ? { source: a.source } : {}),
    };
    // A chip's answer changes only what is said: the answer it rewrites keeps its place, code, plan and edits.
    const base = a.rewrite_of ? state.list.find((x) => x.suggestion_id === a.rewrite_of && !x.partial) : undefined;
    if (base) {
      answer = {
        ...base, suggestion_id: a.suggestion_id, edits_of: editsId(base), say: answer.say, looks_left: answer.looks_left ?? base.looks_left, rewrite: (a as { rewrite?: Again }).rewrite,
        ...(a.at != null ? { at: a.at } : {}),
      };
      return { list: keep([...state.list.filter((x) => x.suggestion_id !== answer.suggestion_id && x.suggestion_id !== base.suggestion_id), answer]), error: null };
    }
    return { list: keep([...state.list.filter((x) => x.suggestion_id !== answer.suggestion_id), answer]), error: null };
  }
  if (m.type === "screen_error") {
    const e = m as Extract<ScreenMessage, { type: "screen_error" }>;
    return { list: state.list.filter((a) => !(a.partial && a.suggestion_id === e.suggestion_id)), error: { code: e.code, message: e.message } };
  }
  // The plan was raised since the month's looks ran out: the limit is no longer the last word.
  if (m.type === "limit_lifted") return state.error?.code === "screen_help_limit" ? { ...state, error: null } : state;
  // A new session starts with none, and closing the card after the call forgets them.
  if (m.type === "forget" || (m.type === "ready" && (m as { resumed?: boolean }).resumed === false)) return NO_ANSWERS;
  return state;
}

/**
 * Say's text in parts: the ⟦key words⟧ the natural style marks (tinted on the card) and the rest. A mark without its
 * pair is never shown: its words read as plain text.
 */
export function keyWordParts(text: string): { text: string; key: boolean }[] {
  const parts: { text: string; key: boolean }[] = [];
  const plain = (words: string) => {
    const clean = stripMarks(words);
    if (!clean) return;
    const last = parts[parts.length - 1];
    if (last && !last.key) last.text += clean;
    else parts.push({ text: clean, key: false });
  };
  const re = /⟦([^⟦⟧]*)⟧/g;
  let at = 0;
  for (const m of text.matchAll(re)) {
    if (m.index! > at) plain(text.slice(at, m.index));
    if (m[1]) parts.push({ text: m[1], key: true });
    at = m.index! + m[0].length;
  }
  if (at < text.length) plain(text.slice(at));
  return parts.length ? parts : [{ text: "", key: false }];
}

/** What Copy puts on the clipboard: the words without their ⟦ ⟧ marks. */
export function stripMarks(text: string): string {
  return text.replace(/[⟦⟧]/g, "");
}

/** A plan's change as the card says it: "new", "+2 lines" or "edit", in the window's language. */
export function changeWords(change: string, t: (key: string, args?: Record<string, string | number>) => string): string {
  const c = change.trim().toLowerCase();
  // Words, never a bare "+1": a new file, or one that is changed (however many lines).
  if (c === "new") return t("screen_help_context.file_new");
  if (c === "edit" || /^\+\d+ lines?$/.test(c)) return t("screen_help_context.file_changed");
  return change;
}

/** The code's place as the card says it: its file, else its language. */
export function blockTitle(code: CodeBlock): string {
  return code.file_hint || code.language || "text";
}

/**
 * The core's state as the card reads it (pure): what it sent over OFF_STATE, so a part it left out (none at all, or a
 * field this card knows and that core doesn't) reads as off, never undefined. Read defensively like the flags (flags.ts):
 * a state the card couldn't read once blanked the whole card.
 */
export function readState(raw: unknown): ScreenHelpState {
  return raw && typeof raw === "object" && !Array.isArray(raw) ? { ...OFF_STATE, ...(raw as Partial<ScreenHelpState>) } : OFF_STATE;
}

/** The core's screen help commands (lib/ipc.ts) and its two events, typed for the panel. */
export const screenHelp = {
  state: () => api.screenHelpState().then(readState),
  set: (on: boolean) => api.screenHelpSet(on).then(readState),
  windows: () => api.screenHelpWindows() as Promise<Pickable[]>,
  pick: (id: number) => api.screenHelpPick(id).then(readState),
  pickWithSystem: () => api.screenHelpPickSystem().then(readState),
  look: (question: string, trigger: "button" | "hotkey" = "button", options: { closer?: boolean; sendAnyway?: boolean } = {}) =>
    api.screenHelpLook(question, trigger, options.closer ?? false, options.sendAnyway ?? false).then(readState),
  /** Don't send: the look the card asked about is forgotten. */
  dropLook: () => api.screenHelpDropLook().then(readState),
  /** Go deeper on the last look, or a chip on answer `of`: the same picture again. */
  again: (kind: Again, of: string) => api.screenHelpAgain(kind, of).then(readState),
  /** Keep: the last look's picture as a screen moment of the running recording. */
  keep: () => api.screenHelpKeep().then(readState),
  connectFolder: () => api.screenHelpFolderConnect().then(readState),
  forgetFolder: () => api.screenHelpFolderForget().then(readState),
  search: (query: string) => api.screenHelpSearch(query) as Promise<FileHit[]>,
  pin: (path: string, pinned: boolean) => api.screenHelpPin(path, pinned).then(readState),
  apply: (requestId: string, shown: string, confirmed = false) => api.screenHelpApply(requestId, shown, confirmed),
  undo: (requestId: string) => api.screenHelpUndo(requestId),
  plans: () => api.screenHelpPlans(),
  defaultOn: () => api.screenHelpDefault(),
  setDefaultOn: (on: boolean) => api.screenHelpDefaultSet(on),
  onState: (cb: (s: ScreenHelpState) => void) => listen<unknown>("screen_help:state", (e) => cb(readState(e.payload))),
};
