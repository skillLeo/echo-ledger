// The window's own words (menus, buttons): Arabic and Urdu both in IBM Plex Sans Arabic, as in the design pictures. Only
// caption lines are drawn in Nastaliq, so this is the one place where Urdu does not take langProps' face.
import { langProps } from "../bidi";
import type { WindowLang } from "../words";

export function menuProps(lang: WindowLang) {
  const own = langProps(lang);
  return { ...own, "data-face": own.dir === "rtl" ? ("ar" as const) : own["data-face"] };
}
