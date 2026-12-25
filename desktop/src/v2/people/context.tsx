// The language of People & projects: Arabic is one of the design's languages and not (yet) one of the app's menus, so
// these screens carry their own language and words. Everything here reads it from this one place.
import { createContext, useContext, type ReactNode } from "react";
import { PeopleError, whyOf } from "./data";
import { wordsOf, type PeopleLang, type Words } from "./words";

export interface Place {
  words: Words;
  now: () => Date;
}

const PlaceContext = createContext<Place>({ words: wordsOf("en"), now: () => new Date() });

export function PeoplePlace({ lang, now = () => new Date(), children }: { lang: PeopleLang; now?: () => Date; children: ReactNode }) {
  return <PlaceContext.Provider value={{ words: wordsOf(lang), now }}>{children}</PlaceContext.Provider>;
}

export const usePlace = (): Place => useContext(PlaceContext);
/** Why something was not saved, in one short sentence. */
export function failedWords(e: unknown, { w }: Words): string {
  const why = whyOf(e);
  return (e instanceof PeopleError && e.said) || (why === "offline" ? w("offlineNotSaved") : why === "failed" ? w("notSaved") : w(`why.${why}`));
}
export const useWords = (): Words => useContext(PlaceContext).words;
