// The `assist` window (the core opens it per L4: top-centre under the webcam, hidden from screen sharing, click-through
// outside the card). Shown while live_assist is on for this person, in classic and the new design alike. In a development build
// `?assistfixture` plays the fixture session instead of listening to the core. It speaks the main window's language
// (D-264): Urdu only while the account's is Urdu in the new design, English in classic.
import { useCallback, useEffect, useReducer, useRef, useState } from "react";
import { listen } from "@tauri-apps/api/event";
import { useHitRegions } from "../../lib/hitRegions";
import { useConcealed, usePrivacyStatus } from "../../lib/privacy";
import { api, type ResizeEdge } from "../../lib/ipc";
import { quietStart } from "../../lib/assistButton";
import { Button } from "../components";
import { ShareLine, ShareToggle, WindowShareBadge, frameOf, useShareToggle } from "../../components/ShareVisibility";
import { announceReady } from "../../lib/ipc";
import { useEscape } from "../../lib/callChoice";
import { t, useLanguage } from "../../i18n";
// This window speaks the main window's language (i18n/language.ts' useKeptLanguage, as the Live Translate overlay).
import { useKeptLanguage } from "../../i18n/language";
import { setNewNames } from "../../i18n/names";
import { useUiFlags } from "../flags";
import { assist, failureText, type AssistMessage, type AssistMode, type HintLevel, type SendKind, type Thinking } from "./adapter";
import { AssistCard, CONSENT_LINE } from "./AssistCard";
import { ScreenHelpPanel, panelChips } from "./screenHelp/ScreenHelpPanel";
import { useCardFollows, usePulled } from "./followCard";
import { useScreenHelp } from "./screenHelp/useScreenHelp";
import { consentLine } from "./screenHelp/screenHelp";
import { AssistCardV2 } from "./AssistCardV2";
import { PracticeCard } from "./PracticeCard";
import { CompactFrame } from "../floating/CompactFrame";
import { floatingPlatform, useSizeKeys } from "../floating/coreBridge";
import "../floating/card.css";
import { replacePractice, startPractice } from "../assistant/practiceEntry";
import { EMPTY_CARD, PLAN_LINE_MS, cardReducer, isSessionActive, practiceHolds, sessionActiveOf, shown, tierPlans, type CallLineAction, type CardState } from "./card";
import { refreshEntitlements, useEntitlements } from "../../lib/entitlements";
import type { SessionActive } from "./adapter";
import "../components";

type Action =
  | AssistMessage
  | CallLineAction
  | { type: "local_error"; text: string }
  | { type: "reset"; messages: AssistMessage[] }
  | { type: "starting"; prepId: string | null; clientRef: string | null }
  | { type: "session_active_refused"; active: SessionActive }
  | { type: "offer_dismissed" }
  | { type: "session_active_dismissed" }
  | { type: "thinking_chosen"; level: Thinking }
  /** Practice's Next question was pressed: it waits for the relay's answer. */
  | { type: "practice_asked" }
  /** No question came for a long while (a lost connection): Next question may be pressed again. */
  | { type: "practice_wait_over" }
  /** I'm done or Make it English was pressed (V23-23): it waits for the relay's answer. */
  | { type: "practice_waiting"; what: "feedback" | "english" }
  /** The plan's line `n` goes (its time is over, or Keep fast answers). */
  | { type: "plan_line_gone"; n: number }
  /** Which card draws (`ca_card_v2`): only card v2 has Show, so only there does a new question's answer wait. */
  | { type: "card_v2"; on: boolean }
  /** Show on my phone pressed (V23-33): the card says so at once; the relay's `companion` follows. */
  | { type: "phone_chosen"; on: boolean };

/** How long Next question waits for a question before it may be pressed again (the relay's answer usually comes in seconds). */
export const PRACTICE_WAIT_MS = 30_000;

