import { useEffect, useRef, useState } from "react";
import { listen } from "@tauri-apps/api/event";
import { announceReady, api, listenTo, subscribeCaptions, type PermissionKind } from "../../lib/ipc";
import { SETTINGS_LABEL, meterLevel } from "../../lib/controls";
import { useEscape } from "../../lib/callChoice";
import { useHitRegions } from "../../lib/hitRegions";
import { fillWidth } from "../../lib/motion";
import { playTone } from "../../lib/sounds";
import { useConcealed } from "../../lib/privacy";
import { CloseIcon } from "../../components/Icons";
import { t } from "../../i18n";
import { useKeptLanguage } from "../../i18n/language";

/**
 * How long the box stays when a dictation ended while it was still shown (it could not start: not paired, the
 * connection failed): long enough to read why, then it hides, because a box left on screen keeps drawing (C9). When a
 * permission kept it from starting, the box stays until it is closed, with the button that fixes it (D-108).
 */
export const ENDED_MESSAGE_MS = 4000;

/** The settings button in this computer's words (the window's platform, set at start in main.tsx). */
function settingsLabel(): string {
  const platform = document.documentElement.dataset.platform as keyof typeof SETTINGS_LABEL | undefined;
  return (platform && SETTINGS_LABEL[platform]) || "Open settings";
}

/**
 * The refused box's settings button and close. The window takes no clicks but where it says (lib/hitRegions), so the
 * two buttons are its only regions while they show, and none once they are gone.
 *
 * Keyboard: the dictation window is built unfocusable (`.focusable(false)`, overlay/mod.rs), so the person keeps typing
 * in their own app. The button's focus works only where the page has focus (a plain browser, the tests); Esc closes the
 * box while the pointer is over it (the core reads it, PILL-06), as the × does. From the keyboard the same fix is in the
 * main window, Settings › Microphone & audio › Permissions, as with the after-call card.
 */
function RefusedActions({ permission, onClose }: { permission: PermissionKind; onClose: () => void }) {
  const open = useRef<HTMLButtonElement | null>(null);
  useHitRegions([permission]);
  useEscape(true, onClose);
  useEffect(() => {
    open.current?.focus();
    return () => void api.setHitRegions([]).catch(() => undefined);
  }, []);
  return (
    <span className="overlay-tools dictation-actions">
      <button ref={open} type="button" className="overlay-action" data-hit onClick={() => void api.openPrivacySettings(permission).catch(() => undefined)}>{t(settingsLabel())}</button>
      <button type="button" className="icon-btn" data-hit title={t("Close")} aria-label={t("Close")} onClick={onClose}><CloseIcon size={14} /></button>
    </span>
  );
}

/**
 * The × of a dictation that runs (PILL-06): it ends without typing anything, as Esc over the box does. Its only region,
 * so the rest of the box lets clicks through to the app being typed into.
 */
function CancelAction() {
  useHitRegions([]);
  useEscape(true, cancel);
  useEffect(() => () => void api.setHitRegions([]).catch(() => undefined), []);
  return (
    <span className="overlay-tools dictation-actions">
      <button type="button" className="icon-btn" data-hit title={t("Cancel dictation")} aria-label={t("Cancel dictation")} onClick={cancel}><CloseIcon size={14} /></button>
    </span>
  );
}

function cancel() {
  void api.dictationCancel().catch(() => undefined);
}

/**
 * Tiny unfocusable dictation box with a flow bar (B14): a level meter and what you say; the text is typed into your
 * app when you finish. Plays the start and stop sounds when they are on.
 */
