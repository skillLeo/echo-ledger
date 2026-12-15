// Change plan (contract 2.0.0-ap, docs/API.md "Changing plan"): the plans above and below this one, and for a lower
// plan what changes before anything is asked, in the web's words. Nothing is deleted by a lower plan: over its storage,
// new recordings wait on the device. The one Change plan sheet opens from Settings › Storage and from Plan & usage.
import { useSyncExternalStore } from "react";
import type { Entitlements, PlanCancelAnswer, PlanChangeAnswer, PlanChangePreview } from "./ipc";
import { featureWords, planName } from "./entitlements";
import { count, fileSize, rowDateWithYear, sentenceDate } from "./format";
import { t, tc } from "../i18n";

// ---- Opening the sheet from anywhere --------------------------------------------------------------------------------

type ChangeRequest = { plan: string | null; seq: number } | null;
let sheet: ChangeRequest = null;
let seq = 0;
const listeners = new Set<() => void>();

/** Opens Change plan, on `plan` when one is named (a lower plan's card), else on the first plan in the list. */
export function openChangePlan(plan: string | null = null): void {
  sheet = { plan, seq: ++seq };
  listeners.forEach((l) => l());
}

export function closeChangePlan(): void {
  sheet = null;
  listeners.forEach((l) => l());
}

export function useChangePlan(): ChangeRequest {
  return useSyncExternalStore((l) => {
    listeners.add(l);
    return () => {
      listeners.delete(l);
    };
  }, () => sheet, () => sheet);
}

// ---- Words ----------------------------------------------------------------------------------------------------------

/** A line whose full stop (". " or Urdu "۔") never goes to a line of its own: a word joiner holds it to the word
 * before (a space before it goes). */
export function keepStop(line: string): string {
  return line.replace(/\s*([.۔])$/u, "\u2060$1");
}

/** A plan's name by its key, from the plans on offer (or the change waiting, or made from its key). */
function nameOf(e: Entitlements | null | undefined, key: string): string {
  const offered = e?.plans.find((p) => p.key === key);
  if (offered) return planName(offered);
  if (e?.plan?.next?.key === key && e.plan.next.name) return e.plan.next.name;
  return planName({ key, name: "" });
}

/** "Your plan moves to Pro on 1 February 2027.": the change approved to start when this plan ends; none without one
 * (or without its day). */
export function nextLine(e: Entitlements | null | undefined): string | null {
  const next = e?.plan?.next;
  if (!next?.starts_at) return null;
  return t("Your plan moves to :plan on :date.", { plan: next.name || nameOf(e, next.key), date: sentenceDate(next.starts_at) });
}

/** The same change said where nothing more can be asked, with how to choose another plan on this app's Plan & usage
 * page (the phone's words; the web's own page is Plan & billing); without its day, the same words without it; without a
 * plan to name, `fallback` (the server's sentence). */
export function waitingLine(plan: string, startsAt: string | null, fallback: string | null = null): string | null {
  if (!plan) return fallback;
  if (!startsAt) return t("Your plan moves to :plan. To choose another plan, cancel that change on Plan & usage first.", { plan });
  return t("Your plan moves to :plan on :date. To choose another plan, cancel that change on Plan & usage first.", { plan, date: sentenceDate(startsAt) });
}

/** The ask button: "Move to Free" when there is nothing to pay, else "Request Pro" (the web's words). */
export function askLabel(preview: PlanChangePreview | null, plan: string): string {
  return preview?.payment === false ? t("Move to :plan", { plan }) : t("Request :plan", { plan });
}

/** Only the workspace's owner or an admin may change its plan (`403 not_allowed`, `allowed: false`). */
export function notAllowedLine(): string {
  return t("Only the owner or an admin can change this workspace's plan.");
}

/** Why a change waiting to start was not cancelled, in the window's words. */
export function cancelRefusalLine(answer: Exclude<PlanCancelAnswer, { result: "cancelled" }>): string {
  switch (answer.result) {
    case "not_allowed": return notAllowedLine();
    case "none_waiting": return t("No plan change is waiting.");
    case "started": return t("This change has started already.");
  }
}

