// The call window's own theme. Normally it is the app's; a person who wants it dark beside a light app (or the other way
// round) chooses that here, for this window only.
import { useEffect } from "react";
import { applyTheme, getThemeChoice } from "../../lib/theme";
import type { CallChoices } from "./choices";

const asApp = () => void applyTheme(getThemeChoice());

export function useCallTheme(choice: CallChoices["theme"]): void {
  useEffect(() => {
    if (choice === "app") return;
    const own = () => void applyTheme(choice);
    own();
    // The app follows its own choice and the system's (watchSystemTheme). Heard after it, this window keeps its own.
    const system = typeof window.matchMedia === "function" ? window.matchMedia("(prefers-color-scheme: light)") : null;
    window.addEventListener("storage", own);
    system?.addEventListener("change", own);
    return () => {
      window.removeEventListener("storage", own);
      system?.removeEventListener("change", own);
      asApp();
    };
  }, [choice]);
}
