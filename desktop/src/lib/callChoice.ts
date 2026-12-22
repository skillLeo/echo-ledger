// The call choice (docs/v2/copy/call-choice.md): the words, the setting and the card's small rules, shared by both
// designs' after-call card, the pill's menu and Settings. The words are said in the window's language (getters through
// t()); names and numbers stay isolated so a right-to-left window reads them right.
import { useEffect, useRef, useState, type CSSProperties, type FocusEvent, type PointerEvent as ReactPointerEvent } from "react";
import { listen } from "@tauri-apps/api/event";
import { api, type AfterEachCall, type CallChoice, type CallDone, type PendingItem, type RuleOffer, type Settings, type SettingsPatch } from "./ipc";
import { sourceAppLabel } from "./format";
import { reviewDuration } from "./controls";
import { inPerson } from "./pending";
import { t, tc } from "../i18n";

/**
 * The copy deck's words (key: the deck's key), in the window's language. Never "Keep" or "Skip" alone: they don't say
 * what happens.
 */
export const CALL_WORDS = {
  get transcribe() { return t("Transcribe"); },
  get save_audio_only() { return t("Save audio only"); },
  get save_audio_all() { return t("Save all as audio only"); },
  get delete() { return t("Delete"); },
  get dont_record() { return t("Don't record"); },
  get undo() { return t("Undo"); },
  get setting_title() { return t("After each call"); },
  get setting_ask() { return t("Ask me"); },
  get setting_ask_help() { return t("A small card after each call."); },
  get setting_transcribe() { return t("Transcribe every call"); },
  get setting_transcribe_help() { return t("No question."); },
  get setting_audio() { return t("Save audio only"); },
  get setting_audio_help() { return t("No question. Transcribe later from the Library if you want."); },
  get setting_off() { return t("Don't record calls"); },
  get setting_off_help() { return t("Calls are not recorded. You can still record one from the pill or Record."); },
  get when_title() { return t("When to ask"); },
  get when_after() { return t("After the call (recommended)"); },
  get when_start() { return t("At the start of the call"); },
  get pill_transcribe() { return t("Transcribe this call"); },
  get pill_audio() { return t("Save audio only"); },
  get pill_stop_delete() { return t("Stop and delete"); },
  get start_banner() { return t("Recording this call"); },
  get card_close_desktop() { return t("Close to keep audio only"); },
  get card_first_hint() { return t("You can change this in Settings › After each call."); },
  get card_always() { return t("Always do this?"); },
  get card_always_yes() { return t("Yes"); },
  get done_transcribing() { return t("Transcribing…"); },
  get done_audio() { return t("Saved as audio"); },
  get done_deleted() { return t("Deleted"); },
  get grouped_review() { return t("Review"); },
  get restored_delete() { return t("Deleted just before EchoLedger closed. Choose again."); },
};

/**
 * The Recording reminder (PR-H07): its line beside the pill once a call starts recording and its OK, and the setting's
 * words, in the window's language.
 */
export const REMINDER_WORDS = {
  get line() { return t("Let them know you're recording"); },
  get ok() { return t("OK"); },
  get setting_title() { return t("Recording reminder"); },
  get remind() { return t("Remind me"); },
  get remind_help() { return t("When a call starts recording: “Let them know you're recording.”"); },
  get off() { return t("Don't remind me"); },
  get off_help() { return t("You tell people yourself."); },
  get why() { return t("In some places everyone on a call must agree to be recorded."); },
};
export const REMINDER_OPTIONS: { value: "remind" | "off"; readonly label: string; readonly hint: string }[] = [
  { value: "remind", get label() { return REMINDER_WORDS.remind; }, get hint() { return REMINDER_WORDS.remind_help; } },
  { value: "off", get label() { return REMINDER_WORDS.off; }, get hint() { return REMINDER_WORDS.off_help; } },
];

/** "0:44 · just now" (card_meta). */
export const cardMeta = (durationMs: number): string => t(":duration · just now", { duration: reviewDuration(durationMs) });
/** "3 calls saved as audio" (grouped_audio). */
export const groupedAudio = (count: number): string => tc(":count calls saved as audio", count);

/** The seconds the card waits before it saves the audio only (it was 12 s). */
export const CARD_SECONDS = 8;
/** The seconds a confirmation and its Undo stay; the choice is applied then. */
export const CONFIRM_SECONDS = 8;
/** The seconds the start banner stays beside the pill. */
export const START_BANNER_SECONDS = 5;
/** How far the card is dragged sideways before letting go saves the audio only ("Swipe away"). */
export const SWIPE_AWAY_PX = 80;

/** The card's name: the recording's title, else who the call was with, else "Call" ("Recording" for Record now's
 * recording in the room, REC-02). */
