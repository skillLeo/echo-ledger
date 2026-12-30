import { useLayoutEffect } from "react";
import "../styles/classicForms.css";

/**
 * Says on the page's root that the new design is on. The few windows that are still classic's (`.sheet`: Share, moving or
 * deleting a project, the question window) and the sign-in forms stand on the page itself, outside the new design's root;
 * by this mark they wear its clothes (styles/classicForms.css). Without it they look as in classic.
 */
export function useDesignMark(on: boolean): void {
  useLayoutEffect(() => {
    if (!on) return;
    const root = document.documentElement;
    root.dataset.design = "v2";
    return () => {
      delete root.dataset.design;
    };
  }, [on]);
}
