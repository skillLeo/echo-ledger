// Where the person is (decided 25 December): empty at first; a suggestion stands there as a question and counts only
// after one press; it can be changed and taken away. The time there runs along, unless the country has several clocks:
// then the city is asked for, and no clock is guessed.
import { useEffect, useReducer } from "react";
import { Button, Icon, Icons, Menu } from "../components";
import { usePlace } from "./context";
import type { Person } from "./data";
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
  setWhere: (place: string | null) => void;
  openWhere: () => void;
}

export function Whereabouts({ name, person, setWhere, openWhere }: WhereActions & { name: string; person: Person }) {
  const { words, now } = usePlace();
  const { w } = words;
  useMinute();
  const { where, where_guess: guess, places, row } = person;
  if (!places) return null;
  if (where) {
    const time = where.tz && clockThere(where.tz, words, now());
    return (
      <div className="el-people-where">
        <Icon icon={Icons.WebIcon} />
        <Menu label={w("whereIs", { name })} align="start" button={{ size: "sm", variant: "quiet", iconEnd: Icons.ChevronDownIcon, text: where.name, "aria-label": `${w("whereIs", { name })} ${where.name}` }}
          items={[{ label: w("change"), icon: Icons.RenameIcon, onPick: openWhere }, { label: w("takeAway"), icon: Icons.TrashIcon, danger: true, onPick: () => setWhere(null) }]} />
        {time ? <span className="el-secondary">{w("timeThere", { time })}</span> : !where.tz && <Button size="sm" onClick={openWhere}>{w("whichCity")}</Button>}
      </div>
    );
  }
  // A project and a team are in no one place, so nobody is asked for it.
  if (!guess && (row.label === "project" || row.label === "team")) return null;
  return (
    <div className="el-people-where">
      <Icon icon={Icons.WebIcon} />
      {guess ? (
        <>
          <b>{w("isIt", { place: guess.name })}</b>
          {/* The answers stay together: in a narrow window they go to the next line as one. */}
          <span className="el-people-where__answers">
            <Button size="sm" className="el-people-soft" aria-label={`${w("yes")}: ${guess.name}`} onClick={() => setWhere(guess.id)}>{w("yes")}</Button>
            <Button size="sm" onClick={openWhere}>{w("otherPlace")}</Button>
            <Button size="sm" variant="quiet" aria-label={`${w("no")}: ${guess.name}`} onClick={() => setWhere(null)}>{w("no")}</Button>
          </span>
        </>
      ) : <Button size="sm" onClick={openWhere}>{w("whereIs", { name })}</Button>}
      <span className="el-caption">{w("whereWhy")}</span>
    </div>
  );
}
