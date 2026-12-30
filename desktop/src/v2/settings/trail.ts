// The way back inside Settings beside the panel: the groups opened one after the other, for the title row's ← → (⌘[ ⌘],
// Alt+← →). null is the list of the groups. Going to another setting or page of the same group (Help in About & help) is
// no step of its own: a sub-page has its own way back to its group.
import { useEffect, useState } from "react";
import { usePageHistory } from "../shell/NavRail";
import { groupOf } from "./groups";
import { sectionTarget } from "./pages/route";

type Stop = string | null;
type Trail = { at: Stop; back: Stop[]; forward: Stop[] };

const groupAt = (stop: Stop) => (stop === null ? null : groupOf(sectionTarget(stop, true)?.page ?? stop)?.title ?? stop);

/** `section` is what Settings shows (null: the list); `go` opens a stop. Returns `up`, the way to the list. */
export function useSettingsTrail(on: boolean, section: Stop, go: (to: Stop) => void): { up: () => void } {
  const [trail, setTrail] = useState<Trail>({ at: section, back: [], forward: [] });
  const arrive = (to: Stop) => setTrail((was) => (groupAt(was.at) === groupAt(to)
    ? { ...was, at: to }
    : { at: to, back: [...was.back, was.at], forward: [] }));
  useEffect(() => arrive(section), [section]); // eslint-disable-line react-hooks/exhaustive-deps
  const walk = (way: "back" | "forward") => {
    const left = trail[way].slice(0, -1), to = trail[way][trail[way].length - 1];
    if (to === undefined) return;
    // Where we are is said first, so opening it is not taken for a new step.
    setTrail(way === "back" ? { at: to, back: left, forward: [...trail.forward, trail.at] } : { at: to, back: [...trail.back, trail.at], forward: left });
    go(to);
  };
  usePageHistory(on ? { back: trail.back.length ? () => walk("back") : null, forward: trail.forward.length ? () => walk("forward") : null } : null);
  return { up: () => (trail.back[trail.back.length - 1] === null ? walk("back") : go(null)) };
}