export function reduce(state: CardState, a: Action): CardState {
  switch (a.type) {
    case "reset": return a.messages.reduce(cardReducer, { ...EMPTY_CARD, offersShow: state.offersShow });
    // The old card has no Show: an answer waiting off the card comes onto it at once.
    case "card_v2":
      if (a.on === state.offersShow) return state;
      return a.on ? { ...state, offersShow: true } : cardReducer({ ...state, offersShow: false }, { type: "show_waiting" });
    // A failure the app met itself (a command refused): its words as said then (failureText), the core's text or the app's.
    // A start that failed is not one to start again.
    // A practice's Next question or I'm done the app couldn't send: it may be pressed again.
    case "local_error": return { ...state, error: { text: a.text, fatal: false, suggestionId: null }, pendingStart: null, practiceAsking: false,
      practiceStuck: state.practiceAsking || state.practiceStuck, practiceWaiting: null };
    case "starting": return { ...state, pendingStart: { prepId: a.prepId, clientRef: a.clientRef }, offer: null, error: null };
    case "session_active_refused": return { ...state, sessionActive: a.active };
    case "offer_dismissed": return { ...state, offer: null };
    case "session_active_dismissed": return { ...state, sessionActive: null, pendingStart: null };
    // Chosen on the card: shown at once; the relay's `thinking` confirms it from its next answer on.
    case "thinking_chosen": return { ...state, thinking: { ...state.thinking, level: a.level } };
    case "practice_asked": return { ...state, practiceAsking: true, practiceStuck: false, error: null };
    case "practice_wait_over":
      return state.practiceAsking || state.practiceWaiting ? { ...state, practiceAsking: false, practiceStuck: state.practiceAsking || state.practiceStuck, practiceWaiting: null } : state;
    case "practice_waiting": return { ...state, practiceWaiting: a.what, error: null };
    // Only the line it was for: a newer one keeps its own time.
    case "plan_line_gone": return state.planLine?.n === a.n ? { ...state, planLine: null } : state;
    case "phone_chosen": return { ...state, phone: a.on ? { offered: true, connected: state.phone?.connected ?? false } : null };
    default: return cardReducer(state, a);
  }
}

type CardLocal = { hint: HintLevel; setHint: (h: HintLevel) => void; mutedUntil: number; setMutedUntil: (t: number) => void; paused: boolean; setPaused: (p: boolean) => void };

export function useAssistCard(fixture: boolean): [CardState, (a: Action) => void, CardLocal] {
  const [state, dispatch] = useReducer(reduce, EMPTY_CARD);
  const [hint, setHint] = useState<HintLevel>("outline");
  const [mutedUntil, setMutedUntil] = useState(0);
  // Paused by the core's settings (as read when the card opened): a practice's microphone is held meanwhile.
  const [paused, setPaused] = useState(false);
  useEffect(() => {
    if (import.meta.env.DEV && fixture) {
      // Development builds only: a release build drops this branch and never loads the fixture.
      let stop: (() => void) | null = null;
      let alive = true;
      void import("./fixture").then((m) => {
        if (alive) stop = m.fixtureStream(dispatch);
      });
      return () => {
        alive = false;
        stop?.();
      };
    }
    let alive = true;
    assist.state().then((snap) => {
      if (!alive || !snap) return;
      dispatch({ type: "reset", messages: snap.messages });
      setHint(snap.hint_level);
      if (snap.thinking) dispatch({ type: "thinking_chosen", level: snap.thinking });
      if (snap.muted_until) setMutedUntil(Date.parse(snap.muted_until));
      setPaused(snap.paused === true);
    }).catch(() => undefined);
    const un = assist.listen((m) => {
      if (!alive) return;
      // A new session starts with the style the core chose for it (the prep's, or the one last used on the card).
      if (m.type === "ready" && m.hint_level) setHint(m.hint_level);
      dispatch(m);
    });
    // The core builds this window like the others and waits for it to say it listens (C9), whatever the flags: until
    // it does, the window is never let go after a session, and the smoke test waits for it.
    announceReady([un], () => alive);
    return () => {
      alive = false;
      void un.then((f) => f()).catch(() => undefined);
    };
  }, [fixture]);
  return [state, dispatch, { hint, setHint, mutedUntil, setMutedUntil, paused, setPaused }];
}

