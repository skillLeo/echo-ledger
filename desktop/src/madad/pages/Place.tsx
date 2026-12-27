// Where something was said or written: "Call · Tue 1 Dec 2026 · minute 14:32". Where the window knows a way there, the place itself is
// the way, one press from the question whether it is right: before a call to the person's page, after it to the recording.
import { createContext, useContext } from "react";
import { word, type WindowLang, type WordKey } from "../words";
import { Words } from "./Words";

export interface Way {
  /** What the press does, for who cannot see where it leads. */
  says: WordKey;
  go: () => void;
}

const Ways = createContext<Way | null>(null);
/** Around a page. Null: nothing can be opened from it. */
export const WayThere = Ways.Provider;

/** `still`: our user has answered, and what stands there now is their own word. */
export function Place({ lang, from, still = false }: { lang: WindowLang; from: string; still?: boolean }) {
  const way = useContext(Ways);
  if (!way || !from || still) return <span className="mdp-quiet"><Words lang={lang}>{from}</Words></span>;
  return <button type="button" className="mdp-place" onClick={way.go}><span className="mdf-only-heard">{word(way.says, lang)}:</span> <Words lang={lang}>{from}</Words></button>;
}
