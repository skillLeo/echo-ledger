// The prep's Screen help switch (CA-C1): off by default, with its one line; on, screen help comes on as the call's
// Call Assistant starts (Settings `assistScreenHelp`, kept on this computer). Shown only while `ca_screen_help` is on.
import { useEffect, useState } from "react";
import { wordsIn, type Lang } from "../../../i18n";
import { Toggle } from "../../components";
import { readUiState } from "../../flags";
import { FLAG, SWITCH_LINE, screenHelp } from "./screenHelp";

export function ScreenHelpPrepSwitch({ lang }: { lang?: Lang }) {
  const { t } = wordsIn(lang);
  const [shown, setShown] = useState(false);
  const [on, setOn] = useState(false);
  useEffect(() => {
    let alive = true;
    readUiState().then((s) => {
      if (!alive || !s.flags[FLAG]) return;
      setShown(true);
      screenHelp.defaultOn().then((v) => alive && setOn(v), () => undefined);
    }, () => undefined);
    return () => {
      alive = false;
    };
  }, []);
  if (!shown) return null;
  return (
    <Toggle label={t("Screen help")} hint={t(SWITCH_LINE)} checked={on}
      onChange={(next) => {
        setOn(next);
        screenHelp.setDefaultOn(next).then(setOn, () => setOn(!next));
      }} />
  );
}