export default function AssistApp() {
  useKeptLanguage();
  useLanguage();
  const fixture = import.meta.env.DEV && new URLSearchParams(location.search).has("assistfixture");
  // Read once; the core's first config answer (ui:flags) still arrives when this card opened before it: from nothing
  // to the card, never one look to another.
  const [ui, , readFor] = useUiFlags(true, "assist", false);
  // V23-34: the card's own lines in the Call Assistant's name while `ca_names` is on (t() says RENAMED's new lines).
  setNewNames(!!ui.flags.ca_names);
  const [state, dispatch, local] = useAssistCard(fixture);
  const cardV2 = !!ui.flags.ca_card_v2;
  // Small by default (RD-1, ui_compact_floating): card v2 in the frame the captions have, at S, M or L. A practice keeps
  // its own card.
  const compactCard = !!ui.flags.ui_compact_floating && cardV2;
  useEffect(() => dispatch({ type: "card_v2", on: cardV2 }), [cardV2, dispatch]);
  // After the call its answers stay for the list (memory only) until the card closes.
  const screenHelp = useScreenHelp(state.sessionId, ui.flags, state.ended);
  const [now, setNow] = useState(() => Date.now());
  const concealed = useConcealed();
  // Hidden with its × (or by the core): off the screen at once, its clicks going through; the core showing the card
  // again (a session, an offer, the pill's Show Live Assist card) brings it back.
  const [hidden, setHidden] = useState(false);
  // Asked for by the person (the pill's or the captions' Live Assist button, Show Live Assist card): it opens up too.
  const [reveal, setReveal] = useState(0);
  useEffect(() => {
    const subscriptions = [
      listen<boolean>("assist:visibility", (e) => setHidden(!e.payload)),
      listen<boolean>("assist:reveal", () => {
        setHidden(false);
        setReveal((n) => n + 1);
      }),
    ];
    return () => {
      subscriptions.forEach((un) => void un.then((f) => f()).catch(() => undefined));
    };
  }, []);
  // live_assist alone: the card is the same in classic and the new design (classic reaches it from its Record page).
  const on = fixture || ui.flags.live_assist;
  useHitRegions([on, state.shownId, state.captions.length, state.modeChange, concealed, hidden, state.practiceQuestion?.id, state.practiceDone, state.ended, state.practiceSpoke, state.practiceStuck]);
  // Next question waits for the relay's answer; one that never comes (a lost connection) lets it be pressed again.
  useEffect(() => {
    if (!state.practiceAsking && !state.practiceWaiting) return;
    const timer = setTimeout(() => dispatch({ type: "practice_wait_over" }), PRACTICE_WAIT_MS);
    return () => clearTimeout(timer);
  }, [state.practiceAsking, state.practiceWaiting, dispatch]);
  // The plan's line goes after PLAN_LINE_MS from when it came (7.8), shown or not; its time waits while the pointer or
  // focus is in it, and goes on from where it stopped. The plans on offer name the plan each tier comes with: read
  // again when a line comes.
  const entitlements = useEntitlements();
  const planLineN = state.planLine?.n ?? null;
  const [planHeld, setPlanHeld] = useState(false);
  const planLeft = useRef<{ line: string; ms: number } | null>(null);
  useEffect(() => {
    if (planLineN !== null) void refreshEntitlements();
  }, [planLineN, state.sessionId]);
  useEffect(() => {
    if (planLineN === null) {
      planLeft.current = null;
      return;
    }
    // A line is its session's n-th: a new session counts from 1 again.
    const line = `${state.sessionId ?? ""}:${planLineN}`;
    if (planLeft.current?.line !== line) planLeft.current = { line, ms: PLAN_LINE_MS };
    if (planHeld) return;
    const left = planLeft.current;
    const from = Date.now();
    const timer = setTimeout(() => dispatch({ type: "plan_line_gone", n: planLineN }), left.ms);
    return () => {
      clearTimeout(timer);
      left.ms = Math.max(0, left.ms - (Date.now() - from));
    };
  }, [planLineN, planHeld, state.sessionId, dispatch]);
  useEffect(() => {
    if (local.mutedUntil <= now) return;
    const t = window.setTimeout(() => setNow(Date.now()), local.mutedUntil - now);
    return () => window.clearTimeout(t);
  }, [local.mutedUntil, now]);

  // 1.9.0-n's "shown" report: when a suggestion's first text is drawn, the time since its suggestion_start.
  const startedAt = useRef(new Map<string, number>());
  const reported = useRef(new Set<string>());
  useEffect(() => {
    for (const sug of state.suggestions) if (!startedAt.current.has(sug.id)) startedAt.current.set(sug.id, performance.now());
  }, [state.suggestions]);
  // The beginner practice (V23-23): a practice whose relay takes it, or one still connecting, gets the practice card;
  // a relay before it keeps the card's practice area.
  const beginner = state.practice && (state.practiceKinds || !state.connected);
  // A practice's answer held back until the person has said theirs is not on the card, nor a practice card's hint
  // (shown only when asked, in steps): never reported as shown.
  const onCard = practiceHolds(state) || beginner ? null : shown(state);
  useEffect(() => {
    if (fixture || !onCard?.text || reported.current.has(onCard.id)) return;
    reported.current.add(onCard.id);
    const since = startedAt.current.get(onCard.id);
    const renderMs = since === undefined ? 0 : Math.max(0, Math.round(performance.now() - since));
    // With the paint's wall-clock moment: the core counts end to end from the other side's last voiced moment (V23-25).
    assist.shown(onCard.id, renderMs, Date.now()).catch(() => undefined);
  }, [fixture, onCard?.id, onCard?.text]);

  const run = useCallback((fn: () => Promise<unknown>) => {
    fn().catch((e) => {
      // Stopped while it waited, or another start's card comes: nothing to say.
      if (quietStart(e)) return;
      dispatch(isSessionActive(e) ? { type: "session_active_refused", active: sessionActiveOf(e) } : { type: "local_error", text: failureText(e) });
    });
  }, [dispatch]);
  const start = (prepId: string | null, clientRef: string | null) => {
    dispatch({ type: "starting", prepId, clientRef });
    run(() => assist.start(prepId, null, clientRef));
  };

  const onHide = () => {
    // After the call, closing the card forgets screen help's answers (they were never saved anywhere).
    if (state.ended) screenHelp.forget();
    // Closing the card while it asks about a running session keeps that session.
    if (state.sessionActive && state.pendingStart) {
      dispatch({ type: "session_active_dismissed" });
      run(() => assist.keepRunning());
    }
    setHidden(true);
    run(() => assist.hideCard());
  };
  // Help me now before the relay is ready waits for it, once: the card says so until it connects.
  const [helpWaiting, setHelpWaiting] = useState(false);
  // A new session (or none) starts with nothing waiting; the one waiting goes once the relay is ready.
  useEffect(() => setHelpWaiting(false), [state.sessionId]);
  useEffect(() => {
    if (state.connected) setHelpWaiting(false);
  }, [state.connected]);
  // Hidden by the core after the call (or a new card): this call's screen help answers go too.
  useEffect(() => {
    if (hidden && state.ended) screenHelp.forget();
  }, [hidden, state.ended]); // eslint-disable-line react-hooks/exhaustive-deps
  // A practice that asked every question ended its session but stays on Practice done until closed (V23-08); after a
  // call the card stays for screen help's answers (the core keeps its window up for them).
  const showing = !(hidden || concealed || (!fixture && readFor === null) || !on || (state.ended && !state.offer && !state.practiceDone && !screenHelp.afterCall));
  // Card v2's window follows its card (overlay/follow.rs): only growing during a call, filled while an edge is pulled.
  const pulled = usePulled();
  // While screen help shows an answer it may grow taller (the answer and its chips above the fold).
  const screenAnswer = (screenHelp.shown || screenHelp.afterCall) && screenHelp.props.answers.list.length > 0;
  // The core sizes a compact card (S, M, L or dragged), so it doesn't follow what the card shows.
  useCardFollows(cardV2 && showing && !(compactCard && !beginner), state.ended ? null : state.sessionId, pulled, screenAnswer);
  // The card's own screen-share toggle (in its header), its line (at its foot) and its frame: dashed while hidden.
  const share = useShareToggle(null);
  const sizeKeys = useSizeKeys(compactCard);
  // CA-A5 on a Mac that failed the Share Check or never ran it: a tip once per session before a whole-screen share, and
  // after one (the card stepped away for it) the line that says so.
  const privacyNow = usePrivacyStatus();
  const v2 = !!share.view?.v2;
  const unchecked = v2 && privacyNow?.platform === "macos" && privacyNow.lastCheck?.result !== "pass";
  // The tip once per session: the core keeps which sessions showed it, so a card window built again doesn't repeat it.
  const [tipFor, setTipFor] = useState<string | null>(null);
  const asked = useRef<string | null>(null);
  useEffect(() => {
    const session = state.sessionId;
    if (!unchecked || !session || asked.current === session) return;
    asked.current = session;
    void assist.shareTipOnce(session).then((first) => first && setTipFor(session)).catch(() => undefined);
  }, [unchecked, state.sessionId]);
  // The card really stepped away for a whole-screen share (private, and the safety net held EchoLedger off): it says so
  // when it comes back.
  const away = v2 && !!privacyNow?.hiddenForShare && !!share.view && !share.view.shown;
  const wasAway = useRef(false);
  const [afterShare, setAfterShare] = useState(false);
  useEffect(() => {
    if (wasAway.current && !away && !privacyNow?.hiddenForShare) setAfterShare(true);
    if (away) wasAway.current = true;
    else if (!privacyNow?.hiddenForShare) wasAway.current = false;
  }, [away, privacyNow?.hiddenForShare]);
  const tip = tipFor !== null && tipFor === state.sessionId && !afterShare;
  const shareNote = afterShare ? (
    <div className="el-assist__note" role="status" data-testid="assist-after-share">
      {/* CA-A5: the line the card comes back with after a whole-screen share took it off the screen. */}
      <span>{t("Your Assistant was hidden while you shared the whole screen.")}</span>
      <Button size="sm" variant="quiet" onClick={() => setAfterShare(false)}>{t("Share one window next time")}</Button>
    </div>
  ) : tip ? (
    <div className="el-assist__note" role="note" data-testid="assist-share-tip">
      {/* CA-A5: once per session on a Mac that failed or never ran the Share Check, before a share. */}
      <span>{t("On this Mac, share one window or a tab, not the whole screen. Then only you can see the Assistant.")}</span>
      <Button size="sm" variant="quiet" onClick={() => void api.privacyOpenCheck().catch(() => undefined)}>{t("How")}</Button>
      <Button size="sm" variant="quiet" onClick={() => setTipFor(null)}>{t("Got it")}</Button>
    </div>
  ) : null;
  // Esc over the card hides it, as its × does (PILL-06).
  // The card's own Esc first (card v2's ⋯ closes before the card hides).
  const escapeFirst = useRef<(() => boolean) | null>(null);
  const registerEscape = useCallback((first: (() => boolean) | null) => { escapeFirst.current = first; }, []);
  useEscape(showing, () => {
    if (escapeFirst.current?.()) return;
    onHide();
  });

  if (!showing) return <div className="el-root el-embedded el-assist-root" />;
  // CA-A2: the card v2 (Natural first, fewer buttons) while `ca_card_v2` is on; the card before it otherwise.
  const Card = cardV2 ? AssistCardV2 : AssistCard;
  // Show on my phone (V23-33): in ⋯ while `ca_phone_view` is on and the session's relay takes it, until the call ends;
  // with the flag turned off, only while the phone still shows the call (the core stops it; the item can too). A
  // refusal takes it back and says why.
  const phoneMenu = state.phoneTakes && !state.phoneOff && !state.ended && (ui.flags.ca_phone_view || !!state.phone) ? {
    on: !!state.phone,
    onToggle: () => {
      const on = !state.phone;
      dispatch({ type: "phone_chosen", on });
      void assist.phoneView(on).catch((e) => {
        dispatch({ type: "phone_chosen", on: !on });
        dispatch({ type: "local_error", text: failureText(e) });
      });
    },
  } : null;
  // The feature's name: Call Assistant with `ca_names` (D1), Live Assist before it.
  const featureName = ui.flags.ca_names ? t("Call Assistant") : t("Live Assist");
  if (beginner) {
    const question = state.practiceQuestion;
    return (
      <div className="el-root el-embedded el-assist-root" data-pulled={pulled || undefined}>
        <h1 className="el-visually-hidden">{t("Practice")}</h1>
        {/* One card per practice: Practice again starts afresh. */}
        <PracticeCard key={state.sessionId ?? "none"} state={state} muted={local.mutedUntil > now} paused={local.paused}
          badge={share.view?.v2 ? <ShareToggle view={share.view} onToggle={share.toggle} testId="window-share-badge" /> : <WindowShareBadge />}
          shareLine={share.view?.v2 && <ShareLine view={share.view} className="el-assist__share" />} frame={share.view?.v2 ? frameOf(share.view) : null}
          name={t("Practice")}
          actions={{
            onHide,
            onDragStart: () => void assist.dragCard().catch(() => undefined),
            onResize: (edge) => void assist.resizeCard(edge).catch(() => undefined),
            onBegin: (level) => {
              dispatch({ type: "practice_asked" });
              run(() => assist.practice("begin", null, level));
            },
            onNext: () => {
              if (state.practiceAsking) return;
              dispatch({ type: "practice_asked" });
              run(() => assist.send("practice_next"));
            },
            onAnswered: (id) => {
              dispatch({ type: "practice_waiting", what: "feedback" });
              run(() => assist.practice("answered", id));
            },
            // Try again: the same question once more, with no model call.
            onRetry: (id) => run(() => assist.practice("retry", id)),
            onInEnglish: (id) => {
              dispatch({ type: "practice_waiting", what: "english" });
              run(() => assist.practice("in_english", id));
            },
            onUrduMode: (on) => run(() => assist.practiceLanguage(on)),
            onHint: () => {
              if (question) run(() => assist.send("help_now"));
            },
            onUnmute: () => {
              local.setMutedUntil(0);
              local.setPaused(false);
              setNow(Date.now());
              run(() => assist.set({ muted_seconds: 0, paused: false }));
            },
            onPracticeAgain: (questions) => {
              dispatch({ type: "starting", prepId: state.prepId, clientRef: null });
              // This practice's own session, still running, ends as the new one starts.
              const request = { prepId: state.prepId, questions };
              run(() => (state.ended ? startPractice(request) : replacePractice(state.sessionId, request)));
            },
            // The prep waits for the call (armed now, as the Assistant page's Start without a call); the card says so.
            onStartCall: state.prepId ? async () => {
              try {
                await assist.schedule(state.prepId!, new Date().toISOString());
                return true;
              } catch (e) {
                dispatch({ type: "local_error", text: failureText(e) });
                return false;
              }
            } : undefined,
          }} />
      </div>
    );
  }
  const dragCard = () => void assist.dragCard().catch(() => undefined);
  const resizeCard = (edge: ResizeEdge) => void assist.resizeCard(edge).catch(() => undefined);
  // In the compact frame the tab has the lock and the frame the edge, so the card has neither, nor its own corners.
  const compact = compactCard;
  const card = (
      <Card state={state} hint={local.hint} muted={local.mutedUntil > now} paused={local.paused}
        badge={compact ? null : share.view?.v2 ? <ShareToggle view={share.view} onToggle={share.toggle} testId="window-share-badge" /> : <WindowShareBadge />}
        offerBadge={!compact && !!share.view?.v2}
        shareLine={!compact && share.view?.v2 && <ShareLine view={share.view} className="el-assist__share" />} frame={!compact && share.view?.v2 ? frameOf(share.view) : null} shareNote={shareNote}
        reveal={reveal} helpWaiting={helpWaiting} name={featureName} names={!!ui.flags.ca_names} tierPlans={tierPlans(entitlements?.plans)}
        screenHelp={screenHelp.shown || screenHelp.afterCall ? <ScreenHelpPanel {...screenHelp.props} chips={panelChips(cardV2, state.screenLast)} /> : null}
        screenHelpMenu={screenHelp.shown ? { on: screenHelp.on, onToggle: screenHelp.toggle } : null}
        screenChips={cardV2 && state.screenLast ? screenHelp.chips : null}
        phoneMenu={phoneMenu}
        actions={{
          onCopy: (text: string) => run(() => navigator.clipboard.writeText(text)),
          registerEscape,
          // The plan's line: See plans opens Plan & usage in the main window; Keep fast answers puts the line away.
          onPlans: () => run(() => assist.plans()),
          onKeepFast: () => { if (state.planLine) dispatch({ type: "plan_line_gone", n: state.planLine.n }); },
          onPlanLineHold: setPlanHeld,
          onSend: (kind: SendKind) => {
            if (kind === "help_now" && state.sessionId && !state.connected) {
              if (helpWaiting) return;
              setHelpWaiting(true);
            }
            run(() => assist.send(kind));
          },
          onMode: (mode: AssistMode) => run(() => assist.set({ mode })),
          onHint: (level: HintLevel) => { local.setHint(level); run(() => assist.set({ hint_level: level })); },
          onThinking: (level: Thinking) => { dispatch({ type: "thinking_chosen", level }); run(() => assist.set({ thinking: level })); },
          onMute: () => {
            const until = Date.now() + 60_000;
            local.setMutedUntil(until);
            setNow(Date.now());
            run(() => assist.set({ muted_seconds: 60 }));
          },
          // A practice's microphone hears again at once (its mute, or a pause, ends).
          onUnmute: () => {
            local.setMutedUntil(0);
            local.setPaused(false);
            setNow(Date.now());
            run(() => assist.set({ muted_seconds: 0, paused: false }));
          },
          onHide,
          onDragStart: dragCard,
          onResize: compact ? undefined : resizeCard,
          onResetPlace: () => void assist.resetPlace().catch(() => undefined),
          // While screen help is on for the call, the notice says it can read what's shared on screen.
          onCopyConsent: () => run(() => navigator.clipboard.writeText(consentLine(CONSENT_LINE, screenHelp.on))),
          // "I can't hear the other person yet" (V23-27): a Mac's System Audio Recording, Windows's sound output. A Mac's Try
          // again opens the call's system side again (a permission just given is used without a restart), and says when
          // that couldn't be.
          onFixAudio: () => {
            dispatch({ type: "audio_fix", step: "opened" });
            run(() => api.openPrivacySettings("call_audio"));
          },
          onRetryAudio: () => void api.captureRetrySystem().then(
            (tried) => dispatch({ type: "audio_fix", step: tried ? "retried" : "failed" }),
            () => dispatch({ type: "audio_fix", step: "failed" }),
          ),
          onHeadphonesShown: () => void api.assistHeadphonesShown().catch(() => undefined),
          onHeadphonesOk: () => dispatch({ type: "headphones_ok" }),
          onStartOffer: () => state.offer && start(state.offer.prepId, state.offer.clientRef),
          onDismissOffer: () => dispatch({ type: "offer_dismissed" }),
          onShowWaiting: () => dispatch({ type: "show_waiting" }),
          onEndAndStart: () => {
            const again = state.pendingStart;
            const running = state.sessionActive;
            dispatch({ type: "session_active_dismissed" });
            dispatch({ type: "starting", prepId: again?.prepId ?? null, clientRef: again?.clientRef ?? null });
            run(() => assist.startReplacing(running?.session_id ?? null, again?.prepId ?? null, again?.mode ?? null, again?.practice ?? false, again?.clientRef ?? null));
          },
          onKeepRunning: () => {
            dispatch({ type: "session_active_dismissed" });
            run(() => assist.keepRunning());
          },
          // The start the server holds back stops here, as at the pill's End: nothing starts, the card goes.
          onStopStart: () => run(() => assist.end()),
          // Practice (V23-08): the next question; once done, the same practice again (from the same prep).
          onPracticeNext: () => {
            if (state.practiceAsking) return;
            dispatch({ type: "practice_asked" });
            run(() => assist.send("practice_next"));
          },
          onPracticeAgain: () => {
            dispatch({ type: "starting", prepId: state.prepId, clientRef: null });
            run(() => state.ended || !state.sessionId
              ? assist.start(state.prepId, null, null, true)
              : assist.startReplacing(state.sessionId, state.prepId, null, true, null));
          },
        }} />
  );
  if (compact) {
    const view = share.view;
    return (
      <div className="el-root el-embedded el-fcard-root" data-testid="assist-compact">
        <h1 className="el-visually-hidden">{featureName}</h1>
        <CompactFrame name={featureName} className="el-fcard" shown share={view} onShare={share.toggle} keys={sizeKeys} platform={floatingPlatform()}
          onDrag={dragCard} onResize={resizeCard} wake={shown(state)?.id}>
          {(_size, { unconfirmed }) => (
            // Meant to be private but not confirmed, or the toggle failed: said above the card, which never scrolls it away.
            <div className="el-fcard__inner">
              {(unconfirmed && view) || share.problem ? (
                <div className="el-fcard__warn" data-testid="compact-share-warning">
                  {unconfirmed && view && <ShareLine view={view} className="el-fcard__share" hideChange />}
                  {share.problem && <p className="el-fcard__problem" role="alert" dir="auto">{share.problem}</p>}
                </div>
              ) : null}
              {card}
            </div>
          )}
        </CompactFrame>
      </div>
    );
  }
  return (
    <div className="el-root el-embedded el-assist-root" data-pulled={pulled || undefined}>
      <h1 className="el-visually-hidden">{featureName}</h1>
      {card}
    </div>
  );
}
