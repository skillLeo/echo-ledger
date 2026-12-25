// The app's text size in the call window: the one kept on this computer, changed with the same keys as in the main window, and followed
// when it is changed there. Only while zoom is on (v21_zoom), as everywhere.
import { useEffect } from "react";
import { api } from "../../lib/ipc";
import { loadZoom, setZoom, watchZoomWheel, zoomBy, zoomKey, ZOOM_KEY } from "../../lib/zoom";

export function useCallZoom(): void {
  useEffect(() => {
    const mac = document.documentElement.dataset.platform === "macos";
    let stop: (() => void) | null = null;
    let alive = true;
    const start = () => {
      setZoom(loadZoom(), false);
      const key = (e: KeyboardEvent) => {
        const dir = zoomKey(e, mac);
        if (dir === null || e.defaultPrevented) return;
        e.preventDefault();
        zoomBy(dir);
      };
      // Another window changed it.
      const kept = (e: StorageEvent) => { if (e.key === ZOOM_KEY || e.key === null) setZoom(loadZoom(), false); };
      window.addEventListener("keydown", key);
      window.addEventListener("storage", kept);
      const stopWheel = mac ? () => undefined : watchZoomWheel();
      stop = () => {
        window.removeEventListener("keydown", key);
        window.removeEventListener("storage", kept);
        stopWheel();
      };
    };
    api.uiFlags().then((answer) => { if (alive && answer.ui_flags?.v21_zoom) start(); }, () => undefined);
    return () => {
      alive = false;
      stop?.();
    };
  }, []);
}