export function cardName(item: Pick<PendingItem, "title" | "callerName"> & Partial<Pick<PendingItem, "mode" | "sourceApp">>): string {
  return item.title?.trim() || item.callerName?.trim() || (inPerson(item) ? t("Recording") : t("Call"));
}

/** What a confirmation says first. */
export function doneText(done: Pick<CallDone, "kind">): string {
  return done.kind === "transcribe" ? CALL_WORDS.done_transcribing : done.kind === "audio" ? CALL_WORDS.done_audio : CALL_WORDS.done_deleted;
}

/** "After each call" as Settings shows it: Don't record calls while calls are not recorded by themselves. */
export function afterEachCallOf(settings: Pick<Settings, "autoMode" | "afterCall">): AfterEachCall {
  return settings.autoMode ? settings.afterCall : "off";
}

/** The patch that chooses `value`: Don't record calls turns automatic recording off and keeps the choice under it. */
export function afterEachCallPatch(value: AfterEachCall): SettingsPatch {
  return value === "off" ? { autoMode: false } : { autoMode: true, afterCall: value };
}

/** The four choices with their help lines, in the deck's order. */
export const AFTER_EACH_CALL_OPTIONS: { value: AfterEachCall; readonly label: string; readonly hint: string }[] = [
  { value: "ask", get label() { return CALL_WORDS.setting_ask; }, get hint() { return CALL_WORDS.setting_ask_help; } },
  { value: "always_transcribe", get label() { return CALL_WORDS.setting_transcribe; }, get hint() { return CALL_WORDS.setting_transcribe_help; } },
  { value: "always_audio", get label() { return CALL_WORDS.setting_audio; }, get hint() { return CALL_WORDS.setting_audio_help; } },
  { value: "off", get label() { return CALL_WORDS.setting_off; }, get hint() { return CALL_WORDS.setting_off_help; } },
];

/** "Always do this? Transcribe every call": the deck's question with the setting Yes will choose (offered only for
 * Transcribe every call and Save audio only, never Don't record calls). */
export function alwaysOffer(value: AfterEachCall): string {
  const choice = AFTER_EACH_CALL_OPTIONS.find((o) => o.value === value)?.label;
  return choice ? t("Always do this? :choice", { choice }) : CALL_WORDS.card_always;
}

/** The offer of a rule in its words: "Always transcribe calls with Ahmed?", "Always save audio only for Zoom calls?". */
export function ruleOfferText(offer: RuleOffer): string {
  const transcribe = offer.action === "always_transcribe";
  if (offer.kind === "contact" && offer.name) {
    return transcribe ? t("Always transcribe calls with :name?", { name: offer.name }) : t("Always save audio only for calls with :name?", { name: offer.name });
  }
  const app = sourceAppLabel(offer.sourceApp ?? "");
  return transcribe ? t("Always transcribe :app calls?", { app }) : t("Always save audio only for :app calls?", { app });
}

/** The rows a list of grouped calls shows before "+N more" (the core's after_call::GROUP_ROWS). */
export const GROUP_ROWS = 3;

/** "4 calls" (grouped_mixed): the grouped card's first line when its calls had different choices. */
export const groupedMixed = (count: number): string => tc(":count calls", count);

/** The grouped card's first line: "3 calls saved as audio" when every call in it is saved as audio, else "3 calls". */
export function groupHeadline(calls: Pick<CallDone, "kind">[]): string {
  return calls.length > 0 && calls.every((c) => c.kind === "audio") ? groupedAudio(calls.length) : groupedMixed(calls.length);
}

/**
 * The rows a list of grouped calls shows (the core's after_call::visible_rows): every Delete, always, so its Undo is
 * always there, and the newest Transcribe and Save audio only rows up to GROUP_ROWS rows in all; the others fold into
 * "+N more" (their audio is kept either way).
 */
export function visibleRows<T extends Pick<CallDone, "kind">>(calls: T[]): { shown: T[]; more: number } {
  const deletes = calls.filter((c) => c.kind === "delete").length;
  const others = calls.length - deletes;
  const room = Math.min(Math.max(GROUP_ROWS - deletes, 0), others);
  const more = others - room;
  let seen = 0;
  return { shown: calls.filter((c) => c.kind === "delete" || ++seen > more), more };
}

/** "+2 more": the folded rows. */
export const moreRows = (count: number): string => tc("+:count more", count);

/** "When to ask" under Ask me. */
export const ASK_WHEN_OPTIONS: { value: Settings["askWhen"]; readonly label: string }[] = [
  { value: "after", get label() { return CALL_WORDS.when_after; } },
  { value: "start", get label() { return CALL_WORDS.when_start; } },
];

/** The pill's menu: what each item chooses. */
export const PILL_MENU: { choice: CallChoice; readonly label: string }[] = [
  { choice: "transcribe", get label() { return CALL_WORDS.pill_transcribe; } },
  { choice: "audio", get label() { return CALL_WORDS.pill_audio; } },
  { choice: "delete", get label() { return CALL_WORDS.pill_stop_delete; } },
];