/** A refusal to ask, in the window's words (the server's are English). */
export function refusalLine(answer: Exclude<PlanChangeAnswer, { result: "made" }>, e: Entitlements | null | undefined): string {
  switch (answer.result) {
    case "not_allowed": return notAllowedLine();
    case "waiting": return waitingLine(answer.plan ? nameOf(e, answer.plan) : "", answer.starts_at, answer.message) ?? answer.message;
    case "needs_confirm": return t("Tick the box to say you have read what happens to older recordings.");
  }
}

export type ChangeRow = {
  id: "storage" | "starts" | "minutes" | "devices" | "seats" | "keep" | "features";
  title: string;
  value: string | null;
  sub: string | null;
  tone: "warning" | null;
};

/**
 * What moving to the preview's plan changes, as rows: for a lower plan, when it starts and the person's storage,
 * minutes, devices and people against the new plan (what happens where they are over; nothing is deleted), how long
 * recordings are kept (the server's sentence as it is) and the features that go. Storage over the new plan comes
 * first. A higher plan says only a shorter keeping.
 */
export function changeRows(preview: PlanChangePreview, e: Entitlements | null | undefined): ChangeRow[] {
  const rows: ChangeRow[] = [];
  const lower = preview.change === "lower";
  const name = preview.plan ? planName(preview.plan) : "";
  const current = preview.current?.name || (e?.plan ? planName(e.plan) : "");
  const storage = preview.storage;
  const storageRow: ChangeRow | null = lower && storage && storage.total_bytes !== null
    ? {
      id: "storage", title: t("Storage"), value: t(":used of :limit", { used: fileSize(storage.used_bytes), limit: fileSize(storage.total_bytes) }),
      sub: storage.over ? t("Nothing is deleted. New recordings wait on your devices until you free up space or get more storage.") : null,
      tone: storage.over ? "warning" : null,
    }
    : null;
  if (storageRow?.tone) rows.push(storageRow);
  if (lower) {
    rows.push({
      id: "starts", title: t("Starts"),
      value: preview.starts_at ? rowDateWithYear(preview.starts_at) : preview.payment === false ? t("Now") : t("Once approved"),
      sub: preview.starts_at && current ? t("Until then you keep :plan.", { plan: current }) : null, tone: null,
    });
  }
  if (storageRow && !storageRow.tone) rows.push(storageRow);
  if (lower) {
    const minutes = preview.monthly_minutes;
    // A plan with no minutes of its own (Free: your own key) says so among the features it does not have.
    if (minutes && minutes.limit !== null && minutes.limit > 0) {
      rows.push({
        id: "minutes", title: t("Transcription minutes"), value: tc(":used of :limit min", minutes.limit, { used: count(minutes.used), limit: count(minutes.limit) }),
        sub: minutes.over ? t("Transcription pauses until the 1st of next month.") : null, tone: minutes.over ? "warning" : null,
      });
    }
    const devices = preview.devices;
    if (devices && devices.limit !== null) {
      rows.push({
        id: "devices", title: t("Devices"), value: tc(":used of :limit", devices.limit, { used: count(devices.used), limit: count(devices.limit) }),
        sub: devices.over ? t("Your devices stay signed in. A new one can sign in once you remove one.") : null, tone: devices.over ? "warning" : null,
      });
    }
    const seats = preview.seats;
    if (seats && seats.limit !== null && (seats.used > 1 || seats.limit > 1)) {
      rows.push({
        id: "seats", title: t("Team members"), value: tc(":used of :limit", seats.limit, { used: count(seats.used), limit: count(seats.limit) }),
        sub: seats.over ? t("Everyone stays. Nobody new can join.") : null, tone: seats.over ? "warning" : null,
      });
    }
  }
  const keep = preview.retention_days;
  if (keep?.shorter && keep.new !== null) {
    rows.push({ id: "keep", title: t("Keep recordings for"), value: tc(":days days", keep.new, { days: count(keep.new) }), sub: keep.message?.trim() || null, tone: "warning" });
  }
  // The features that go, and storage add-ons when the plan takes none (those running keep running until they end).
  const lost = lower ? preview.features_lost.map((f) => featureWords(e, f).name) : [];
  if (lower && storage?.addons_lost) lost.push(t("Storage add-ons (yours run until they end)"));
  if (lost.length > 0) rows.push({ id: "features", title: t(":plan does not have", { plan: name }), value: null, sub: lost.join(t(", ")), tone: null });
  return rows;
}
