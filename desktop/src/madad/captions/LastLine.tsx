// Only the last line: one sentence, big, in a box that never scrolls (CaptionBox.tsx). A line that has no room gets smaller
// letters, and then only its end is seen (fitLine.ts). Once it has settled, a click on it or the Up key opens all of it in
// the normal view.
import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState, useSyncExternalStore, type ReactNode, type RefObject } from "react";
import { flushSync } from "react-dom";
import { AskAgain } from "../again";
import { CaptionLine, type PaintedLine } from "../CaptionLine";
import { langProps } from "../bidi";
import { useLineIds, useLineStore } from "../store/hooks";
import { saysWas } from "../store/paintLine";
import { faces } from "../styles";
import { word } from "../words";
import { usePainted, type BoxView } from "./Column";
import { fitted, shorter, WHOLE, type Fit } from "./fitLine";
import { MissingRow, missingIn, SimplerRow, simplerIn } from "./MissingSound";
import { Face, nameOf } from "./people";
import { stayPut, type StayPut } from "./stayPut";

/** Lines that are looked at for the first words of their big row. */
const LATEST = 3;

/** So long a place without sound is seen when they are heard again already: the core tells of it when it is over. */
const MISSING_MS = 10_000;

/** The line that is seen, as it was drawn last. */
interface Drawn {
  line: PaintedLine;
  fit: Fit;
  draw: (fit: Fit) => void;
}

/** The big words begin at a share of this height. It is written down, so they stay when the box gets lower or higher under
 *  them: a card comes, or the call ends. */
const takeHeight = (box: HTMLElement) => void (box.clientHeight && box.style.setProperty("--mdb-high", `${box.clientHeight}px`));

export interface LastLineProps {
  view: BoxView;
  /** Changes when the line gets another size. */
  sizes: string;
  /** Opens the normal view at this line. */
  onOpen?: (id: string) => void;
}

/** Only the last line that has something to read: while the translation of a new one is not there yet, the one before it
 *  stays. */
export function LastLine({ view, sizes, onOpen }: LastLineProps) {
  const ids = useLineIds("all").slice(-LATEST);
  const [readable, setReadable] = useState<readonly string[]>([]);
  const shown = [...ids].reverse().find((id) => readable.includes(id)) ?? ids[ids.length - 1];
  const now = useRef<readonly string[]>([]);
  const drawn = useRef<Drawn>(null);
  const box = useRef<HTMLDivElement>(null);
  const page = useRef<HTMLDivElement>(null);
  const [stay] = useState(() =>
    stayPut({ ids: () => now.current, setHeight: () => {}, forgetHeights: () => {} }, () => {}, {
      shorten(el, over) {
        const { line, fit, draw } = drawn.current!;
        const next = shorter(el, line, fit, over, box.current!.scrollTop);
        if (next) flushSync(() => draw(next.fit));
        return next?.up;
      },
      whole() {
        takeHeight(box.current!);
        if (!drawn.current || drawn.current.fit === WHOLE) return false;
        flushSync(() => drawn.current!.draw(WHOLE));
        return true;
      },
    }),
  );
  useLayoutEffect(() => stay.attach(box.current!, page.current!, faces), [stay]);
  useLayoutEffect(() => {
    takeHeight(box.current!);
    now.current = shown ? [shown] : [];
    stay.holds({ start: 0, ids: now.current, above: 0, below: 0 });
  }, [stay, shown]);
  useLayoutEffect(() => stay.resized(), [stay, sizes]);
  const hasWords = useCallback((id: string) => setReadable((before) => [...before.slice(1 - LATEST), id]), []);
  const places = missingIn(view.call?.missing, "them");
  const missing = useNow(view, places[places.length - 1]);
  // Words that nobody heard are more than who translates the others.
  const simpler = useNow(view, simplerIn(view.call, "all", view.rows)) && !missing;
  const whole = onOpen && { tabIndex: 0, "aria-keyshortcuts": "ArrowUp" };
  return (
    <div className="mdb-column" data-list="all">
      <div ref={box} className="mdb-box mdb-box--last" role="region" aria-label={word("bar.3", view.uiLang)} {...whole} onScroll={stay.scrolled}>
        <div className="mdb-page">
          <div ref={page} className="mdb-last">
            {ids.map((id) => <LatestLine key={id} id={id} isShown={id === shown} {...{ view, stay, drawn, hasWords, onOpen }} />)}
          </div>
        </div>
      </div>
      <EarlierChange view={view} shown={shown} />
      {missing && <MissingRow at={missing} uiLang={view.uiLang} local={view.localDigits} />}
      {simpler && <SimplerRow uiLang={view.uiLang} />}
    </div>
  );
}

/** The last place without the other side's sound, or the one where a simpler translator goes on: until they are heard again, and for a while
 *  after it was told. */
