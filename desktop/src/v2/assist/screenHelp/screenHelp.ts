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
  /** The answers whose new files can be written to the connected folder. */
  appliable: string[];
  /** Exactly what Apply writes for each answer (shown before Apply), with the hash Apply names. */
  apply_files: { id: string; hash: string; files: { path: string; text: string }[] }[];
  /** They asked about the screen: the panel asks for a press of Look at screen (never sent on its own). */
  nudge: boolean;
  /** The system's own window picker is offered (macOS). */
  system_picker: boolean;
  /** The last look stopped to ask first (Send anyway sends exactly that look; Don't send drops it): a password or key on
   * the screen, or (`unread`) text that couldn't be read to check it. */
  secret_pending: boolean;
  unread: boolean;
  /** Help me now's keys couldn't be held: another app or action has them. */
  help_keys_taken: boolean;
  /** Screen looks left, only when few. */
  looks_left: number | null;
  notice: string | null;
  hotkey: string | null;
  permission: boolean;
};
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
  /** The relay's edits for the connected folder: new files may be applied; a change to an existing file is Copy only. */
  edits?: Edit[];
  truncated?: boolean;
  partial?: boolean;
  /** The number of the last Say sentence taken (the core numbers them). */
  lastN?: number;
};
export type FileHit = { path: string; line: number | null; text: string | null };

/** What the card hears about screen help on `assist:message`. */
export type ScreenMessage =
  | ({ type: "screen_answer" } & ScreenAnswer)
  | { type: "say_delta"; suggestion_id: string; text: string; reset?: boolean; n?: number }
  | { type: "screen_error"; code: string; message: string; retry: boolean; suggestion_id: string | null };

export const OFF_STATE: ScreenHelpState = {
  session_id: null, on: false, supported: null, window: null, busy: false, folder: null, pinned: [], applied: [], appliable: [], apply_files: [], nudge: false, system_picker: false, secret_pending: false, unread: false, help_keys_taken: false, looks_left: null, notice: null, hotkey: null, permission: true,
};

/** The switch's one line (CA-C1), shown the first time it is turned on and beside it in the card's More. */
/** The core's line when Apply needs the second click (screen_help.rs CONFIRM). */
export const CONFIRM_LINE = "This adds a file other tools can run on their own. Check the code, then press Apply anyway.";

/** The core's question when the window seems to show a secret (screen_help.rs SECRET_QUESTION). */
export const SECRET_QUESTION = "This screen seems to show a password or key. Send it anyway?";
/** The core's question when the window's text couldn't be read to check it (screen_help.rs UNREAD_QUESTION). */
export const UNREAD_QUESTION = "Couldn't check this screen for passwords or keys. Send it anyway?";
/** Help me now's keys couldn't be held (screen_help.rs HELP_KEYS_TAKEN). */
export const HELP_KEYS_TAKEN = "Help me now keys are taken. Pick others in Settings.";

export const SWITCH_LINE = "Let the Assistant look at one window (your code, or the screen someone shares) and explain it or write code for you. Nothing is saved.";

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
    const grown: ScreenAnswer = at ? { ...at, say: joined, lastN: d.n ?? at.lastN } : { ...EMPTY_ANSWER, suggestion_id: d.suggestion_id, say: d.text, partial: true, lastN: d.n };
    return { list: keep([...state.list.filter((a) => a.suggestion_id !== d.suggestion_id), grown]), error: null };
  }
  if (m.type === "screen_answer") {
    const a = m as Extract<ScreenMessage, { type: "screen_answer" }>;
    const answer: ScreenAnswer = {
      suggestion_id: a.suggestion_id, intent: a.intent ?? "explain", say: a.say ?? "", where: a.where ?? null, plan: a.plan ?? [], code: a.code ?? [],
      open_next: a.open_next ?? null, scroll_down: !!a.scroll_down, estimate: a.estimate ?? null, looks_left: a.looks_left ?? null, truncated: !!a.truncated,
      edits: a.edits ?? [],
    };
    return { list: keep([...state.list.filter((x) => x.suggestion_id !== answer.suggestion_id), answer]), error: null };
  }
  if (m.type === "screen_error") {
    const e = m as Extract<ScreenMessage, { type: "screen_error" }>;
    return { list: state.list.filter((a) => !(a.partial && a.suggestion_id === e.suggestion_id)), error: { code: e.code, message: e.message } };
  }
  // A new session starts with none.
  if (m.type === "ready" && (m as { resumed?: boolean }).resumed === false) return NO_ANSWERS;
  return state;
}

