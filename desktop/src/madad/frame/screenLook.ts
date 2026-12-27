// "Look at screen" in the call window: the same help as on the Call Assistant's card, through the same commands of the core. The core owns the
// window that is looked at, the picture and every refusal; nothing here starts a look but `look`, which is a press. This file is what the
// page knows of it: how it stands, why it cannot look now in the window's own words, and the answer to the look that was asked for here.
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { assistantName } from "../../lib/assistantName";
import { api, errorMessage, listenTo, type UiFlagsAnswer } from "../../lib/ipc";
import type { WordKey } from "../words";

/** The server's switch for all of it. */
export const LOOK_FLAG = "ca_screen_help";
/** How often the core is asked how it stands, while somebody looks at it: it tells its changes to the card's own window only. */
export const ASK_MS = 1000;

export interface LookedAt { kind: "window" | "meeting"; title: string; app: string }
export interface OtherWindow { id: number; app: string; title: string; meeting: boolean }
/** The number of a window among those of its app, or null where it is the only one. By the system's own numbers, not by the order of the list:
 *  that changes with every window that comes to the front, and a number that then stands at another one would send the wrong picture. */
export function nthOf(one: OtherWindow, all: OtherWindow[]): number | null {
  const same = all.filter((other) => other.app === one.app && other.meeting === one.meeting).map((other) => other.id).sort((a, b) => a - b);
  return same.length > 1 ? same.indexOf(one.id) + 1 : null;
}
/** What this window reads of the core's state (screen_help.rs, HelpState). */
export interface HelpState {
  session_id: string | null;
  on: boolean;
  /** Null: the assistant is still connecting. */
  supported: boolean | null;
  window: LookedAt | null;
  busy: boolean;
  system_picker: boolean;
  /** The last look waits for a yes: it seems to show a password, or (`unread`) nobody could check it. */
  secret_pending: boolean;
  unread: boolean;
  /** Only when few are left. */
  looks_left: number | null;
  notice: string | null;
  permission: boolean;
}
const NOTHING: HelpState = { session_id: null, on: false, supported: null, window: null, busy: false, system_picker: false, secret_pending: false, unread: false, looks_left: null, notice: null, permission: false };
/** What is missing counts as no: a look is offered only when the core said all that it needs. */
const read = (raw: unknown): HelpState => (raw && typeof raw === "object" && !Array.isArray(raw) ? { ...NOTHING, ...(raw as Partial<HelpState>) } : NOTHING);

/** Every sentence the core can say about it (a test reads them from its source). Null: it is about what this window does not have, or the
 *  page says it already in its own place. */
const SENTENCES: Readonly<Record<string, WordKey | null>> = {
  "Screen help isn't available yet.": "look.unavailable",
  "Call Assistant isn't running.": "look.noAssistant",
  "Pick a window first.": null,
  "Still looking at the last one.": "look.busy",
  "This screen seems to show a password or key. Send it anyway?": null,
  "Couldn't check this screen for passwords or keys. Send it anyway?": null,
  "Help me now keys are taken. Pick others in Settings.": null,
  "Call Assistant is reconnecting. Try again in a moment.": "look.connecting",
  "That window closed. Pick it again.": "look.gone",
  "Couldn't capture that window. Try again.": "look.noPicture",
  "Screen help didn't answer. Try again.": "look.noAnswer",
  "This adds a file other tools can run on their own. Check the code, then press Apply anyway.": null,
  "Allow screen capture for EchoLedger in System Settings.": null,
  "Screen help is off on test and exam pages.": "look.testPage",
  "Screen help can't look at your screen on this connection.": "look.connection",
  "There's no picture to keep.": null,
  "Keep works while a recording keeps screen moments.": null,
  "The picture wasn't kept in screen moments.": null,
  "Press Look at screen first.": null,
  "Couldn't check the meeting window. Try again.": "look.unread",
  "There's nothing to apply.": null,
  "A file the change is for didn't go with the question, so it can't be applied.": null,
  "That app is kept out of screens, so screen help can't look at it.": "look.keptOut",
  "Screen help can't use that window. Pick another one.": "look.otherWindow",
};
/** The same, and each under the name the core says while `ca_names` is off: it is only looked up by it, never shown. */
export const NOTICES: Readonly<Record<string, WordKey | null>> = Object.fromEntries(Object.entries(SENTENCES).flatMap(([s, key]) => [[s, key], [assistantName(s, false), key]]));

