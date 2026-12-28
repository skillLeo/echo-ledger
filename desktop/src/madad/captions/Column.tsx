// The lines of one side, or of everybody. A new word draws its own line again and nothing else; a new line draws itself
// and the one before it, which gets small. Where everything stands is stayPut.ts.
import { Component, Fragment, memo, useCallback, useLayoutEffect, useMemo, useRef, useState, type ReactNode, type RefObject } from "react";
import { AskAgain } from "../again";
import { CaptionLine } from "../CaptionLine";
import { langProps } from "../bidi";
import { useLine, useLineIds, useLineStore } from "../store/hooks";
import { columnOf, type ListName } from "../store/lineStore";
import { paintLine, type LineView } from "../store/paintLine";
import { faces } from "../styles";
import { word } from "../words";
import { CaptionIcon } from "./icons";
import { betweenIn, MissingRow, missingUnder, SimplerRow } from "./MissingSound";
import { Face, clockTime, nameOf } from "./people";
import { stayPut, type Look, type StayPut } from "./stayPut";

/** What is the same for every line of the box. */
export interface BoxView extends Omit<LineView, "old" | "pointed"> {
  myName?: string;
}

/** A line as it is painted now, and the handlers that go with it. */
export function usePainted(id: string, view: BoxView, old: boolean) {
  const store = useLineStore();
  const line = useLine(id);
  const [pointed, setPointed] = useState(false);
  const painted = line && paintLine(line, { ...view, old, pointed });
  return { line, painted, onPointerEnter: useCallback(() => setPointed(true), []), onPointerLeave: useCallback(() => setPointed(false), []), onSeen: useCallback(() => store.seen(id), [store, id]) };
}

/** Says when React is about to change the page because of `what`. Only a class is told before, and that is the last moment
 *  at which the box still stands where the reader left it. */
class Before extends Component<{ what: unknown; run: () => void }> {
  getSnapshotBeforeUpdate() {
    this.props.run();
    return null;
  }
  // React wants the two together.
  componentDidUpdate() {}
  render() {
    return null;
  }
}

interface LineProps {
  id: string;
  isBig: boolean;
  view: BoxView;
  stay: StayPut;
  /** With the round picture, the name and the time: everybody stands in one column. */
  withFace: boolean;
  /** So many places without sound stand under it. They count with its height. */
  missing: number;
}

const Line = memo(function Line({ id, isBig, view, stay, withFace, missing }: LineProps) {
  const { line, painted, ...pointing } = usePainted(id, view, !isBig);
  const el = useRef<HTMLDivElement>(null);
  useLayoutEffect(() => {
    if (painted) stay.drawn(id, el.current, isBig);
  }, [stay, id, painted, isBig, missing]);
  useLayoutEffect(() => () => stay.drawn(id, null), [stay, id]);
  const { name, letter } = nameOf(line?.record, view.call, view.uiLang, view.myName);
  const who = useMemo(() => name && <span className="mdb-name"><bdi>{name}</bdi></span>, [name]);
  const under = useMemo(() => line && painted && <AskAgain line={line} painted={painted} />, [line, painted]);
  if (!line || !painted) return null;
  const before = <Before what={painted} run={stay.before} />;
  if (!withFace) return <>{before}<CaptionLine ref={el} line={painted} under={under} {...pointing} /></>;
  // The round picture stands where the big words begin, also when they run the other way than the window.
  return (
    <div ref={el} className="mdb-row" dir={langProps(painted.big.lang).dir} data-side={columnOf(line.record)} data-gone={line.gone ? "" : undefined}>
      <Face letter={letter} />
      <CaptionLine line={painted} who={who} under={under} {...pointing} />
      <time className="mdb-time">{clockTime(line.record.start_ms, view)}</time>
      {before}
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
  /** The line to begin at. */
  opensAt: RefObject<string | undefined>;
}

export const Column = memo(function Column({ list: name, label, view, sizes, opensAt }: ColumnProps) {
  const store = useLineStore();
  const list = store.lists[name];
  const ids = useLineIds(name);
  const [{ start, big }, look] = useState<Look>({});
  const [stay] = useState(() => stayPut(list, look));
  const box = useRef<HTMLDivElement>(null);
  const page = useRef<HTMLDivElement>(null);
  const lines = list.window(start);

  useLayoutEffect(() => stay.attach(box.current!, page.current!, faces), [stay]);
  useLayoutEffect(() => stay.holds(lines));
  useLayoutEffect(() => stay.resized(), [stay, sizes]);
  useLayoutEffect(() => {
    const id = opensAt.current;
    if (id === undefined || !list.ids().includes(id)) return;
    stay.opens(id);
    // They go on reading with the keys.
    box.current!.focus({ preventScroll: true });
  }, [stay, list, opensAt]);

  const newest = big ?? ids[ids.length - 1];
  const missing = missingUnder(betweenIn(view.call, name, view.rows), ids, lines.ids, store);
  const missingRows = (id: string) => missing.get(id)?.map((at) => ("isSimpler" in at
    ? <SimplerRow key="simpler" uiLang={view.uiLang} />
    : <MissingRow key={at.start_ms} at={at} uiLang={view.uiLang} local={view.localDigits} />));
  const room = (px: number): ReactNode => <div className="mdb-room" style={{ blockSize: px }} />;
  return (
    <div className="mdb-column" data-list={name}>
      <Before what={lines} run={stay.before} />
      <div ref={box} className="mdb-box" role="region" aria-label={label} tabIndex={0} onScroll={stay.scrolled}>
        {room(lines.above)}
        <div className="mdb-page">
          <div ref={page} className={`mdw-lines${name === "me" ? " mdw-lines--me" : ""}`}>
            {missingRows("")}
            {lines.ids.map((id) => (
              <Fragment key={id}>
                <Line id={id} isBig={id === newest} view={view} stay={stay} withFace={name === "all"} missing={missing.get(id)?.length ?? 0} />
                {missingRows(id)}
              </Fragment>
            ))}
          </div>
        </div>
        {room(lines.below)}
      </div>
      {big && (
        <button type="button" className="mdb-newest" onClick={stay.toNow}>
          <CaptionIcon name="newest" />
          {word("line.newest", view.uiLang)}
        </button>
      )}
    </div>
  );
});
