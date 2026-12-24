// The free trial's button (the Library's line and the profile card, main window only). Kept out of entitlements.ts,
// which the in-call windows read too, so only the main window may open a server page (permissions/windows.toml).
import { api } from "./ipc";
import { refreshEntitlements } from "./entitlements";

/**
 * Opens the console's trial page on this account's own server, in the browser (the person signs in there if needed and
 * passes its check); the plan is read again when the window comes back to the front.
 */
export function startTrialInBrowser(): Promise<void> {
  return api.openServerPage("app/trial").then(() => {
    window.addEventListener("focus", () => void refreshEntitlements(), { once: true });
  });
}
