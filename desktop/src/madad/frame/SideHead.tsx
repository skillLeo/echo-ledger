// The head of one side: who it is, the language they speak, and bars while they speak. It stands above the lines and never changes its
// height: the ring and the bars only appear, they take no room.
import { word, type WindowLang } from "../words";
import { Bars } from "./Bars";
import { menuProps } from "./menuText";

export interface SideHeadProps {
  lang: WindowLang;
  side: "me" | "them";
  name: string;
  /** The language this side speaks. Not known yet: left out. */
  speaks?: string;
  talking: boolean;
}

/** The first letter of a name, as a person writes it: a letter with its marks is one. */
export const initial = (name: string) => name.trim().match(/^\P{M}\p{M}*/u)?.[0].toLocaleUpperCase() ?? "";

/** The name of a language in the window's language. */
export function languageName(code: string, lang: WindowLang): string {
  try {
    return new Intl.DisplayNames([lang], { type: "language", fallback: "none" }).of(code.split("-")[0]) ?? code;
  } catch {
    return code;
  }
}

export function SideHead({ lang, side, name, speaks, talking }: SideHeadProps) {
  return (
    <header className="mdf-side-head" {...menuProps(lang)} data-side={side} data-talking={talking || undefined}>
      <span className="mdf-side-face" aria-hidden="true">{initial(name)}</span>
      <h2>{side === "me" ? word("L.you", lang) : <bdi>{name}</bdi>}</h2>
      {speaks && <span className="mdf-side-speaks">{word(side === "me" ? "head.youSpeak" : "head.theySpeak", lang, { language: languageName(speaks, lang) })}</span>}
      <Bars side={side} on={talking} />
    </header>
  );
}