/** The progress line's style: it runs from where the time is to empty over the seconds left (one CSS animation, which
 * the stylesheet stops under Reduce motion). */
export function progressStyle(deadlineAt: string | null, now: number): CSSProperties {
  const left = deadlineAt ? Math.max(0, Math.min(CARD_SECONDS, (Date.parse(deadlineAt) - now) / 1000)) : CARD_SECONDS;
  return { animationDuration: `${left}s`, "--from": String(left / CARD_SECONDS) } as CSSProperties;
}

/** Whether a key went to a text field (an input that takes typing, a text area, editable text). */
function typing(target: EventTarget | null): boolean {
  if (!(target instanceof HTMLElement)) return false;
  if (target instanceof HTMLTextAreaElement || target.isContentEditable) return true;
  return target instanceof HTMLInputElement && !["button", "checkbox", "radio", "range", "submit", "reset", "color", "file", "image"].includes(target.type);
}

/**
 * Esc on a floating window: what its × does (the after-call card: Save audio only). The window never takes the
 * keyboard, so the core reads Esc while the pointer is over the captions, the Live Assist card or the dictation box and
 * says so (`window:escape`, PILL-06); never for the after-call card, since the key also reaches the app in front. With
 * focus, as in a browser and the tests, the key itself works too.
 */
export function useEscape(on: boolean, action: () => void) {
  const latest = useRef(action);
  latest.current = action;
  useEffect(() => {
    if (!on) return;
    // A text field's own Esc (it leaves the field) and one already taken are never the window's.
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape" && !e.defaultPrevented && !typing(e.target)) latest.current();
    };
    window.addEventListener("keydown", onKey);
    const heard = listen("window:escape", () => latest.current()).catch(() => undefined);
    return () => {
      window.removeEventListener("keydown", onKey);
      void heard.then((unlisten) => unlisten?.());
    };
  }, [on]);
}

/**
 * "Swipe away to keep audio only": the card follows a sideways drag and, let go past [SWIPE_AWAY_PX], saves the audio
 * only; less than that, it goes back. Buttons inside the card keep their clicks.
 */
export function useSwipeAway(onAway: () => void): { style: CSSProperties; handlers: Record<string, (e: ReactPointerEvent<HTMLElement>) => void> } {
  const [dx, setDx] = useState(0);
  const start = useRef<number | null>(null);
  const end = (e: ReactPointerEvent<HTMLElement>) => {
    if (start.current === null) return;
    const moved = e.clientX - start.current;
    start.current = null;
    setDx(0);
    if (Math.abs(moved) >= SWIPE_AWAY_PX) onAway();
  };
  return {
    style: dx ? { transform: `translateX(${dx}px)`, opacity: Math.max(0.3, 1 - Math.abs(dx) / (SWIPE_AWAY_PX * 2.5)) } : {},
    handlers: {
      onPointerDown: (e) => {
        if (e.button !== 0 || (e.target as Element).closest("button")) return;
        start.current = e.clientX;
        (e.currentTarget as Element).setPointerCapture?.(e.pointerId);
      },
      onPointerMove: (e) => {
        if (start.current !== null) setDx(e.clientX - start.current);
      },
      onPointerUp: end,
      onPointerCancel: () => {
        start.current = null;
        setDx(0);
      },
    },
  };
}

/**
 * The mouse over the Undo confirmation or the grouped card, or the keyboard's focus inside it, holds its time in the
 * core (`call_undo_hover`), as the card asking holds its 8 s; once neither is there, or the card goes while one is, it
 * counts on. Focus moving between the card's own buttons keeps the hold. The core also follows the pointer itself (a
 * Mac's floating window never hears the mouse). Handlers for the card's frame.
 */
export function useUndoHover(): {
  onPointerEnter: () => void;
  onPointerLeave: () => void;
  onFocus: () => void;
  onBlur: (e: FocusEvent<HTMLElement>) => void;
} {
  const pointer = useRef(false);
  const focus = useRef(false);
  const held = useRef(false);
  const tell = () => {
    const now = pointer.current || focus.current;
    if (held.current === now) return;
    held.current = now;
    void api.callUndoHover(now).catch(() => undefined);
  };
  useEffect(() => () => {
    if (held.current) void api.callUndoHover(false).catch(() => undefined);
  }, []);
  return {
    onPointerEnter: () => { pointer.current = true; tell(); },
    onPointerLeave: () => { pointer.current = false; tell(); },
    onFocus: () => { focus.current = true; tell(); },
    onBlur: (e) => {
      // Still inside the card (Tab to its next button): the hold stays.
      if (e.relatedTarget instanceof Node && e.currentTarget.contains(e.relatedTarget)) return;
      focus.current = false;
      tell();
    },
  };
}
