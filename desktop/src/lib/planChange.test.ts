// Lower plans as well as higher ones (contract 2.0.0-ap): which plans each group lists, the words of the preview before
// asking for a lower plan, and the line for a change waiting to start. An older server (no `change`) keeps today's
// ranking and lists no lower plans.
import { afterEach, describe, expect, it, vi } from "vitest";
import { featureWords, monthlyPrice, planDescription, plansAbove, plansBelow } from "./entitlements";
import { askLabel, changeRows, keepStop, nextLine, refusalLine } from "./planChange";
import type { Entitlements, OfferedPlan, PlanChangePreview } from "./ipc";
import { makeEntitlements } from "../test/fixtures";
import { resetLanguageForTests, setLanguage } from "../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../test/tauri")).eventModule);

const FEB = "2027-02-01T12:00:00+05:00";
/** Without the isolates that keep a name or a date whole in a right-to-left line. */
const plain = (line: string | null | undefined) => (line ?? "").replace(/[\u2066-\u2069]/g, "");

function plan(key: string, name: string, change: OfferedPlan["change"], price_pkr: number | null = null): OfferedPlan {
  return { key, name, badge: null, color: null, price: null, price_pkr, description: null, features: [], limits: {}, change };
}

/** Business, with Free and Pro below it and Enterprise (a made-up plan) above. */
function onBusiness(overrides: Partial<Entitlements> = {}): Entitlements {
  return makeEntitlements({
    plan: { key: "business", name: "Business", badge: null, color: null, expires_at: FEB, trial_minutes_left: null },
    plans: [plan("free", "Free", "lower", 0), plan("pro", "Pro", "lower", 2999), plan("business", "Business", "current", 12499), plan("enterprise", "Enterprise", "higher", 24999)],
    ...overrides,
  });
}

/** A preview of Pro from Business as docs/API.md's sample says it. */
function lowerPreview(overrides: Partial<PlanChangePreview> = {}): PlanChangePreview {
  return {
    plan: plan("pro", "Pro", "lower", 2999), change: "lower",
    current: { key: "business", name: "Business", expires_at: FEB },
    allowed: true, payment: true, needs_confirm: true, starts_at: FEB, waiting: null,
    storage: { used_bytes: 32212254720, total_bytes: 21474836480, over: true, over_bytes: 10737418240 },
    monthly_minutes: { used: 820, limit: 600, over: true },
    devices: { used: 3, limit: 5, over: false },
    seats: { used: 4, limit: 1, over: true },
    retention_days: { now: 365, new: 30, shorter: true, scope: "all", recordings: 12, bytes: 1503238553, warn_days: 3, trash_days: 7,
      message: "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 12 recordings, 1.4 GB." },
    features_lost: ["team", "premium_engines"],
    ...overrides,
  };
}

describe("the plans each group lists", () => {
  it("takes the server's change: higher above, lower below, nearest first", () => {
    const e = onBusiness();
    expect(plansAbove(e).map((p) => p.key)).toEqual(["enterprise"]);
    expect(plansBelow(e).map((p) => p.key)).toEqual(["pro", "free"]);
  });

  it("an older server (no change) keeps today's ranking and has no lower plans", () => {
    const e = makeEntitlements();
    expect(plansAbove(e).map((p) => p.key)).toEqual(["pro", "business"]);
    expect(plansBelow(e)).toEqual([]);
    expect(plansBelow(null)).toEqual([]);
  });

  it("a plan the server marks current is in neither group", () => {
    const e = onBusiness();
    expect([...plansAbove(e), ...plansBelow(e)].some((p) => p.key === "business")).toBe(false);
  });
});

describe("a change waiting to start", () => {
  afterEach(() => resetLanguageForTests());

  it("says the plan and the day", () => {
    const e = onBusiness({ plan: { key: "business", name: "Business", badge: null, color: null, expires_at: FEB, trial_minutes_left: null, next: { key: "pro", name: "Pro", starts_at: FEB, until: null } } });
    expect(nextLine(e)).toBe("Your plan moves to Pro on 1 February 2027.");
    expect(nextLine(onBusiness())).toBeNull();
    expect(nextLine(null)).toBeNull();
  });

  it("in Urdu", async () => {
    await setLanguage("ur", { root: false });
    const e = onBusiness({ plan: { key: "business", name: "Business", badge: null, color: null, expires_at: FEB, trial_minutes_left: null, next: { key: "pro", name: "Pro", starts_at: FEB, until: null } } });
    expect(plain(nextLine(e))).toMatch(/^آپ کا پلان .+ کو Pro ہو جائے گا۔$/);
  });
});

