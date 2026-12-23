// The captions window small by default (flag ui_compact_floating, RD-1): the toolbar tab above (Captions, S M L and the
// lock) and the body under it. S shows the newest two lines at 16 px, M three at 18 px, L the call's lines with their
// time, scrolled to the live end unless the person scrolled back. Each line is the speaker's name in their colour, then
// the words; the newest is at the bottom. Hover only shows the tab, a double-click switches S and M, a corner gives a
// free size; the core sizes and places the window (overlay/floating.rs), the page draws the body at (24, 32) in it.
import { useLayoutEffect, useMemo, useRef, useState, type PointerEvent } from "react";
import { api, type ResizeEdge, type WindowShareView } from "../../lib/ipc";
import { dragsFromHeader } from "../../lib/floatingDrag";
import { timestamp } from "../../lib/format";
import { CORNERS, ResizeHandles } from "../../components/ResizeHandles";
import { ShareLine } from "../../components/ShareVisibility";
import { FloatingBody, FloatingTab } from "../../v2/floating/FloatingTab";
import { coreFloating, useTabRect } from "../../v2/floating/coreBridge";
import { useFloatingFrame } from "../../v2/floating/useFloatingFrame";
import type { FloatSize } from "../../v2/floating/compactFloating";
import { useT } from "../../i18n";
import "../../v2/floating/captions.css";

/** One caption as the window shows it: a final line (with when it was said, from the recording's start) or the words
 *  still coming in for a channel. */
export interface ShownCaption {
  key: string;
  channel: number;
  text: string;
  /** Milliseconds from the recording's start; none for words still coming in. */
  at?: number;
  partial?: boolean;
}

/** Arabic script: the line is drawn in the Urdu face (Nastaliq) and right to left. */
const ARABIC = /[\u0600-\u06FF]/;

/** How many of the newest captions S and M draw (the body clips what doesn't fit at its top edge). */
const NEWEST: Readonly<Record<Exclude<FloatSize, "L">, number>> = { S: 3, M: 4 };

export function CompactCaptions({ captions, notes, stream, retry, onRetry, whoSays, shown, share, onShare, keys, platform, onDrag, onResize }: {
  captions: ShownCaption[];
  /** Short lines about the recording (what it misses, a language or Live Assist that failed), above the captions. */
  notes: string[];
  /** Where the live stream stands (reconnecting, unavailable), under the newest words. */
  stream: string | null;
  retry: boolean;
  onRetry: () => void;
  whoSays: (channel: number) => string;
  /** The captions are on screen (not hidden, idle or concealed). */
  shown: boolean;
  share: WindowShareView | null;
  onShare: () => void;
  keys?: Partial<Record<FloatSize, string>>;
  platform: string;
  onDrag: () => void;
  onResize: (edge: ResizeEdge) => void;
}) {
  const { t } = useT();
  const urdu = useMemo(() => captions.slice(-4).some((c) => ARABIC.test(c.text)), [captions]);
  const bridge = useMemo(() => coreFloating(urdu), []); // eslint-disable-line react-hooks/exhaustive-deps
  const newest = captions.length ? captions[captions.length - 1].key : "";
  const frame = useFloatingFrame(bridge, { urdu, wake: newest });
  const size = frame.size;
  const tabRef = useRef<HTMLDivElement>(null);
  useTabRect(tabRef, shown);

  // L keeps the live end in view unless the person scrolled back; S and M always show the newest.
  const history = size === "L" || size === null;
  const bodyRef = useRef<HTMLDivElement>(null);
  const [following, setFollowing] = useState(true);
  useLayoutEffect(() => {
    const body = bodyRef.current;
    if (body && (following || !history)) body.scrollTop = body.scrollHeight;
  }, [captions, stream, following, history, size]);
  const onScroll = () => {
    const body = bodyRef.current;
    if (body && history) setFollowing(body.scrollHeight - body.scrollTop - body.clientHeight <= 8);
  };

  const grab = (e: PointerEvent) => {
    if (dragsFromHeader(e.target, e.button)) onDrag();
  };
  const drawn = history ? captions : captions.slice(-NEWEST[size]);
  // The dashed edge only when the core says the window is out of screen shares; meant to be private but not (yet)
  // confirmed, or failed, the window says so in words at its top, as the full window's line does.
  const confirmedPrivate = share?.line === "private";
  const unconfirmed = !!share && !share.shown && !confirmedPrivate;
  return (
    <div className="el-fwin el-fcap" data-size={size ?? "custom"} data-urdu={urdu} data-shown={shown} {...frame.focusProps}>
      <div className="el-fwin__tab" ref={tabRef}>
        <FloatingTab name={t("Captions")} size={size} onSize={frame.setSize} shown={frame.shown && shown} share={share} onShare={onShare}
          keys={keys} platform={platform} onGrab={grab} />
      </div>
      <div className="el-fwin__body" data-hit={shown || undefined} onPointerDown={history ? undefined : grab}>
        <FloatingBody size={size} onSize={frame.setSize} private={confirmedPrivate} dimmed={frame.dimmed}>
          <div className="el-fcap__lines" ref={bodyRef} onScroll={onScroll} data-testid="compact-captions" aria-live="off">
            <div className="el-fcap__stack">
            {unconfirmed && share && <ShareLine view={share} className="el-fcap__share" hideChange />}
            {notes.map((note) => <p key={note} className="el-fcap__note" dir="auto">{note}</p>)}
            {drawn.length === 0 && !stream && <p className="el-fcap__line el-fcap__line--waiting">{t("Listening…")}</p>}
            {drawn.map((c) => {
              const ur = ARABIC.test(c.text);
              return (
                <p key={c.key} className={`el-fcap__line${c.partial ? " el-fcap__line--partial" : ""}`} data-channel={c.channel === 2 ? "them" : "me"}
                  lang={ur ? "ur" : undefined} dir={ur ? "rtl" : "auto"}>
                  {history && <span className="el-fcap__time" dir="ltr">{c.at === undefined ? "" : timestamp(c.at)}</span>}
                  <b className="el-fcap__who">{whoSays(c.channel)}</b>
                  <span className="el-fcap__words">{c.text}</span>
                </p>
              );
            })}
            {stream && (
              <p className="el-fcap__note el-fcap__note--stream" data-testid="caption-stream" dir="auto">
                {t(stream)}
                {retry && <button type="button" className="el-fcap__retry" data-hit={shown || undefined} onClick={onRetry}>{t("Try again")}</button>}
              </p>
            )}
            </div>
          </div>
          {history && !following && shown && (
            <button type="button" className="el-fcap__jump" data-hit onClick={() => setFollowing(true)}>{t("Jump to live")}</button>
          )}
        </FloatingBody>
        {shown && <ResizeHandles onResize={onResize} edges={CORNERS} />}
      </div>
    </div>
  );
}

/** Retry for a stream that dropped, as the full window's. */
export const retryCaptions = () => void api.retryCaptions().catch(() => undefined);
