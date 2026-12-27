// Where something was said or written: "Call · Tue 1 Dec 2026 · minute 14:32". Where the window knows whose page it is on, the place is one
// press from the question whether it is right: that page has the same question, and plays the minute or opens the page of the paper. It
// never opens a recording itself: on the page after a call there is also what was said in other calls and written in papers.
import { createContext, useContext } from "react";
import { api } from "../../lib/ipc";
import { word, type WindowLang } from "../words";
import { Words } from "./Words";

const Whose = createContext<string | null>(null);
/** Around a page: the person or project it is about. Null: nobody is picked, so nothing leads anywhere. */
export const PlacesOf = Whose.Provider;

/** `still`: our user has answered, and what stands there now is their own word. */
export function Place({ lang, from, still = false }: { lang: WindowLang; from: string; still?: boolean }) {
  const file = useContext(Whose);
  if (!file || !from || still) return <span className="mdp-quiet"><Words lang={lang}>{from}</Words></span>;
  // Refused only while the app is locked, and then this page is covered as well.
  return <button type="button" className="mdp-place" onClick={() => void api.madadOpenFile(file).catch(() => undefined)}><span className="mdf-only-heard">{word("L.openFile", lang)}:</span> <Words lang={lang}>{from}</Words></button>;
}
