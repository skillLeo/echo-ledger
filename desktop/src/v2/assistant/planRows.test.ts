// Call Assistant's rows on the Change plan sheet (V23-22, CA-A10): every count from the entitlements; a row the server
// says nothing about is left out.
import { describe, expect, it } from "vitest";
import { makeEntitlements } from "../../test/fixtures";
import { assistantPlanRows } from "./planRows";

const CA = { tiers: ["light", "standard"], features: ["screen_help"], trial: null };

describe("Call Assistant on your plan", () => {
  it("Get ready and Go deeper say the plan's own counts; Screen help, Best model and Project folder say Included or not", () => {
    const e = makeEntitlements({
      limits: { ...makeEntitlements().limits, get_ready: { limit: 30, used: 4 }, go_deeper: { limit: null, used: 12 } },
      call_assistant: CA,
    });
    expect(assistantPlanRows(e).map((r) => [r.id, r.value])).toEqual([
      ["get_ready", "4 of 30 used"], ["go_deeper", "No limit"],
      ["screen_help", "Included"], ["best", "Not included"], ["project_folder", "Not included"],
    ]);
  });

  it("the plan being looked at adds its own count, only when its card has one", () => {
    const base = makeEntitlements();
    const e = makeEntitlements({ limits: { ...base.limits, get_ready: { limit: 3, used: 0 }, go_deeper: { limit: 10, used: 1 } } });
    const pro = { ...base.plans[0], limits: { ...base.plans[0].limits, get_ready: 60 } };
    const rows = assistantPlanRows(e, pro);
    expect(rows.find((r) => r.id === "get_ready")?.sub).toBe("On Pro: 60 a month");
    expect(rows.find((r) => r.id === "go_deeper")?.sub).toBeNull();
  });

  it("another plan looked at: Screen help, Best model and Project folder say that plan's, from its card, or are left out", () => {
    const base = makeEntitlements();
    const e = makeEntitlements({ call_assistant: CA });
    const current = { ...base.plans[0], key: e.plan?.key ?? "free" };
    // The plan in use: its own.
    expect(assistantPlanRows(e, current).map((r) => [r.id, r.value])).toEqual([["screen_help", "Included"], ["best", "Not included"], ["project_folder", "Not included"]]);
    // Another plan whose card says nothing: none of the plan in use's are shown for it.
    const other = { ...base.plans[0], key: "business" };
    expect(assistantPlanRows(e, other)).toEqual([]);
    // Another plan whose card carries them: its own.
    const carried = { ...other, call_assistant: { tiers: ["light", "standard", "best"], features: ["screen_help", "project_folder"] } };
    expect(assistantPlanRows(e, carried).map((r) => [r.id, r.value])).toEqual([["screen_help", "Included"], ["best", "Included"], ["project_folder", "Included"]]);
  });

  it("each row says whose it is: the counts are the plan in use's; another plan's Screen help, Best model and Project folder are named as that plan's", () => {
    const base = makeEntitlements();
    const e = makeEntitlements({
      plan: { key: "business", name: "Business", badge: null, color: null, expires_at: null, trial_minutes_left: null },
      limits: { ...base.limits, get_ready: { limit: 100, used: 4 } },
      call_assistant: { tiers: ["light", "standard", "best"], features: ["screen_help", "project_folder"], trial: null },
    });
    const pro = { ...base.plans[0], key: "pro", name: "Pro", limits: { ...base.plans[0].limits, get_ready: 30 }, call_assistant: { tiers: ["light", "standard"], features: ["screen_help"] } };
    // A Business account looking at Pro reads Pro's Best model as Pro's, never as its own plan's.
    expect(assistantPlanRows(e, pro).map((r) => [r.id, r.value, r.plan])).toEqual([
      ["get_ready", "4 of 100 used", null],
      ["screen_help", "Included", "Pro"], ["best", "Not included", "Pro"], ["project_folder", "Not included", "Pro"],
    ]);
    // Its own plan looked at (or none): every row is the plan in use's.
    const business = { ...pro, key: "business", name: "Business", call_assistant: undefined };
    expect(assistantPlanRows(e, business).map((r) => r.plan)).toEqual([null, null, null, null]);
    expect(assistantPlanRows(e).map((r) => r.plan)).toEqual([null, null, null, null]);
  });

  it("a count of 0 is not in that plan (the contract's limit 0), and says so: never \"0 of 0 used\" or \"0 a month\"", () => {
    const base = makeEntitlements();
    // Free (Go deeper 0, its upgrade line) looking at Pro.
    const free = makeEntitlements({ limits: { ...base.limits, get_ready: { limit: 3, used: 1 }, go_deeper: { limit: 0, used: 0 } } });
    const pro = { ...base.plans[0], key: "pro", name: "Pro", limits: { ...base.plans[0].limits, get_ready: 30, go_deeper: 30 } };
    expect(assistantPlanRows(free, pro).map((r) => [r.id, r.value, r.sub])).toEqual([
      ["get_ready", "1 of 3 used", "On Pro: 30 a month"], ["go_deeper", "Not in your plan", "On Pro: 30 a month"],
    ]);
    // Business looking at Free.
    const business = makeEntitlements({ limits: { ...base.limits, get_ready: { limit: 100, used: 4 }, go_deeper: { limit: 100, used: 12 } } });
    const freeCard = { ...base.plans[0], key: "free", name: "Free", limits: { ...base.plans[0].limits, get_ready: 3, go_deeper: 0 } };
    expect(assistantPlanRows(business, freeCard).map((r) => [r.id, r.value, r.sub])).toEqual([
      ["get_ready", "4 of 100 used", "On Free: 3 a month"], ["go_deeper", "12 of 100 used", "On Free: not included"],
    ]);
  });

  it("an older server: no rows at all, never a number of the app's own", () => {
    expect(assistantPlanRows(makeEntitlements())).toEqual([]);
    const half = makeEntitlements({ limits: { ...makeEntitlements().limits, get_ready: { limit: 5, used: null } } });
    expect(assistantPlanRows(half).map((r) => [r.id, r.value])).toEqual([["get_ready", "0 of 5 used"]]);
  });
});