function useNow<T extends { start_ms: number }>(view: BoxView, last: T | undefined) {
  const store = useLineStore();
  const ids = useLineIds("them");
  const heard = store.line(ids[ids.length - 1] ?? "")?.record.start_ms ?? -1;
  const isKnown = view.call !== undefined;
  const now = `${store.callId()} ${last?.start_ms ?? ""}`;
  /** What was known when the window opened is no news. */
  const known = useRef<string>(undefined);
  const [news, setNews] = useState<string>();
  useLayoutEffect(() => {
    if (!isKnown) return;
    const before = known.current;
    known.current = now;
    if (before === undefined || before === now) return;
    setNews(now);
    const timer = setTimeout(() => setNews(undefined), MISSING_MS);
    return () => clearTimeout(timer);
  }, [isKnown, now]);
  return last && (news === now || last.start_ms >= heard) ? last : undefined;
}

interface LatestLineProps extends Pick<LastLineProps, "view" | "onOpen"> {
  id: string;
  isShown: boolean;
  stay: StayPut;
  drawn: RefObject<Drawn | null>;
  hasWords: (id: string) => void;
}

function LatestLine({ id, isShown, view, stay, drawn, hasWords, onOpen }: LatestLineProps) {
  const { line, painted, ...pointing } = usePainted(id, view, false);
  const isReadable = painted !== undefined && !painted.gone && painted.big.segments.length > 0;
  useEffect(() => {
    if (isReadable) hasWords(id);
  }, [id, isReadable, hasWords]);
  const { name, letter } = nameOf(line?.record, view.call, view.uiLang, view.myName);
  const dir = painted && langProps(painted.big.lang).dir;
  const who = useMemo(() => <div className="mdb-who" dir={dir}><Face letter={letter} />{name && <bdi>{name}</bdi>}</div>, [name, letter, dir]);
  const isSettled = line !== undefined && !line.gone && line.record.state !== "moving";
  const open = useMemo(() => (isSettled && onOpen ? () => onOpen(id) : undefined), [isSettled, onOpen, id]);
  const under = useMemo(() => line && painted && <AskAgain line={line} painted={painted} />, [line, painted]);
  return isShown && painted ? <BigLine id={id} line={painted} {...{ who, under, stay, drawn, open }} {...pointing} /> : null;
}

/** A better translation came for a line that is not seen here any more. It stands under the last line until our user has seen it. While
 *  the last line has one itself, that one comes first: both together leave too little room for the words. A line that shows no translation
 *  here says nothing of it, so it never keeps the place. */
function EarlierChange({ view, shown }: { view: BoxView; shown?: string }) {
  const store = useLineStore();
  const newest = () => {
    const ids = store.unseen().filter((id) => saysWas(store.line(id)!, { rows: view.rows, old: id !== shown }));
    return shown && ids.includes(shown) ? "" : (ids[ids.length - 1] ?? "");
  };
  const id = useSyncExternalStore(store.subscribeLines, newest);
  return id ? <EarlierLine key={id} id={id} view={view} /> : null;
}

function EarlierLine({ id, view }: { id: string; view: BoxView }) {
  const { line, painted, onSeen } = usePainted(id, view, true);
  const { name } = nameOf(line?.record, view.call, view.uiLang, view.myName);
  const who = useMemo(() => name && <span className="mdb-name"><bdi>{name}</bdi></span>, [name]);
  return painted?.was ? <div className="mdb-earlier"><CaptionLine line={painted} who={who} onSeen={onSeen} /></div> : null;
}

interface BigLineProps extends Pick<LatestLineProps, "id" | "stay" | "drawn"> {
  line: PaintedLine;
  who: ReactNode;
  under: ReactNode;
  open?: () => void;
  onPointerEnter: () => void;
  onPointerLeave: () => void;
  onSeen: () => void;
}

/** The line that is seen, as much of it as has room. The next line is a new one of these, and has its full size again. */
function BigLine({ id, line, stay, drawn, open, ...more }: BigLineProps) {
  const [fit, draw] = useState(WHOLE);
  const el = useRef<HTMLDivElement>(null);
  const seen = useMemo(() => fitted(line, fit), [line, fit]);
  useLayoutEffect(() => {
    drawn.current = { line, fit, draw };
    stay.drawn(id, el.current, true);
  }, [stay, drawn, id, line, fit]);
  useLayoutEffect(() => () => {
    drawn.current = null;
    stay.drawn(id, null);
  }, [stay, drawn, id]);
  useEffect(() => {
    if (!open) return;
    const onKey = (event: KeyboardEvent) => {
      const isHere = event.target === document.body || (event.target instanceof Node && el.current!.closest(".mdb-box")!.contains(event.target));
      if (event.key !== "ArrowUp" || !isHere || event.defaultPrevented) return;
      event.preventDefault();
      open();
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [open]);
  return <CaptionLine ref={el} line={seen} onOpen={open} {...more} />;
}
