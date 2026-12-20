// The card's side of screen help: the core's state (`screen_help:state`), the answers from `assist:message`, the plan
// (entitlements) and the first-time line, wired to the core's commands. Shown only while the server's `ca_screen_help`
// flag is on and a session runs; the project folder only with `ca_project_folder` too.
import { useCallback, useEffect, useReducer, useRef, useState } from "react";
import { api, errorMessage } from "../../../lib/ipc";
import { isLocked, lowestPlan, planName, refreshEntitlements, useEntitlements } from "../../../lib/entitlements";
import { t } from "../../../i18n";
import { Button } from "../../components";
import { assist } from "../adapter";
import {
  CONFIRM_LINE, FEATURE, FLAG, FOLDER_FEATURE, FOLDER_FLAG, NO_ANSWERS, OFF_STATE, SWITCH_LINE, answersReducer, screenHelp,
  type FileHit, type Pickable, type ScreenHelpState,
} from "./screenHelp";
import type { ScreenHelpPanelProps } from "./ScreenHelpPanel";

/** Remembered once the first-time line was answered with Turn on (this computer). */
export const INTRO_KEY = "echoledger-screen-help-intro";

function introSeen(): boolean {
  try {
    return localStorage.getItem(INTRO_KEY) === "1";
  } catch {
    return false;
  }
}

export type ScreenHelpWiring = {
  /** The panel is shown on the card. */
  shown: boolean;
  props: ScreenHelpPanelProps;
  /** The card's More: Screen help on or off. */
  toggle: () => void;
};

export function useScreenHelp(sessionId: string | null, flags: Record<string, boolean | undefined>): ScreenHelpWiring {
  const [state, setState] = useState<ScreenHelpState>(OFF_STATE);
  const [answers, dispatch] = useReducer(answersReducer, NO_ANSWERS);
  const [intro, setIntro] = useState(false);
  const [windows, setWindows] = useState<Pickable[] | null>(null);
  const [checks, setChecks] = useState<Record<string, string | null>>({});
  const [hits, setHits] = useState<FileHit[] | null>(null);
  const [localNotice, setLocalNotice] = useState<string | null>(null);
  const [confirming, setConfirming] = useState<string | null>(null);
  const entitlements = useEntitlements();
  const shown = !!flags[FLAG] && !!sessionId;

  useEffect(() => {
    if (!shown) return;
    void refreshEntitlements();
    let alive = true;
    screenHelp.state().then((s) => alive && setState(s), () => undefined);
    // Answers already given in this call (a card opened mid-session).
    assist.state().then((snap) => {
      if (alive) for (const m of snap?.messages ?? []) dispatch(m);
    }, () => undefined);
    const offState = screenHelp.onState((s) => alive && setState(s));
    const offMessages = assist.listen((m) => alive && dispatch(m));
    return () => {
      alive = false;
      void offState.then((f) => f()).catch(() => undefined);
      void offMessages.then((f) => f()).catch(() => undefined);
    };
  }, [shown, sessionId]);

  // Whether the newest answer's new files can be added as the folder is now.
  const latest = answers.list[answers.list.length - 1];
  const latestEdits = latest && state.appliable.includes(latest.suggestion_id) ? latest.suggestion_id : null;
  useEffect(() => {
    if (!latestEdits || !state.folder) return;
    let alive = true;
    screenHelp.check(latestEdits).then((reason) => alive && setChecks((c) => ({ ...c, [latestEdits]: reason })), () => undefined);
    return () => {
      alive = false;
    };
  }, [latestEdits, state.folder, state.applied.length]);

  const run = useCallback((fn: () => Promise<unknown>) => {
    setLocalNotice(null);
    fn().then((s) => {
      if (s && typeof s === "object" && "on" in (s as object)) setState(s as ScreenHelpState);
    }, (e) => setLocalNotice(errorMessage(e)));
  }, []);

  const turnOn = () => {
    if (introSeen()) run(() => screenHelp.set(true));
    else setIntro(true);
  };
  const searchTimer = useRef<number | undefined>(undefined);
  // The question of the look the secrets question stopped, sent again as it is by Send anyway.
  const lastQuestion = useRef("");
  const lockedPlan = (feature: string) => (isLocked(entitlements, feature) ? { plan: planName(lowestPlan(entitlements, feature)) } : null);

  const props: ScreenHelpPanelProps = {
    state: localNotice ? { ...state, notice: localNotice } : state,
    answers,
    locked: lockedPlan(FEATURE),
    folderShown: !!flags[FOLDER_FLAG],
    folderLocked: lockedPlan(FOLDER_FEATURE),
    intro,
    windows,
    checks,
    hits,
    confirming,
    actions: {
      onTurnOn: turnOn,
      onTurnOff: () => run(() => screenHelp.set(false)),
      onIntroDone: (on) => {
        setIntro(false);
        if (!on) return;
        try {
          localStorage.setItem(INTRO_KEY, "1");
        } catch {
          // A private window keeps nothing: the line shows again next time.
        }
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
      onLook: (question) => {
        lastQuestion.current = question;
        run(() => screenHelp.look(question));
      },
      onSendAnyway: () => run(() => screenHelp.look(lastQuestion.current, "button", { sendAnyway: true })),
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
      onApply: (id, shown, confirmed = false) => {
        setConfirming(null);
        screenHelp.apply(id, shown, confirmed).then(() => setChecks((c) => ({ ...c, [id]: null })), (e) => {
          // A file other tools can run on their own: the warning and Apply anyway, never written on the first click.
          if (errorMessage(e) === CONFIRM_LINE) setConfirming(id);
          else setChecks((c) => ({ ...c, [id]: errorMessage(e) }));
        });
      },
      onUndo: (id) => run(() => screenHelp.undo(id)),
      onPlans: () => void screenHelp.plans().catch(() => undefined),
    },
  };
  return { shown, props, toggle: () => (state.on ? run(() => screenHelp.set(false)) : turnOn()) };
}

/** Screen help in the card's More: on or off, its line beside it. */
export function ScreenHelpMenuItem({ on, onToggle }: { on: boolean; onToggle: () => void }) {
  return (
    <Button size="sm" variant="quiet" role="menuitemcheckbox" aria-checked={on} title={t(SWITCH_LINE)} onClick={onToggle}>
      {on ? t("Turn off screen help") : t("Turn on screen help")}
    </Button>
  );
}
