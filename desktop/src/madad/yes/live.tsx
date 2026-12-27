// "Everybody said yes" in the real call window: the step and the sign as the core has them (useYes), and their presses back to it.
import { t } from "../../i18n";
import type { WindowLang } from "../words";
import { TheirYes } from "./TheirYes";
import type { YesNow } from "./useYes";
import { YesStep } from "./YesStep";

export interface LiveYesProps {
  lang: WindowLang;
  yes: YesNow;
  theirLanguage?: string | null;
}

/** The step, on the page before a call. `onNotYet`: the window steps aside, and the question waits. */
export function LiveYesStep({ lang, yes, theirLanguage, onNotYet }: LiveYesProps & { onNotYet: () => void }) {
  if (!yes.step) return null;
  const { why } = yes.step;
  return <YesStep lang={lang} step={{ ...yes.step, why: why && t(why) }} theirLanguage={theirLanguage} onNotYet={onNotYet}
    onYes={(question) => yes.press({ yes: question })} onNo={() => yes.press("no")} onAskAgain={() => yes.press("again")} />;
}

/** The sign beside the privacy sign, while the recording runs that the yes began. */
export function LiveTheirYes({ lang, yes, theirLanguage }: LiveYesProps) {
  if (!yes.given) return null;
  return <TheirYes lang={lang} kind={yes.given.kind} pressed={new Date(yes.given.pressedAt)} theirLanguage={theirLanguage} onNo={() => yes.press("no")} />;
}
