// Get more storage (or Upgrade): the plans, as Settings › Plan opens them. A request already on its way opens at its
// status; otherwise the sheet opens on the next plan up. Storage add-ons (STO-D) are bought there too once they exist.
import type { Entitlements } from "../../lib/ipc";
import { openRequest, openUpgradeSheet, plansAbove } from "../../lib/entitlements";

export function openGetMore(e: Entitlements | null | undefined): void {
  if (openRequest(e)) openUpgradeSheet(null, { step: "status" });
  else openUpgradeSheet(null, { plan: plansAbove(e)[0]?.key ?? null });
}
