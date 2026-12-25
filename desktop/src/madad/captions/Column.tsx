// The lines of one side, or of everybody. A new word draws its own line again and nothing else; a new line draws itself
// and the one before it, which gets small. Where everything stands is stayPut.ts.
import { memo, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState, type ReactNode } from "react";
import { CaptionLine, type PaintedLine } from "../CaptionLine";
import { langProps } from "../bidi";
import { useLine, useLineIds, useLineStore } from "../store/hooks";
import { columnOf, type ListName, type StoredLine } from "../store/lineStore";
import { paintLine, type LineView } from "../store/paintLine";
import { word } from "../words";
import { Face, clockTime, nameOf } from "./people";
import { stayPut, type Look, type StayPut } from "./stayPut";

/** What is the same for every line of the box. */
export interface BoxView extends Omit<LineView, "old" | "pointed"> {
  myName?: string;
}
/** Tells people who listen to the screen what was said, once it will not change any more. */
export type Tell = (line: PaintedLine) => void;

const isFinished = ({ record }: StoredLine) => record.state !== "moving" && record.translation?.state !== "moving";

/** A line as it is painted now, and the handlers that go with it. */
export function usePainted(id: string, view: BoxView, old: boolean, tell: Tell) {
  const line = useLine(id);
  const [pointed, setPointed] = useState(false);
  const painted = line && paintLine(line, { ...view, old, pointed });
  const finished = line !== undefined && isFinished(line);
  // Only a line that was seen moving is told: whoever opens the window late does not hear the whole call again.
  const wasMoving = useRef(!finished);
  useEffect(() => {
    if (!painted || painted.gone || !finished) return;
    const isCorrected = painted.note?.kind === "clear" && painted.note.value !== undefined;
    if (wasMoving.current || isCorrected) tell(painted);
    wasMoving.current = false;
  }, [painted, finished, tell]);
  return { line, painted, onPointerEnter: useCallback(() => setPointed(true), []), onPointerLeave: useCallback(() => setPointed(false), []) };
}

interface LineProps {
  id: string;
  isBig: boolean;
  view: BoxView;
  stay: StayPut;
  /** With the round picture, the name and the time: everybody stands in one column. */
  withFace: boolean;
  tell: Tell;
}

const Line = memo(function Line({ id, isBig, view, stay, withFace, tell }: LineProps) {
  const { line, painted, ...pointing } = usePainted(id, view, !isBig, tell);
  const el = useRef<HTMLDivElement>(null);
  useLayoutEffect(() => {
    if (painted) stay.drawn(id, el.current, isBig);
  }, [stay, id, painted, isBig]);
  useLayoutEffect(() => () => stay.drawn(id, null), [stay, id]);
  const { name, letter } = nameOf(line?.record, view.call, view.uiLang, view.myName);
  const who = useMemo(() => name && <span className="mdb-name"><bdi>{name}</bdi></span>, [name]);
  if (!line || !painted) return null;
  if (!withFace) return <CaptionLine ref={el} line={painted} {...pointing} />;
  // The round picture stands where the big words begin, also when they run the other way than the window.
  return (
    <div ref={el} className="mdb-row" dir={langProps(painted.big.lang).dir} data-side={columnOf(line.record)} data-gone={line.gone ? "" : undefined}>
      <Face letter={letter} />
      <CaptionLine line={painted} who={who} {...pointing} />
      <time className="mdb-time">{clockTime(line.record.start_ms, view)}</time>
    </div>
  );
});

interface ColumnProps {
  list: ListName;
  /** Whose lines these are, for people who listen to the screen. */
  label: string;
  view: BoxView;
  /** Changes when every line gets another size. */
  sizes: string;
  tell: Tell;
}

export const Column = memo(function Column({ list: name, label, view, sizes, tell }: ColumnProps) {
  const list = useLineStore().lists[name];
  const ids = useLineIds(name);
  const [{ start, big }, look] = useState<Look>({});
  const [stay] = useState(() => stayPut(list, look));
  const box = useRef<HTMLDivElement>(null);
  const page = useRef<HTMLDivElement>(null);
  const lines = list.window(start);

  useLayoutEffect(() => stay.attach(box.current!, page.current!), [stay]);
  useLayoutEffect(() => stay.holds(lines));
  useLayoutEffect(() => stay.resized(), [stay, sizes]);

  const newest = big ?? ids[ids.length - 1];
  const room = (px: number): ReactNode => <div className="mdb-room" style={{ blockSize: px }} />;
  return (
    <div className="mdb-column" data-list={name}>
      <div ref={box} className="mdb-box" role="region" aria-label={label} tabIndex={0} onScroll={stay.scrolled}>
        {room(lines.above)}
        <div className="mdb-page">
          <div ref={page} className={`mdw-lines${name === "me" ? " mdw-lines--me" : ""}`}>
            {lines.ids.map((id) => <Line key={id} id={id} isBig={id === newest} view={view} stay={stay} withFace={name === "all"} tell={tell} />)}
          </div>
        </div>
        {room(lines.below)}
      </div>
      {big && (
        <button type="button" className="mdb-newest" onClick={stay.toNow}>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M6 13l6 6 6-6" /></svg>
          {word("line.newest", view.uiLang)}
        </button>
      )}
    </div>
  );
});