export default function DictationApp() {
  // The box speaks the main window's language (as the Live Assist card does): Urdu right to left.
  useKeptLanguage();
  const [visible, setVisible] = useState(false);
  const [finals, setFinals] = useState<string[]>([]);
  const [partial, setPartial] = useState("");
  const [message, setMessage] = useState<string | null>(null);
  const [level, setLevel] = useState(0);
  const [holding, setHolding] = useState(false);
  const [ended, setEnded] = useState(false);
  /** The permission that kept this dictation from starting: the box then stays until it is closed. */
  const [refused, setRefused] = useState<PermissionKind | null>(null);
  const concealed = useConcealed();
  const textRef = useRef<HTMLDivElement | null>(null);

  useEffect(() => {
    let alive = true;
    const subscribed = subscribeCaptions((e) => {
      if (e.kind === "clear") {
        setFinals([]);
        setPartial("");
        setMessage(null);
      } else if (e.kind === "partial") setPartial(e.text);
      else if (e.kind === "final") {
        setFinals((f) => [...f, e.text]);
        setPartial("");
      } else if (e.kind === "status") setMessage(e.message);
    }).catch(() => undefined);
    const subscriptions = [
      listen<boolean>("overlay:visibility", (e) => {
        setVisible(e.payload);
        if (e.payload) {
          setEnded(false);
          setRefused(null);
        }
      }),
      listenTo("dictation:level", (l) => setLevel(typeof l === "number" ? l : 0)),
      listenTo("dictation:state", (s) => {
        if (!s) return;
        setHolding(s.mode === "push_to_talk");
        if (s.sounds) playTone(s.active ? "start" : "stop");
        setEnded(!s.active);
        setRefused(!s.active && s.permission ? s.permission : null);
        if (!s.active) setLevel(0);
      }),
    ];
    announceReady([subscribed, ...subscriptions], () => alive);
    return () => {
      alive = false;
      subscriptions.forEach((p) => p.then((f) => f()).catch(() => undefined));
    };
  }, []);

  // A finished dictation hides the box before it ends; one that could not start leaves it shown with the reason, for a
  // few seconds, or until it is closed when a permission kept it from starting.
  useEffect(() => {
    if (!visible || !ended || refused) return;
    const timer = window.setTimeout(() => setVisible(false), ENDED_MESSAGE_MS);
    return () => window.clearTimeout(timer);
  }, [visible, ended, refused]);

  // Long dictation wraps inside the small box and scrolls; the newest words stay in view (A6.DU8).
  useEffect(() => {
    const el = textRef.current;
    if (el) el.scrollTop = el.scrollHeight;
  }, [finals, partial]);

  return (
    <div className={`overlay-root ${visible && !concealed ? "" : "overlay-hidden"}`} style={{ alignItems: "flex-start" }}>
      <div className="overlay-card dictation-card">
        <div className="overlay-head">
          {/* No privacy badge (FIX-01, decision 8): the box is shown in screen shares, so a lock here would say the opposite. */}
          {!ended && <span className="listening"><span /><span /><span /></span>}
          <span>{ended ? t("Dictation did not start") : holding ? t("Dictating — let go of the shortcut to insert") : t("Dictating — press the shortcut again to insert")}</span>
          {visible && refused && <RefusedActions permission={refused} onClose={() => { setVisible(false); void api.dictationCancel().catch(() => undefined); }} />}
          {visible && !ended && <CancelAction />}
        </div>
        {!ended && (
          <div className="flow-bar" role="meter" aria-label={t("Microphone level")} aria-valuemin={0} aria-valuemax={100} aria-valuenow={Math.round(meterLevel(level) * 100)}>
            <span style={fillWidth(meterLevel(level))} />
          </div>
        )}
        {/* A status, so a screen reader says why dictation did not start (or what it says now). The core's lines in the
            box's language (i18n/runtimeKeys.test.ts lists them), each in its own direction. */}
        {message && <div className="caption-line small caption-message" role="status" dir="auto">{t(message)}</div>}
        <div ref={textRef} className="caption-line dictation-text" dir="auto">{finals.join(" ")} <span className="partial" style={{ opacity: 0.7 }}>{partial}</span></div>
      </div>
    </div>
  );
}
