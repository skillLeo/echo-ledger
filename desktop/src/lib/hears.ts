import { useEffect, useState } from "react";
import { api } from "./ipc";

/** Whether this app plays the sound of a proof ("Hear it" in the call window). The core knows, and it is asked once the call window is on.
 *  Until it has said so: no. */
export function useHears(on: boolean): boolean {
  const [hears, setHears] = useState(false);
  useEffect(() => { if (on) void api.madadHeadsets().then((all) => setHears(all !== null), () => undefined); }, [on]);
  return on && hears;
}