describe("what a lower plan changes", () => {
  afterEach(() => resetLanguageForTests());

  it("puts storage over the limit first, then when it starts, then the rest", () => {
    const rows = changeRows(lowerPreview(), onBusiness());
    expect(rows.map((r) => r.id)).toEqual(["storage", "starts", "minutes", "devices", "seats", "keep", "features"]);
    expect(rows[0]).toMatchObject({ title: "Storage", tone: "warning",
      sub: "Nothing is deleted. New recordings wait on your devices until you free up space or get more storage." });
    expect(rows[0].value).toMatch(/^30 GB of 20 GB$/);
    expect(rows[1]).toMatchObject({ title: "Starts", value: "1 Feb 2027", sub: "Until then you keep Business." });
    expect(rows[2]).toMatchObject({ title: "Transcription minutes", value: "820 of 600 min", sub: "Transcription pauses until the 1st of next month.", tone: "warning" });
    expect(rows[3]).toMatchObject({ title: "Devices", value: "3 of 5", sub: null, tone: null });
    expect(rows[4]).toMatchObject({ title: "Team members", value: "4 of 1", sub: "Everyone stays. Nobody new can join.", tone: "warning" });
    expect(rows[5]).toMatchObject({ title: "Keep recordings for", value: "30 days", tone: "warning",
      sub: "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 12 recordings, 1.4 GB." });
    expect(rows[6]).toMatchObject({ title: "Pro does not have", sub: "Team workspace, Premium engines" });
  });

  it("storage under the limit comes after when it starts; Free starts now with nothing to pay", () => {
    const rows = changeRows(lowerPreview({
      plan: plan("free", "Free", "lower", 0), payment: false, starts_at: null, needs_confirm: false,
      storage: { used_bytes: 100, total_bytes: 1073741824, over: false, over_bytes: 0 },
      monthly_minutes: { used: 0, limit: 0, over: false }, seats: { used: 1, limit: 1, over: false },
      retention_days: { now: 30, new: 30, shorter: false, scope: "all", recordings: 0, bytes: 0, warn_days: 3, trash_days: 7, message: null },
      features_lost: [],
    }), onBusiness());
    expect(rows.map((r) => r.id)).toEqual(["starts", "storage", "devices"]);
    expect(rows[0]).toMatchObject({ value: "Now", sub: null });
    expect(rows[1]).toMatchObject({ tone: null, sub: null });
  });

  it("a plan without storage add-ons says so among what it does not have", () => {
    const base = lowerPreview();
    const rows = changeRows(lowerPreview({ storage: { ...base.storage!, addons_lost: true } }), onBusiness());
    expect(rows.find((r) => r.id === "features")?.sub).toBe("Team workspace, Premium engines, Storage add-ons (yours run until they end)");
    const only = changeRows(lowerPreview({ storage: { ...base.storage!, addons_lost: true }, features_lost: [] }), onBusiness());
    expect(only.find((r) => r.id === "features")).toMatchObject({ title: "Pro does not have", sub: "Storage add-ons (yours run until they end)" });
  });

  it("a higher plan says only a shorter keeping", () => {
    const rows = changeRows(lowerPreview({ change: "higher", plan: plan("enterprise", "Enterprise", "higher") }), onBusiness());
    expect(rows.map((r) => r.id)).toEqual(["keep"]);
  });

  it("the ask button: Move to Free with nothing to pay, else Request", () => {
    expect(askLabel(lowerPreview({ payment: false, plan: plan("free", "Free", "lower", 0) }), "Free")).toBe("Move to Free");
    expect(askLabel(lowerPreview(), "Pro")).toBe("Request Pro");
    expect(askLabel(null, "Pro")).toBe("Request Pro");
  });

  it("the refusals in the window's words", () => {
    expect(refusalLine({ result: "not_allowed", message: "x" }, onBusiness())).toBe("Only the owner or an admin can change this workspace's plan.");
    expect(refusalLine({ result: "waiting", plan: "pro", starts_at: FEB, message: "x" }, onBusiness()))
      .toBe("Your plan moves to Pro on 1 February 2027. To choose another plan, cancel that change on Plan & usage first.");
    // Without a day, the same words without it (the phone's); they name this app's page, never the web's Plan & billing.
    expect(refusalLine({ result: "waiting", plan: "pro", starts_at: null, message: "Server words" }, onBusiness()))
      .toBe("Your plan moves to Pro. To choose another plan, cancel that change on Plan & usage first.");
    // Without a plan to name, the server's own sentence.
    expect(refusalLine({ result: "waiting", plan: null, starts_at: null, message: "Server words" }, onBusiness())).toBe("Server words");
    expect(refusalLine({ result: "needs_confirm", message: "x", retention_days: null }, onBusiness())).toBe("Tick the box to say you have read what happens to older recordings.");
  });

  it("says it in Urdu, the server's sentence as it is", async () => {
    await setLanguage("ur", { root: false });
    const message = "30 دن سے پرانی ریکارڈنگز ردی میں چلی جائیں گی (ہم 3 دن پہلے بتا دیں گے)۔";
    const rows = changeRows(lowerPreview({ retention_days: { ...lowerPreview().retention_days!, message } }), onBusiness());
    expect(rows[0].title).toBe("اسٹوریج");
    expect(rows[0].sub).toBe("کچھ حذف نہیں ہوگا۔ نئی ریکارڈنگز آپ کی ڈیوائسز پر رہیں گی جب تک آپ جگہ خالی نہ کریں یا مزید اسٹوریج نہ لیں۔");
    expect(plain(rows.find((r) => r.id === "starts")?.sub)).toBe("تب تک آپ کا Business پلان رہے گا۔");
    const keep = rows.find((r) => r.id === "keep")!;
    expect([keep.title, plain(keep.value), keep.sub]).toEqual(["ریکارڈنگز کتنے دن رکھیں", "30 دن", message]);
    expect(rows.find((r) => r.id === "seats")?.sub).toBe("سب لوگ رہیں گے۔ کوئی نیا شامل نہیں ہو سکے گا۔");
    expect(plain(askLabel(lowerPreview({ payment: false }), "Free"))).toBe("Free پر جائیں");
    expect(refusalLine({ result: "not_allowed", message: "x" }, onBusiness())).toBe("اس ورک اسپیس کا پلان صرف مالک یا ایڈمن تبدیل کر سکتا ہے۔");
    // A change waiting names this app's page, پلان اور استعمال (Plan & usage), with or without its day.
    const waiting = plain(refusalLine({ result: "waiting", plan: "pro", starts_at: FEB, message: "x" }, onBusiness()));
    expect(waiting).toContain("کوئی اور پلان چننے کے لیے پہلے پلان اور استعمال میں وہ تبدیلی منسوخ کریں۔");
    expect(waiting).not.toContain("بلنگ");
    expect(plain(refusalLine({ result: "waiting", plan: "pro", starts_at: null, message: "x" }, onBusiness())))
      .toBe("آپ کا پلان Pro ہو جائے گا۔ کوئی اور پلان چننے کے لیے پہلے پلان اور استعمال میں وہ تبدیلی منسوخ کریں۔");
  });
});

