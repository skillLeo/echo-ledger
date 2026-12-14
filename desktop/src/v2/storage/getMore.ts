// Get more storage (or Upgrade). With the storage's `get_more_url` (STO-D, contract 2.0.0-an) the website's page opens
// in the browser: the packs when the plan takes add-ons, else the plans (the core opens it only on the signed-in
// server). Without one (an older server), or when the core refuses it, the plans as Settings › Plan opens them: a
// request already on its way opens at its status; otherwise the sheet opens on the next plan up.
import { api, type Entitlements, type StorageSpace } from "../../lib/ipc";
import { openRequest, openUpgradeSheet, plansAbove } from "../../lib/entitlements";

/** Change plan (Settings › Storage) and Upgrade without a page of the website: the plans, as Settings › Plan opens them. */
export function openUpgrade(e: Entitlements | null | undefined): void {
  if (openRequest(e)) openUpgradeSheet(null, { step: "status" });
  else openUpgradeSheet(null, { plan: plansAbove(e)[0]?.key ?? null });
}

export function openGetMore(e: Entitlements | null | undefined, space?: Pick<StorageSpace, "get_more_url"> | null): void {
  const url = space?.get_more_url?.trim();
  if (!url) {
    openUpgrade(e);
    return;
  }
  void api.storageGetMoreOpen(url).catch(() => openUpgrade(e));
}
