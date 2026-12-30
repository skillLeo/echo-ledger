// The free trial's button and its line (the Library, the profile card and Plan & usage, main window only). Kept out of
// entitlements.ts, which the in-call windows read too, so only the main window may open a server page
// (permissions/windows.toml).
import { api } from "./ipc";
import { refreshEntitlements } from "./entitlements";
import { t, tc } from "../i18n";

/** The free Pro trial's line (plan.trial from the server, since 2.2): the days left, or that it ends today. */
export function trialLine(trial: { days_left: number } | null | undefined): string | null {
  if (!trial || !Number.isFinite(trial.days_left)) return null;
  const days = Math.max(0, Math.floor(trial.days_left));
  return days === 0 ? t("Your free Pro trial ends today") : tc(":count day left in your free Pro trial|:count days left in your free Pro trial", days);
}

/**
 * Opens the console's trial page on this account's own server, in the browser (the person signs in there if needed and
 * passes its check); the plan is read again when the window comes back to the front.
 */
export function startTrialInBrowser(): Promise<void> {
  return api.openServerPage("app/trial").then(() => {
    window.addEventListener("focus", () => void refreshEntitlements(), { once: true });
  });
}