describe("words the server sends in the person's language", () => {
  afterEach(() => resetLanguageForTests());

  it("shows a plan's description and a feature's words as the server sends them, in the person's language", async () => {
    const pro = { ...plan("pro", "Pro", "lower"), description: "ایک فرد کے لیے۔" };
    const e = makeEntitlements({ features: { ...makeEntitlements().features,
      views: { enabled: false, name: "ٹرانسکرپٹ کے انداز", description: "پڑھیں۔", cost: "paid", lowest_plan: "pro" } } });
    await setLanguage("ur", { root: false });
    expect(planDescription(pro)).toBe("ایک فرد کے لیے۔");
    expect(featureWords(e, "views")).toEqual({ name: "ٹرانسکرپٹ کے انداز", description: "پڑھیں۔" });
    expect(planDescription({ ...pro, description: "  " })).toBeNull();
  });

  it("never leaves a full stop alone on a line", () => {
    expect(keepStop("Nothing is deleted .")).toBe("Nothing is deleted\u2060.");
    expect(keepStop("کچھ حذف نہیں ہوگا۔")).toBe("کچھ حذف نہیں ہوگا\u2060۔");
    expect(keepStop("Pro\u2069.")).toBe("Pro\u2069\u2060.");
    expect(keepStop("No stop")).toBe("No stop");
    expect(keepStop("")).toBe("");
  });
});

describe("a plan's price a month", () => {
  afterEach(() => resetLanguageForTests());

  it("is the server's words in English, and Rs with its amount kept whole in Urdu", async () => {
    const pro = { ...plan("pro", "Pro", "lower", 2999), price_text: "Rs 2,999 a month" };
    expect(monthlyPrice(pro)).toBe("Rs 2,999 a month");
    await setLanguage("ur", { root: false });
    const line = monthlyPrice(pro)!;
    // "Rs 2,999" in one isolate, so right to left it still reads Rs 2,999 (not 2,999 Rs).
    expect(line).toMatch(/^\u2068Rs 2,999\u2069 ماہانہ$/);
    expect(monthlyPrice(plan("free", "Free", "lower", 0))).toBeNull();
  });
});