/** The server's reasons (services/assist-relay/PROTOCOL.md, "Screen help"). */
export const CODES: Readonly<Record<string, WordKey>> = {
  screen_help_limit: "look.usedUp",
  screen_help_not_in_plan: "look.notInPlan",
  tier_locked: "look.notInPlan",
  budget_exhausted: "look.timeUsedUp",
  frame_invalid: "look.noPicture",
  screen_help_unavailable: "look.unavailable",
  bad_message: "look.unavailable",
  provider_not_configured: "look.unavailable",
  // The AI answers nothing for now (docs/API_ASSIST.md 1.10.12).
  turned_off: "look.paused",
  screen_http_unavailable: "look.connection",
  rate_limited: "look.busy",
  model_declined: "look.declined",
};
const has = <T,>(of: Readonly<Record<string, T>>, key: string) => Object.prototype.hasOwnProperty.call(of, key);
/** A sentence nobody has words for here is never shown as it came: it would be English in an Arabic window. */
const said = (sentence: string | null): WordKey | null => (sentence === null ? null : has(NOTICES, sentence) ? NOTICES[sentence] : "agreed.failed");

const whyOf = (code: unknown, again: boolean): WordKey => {
  const key = String(code);
  // Out of time for good, or only for a moment.
  if (key === "budget_exhausted" && again) return "look.later";
  return has(CODES, key) ? CODES[key] : "look.noAnswer";
};

/** What has to come first, or "ready": then a press looks. */
export type Step = "unavailable" | "noAssistant" | "off" | "permission" | "connecting" | "secret" | "unchecked" | "usedUp" | "pick" | "ready";
export function stepOf(state: HelpState): Step {
  if (state.session_id === null) return "noAssistant";
  if (state.supported === false) return "unavailable";
  if (!state.on) return "off";
  if (!state.permission) return "permission";
  if (state.supported === null) return "connecting";
  if (state.secret_pending) return state.unread ? "unchecked" : "secret";
  if (state.looks_left === 0) return "usedUp";
  return state.window ? "ready" : "pick";
}

export interface Seen {
  stands: "looking" | "answered" | "failed";
  window: LookedAt | null;
  say: string;
  where: string | null;
  code: { text: string; note: string | null }[];
  /** What was asked about goes on under the picture. */
  goesOn: boolean;
  /** The end of it did not fit. */
  isCut: boolean;
  why: WordKey | null;
}
/** The answer to one look, and the server's name for it once a word of it came. */
interface Asked extends Seen { id: string | null }
const asked = (window: LookedAt | null): Asked => ({ id: null, stands: "looking", window, say: "", where: null, code: [], goesOn: false, isCut: false, why: null });

/** The marks around the words that the card tints. */
const plain = (text: string) => text.replace(/[⟦⟧]/g, "");
interface Message {
  type?: string;
  suggestion_id?: string | null;
  rewrite_of?: string;
  text?: string;
  reset?: boolean;
  say?: string;
  where?: string | null;
  /** The answer's pieces of code, or the name of an error. */
  code?: unknown;
  retry?: boolean;
  scroll_down?: boolean;
  truncated?: boolean;
  looked_at?: LookedAt | null;
}
const pieces = (code: unknown) => (Array.isArray(code) ? (code as { code?: unknown; note?: string | null }[]) : []).flatMap((one) => (typeof one?.code === "string" ? [{ text: one.code, note: one.note ?? null }] : []));

