// The `assist` window (the core opens it per L4: top-centre under the webcam, hidden from screen sharing, click-through
// outside the card). Shown while live_assist is on for this person, in classic and the new design alike. In a development build
// `?assistfixture` plays the fixture session instead of listening to the core. It speaks the main window's language
// (D-264): Urdu only while the account's is Urdu in the new design, English in classic.
import { useCallback, useEffect, useReducer, useRef, useState } from "react";
import { listen } from "@tauri-apps/api/event";
import { useHitRegions } from "../../lib/hitRegions";
import { useConcealed } from "../../lib/privacy";
import { WindowShareBadge } from "../../components/ShareVisibility";
import { announceReady } from "../../lib/ipc";
import { useEscape } from "../../lib/callChoice";
import { t, useLanguage } from "../../i18n";
// This window speaks the main window's language (i18n/language.ts' useKeptLanguage, as the Live Translate overlay).
import { useKeptLanguage } from "../../i18n/language";
import { useUiFlags } from "../flags";
import { assist, failureText, type AssistMessage, type AssistMode, type HintLevel, type SendKind, type Thinking } from "./adapter";
import { AssistCard, CONSENT_LINE } from "./AssistCard";
import { AssistCardV2 } from "./AssistCardV2";
import { EMPTY_CARD, cardReducer, isSessionActive, sessionActiveOf, shown, type CardState } from "./card";
import type { SessionActive } from "./adapter";
import "../components";

type Action =
  | AssistMessage
  | { type: "local_error"; text: string }
  | { type: "reset"; messages: AssistMessage[] }
  | { type: "starting"; prepId: string | null; clientRef: string | null }
  | { type: "session_active_refused"; active: SessionActive }
  | { type: "offer_dismissed" }
  | { type: "session_active_dismissed" }
  | { type: "thinking_chosen"; level: Thinking };

export function reduce(state: CardState, a: Action): CardState {
  switch (a.type) {
    case "reset": return a.messages.reduce(cardReducer, EMPTY_CARD);
    // A failure the app met itself (a command refused): its words as said then (failureText), the core's text or the app's.
    // A start that failed is not one to start again.
    case "local_error": return { ...state, error: { text: a.text, fatal: false, suggestionId: null }, pendingStart: null };
    case "starting": return { ...state, pendingStart: { prepId: a.prepId, clientRef: a.clientRef }, offer: null, error: null };
    case "session_active_refused": return { ...state, sessionActive: a.active };
    case "offer_dismissed": return { ...state, offer: null };
    case "session_active_dismissed": return { ...state, sessionActive: null, pendingStart: null };
    // Chosen on the card: shown at once; the relay's `thinking` confirms it from its next answer on.
    case "thinking_chosen": return { ...state, thinking: { ...state.thinking, level: a.level } };
    default: return cardReducer(state, a);
  }
}

export function useAssistCard(fixture: boolean): [CardState, (a: Action) => void, { hint: HintLevel; setHint: (h: HintLevel) => void; mutedUntil: number; setMutedUntil: (t: number) => void }] {
  const [state, dispatch] = useReducer(reduce, EMPTY_CARD);
  const [hint, setHint] = useState<HintLevel>("outline");
  const [mutedUntil, setMutedUntil] = useState(0);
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
  return [state, dispatch, { hint, setHint, mutedUntil, setMutedUntil }];
}

export default function AssistApp() {
  useKeptLanguage();
  useLanguage();
  const fixture = import.meta.env.DEV && new URLSearchParams(location.search).has("assistfixture");
  // Read once; the core's first config answer (ui:flags) still arrives when this card opened before it: from nothing
  // to the card, never one look to another.
  const [ui, , readFor] = useUiFlags(true, "assist", false);
  const [state, dispatch, local] = useAssistCard(fixture);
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
  useHitRegions([on, state.shownId, state.captions.length, state.modeChange, concealed, hidden]);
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
  const onCard = shown(state);
  useEffect(() => {
    if (fixture || !onCard?.text || reported.current.has(onCard.id)) return;
    reported.current.add(onCard.id);
    const since = startedAt.current.get(onCard.id);
    const renderMs = since === undefined ? 0 : Math.max(0, Math.round(performance.now() - since));
    assist.shown(onCard.id, renderMs).catch(() => undefined);
  }, [fixture, onCard?.id, onCard?.text]);

  const run = useCallback((fn: () => Promise<unknown>) => {
    fn().catch((e) => dispatch(isSessionActive(e) ? { type: "session_active_refused", active: sessionActiveOf(e) } : { type: "local_error", text: failureText(e) }));
  }, [dispatch]);
  const start = (prepId: string | null, clientRef: string | null) => {
    dispatch({ type: "starting", prepId, clientRef });
    run(() => assist.start(prepId, null, clientRef));
  };

  const onHide = () => {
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
  const showing = !(hidden || concealed || (!fixture && readFor === null) || !on || (state.ended && !state.offer));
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
  const Card = ui.flags.ca_card_v2 ? AssistCardV2 : AssistCard;
  // The feature's name: Call Assistant with `ca_names` (D1), Live Assist before it.
  const featureName = ui.flags.ca_names ? t("Call Assistant") : t("Live Assist");
  return (
    <div className="el-root el-embedded el-assist-root">
      <h1 className="el-visually-hidden">{featureName}</h1>
      <Card state={state} hint={local.hint} muted={local.mutedUntil > now} badge={<WindowShareBadge />} reveal={reveal} helpWaiting={helpWaiting} name={featureName}
        actions={{
          onCopy: (text: string) => run(() => navigator.clipboard.writeText(text)),
          registerEscape,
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
          onHide,
          onDragStart: () => void assist.dragCard().catch(() => undefined),
          onResize: (edge) => void assist.resizeCard(edge).catch(() => undefined),
          onResetPlace: () => void assist.resetPlace().catch(() => undefined),
          onCopyConsent: () => run(() => navigator.clipboard.writeText(CONSENT_LINE)),
          onStartOffer: () => state.offer && start(state.offer.prepId, state.offer.clientRef),
          onDismissOffer: () => dispatch({ type: "offer_dismissed" }),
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
        }} />
    </div>
  );
}
