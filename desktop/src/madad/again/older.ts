// Whether every finished line can be heard again, not only those of the last minute: the relay of this call takes an older line
// out of this computer's own recording (madad/piece.rs). The core says so. It is a thing of this app, so it is no message of
// the call, and the web page, which only reads, never loads this file.
import { useEffect, useState } from "react";
import { api, listenTo } from "../../lib/ipc";

export function useHearsOlder(): boolean {
  const [can, setCan] = useState(false);
  useEffect(() => {
    let told = false;
    const listens = listenTo("madad:older", (now) => {
      told = true;
      setCan(now);
    });
    // News that came meanwhile is newer than this answer.
    void listens.then(() => api.madadHearsOlder()).then((now) => { if (!told) setCan(now); }, () => {});
    return () => {
      told = true;
      void listens.then((stop) => stop(), () => {});
    };
  }, []);
  return can;
}