/** The look after one more message of the assistant. Others look too, with the card or its keys: only the first answer that begins after
 *  a press here is this look's, for the core lets one go at a time. */
export function hear(now: Asked | null, message: unknown): Asked | null {
  const m = (message ?? {}) as Message;
  if (!now || now.stands !== "looking" || m.rewrite_of) return now;
  const id = m.suggestion_id ?? null;
  const isMine = now.id === null || id === null || id === now.id;
  if (!isMine) return now;
  if (m.type === "screen_error") return { ...now, stands: "failed", why: whyOf(m.code, m.retry === true) };
  if (id === null) return now;
  if (m.type === "say_delta" && typeof m.text === "string") {
    const text = plain(m.text);
    // A whole sentence each time. `reset`: it begins anew.
    return { ...now, id, say: now.say && !m.reset ? `${now.say} ${text.trimStart()}` : text };
  }
  if (m.type !== "screen_answer") return now;
  return {
    ...now, id, stands: "answered", say: plain(m.say ?? now.say), where: m.where || null, code: pieces(m.code), window: m.looked_at ?? now.window,
    goesOn: m.scroll_down === true, isCut: m.truncated === true,
  };
}

export interface LookAtScreen {
  /** The server lets this computer have it. Null: nobody has said so yet. */
  isOffered: boolean | null;
  state: HelpState;
  step: Step;
  /** Why the last press came to nothing. */
  why: WordKey | null;
  /** A press is on its way. */
  isBusy: boolean;
  /** The windows to choose from, once somebody asked for them. */
  windows: OtherWindow[] | "coming" | null;
  /** Which of its app's windows the picked one is (nthOf), if it was picked from the list here. */
  nth: number | null;
  /** The answer to the last look asked for here. */
  seen: Seen | null;
  /** The person's own switch, for this call. */
  turn: (on: boolean) => void;
  /** The system's own choice of a window where it has one, or else the list. */
  choose: () => void;
  pick: (id: number) => void;
  /** One picture of the one window, once. True when it went. */
  look: (anyway?: boolean) => Promise<boolean>;
  dontSend: () => void;
  allow: () => void;
  /** Somebody looks at how it stands: it is asked for again and again until this is called off. */
  watch: () => () => void;
}

const quiet = () => undefined;

