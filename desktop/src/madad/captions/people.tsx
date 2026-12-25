// Who said a line, and when, as the caption box writes it.
import type { CallState, LineRecord } from "../store/events";
import { langProps, localDigits } from "../bidi";
import { word, type WindowLang } from "../words";

/** The first letter of a name, as a person writes it: a letter with its marks is one. */
const letterOf = (name: string) => name.trim().match(/^\P{M}\p{M}*/u)?.[0].toLocaleUpperCase();

/** The name to write above a line and the letter in its round picture. When one microphone hears everybody nobody knows
 *  who it was, so there is no name. */
export function nameOf(line: LineRecord | undefined, call: CallState | undefined, lang: WindowLang, myName?: string): { name?: string; letter?: string } {
  if (!line) return {};
  const { side, speaker } = line;
  if (side === "both") return { letter: speaker?.replace(/^s/, "") };
  const name = call?.sides[side]?.name;
  return side === "me" ? { name: word("L.you", lang), letter: letterOf(myName || name || word("L.you", lang)) } : { name, letter: name && letterOf(name) };
}

/** Without a letter: the outline of a person. */
export const Face = ({ letter }: { letter?: string }) => (
  <span className="mdb-face" aria-hidden="true">
    {letter ?? <svg viewBox="0 0 24 24"><path d="M12 11.500a3.500 3.500 0 1 0 0-7 3.500 3.500 0 0 0 0 7ZM5 19.500c.6-3.200 3.400-5 7-5s6.400 1.800 7 5" /></svg>}
  </span>
);

/** 4:16, and 1:04:16 after the first hour: how far into the recording, in the digits of the captions. */
export function clockTime(ms: number, { uiLang, localDigits: local }: { uiLang: WindowLang; localDigits?: boolean }): string {
  const s = Math.floor(ms / 1000);
  const two = (n: number) => String(n).padStart(2, "0");
  const [h, m] = [Math.floor(s / 3600), Math.floor(s / 60) % 60];
  const time = h ? `${h}:${two(m)}:${two(s % 60)}` : `${m}:${two(s % 60)}`;
  return local ? localDigits(time, langProps(uiLang)["data-face"]) : time;
}
