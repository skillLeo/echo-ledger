// How the core has "Everybody said yes" now (`call_yes`, `call:yes`), and the presses back to it. Nothing is decided here: while
// the core has not answered nothing is drawn of it, and never a yes.
import { useCallback, useEffect, useState } from "react";
import { api, listenTo, type CallYes, type CallYesPress } from "../../lib/ipc";

const NOTHING: CallYes = { step: null, given: null };

export interface YesNow extends CallYes {
  press: (press: CallYesPress) => void;
}

export function useYes(): YesNow {
  const [now, setNow] = useState(NOTHING);
  useEffect(() => {
    let here = true;
    // The core tells every change; the first answer may come after one, and is then the older of the two.
    let told = false;
    const listening = listenTo("call:yes", (next) => { told = true; if (here) setNow(next); });
    void listening.then(() => api.callYes()).then((first) => { if (here && !told && first) setNow(first); }).catch(() => undefined);
    return () => { here = false; void listening.then((stop) => stop()).catch(() => undefined); };
  }, []);
  const press = useCallback((what: CallYesPress) => void api.callYes(what).catch(() => undefined), []);
  return { ...now, press };
}
