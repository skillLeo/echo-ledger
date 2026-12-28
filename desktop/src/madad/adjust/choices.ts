// What the person chose for the call window, kept on this computer. One object under one key: read once when the window
// opens, written at each change. A broken or an old entry costs only the field that is wrong, never the others, and every
// number is brought back into its limits, so nothing kept can make the window unusable.
//
// Not here: hiding in screen sharing and keeping on top. Those are the core's, and the window shows what the core reads back.
import tokens from "../../../../tokens/component/call.json";
import type { WindowLang } from "../words";

export const KEPT_KEY = "echoledger.callWindow.v1";

const px = (token: { $value: string }) => Number.parseFloat(token.$value);
export const LETTERS = { min: px(tokens.call.caption.min), max: px(tokens.call.caption.max), step: 2 } as const;
/** Your side's share of the width. */
export const SPLIT = { min: 0.25, max: 0.6, normal: tokens.call.window.split.$value, step: 0.02 } as const;

/** No side gets narrower than this, in px: with big letters it would hold one word on a line. It wins over the share. */
export const SIDE_MIN = 240;

export interface CallChoices {
  layout: "split" | "column" | "focus";
  /** The newest line's size in px. Not set: the size of the captions' language. */
  letters: number | null;
  split: number;
  original: boolean;
  translation: boolean;
  check: boolean;
  say: boolean;
  /** `local`: ٠١٢٣ in Arabic, ۰۱۲۳ in Urdu. */
  digits: "latin" | "local";
  /** `app`: as the rest of EchoLedger. */
  theme: "app" | "dark" | "light";
  panel: boolean;
  /** "What now?" after a call: after each one, only after one with a price, a date or a task, or not at all. */
  ask: "always" | "needed" | "never";
}

export const NORMAL: Readonly<CallChoices> = {
  layout: "split", letters: null, split: SPLIT.normal, original: true, translation: true, check: true, say: true, digits: "latin", theme: "app", panel: true, ask: "needed",
};

const within = (value: number, { min, max }: { min: number; max: number }) => Math.min(max, Math.max(min, value));
const steps = (value: number) => within(LETTERS.min + Math.round((value - LETTERS.min) / LETTERS.step) * LETTERS.step, LETTERS);
const isNumber = (value: unknown): value is number => typeof value === "number" && Number.isFinite(value);
const oneOf = <T extends string>(value: unknown, all: readonly T[], normal: T): T => all.find((v) => v === value) ?? normal;
const onOff = (value: unknown, normal: boolean) => (typeof value === "boolean" ? value : normal);

/** Your side's share as it can stand in a box of this width. */
export function splitWithin(share: number, width: number): number {
  const room = width > 0 ? SIDE_MIN / width : 0;
  if (room >= 0.5) return 0.5;
  return within(share, { min: Math.max(SPLIT.min, room), max: Math.min(SPLIT.max, 1 - room) });
}

/** The size the newest line has before anybody moves the slider. */
export const normalLetters = (lang: WindowLang | string) => px(lang === "ur" ? tokens.call.caption["big-urdu"] : tokens.call.caption.big);

/** Any kept value as choices that can be used. */
export function asChoices(kept: unknown): CallChoices {
  const k = (typeof kept === "object" && kept !== null ? kept : {}) as Record<string, unknown>;
  const original = onOff(k.original, NORMAL.original);
  return {
    layout: oneOf(k.layout, ["split", "column", "focus"], NORMAL.layout),
    letters: isNumber(k.letters) ? steps(k.letters) : null,
    split: isNumber(k.split) ? within(k.split, SPLIT) : NORMAL.split,
    original,
    // With both off there would be no captions at all: the switch for that is Captions in the bottom bar.
    translation: onOff(k.translation, NORMAL.translation) || !original,
    check: onOff(k.check, NORMAL.check),
    say: onOff(k.say, NORMAL.say),
    digits: oneOf(k.digits, ["latin", "local"], NORMAL.digits),
    theme: oneOf(k.theme, ["app", "dark", "light"], NORMAL.theme),
    panel: onOff(k.panel, NORMAL.panel),
    ask: oneOf(k.ask, ["always", "needed", "never"], NORMAL.ask),
  };
}

/** One change. Turning the last of the two captions off turns the other one on. */
export function changed(now: CallChoices, change: Partial<CallChoices>): CallChoices {
  const next = { ...now, ...change };
  if (!next.original && !next.translation) {
    if (change.original === false) next.translation = true;
    else next.original = true;
  }
  return asChoices(next);
}

export function readChoices(): CallChoices {
  try {
    return asChoices(JSON.parse(window.localStorage.getItem(KEPT_KEY) ?? "null"));
  } catch {
    return { ...NORMAL };
  }
}

export function keepChoices(choices: CallChoices): void {
  try {
    window.localStorage.setItem(KEPT_KEY, JSON.stringify(choices));
  } catch {
    // Full or switched off: the choice still holds until the window closes.
  }
}
