// The card's side of screen help: the core's state (`screen_help:state`), the answers from `assist:message`, the plan
// (entitlements) and the first-time sheet, wired to the core's commands. Shown only while the server's `ca_screen_help`
// flag is on and a session runs; the project folder only with `ca_project_folder` too. After the call the answers stay
// (memory only) for the list with Copy all, until the card closes (`forget`) or a new session starts.
import { useCallback, useEffect, useReducer, useRef, useState } from "react";
import { api, errorMessage } from "../../../lib/ipc";
import { isLocked, lowestPlan, planName, refreshEntitlements, useEntitlements } from "../../../lib/entitlements";
import { t } from "../../../i18n";
import { Button } from "../../components";
import { assist } from "../adapter";
import {
  FEATURE, FLAG, FOLDER_FEATURE, FOLDER_FLAG, NO_ANSWERS, editsId, OFF_STATE, ONE_LINE, answersReducer, screenHelp, stamped,
  type Again, type FileHit, type Pickable, type ScreenAnswer, type ScreenHelpState,
} from "./screenHelp";
import type { Asked, ScreenHelpPanelProps } from "./ScreenHelpPanel";
import { introSeen, rememberIntro } from "./ScreenHelpSheet";
import { useProjectChanges } from "./ProjectChange";
import { usePlanReread } from "./planReread";

export { INTRO_KEY } from "./ScreenHelpSheet";

export type ScreenHelpWiring = {
  /** The panel is shown on the card (a session runs). */
  shown: boolean;
  /** After the call: this call's answers are kept for the list (the card stays for it). */
  afterCall: boolean;
  props: ScreenHelpPanelProps;
  /** Screen help is on for this call (the recording notice says what it reads). */
  on: boolean;
  /** The card's ⋯: Screen help on or off for this call. */
  toggle: () => void;
  /** The card closed: this call's answers are forgotten. */
  forget: () => void;
  /** Card v2's chips about the latest answer while the panel shows it (D3: one row, under it); null otherwise. */
  chips: ScreenChips | null;
};

export type ScreenChips = { ready: boolean; again: (kind: Again) => void };

/** Card v2's three chips about screen help's latest answer (pure): there while the panel shows that answer, ready while
 * its look is still held and nothing runs or is still being written (greyed once the hold ended); none otherwise. */
export function screenChipsFor(shown: boolean, state: ScreenHelpState, latest: ScreenAnswer | undefined, again: (kind: Again) => void): ScreenChips | null {
  if (!shown || !state.on || !latest) return null;
  const held = (state.asks_again ?? []).includes(latest.suggestion_id);
  return { ready: held && !latest.partial && !state.busy, again };
}

