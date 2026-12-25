// What stands over the button "Languages": the two languages of this call. A press changes one at once, while the call goes on.
import { Pick } from "../adjust/Pick";
import type { LanguagesOfCall } from "../live/languages";
import { word, type WindowLang, type WordKey } from "../words";
import { languageName } from "./SideHead";
import { ToolPage } from "./ToolPage";

export function LanguagesPopUp({ lang, them, languages, onClose }: { lang: WindowLang; them: string; languages: LanguagesOfCall; /** Given where it covers the page. */ onClose: (() => void) | null }) {
  const w = (key: WordKey, fill?: Record<string, string>) => word(key, lang, fill);
  const { now, isChanging, ended, pick } = languages;
  if (!now) return null;
  const name = them || w("before.they");
  const options = (own: string | null) => [...now.choices, ...(own !== null && !now.choices.includes(own) ? [own] : [])].map((code) => ({ value: code, label: languageName(code, lang) }));
  const row = (side: "me" | "them", label: string) => (
    <div className="mdt-row">
      <span aria-hidden="true"><bdi>{label}</bdi></span>
      <Pick label={label} value={now[side]} options={options(now[side])} onPick={(language) => pick(side, language)} />
    </div>
  );
  return (
    <ToolPage lang={lang} heading={w("L.langT")} onClose={onClose}>
      {row("me", w("before.youSpeak"))}
      {row("them", w("before.theySpeak", { name }))}
      {now.them === null && <p className="mdt-quiet">{w("langs.unsaid", { name })}</p>}
      <p className={ended === "failed" ? "mdt-why" : "mdt-quiet"} role="status">{w(isChanging ? "langs.changing" : ended === "failed" ? "langs.failed" : ended === "changed" ? "langs.changed" : "langs.about")}</p>
    </ToolPage>
  );
}