/** `of`: the call that runs, or undefined. The answer goes with it. */
export function useLookAtScreen(of: string | undefined): LookAtScreen {
  const [isOffered, setOffered] = useState<boolean | null>(null);
  const [state, setState] = useState(NOTHING);
  const [failed, setFailed] = useState<WordKey | null>(null);
  const [running, setRunning] = useState(0);
  const [windows, setWindows] = useState<LookAtScreen["windows"]>(null);
  const [picked, setPicked] = useState<{ window: LookedAt | null; nth: number | null } | null>(null);
  const [seen, setSeen] = useState<Asked | null>(null);
  const [watched, setWatched] = useState(0);
  const now = useRef<Asked | null>(null);
  const call = useRef(of);
  const isAsking = useRef(0);
  const put = useCallback((next: Asked | null) => { now.current = next; setSeen(next); }, []);

  useEffect(() => {
    let alive = true;
    const take = (answer: UiFlagsAnswer) => { if (alive) setOffered(answer?.ui_flags?.[LOOK_FLAG] === true); };
    const listening = listenTo("ui:flags", take);
    api.uiFlags().then(take, () => { if (alive) setOffered((was) => was ?? false); });
    return () => { alive = false; listening.then((stop) => stop(), quiet); };
  }, []);

  const isOn = isOffered === true && of !== undefined;
  // Another call, or none: what was looked at in the one before is nobody's any more.
  useEffect(() => { call.current = of; put(null); setFailed(null); setWindows(null); setPicked(null); setState(NOTHING); }, [of, put]);
  useEffect(() => {
    if (!isOn) return;
    const listening = listenTo("assist:message", (message) => { const next = hear(now.current, message); if (next !== now.current) put(next); });
    return () => void listening.then((stop) => stop(), quiet);
  }, [isOn, put]);

  /** One press at a time, and its answer counts more than one that was asked for in between. */
  const press = useCallback(async (ask: () => Promise<unknown>): Promise<HelpState | null> => {
    const mine = call.current;
    isAsking.current++;
    setRunning((n) => n + 1);
    setFailed(null);
    try {
      const next = read(await ask());
      if (mine !== call.current) return null;
      setState(next);
      return next;
    } catch (error) {
      if (mine === call.current) setFailed(said(errorMessage(error)) ?? "agreed.failed");
      return null;
    } finally {
      isAsking.current--;
      setRunning((n) => n - 1);
    }
  }, []);

  const isLooking = seen?.stands === "looking";
  const isAsked = isOn && (watched > 0 || isLooking);
  useEffect(() => {
    if (!isAsked) return;
    let alive = true;
    let quietFor = 0;
    const ask = async () => {
      if (isAsking.current) return;
      const next = await api.screenHelpState().then(read, () => null);
      if (!alive || !next || isAsking.current) return;
      setState(next);
      // It stopped looking without a word to this window. The answer may still be on its way: once more, then the look is over.
      const looks = now.current;
      if (looks?.stands !== "looking" || next.busy) quietFor = 0;
      else if (++quietFor > 1) put({ ...looks, stands: "failed", why: (next.session_id === null ? "look.noAssistant" : said(next.notice)) ?? "look.noAnswer" });
    };
    void ask();
    const again = setInterval(() => void ask(), ASK_MS);
    return () => { alive = false; clearInterval(again); };
  }, [isAsked, put]);

  const look = useCallback(async (anyway = false) => {
    if (now.current?.stands === "looking") return false;
    const before = now.current;
    const mine = asked(state.window);
    put(mine);
    const next = await press(() => api.screenHelpLook("", "button", false, anyway));
    // The first words may have been quicker than the core's own answer.
    if (next?.busy || (now.current !== null && now.current !== mine)) return true;
    if (now.current === mine) put(before);
    return false;
  }, [press, put, state.window]);

  const step = stepOf(state);
  // Somebody may have picked another one since, with the card.
  const isPicked = picked?.window?.app === state.window?.app && picked?.window?.title === state.window?.title;
  const nth = isPicked ? picked?.nth ?? null : null;
  return useMemo(() => ({
    isOffered, state, step, windows, nth, seen, look,
    isBusy: running > 0,
    why: failed ?? (step === "ready" || step === "pick" ? said(state.notice) : null),
    turn: (on) => { setWindows(null); void press(() => api.screenHelpSet(on)); },
    choose: () => {
      const list = () => { setWindows("coming"); void api.screenHelpWindows().then((all) => setWindows(all as OtherWindow[]), () => { setWindows(null); setFailed("agreed.failed"); }); };
      if (!state.system_picker) return list();
      // The system could not show its own: the app's list is there for that.
      void press(() => api.screenHelpPickSystem()).then((next) => { if (!next) { setFailed(null); list(); } });
    },
    pick: (id) => {
      const one = Array.isArray(windows) ? windows.find((other) => other.id === id) : undefined;
      void press(() => api.screenHelpPick(id)).then((next) => {
        if (!next) return;
        setPicked(one ? { window: next.window, nth: nthOf(one, windows as OtherWindow[]) } : null);
        setWindows(null);
      });
    },
    dontSend: () => void press(() => api.screenHelpDropLook()),
    allow: () => void api.openPrivacySettings("screen").catch(() => setFailed("agreed.failed")),
    watch: () => { setWatched((n) => n + 1); return () => setWatched((n) => n - 1); },
  }), [failed, isOffered, look, nth, press, running, seen, state, step, windows]);
}
