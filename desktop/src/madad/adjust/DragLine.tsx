// The line between the two sides. It stands on the border inside the caption box, which gives it its place and its height. Drag it, or
// move it with the arrow keys; a double click, or Enter, gives half and half. While it is dragged the sides follow, once for each
// painted picture; it is kept when it is let go, so one drag is one write.
import { useEffect, useRef, useState, type KeyboardEvent, type PointerEvent } from "react";
import { holdSign } from "../../lib/pull";
import { SPLIT, splitWithin } from "./choices";

interface DragLineProps {
  label: string;
  /** Your side's share, 0 to 1. Your side is where reading starts. */
  split: number;
  onMove: (split: number) => void;
  onLetGo: (split: number) => void;
}

/** What the two sides share: the middle of the window. */
const shared = (line: HTMLElement) => (line.closest("main") ?? line.parentElement ?? line).getBoundingClientRect();
const isRtl = (line: HTMLElement) => getComputedStyle(line).direction === "rtl";

export function DragLine({ label, split, onMove, onLetGo }: DragLineProps) {
  const [dragging, setDragging] = useState(false);
  // The same, known at once: the release and the lost pointer come one after the other, and only the first one counts.
  const going = useRef(false);
  const last = useRef(split);
  const moved = useRef(false);
  const frame = useRef(0);
  useEffect(() => () => cancelAnimationFrame(frame.current), []);
  const shareAt = (line: HTMLElement, x: number) => {
    const box = shared(line);
    if (box.width === 0) return last.current;
    return splitWithin((isRtl(line) ? box.right - x : x - box.left) / box.width, box.width);
  };
  const to = (share: number) => {
    last.current = share;
    onMove(share);
  };
  const down = (e: PointerEvent<HTMLDivElement>) => {
    if (e.button !== 0) return;
    holdSign("col", { press: e.nativeEvent, take: e.currentTarget });
    last.current = split;
    moved.current = false;
    going.current = true;
    setDragging(true);
  };
  const move = (e: PointerEvent<HTMLDivElement>) => {
    if (!dragging) return;
    moved.current = true;
    const [line, x] = [e.currentTarget, e.clientX];
    cancelAnimationFrame(frame.current);
    frame.current = requestAnimationFrame(() => to(shareAt(line, x)));
  };
  const up = (e: PointerEvent<HTMLDivElement>) => {
    if (!going.current) return;
    going.current = false;
    cancelAnimationFrame(frame.current);
    setDragging(false);
    // A press that did not move the line changes nothing.
    if (!moved.current) return;
    if (e.type === "pointerup") to(shareAt(e.currentTarget, e.clientX));
    onLetGo(last.current);
  };
  const keep = (line: HTMLElement, share: number) => {
    to(splitWithin(share, shared(line).width));
    onLetGo(last.current);
  };
  const key = (e: KeyboardEvent<HTMLDivElement>) => {
    const step = isRtl(e.currentTarget) ? -SPLIT.step : SPLIT.step;
    const next: Record<string, number> = { ArrowRight: split + step, ArrowLeft: split - step, Home: SPLIT.min, End: SPLIT.max, Enter: 0.5 };
    if (!(e.key in next)) return;
    e.preventDefault();
    keep(e.currentTarget, next[e.key]);
  };
  return (
    <div className="mda-line" role="separator" data-ptr="col" aria-orientation="vertical" aria-label={label} aria-valuemin={SPLIT.min * 100} aria-valuemax={SPLIT.max * 100} aria-valuenow={Math.round(split * 100)}
      tabIndex={0} data-dragging={dragging || undefined} onPointerDown={down} onPointerMove={move} onPointerUp={up} onPointerCancel={up} onLostPointerCapture={up} onDoubleClick={(e) => keep(e.currentTarget, 0.5)} onKeyDown={key}>
      <span className="mda-grip" aria-hidden="true" />
    </div>
  );
}