export function useScreenHelp(sessionId: string | null, flags: Record<string, boolean | undefined>, ended = false): ScreenHelpWiring {
  const [state, setState] = useState<ScreenHelpState>(OFF_STATE);
  const [answers, dispatch] = useReducer(answersReducer, NO_ANSWERS);
  const [sheet, setSheet] = useState(false);
  // The ⋯ was pressed on a plan without screen help: its upgrade line shows (never a dead switch).
  const [askedLocked, setAskedLocked] = useState(false);
  const [windows, setWindows] = useState<Pickable[] | null>(null);
  const [hits, setHits] = useState<FileHit[] | null>(null);
  const [localNotice, setLocalNotice] = useState<string | null>(null);
  const entitlements = useEntitlements();
  const shown = !!flags[FLAG] && !!sessionId && !ended;
  // See plans was pressed: the plan is read again (every 10 s for 5 minutes, and as the pointer comes onto the card)
  // until it changes. The plan the month's looks ran out on, and whether a different one has lifted that limit since:
  // the core's count of 0, read on the old plan, no longer stops a look until it says another number.
  const { start: rereadPlan, stop: stopRereads } = usePlanReread(refreshEntitlements);
  const planKey = entitlements ? (entitlements.plan?.key ?? "") : null;
  const [outOn, setOutOn] = useState<string | null>(null);
  const [lifted, setLifted] = useState(false);
  const limited = (state.looks_left === 0 && !lifted) || answers.error?.code === "screen_help_limit";
  useEffect(() => {
    if (limited && outOn === null && planKey !== null) setOutOn(planKey);
    else if (outOn !== null && planKey !== null && planKey !== outOn) {
      setOutOn(null);
      setLifted(true);
      stopRereads();
      dispatch({ type: "limit_lifted" });
    }
  }, [limited, outOn, planKey, stopRereads]);
  useEffect(() => {
    if (state.looks_left !== 0) setLifted(false);
  }, [state.looks_left]);

  useEffect(() => {
    if (!shown) return;
    void refreshEntitlements();
    let alive = true;
    screenHelp.state().then((s) => alive && setState(s), () => undefined);
    // Answers already given in this call (a card opened mid-session), each with what its own request looked at.
    assist.state().then((snap) => {
      if (alive) for (const m of snap?.messages ?? []) dispatch(stamped(m, null, t));
    }, () => undefined);
    const offState = screenHelp.onState((s) => alive && setState(s));
    const offMessages = assist.listen((m) => {
      if (alive) dispatch(stamped(m, Date.now(), t));
    });
    return () => {
      alive = false;
      void offState.then((f) => f()).catch(() => undefined);
      void offMessages.then((f) => f()).catch(() => undefined);
    };
  }, [shown, sessionId]);

  // The newest answer's change, as Apply would write it to the folder now (read again after its Undo).
  const latest = answers.list[answers.list.length - 1];
  const latestEdits = latest && state.appliable.includes(editsId(latest)) ? editsId(latest) : null;
  const changes = useProjectChanges(latestEdits, !!state.folder, !!latestEdits && state.applied.includes(latestEdits));

  const run = useCallback((fn: () => Promise<unknown>, failed?: () => void) => {
    setLocalNotice(null);
    fn().then((s) => {
      if (s && typeof s === "object" && "on" in (s as object)) setState(s as ScreenHelpState);
    }, (e) => {
      failed?.();
      setLocalNotice(errorMessage(e));
    });
  }, []);

  const lockedPlan = (feature: string) => (isLocked(entitlements, feature) ? { plan: planName(lowestPlan(entitlements, feature)) } : null);
  const turnOn = () => {
    if (lockedPlan(FEATURE)) setAskedLocked(true);
    else if (introSeen()) run(() => screenHelp.set(true));
    else setSheet(true);
  };
  const searchTimer = useRef<number | undefined>(undefined);
  // Shared with the panel: a chip pressed on the card is a chip about the last answer, as one pressed in the panel was.
  const asked = useRef<Asked>(null);
  // A chip whose ask failed is no running request: the next look is a look.
  const askAgain = (kind: Again, of: string) => run(() => screenHelp.again(kind, of), () => {
    asked.current = null;
  });
  const again = (kind: Again) => {
    if (!latest) return;
    asked.current = "again";
    askAgain(kind, latest.suggestion_id);
  };

  const seen = lifted && state.looks_left === 0 ? { ...state, looks_left: null } : state;
  const props: ScreenHelpPanelProps = {
    state: localNotice ? { ...seen, notice: localNotice } : seen,
    answers,
    locked: askedLocked ? lockedPlan(FEATURE) : null,
    folderShown: !!flags[FOLDER_FLAG],
    folderLocked: lockedPlan(FOLDER_FEATURE),
    sheet,
    ended,
    name: flags.ca_names ? t("Call Assistant") : t("Live Assist"),
    windows,
    changes,
    hits,
    asked,
    actions: {
      onTurnOff: () => run(() => screenHelp.set(false)),
      onSheetDone: (on) => {
        setSheet(false);
        if (!on) return;
        rememberIntro();
        run(() => screenHelp.set(true));
      },
      onOpenWindows: () => {
        setWindows(null);
        screenHelp.windows().then(setWindows, () => setWindows([]));
      },
      onPick: (id) => run(() => screenHelp.pick(id)),
      onPickSystem: () => run(() => screenHelp.pickWithSystem().catch(() => {
        throw new Error(t("Choose a window from the list."));
      })),
      onLook: (question) => run(() => screenHelp.look(question)),
      onLookCloser: () => run(() => screenHelp.look("", "button", { closer: true })),
      onAgain: askAgain,
      onKeep: () => run(() => screenHelp.keep()),
      // The core holds the look it asked about (its picture, question and size): Send anyway sends exactly that one.
      onSendAnyway: () => run(() => screenHelp.look("", "button", { sendAnyway: true })),
      onDropLook: () => run(() => screenHelp.dropLook()),
      onAllowCapture: () => void api.openPrivacySettings("screen").catch(() => undefined),
      onConnectFolder: () => run(() => screenHelp.connectFolder()),
      onForgetFolder: () => {
        setHits(null);
        run(() => screenHelp.forgetFolder());
      },
      onSearch: (query) => {
        window.clearTimeout(searchTimer.current);
        if (!query.trim()) {
          setHits(null);
          return;
        }
        searchTimer.current = window.setTimeout(() => screenHelp.search(query).then(setHits, () => setHits([])), 200);
      },
      onPin: (path, pinned) => run(() => screenHelp.pin(path, pinned)),
      onCopy: (text) => void navigator.clipboard?.writeText(text).catch(() => undefined),
      onApply: (id, shown, confirmed = false) => changes.apply(id, shown, confirmed),
      onUndo: (id) => changes.undo(id),
      onKeyboard: (on) => void api.assistKeyboard(on).catch(() => undefined),
      onPlans: () => {
        rereadPlan();
        void screenHelp.plans().catch(() => undefined);
      },
    },
  };
  return {
    shown,
    afterCall: !!flags[FLAG] && ended && answers.list.some((a) => !a.partial),
    props,
    on: shown && state.on,
    toggle: () => (state.on ? run(() => screenHelp.set(false)) : turnOn()),
    forget: () => dispatch({ type: "forget" }),
    chips: screenChipsFor(shown, state, latest, again),
  };
}

/** The ⋯ item's words: "Screen help: On for this call" or "Screen help: Off". */
export function menuWords(on: boolean): string {
  return on ? t("Screen help: On for this call") : t("Screen help: Off");
}

/** Screen help in the card's More: on or off for this call, its one line as the tooltip. */
export function ScreenHelpMenuItem({ on, onToggle, name }: { on: boolean; onToggle: () => void; name?: string }) {
  return (
    <Button size="sm" variant="quiet" role="menuitemcheckbox" aria-checked={on} title={t(ONE_LINE, { name: name ?? t("Call Assistant") })} onClick={onToggle}>
      {menuWords(on)}
    </Button>
  );
}
