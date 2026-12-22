// Call Assistant's rows on the Change plan sheet (V23-22, CA-A10, behind `ca_tiers`): Get ready, Go deeper, Screen
// help, Best model and Project folder, from the entitlements (V23-15: `limits.get_ready`, `limits.go_deeper`,
// `call_assistant`). The plan in use says its counts this month; the plan being looked at adds its own count when its
// card carries one. Each row says whose it is: Screen help, Best model and Project folder of another plan are named as
// that plan's (the sheet puts them under its name), never read as the plan in use's. A count of 0 is not in that plan
// (the contract's limit 0: Free's Go deeper) and says so. A row the server says nothing about is left out: no number is
// the app's own.
import { t } from "../../i18n";
import { planName } from "../../lib/entitlements";
import type { Entitlements, LimitEntitlement, OfferedPlan } from "../../lib/ipc";

export type AssistantPlanRow = {
  id: string; title: string; value: string; sub: string | null;
  /** The plan the row is about when it is the plan being looked at, not the plan in use ("Pro"); null: the plan in use's. */
  plan: string | null;
};

const COUNTED: readonly (readonly [string, string])[] = [
  ["get_ready", "Get ready"],
  ["go_deeper", "Go deeper"],
];

type Included = { tiers: string[]; features: string[] };
const INCLUDED: readonly (readonly [string, string, (ca: Included) => boolean])[] = [
  ["screen_help", "Screen help", (ca) => ca.features.includes("screen_help")],
  ["best", "Best model", (ca) => ca.tiers.includes("best")],
  ["project_folder", "Project folder", (ca) => ca.features.includes("project_folder")],
];

const count = (n: unknown): n is number => typeof n === "number" && Number.isFinite(n) && n >= 0;

/**
 * A counted row's value (pure): "3 of 30 used", "No limit" (the server's null limit), "Not in your plan" (its 0: Free's
 * Go deeper), none when it sent nothing usable.
 */
function counted(limit: LimitEntitlement | undefined): string | null {
  if (!limit) return null;
  if (limit.limit === null) return t("No limit");
  if (!count(limit.limit)) return null;
  if (limit.limit === 0) return t("Not in your plan");
  return t(":used of :limit used", { used: String(count(limit.used) ? limit.used : 0), limit: String(limit.limit) });
}

/**
 * The rows (pure): the plan in use's, with `chosen`'s own count under a counted row when its card has one. Screen
 * help, Best model and Project folder say the plan being looked at: the plan in use's own (`call_assistant`), or, for
 * another plan, its card's when the card carries them; left out when it doesn't (never the plan in use's for it).
 */
export function assistantPlanRows(e: Entitlements, chosen: OfferedPlan | null = null): AssistantPlanRow[] {
  const rows: AssistantPlanRow[] = [];
  for (const [id, title] of COUNTED) {
    const value = counted(e.limits?.[id]);
    if (value === null) continue;
    const other = chosen?.limits?.[id];
    const sub = !chosen || !count(other) ? null
      : other === 0 ? t("On :plan: not included", { plan: planName(chosen) }) : t("On :plan: :count a month", { plan: planName(chosen), count: String(other) });
    rows.push({ id, title: t(title), value, sub, plan: null });
  }
  const another = !!chosen && !!e.plan && chosen.key !== e.plan.key;
  const ca = another ? chosen?.call_assistant : e.call_assistant;
  const whose = another && chosen ? planName(chosen) || null : null;
  if (ca && Array.isArray(ca.features) && Array.isArray(ca.tiers)) {
    for (const [id, title, has] of INCLUDED) rows.push({ id, title: t(title), value: has(ca) ? t("Included") : t("Not included"), sub: null, plan: whose });
  }
  return rows;
}