/** Say's text in parts: the ⟦key words⟧ the natural style marks (tinted on the card) and the rest. */
export function keyWordParts(text: string): { text: string; key: boolean }[] {
  const parts: { text: string; key: boolean }[] = [];
  const re = /⟦([^⟦⟧]*)⟧/g;
  let at = 0;
  for (const m of text.matchAll(re)) {
    if (m.index! > at) parts.push({ text: text.slice(at, m.index), key: false });
    if (m[1]) parts.push({ text: m[1], key: true });
    at = m.index! + m[0].length;
  }
  if (at < text.length) parts.push({ text: text.slice(at), key: false });
  return parts.length ? parts : [{ text: "", key: false }];
}

/** What Copy puts on the clipboard: the words without their ⟦ ⟧ marks. */
export function stripMarks(text: string): string {
  return text.replace(/[⟦⟧]/g, "");
}

/** A plan's change as the card says it: "new", "+2 lines" or "edit", in the window's language. */
export function changeWords(change: string, t: (key: string, args?: Record<string, string | number>) => string): string {
  const c = change.trim().toLowerCase();
  if (c === "new") return t("(new)");
  if (c === "edit") return t("(edit)");
  const lines = /^\+(\d+) lines?$/.exec(c);
  return lines ? `+${lines[1]}` : change;
}

/** The code's place as the card says it: its file, else its language. */
export function blockTitle(code: CodeBlock): string {
  return code.file_hint || code.language || "text";
}

/** The core's screen help commands (lib/ipc.ts) and its two events, typed for the panel. */
export const screenHelp = {
  state: () => api.screenHelpState() as Promise<ScreenHelpState>,
  set: (on: boolean) => api.screenHelpSet(on) as Promise<ScreenHelpState>,
  windows: () => api.screenHelpWindows() as Promise<Pickable[]>,
  pick: (id: number) => api.screenHelpPick(id) as Promise<ScreenHelpState>,
  pickWithSystem: () => api.screenHelpPickSystem() as Promise<ScreenHelpState>,
  look: (question: string, trigger: "button" | "hotkey" = "button", options: { closer?: boolean; sendAnyway?: boolean } = {}) =>
    api.screenHelpLook(question, trigger, options.closer ?? false, options.sendAnyway ?? false) as Promise<ScreenHelpState>,
  /** Don't send: the look the card asked about is forgotten. */
  dropLook: () => api.screenHelpDropLook() as Promise<ScreenHelpState>,
  connectFolder: () => api.screenHelpFolderConnect() as Promise<ScreenHelpState>,
  forgetFolder: () => api.screenHelpFolderForget() as Promise<ScreenHelpState>,
  search: (query: string) => api.screenHelpSearch(query) as Promise<FileHit[]>,
  pin: (path: string, pinned: boolean) => api.screenHelpPin(path, pinned) as Promise<ScreenHelpState>,
  check: (requestId: string) => api.screenHelpCheck(requestId),
  apply: (requestId: string, shown: string, confirmed = false) => api.screenHelpApply(requestId, shown, confirmed),
  undo: (requestId: string) => api.screenHelpUndo(requestId),
  plans: () => api.screenHelpPlans(),
  defaultOn: () => api.screenHelpDefault(),
  setDefaultOn: (on: boolean) => api.screenHelpDefaultSet(on),
  onState: (cb: (s: ScreenHelpState) => void) => listen<ScreenHelpState>("screen_help:state", (e) => cb(e.payload)),
};
