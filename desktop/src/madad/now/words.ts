// The words of "What now?", from their own file beside the call window's (tokens/words/now.json). The assistant's name stands in one place
// for the whole app, so it is filled in here and nobody has to give it.
import file from "../../../../tokens/words/now.json";
import { word, type WindowLang } from "../words";

export type NowKey = keyof typeof file.words;
const HOLE = /\{(\w+)\}/g;

export function say(key: NowKey, lang: WindowLang, fill: Record<string, string> = {}): string {
  const places: Record<string, string> = { assistant: word("brand.assistant", lang), ...fill };
  return file.words[key][lang].replace(HOLE, (_, name: string) => {
    if (import.meta.env.DEV && !(name in places)) throw new Error(`"What now?" ${key} needs: ${name}`);
    return places[name] ?? "";
  });
}
