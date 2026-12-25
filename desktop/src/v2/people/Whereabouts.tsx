// Where the person is (decided 25 December): empty at first; a suggestion stands there as a question and counts only
// after one press; it can be changed and taken away. The time there runs along.
import { useEffect, useReducer } from "react";
import { Button, Icon, Icons, Menu } from "../components";
import { usePlace } from "./context";
import type { Where } from "./data";
import { placeName } from "./places";
import { clockThere } from "./when";

/** Draws again when the next minute begins. */
function useMinute() {
  const [minute, next] = useReducer((n: number) => n + 1, 0);
  useEffect(() => {
    const timer = setTimeout(next, 60_000 - (Date.now() % 60_000));
    return () => clearTimeout(timer);
  }, [minute]);
}

export interface WhereActions {
  /** The press that makes a place count; null takes the place, or the question, away. */
  setWhere: (where: Where | null) => void;
  openWhere: () => void;
}

export function Whereabouts({ name, where, guess, setWhere, openWhere }: WhereActions & { name: string; where?: Where; guess?: Where }) {
  const { words, now } = usePlace();
  const { w } = words;
  useMinute();
  if (where) {
    const time = clockThere(where.tz, words, now());
    return (
      <div className="el-people-where">
        <Icon icon={Icons.WebIcon} />
        <Menu label={w("whereIs", { name })} align="start" button={{ size: "sm", variant: "quiet", iconEnd: Icons.ChevronDownIcon, text: placeName(where, words), "aria-label": `${w("whereIs", { name })} ${placeName(where, words)}` }}
          items={[{ label: w("change"), icon: Icons.RenameIcon, onPick: openWhere }, { label: w("takeAway"), icon: Icons.TrashIcon, danger: true, onPick: () => setWhere(null) }]} />
        {time && <span className="el-secondary">{w("timeThere", { time })}</span>}
      </div>
    );
  }
  const place = guess && placeName(guess, words);
  return (
    <div className="el-people-where">
      <Icon icon={Icons.WebIcon} />
      {place ? (
        <>
          <b>{w("isIt", { place })}</b>
          <Button size="sm" className="el-people-soft" aria-label={`${w("yes")}: ${place}`} onClick={() => setWhere(guess)}>{w("yes")}</Button>
          <Button size="sm" onClick={openWhere}>{w("otherPlace")}</Button>
          <Button size="sm" variant="quiet" aria-label={`${w("no")}: ${place}`} onClick={() => setWhere(null)}>{w("no")}</Button>
        </>
      ) : <Button size="sm" onClick={openWhere}>{w("whereIs", { name })}</Button>}
      <span className="el-caption">{w("whereWhy")}</span>
    </div>
  );
}
