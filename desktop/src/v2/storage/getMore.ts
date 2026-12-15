// Get more storage (or Upgrade). With the storage's `get_more_url` (STO-D, contract 2.0.0-an) the website's page opens
// in the browser: the packs when the plan takes add-ons, else the plans (the core opens it only on the signed-in
// server). Without one (an older server), or when the core refuses it, the plans as Settings › Plan opens them: a
// request already on its way opens at its status; otherwise the sheet opens on the next plan up. Storage's Change plan
// lists the plans above and below (since 2.0.0-ap).
import { api, type Entitlements, type StorageSpace } from "../../lib/ipc";
import { openRequest, openUpgradeSheet, plansAbove, plansBelow } from "../../lib/entitlements";
import { openChangePlan } from "../../lib/planChange";

/** Upgrade without a page of the website: the plans, as Settings › Plan opens them. */
export function openUpgrade(e: Entitlements | null | undefined): void {
  if (openRequest(e)) openUpgradeSheet(null, { step: "status" });
  else openUpgradeSheet(null, { plan: plansAbove(e)[0]?.key ?? null });
}

/** Settings › Storage › Change plan (the owner's "upgrade or downgrade"): the plans above and below this one; an older
 * server (no lower plans) opens the upgrade as before. */
export function openChangePlanFrom(e: Entitlements | null | undefined): void {
  if (!openRequest(e) && plansBelow(e).length > 0) openChangePlan(null);
  else openUpgrade(e);
}

export function openGetMore(e: Entitlements | null | undefined, space?: Pick<StorageSpace, "get_more_url"> | null): void {
  const url = space?.get_more_url?.trim();
  if (!url) {
    openUpgrade(e);
    return;
  }
  void api.storageGetMoreOpen(url).catch(() => openUpgrade(e));
}
