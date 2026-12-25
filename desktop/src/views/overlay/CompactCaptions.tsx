// The captions window small by default (flag ui_compact_floating, RD-1): the toolbar tab above (Captions, S M L and the
// lock) and the body under it. S shows the newest two lines at 16 px, M three at 18 px, L the call's lines with their
// time, scrolled to the live end unless the person scrolled back. Each line is the speaker's name in their colour, then
// the words; the newest is at the bottom. Hover only shows the tab, a double-click switches S and M, a corner gives a
// free size; the core sizes and places the window (overlay/floating.rs), the page draws the body at (24, 32) in it.
import { useLayoutEffect, useMemo, useRef, useState, type ReactNode } from "react";
import { api, type CaptionPlanOffer, type ResizeEdge, type WindowShareView } from "../../lib/ipc";
import { timestamp } from "../../lib/format";
import { ShareLine } from "../../components/ShareVisibility";
import { CompactFrame } from "../../v2/floating/CompactFrame";
import type { FloatSize } from "../../v2/floating/compactFloating";
import { useT } from "../../i18n";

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

export function CompactCaptions({ captions, notes, warning = null, stream, retry, onRetry, offer = null, whoSays, shown, share, onShare, keys, platform, onDrag, onResize }: {
  captions: ShownCaption[];
  /** Short lines about the recording (what it misses, a language or Live Assist that failed), above the captions. */
  notes: string[];
  /** Why the share toggle failed: pinned above the lines with the share line, never clipped away with old captions. */
  warning?: string | null;
  /** Where the live stream stands (reconnecting, unavailable), under the newest words. */
  stream: string | null;
  retry: boolean;
  onRetry: () => void;
  /** Refused for the plan: the plan that has live captions, said in place of the stream's line, with See plans. */
  offer?: CaptionPlanOffer | null;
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
  const newest = captions.length ? captions[captions.length - 1].key : "";
  return (
    <CompactFrame name={t("Captions")} className="el-fcap" shown={shown} share={share} onShare={onShare} keys={keys} platform={platform}
      onDrag={onDrag} onResize={onResize} urdu={urdu} wake={newest} dragsAt={["S", "M"]}>
      {(size, { unconfirmed }) => (
        <CaptionLines size={size} captions={captions} notes={notes} stream={stream} retry={retry} onRetry={onRetry} offer={offer} whoSays={whoSays} shown={shown}
          warn={unconfirmed && share || warning ? (
            <div className="el-fcap__warn" data-testid="compact-share-warning">
              {unconfirmed && share && <ShareLine view={share} className="el-fcap__share" hideChange />}
              {warning && <p className="el-fcap__note el-fcap__note--warn" role="alert" dir="auto">{warning}</p>}
            </div>
          ) : null} />
      )}
    </CompactFrame>
  );
}

/** The lines at a size: S and M the newest, L (and a dragged size) all of them with their time, following the live end
 *  unless the person scrolled back. */
function CaptionLines({ size, captions, notes, stream, retry, onRetry, offer = null, whoSays, shown, warn }: {
  size: FloatSize | null;
  captions: ShownCaption[];
  notes: string[];
  stream: string | null;
  retry: boolean;
  onRetry: () => void;
  /** Refused for the plan: the plan that has live captions, said in place of the stream's line, with See plans. */
  offer?: CaptionPlanOffer | null;
  whoSays: (channel: number) => string;
  shown: boolean;
  /** Meant to be private but not confirmed, or the toggle failed: kept in sight above the lines, which give it a row. */
  warn: ReactNode;
}) {
  const { t } = useT();
  const history = size === "L" || size === null;
  const bodyRef = useRef<HTMLDivElement>(null);
  const stackRef = useRef<HTMLDivElement>(null);
  const [following, setFollowing] = useState(true);
  // S and M keep the newest rows at the bottom: a line whose start is above the top edge is cut (its wrapped tail alone,
  // a "Monday?" with no speaker), so it shows nothing; the newest line always shows.
  const [cut, setCut] = useState(0);
  useLayoutEffect(() => {
    const body = bodyRef.current;
    if (body && (following || !history)) body.scrollTop = body.scrollHeight;
    const stack = stackRef.current;
    if (history || !stack) {
      setCut(0);
      return;
    }
    const top = stack.getBoundingClientRect().top;
    const lines = [...stack.querySelectorAll<HTMLElement>(".el-fcap__line")];
    // Cut: more than half of one row above the edge (an Urdu line's box may start a little above it, its letters whole).
    const isCut = (line: HTMLElement) => {
      const box = line.getBoundingClientRect();
      const row = parseFloat(getComputedStyle(line).lineHeight) || box.height;
      return top - box.top > row / 2;
    };
    const shown = lines.findIndex((line) => !isCut(line));
    setCut(Math.max(0, Math.min(shown === -1 ? lines.length : shown, lines.length - 1)));
  }, [captions, stream, following, history, size]);
  const onScroll = () => {
    const body = bodyRef.current;
    if (body && history) setFollowing(body.scrollHeight - body.scrollTop - body.clientHeight <= 8);
  };
  const drawn = history ? captions : captions.slice(-NEWEST[size]);
  return (
    <div className="el-fcap__inner" data-warn={!!warn}>
      {warn}
      <div className="el-fcap__lines" ref={bodyRef} onScroll={onScroll} data-testid="compact-captions" aria-live="off">
        <div className="el-fcap__stack" ref={stackRef}>
          {notes.map((note) => <p key={note} className="el-fcap__note" dir="auto">{note}</p>)}
          {drawn.length === 0 && !stream && <p className="el-fcap__line el-fcap__line--waiting">{t("Listening…")}</p>}
          {drawn.map((c, i) => {
            const ur = ARABIC.test(c.text);
            return (
              <p key={c.key} className={`el-fcap__line${c.partial ? " el-fcap__line--partial" : ""}`} data-channel={c.channel === 2 ? "them" : "me"}
                data-cut={i < cut || undefined}
                lang={ur ? "ur" : undefined} dir={ur ? "rtl" : "auto"}>
                {history && <span className="el-fcap__time" dir="ltr">{c.at === undefined ? "" : timestamp(c.at)}</span>}
                <b className="el-fcap__who">{whoSays(c.channel)}</b>
                {/* In their own direction: an English line under an Urdu speaker's name keeps its "?" at its end. */}
                <span className="el-fcap__words" dir="auto">{c.text}</span>
              </p>
            );
          })}
          {stream && (
            <p className="el-fcap__note el-fcap__note--stream" data-testid="caption-stream" dir="auto">
              {offer ? planLine(t, offer) : t(stream)}
              {offer
                ? <button type="button" className="el-fcap__retry" data-hit={shown || undefined} onClick={() => seePlans(offer)}>{t("See plans")}</button>
                : retry && <button type="button" className="el-fcap__retry" data-hit={shown || undefined} onClick={onRetry}>{t("Try again")}</button>}
            </p>
          )}
        </div>
      </div>
      {history && !following && shown && (
        <button type="button" className="el-fcap__jump" data-hit onClick={() => setFollowing(true)}>{t("Jump to live")}</button>
      )}
    </div>
  );
}

/** Retry for a stream that dropped, as the full window's. */
export const retryCaptions = () => void api.retryCaptions().catch(() => undefined);

/** Live captions refused for the plan (API 2.0.0-ch), named by the plan that has them. */
export const planLine = (t: (text: string, values?: Record<string, string>) => string, offer: CaptionPlanOffer) =>
  t("Live captions are in the :plan plan.", { plan: offer.name });

/** See plans: the main window's upgrade sheet at the plan that has live captions. */
export const seePlans = (offer: CaptionPlanOffer) => void api.seePlans(offer.plan).catch(() => undefined);
