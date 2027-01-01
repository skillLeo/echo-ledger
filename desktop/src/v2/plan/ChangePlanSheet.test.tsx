// Change plan (contract 2.0.0-ap): the higher plans, then the lower ones; a lower plan says what changes before anything
// is asked, a shorter keeping needs the box ticked, Free needs no payment, and the refusals say why. Reached from
// Settings › Storage › Change plan and from Plan & usage.
import { afterEach, beforeEach, describe, expect, it, onTestFinished, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { ChangePlanSheet } from "./ChangePlanSheet";
import { closeChangePlan, openChangePlan } from "../../lib/planChange";
import { closeUpgradeSheet, resetEntitlementsForTests, useUpgradeSheet } from "../../lib/entitlements";
import type { Entitlements, OfferedPlan, PlanChangePreview } from "../../lib/ipc";
import { makeEntitlements } from "../../test/fixtures";
import { callsOf, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import { openChangePlanFrom } from "../storage/getMore";
import { PlanPageV2 } from "../settings/pages/PlanV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const FEB = "2027-02-01T12:00:00+05:00";

function plan(key: string, name: string, change: OfferedPlan["change"], price_pkr: number | null = null): OfferedPlan {
  return { key, name, badge: null, color: null, price: null, price_pkr, description: null, features: [], limits: {}, change };
}

function onBusiness(overrides: Partial<Entitlements> = {}): Entitlements {
  return makeEntitlements({
    plan: { key: "business", name: "Business", badge: null, color: null, expires_at: FEB, trial_minutes_left: null },
    plans: [plan("free", "Free", "lower", 0), plan("pro", "Pro", "lower", 2999), plan("business", "Business", "current", 12499), plan("enterprise", "Enterprise", "higher", 24999)],
    ...overrides,
  });
}

function preview(key: string, overrides: Partial<PlanChangePreview> = {}): PlanChangePreview {
  const lower = key !== "enterprise";
  return {
    plan: plan(key, key === "free" ? "Free" : key === "pro" ? "Pro" : "Enterprise", lower ? "lower" : "higher"), change: lower ? "lower" : "higher",
    current: { key: "business", name: "Business", expires_at: FEB },
    allowed: true, payment: key !== "free", needs_confirm: lower, starts_at: lower ? FEB : null, waiting: null,
    storage: { used_bytes: 32212254720, total_bytes: lower ? 21474836480 : 214748364800, over: lower, over_bytes: lower ? 10737418240 : 0 },
    monthly_minutes: { used: 820, limit: 600, over: false },
    devices: { used: 3, limit: 5, over: false },
    seats: { used: 1, limit: 1, over: false },
    retention_days: lower
      ? { now: 365, new: 30, shorter: true, scope: "all", recordings: 5, bytes: 1017118720, warn_days: 3, trash_days: 7,
        message: "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 5 recordings, 970 MB." }
      : { now: 365, new: 365, shorter: false, scope: "all", recordings: 0, bytes: 0, warn_days: 3, trash_days: 7, message: null },
    features_lost: lower ? ["team"] : [],
    ...overrides,
  };
}

let upgradeSheet: ReturnType<typeof useUpgradeSheet> = null;
function SheetSpy() {
  upgradeSheet = useUpgradeSheet();
  return null;
}

function show(e: Entitlements, planKey: string | null = null) {
  respond("entitlements_get", e);
  act(() => resetEntitlementsForTests(e));
  render(<><ChangePlanSheet /><SheetSpy /></>);
  act(() => openChangePlan(planKey));
}

beforeEach(() => {
  resetTauriMock();
  respondWith("plan_change_preview", ({ plan }) => preview(String(plan)));
  respond("entitlements_get", null);
  respond("upgrade_request_latest", null);
});
afterEach(() => {
  cleanup();
  act(() => {
    closeChangePlan();
    closeUpgradeSheet();
    resetEntitlementsForTests();
  });
  resetLanguageForTests();
});

describe("Change plan", () => {
  it("lists the higher plans, then the lower ones nearest first", async () => {
    show(onBusiness());
    const dialog = await screen.findByRole("dialog", { name: "Change plan" });
    const higher = within(dialog).getByRole("radiogroup", { name: "Higher plans" });
    const lower = within(dialog).getByRole("radiogroup", { name: "Lower plans" });
    expect(within(higher).getAllByRole("radio").map((r) => r.getAttribute("value"))).toEqual(["enterprise"]);
    expect(within(lower).getAllByRole("radio").map((r) => r.getAttribute("value"))).toEqual(["pro", "free"]);
    expect(dialog).toHaveTextContent("You're on Business.");
  });

  it("a lower plan says what changes first, storage over the limit at the top, and asks only once the box is ticked", async () => {
    let made = 0;
    respondWith("plan_change_request", ({ plan, confirmRetention }) => {
      made++;
      expect([plan, confirmRetention]).toEqual(["pro", true]);
      return { result: "made", request: { id: "01JG", plan: "pro", status: "pending", message: null, payment_instructions: null, created_at: FEB, decided_at: null, reply: null,
        change: "lower", starts_at: null, payment: { stage: "awaiting_payment", accounts: [], note: null, review_hours: null, paid_at: null, reference: null, payer_name: null, proof_request: null, proofs: [], max_proofs: 3, max_bytes: null, accepts: [] } } };
    });
    show(onBusiness(), "pro");
    const changes = await screen.findByRole("list", { name: "What changes" });
    expect(callsOf("plan_change_preview")).toEqual([{ plan: "pro" }]);
    const rows = within(changes).getAllByRole("listitem");
    expect(rows[0]).toHaveTextContent("Storage");
    expect(rows[0]).toHaveTextContent("Nothing is deleted.");
    expect(rows[1]).toHaveTextContent("Starts");
    expect(rows[1]).toHaveTextContent("Until then you keep Business.");
    expect(changes).toHaveTextContent("Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 5 recordings, 970 MB.");
    const ask = screen.getByRole("button", { name: "Request Pro" });
    expect(ask).toBeDisabled();
    fireEvent.click(screen.getByRole("checkbox", { name: "I understand that older recordings will move to Trash." }));
    expect(ask).toBeEnabled();
    fireEvent.click(ask);
    // Something to pay: the same payment screens as an upgrade.
    await waitFor(() => expect(upgradeSheet?.step).toBe("pay"));
    expect(made).toBe(1);
    expect(screen.queryByRole("dialog", { name: "Change plan" })).toBeNull();
  });

  it("Free needs no payment: Move to Free, then when it starts", async () => {
    respondWith("plan_change_request", () => ({ result: "made", request: { id: "01JH", plan: "free", status: "approved", message: null, payment_instructions: null,
      created_at: FEB, decided_at: FEB, reply: null, amount_due: "Free", change: "lower", starts_at: FEB } }));
    show(onBusiness(), "free");
    fireEvent.click(await screen.findByRole("checkbox", { name: "I understand that older recordings will move to Trash." }));
    expect(screen.getByText("Nothing")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Move to Free" }));
    expect(await screen.findByText("Your plan moves to Free on 1 February 2027.")).toBeInTheDocument();
    expect(upgradeSheet).toBeNull();
    expect(callsOf("entitlements_get").length).toBeGreaterThan(0);
  });

  it("a higher plan goes on to the upgrade with its promo code and note", async () => {
    show(onBusiness(), "enterprise");
    await waitFor(() => expect(callsOf("plan_change_preview")).toEqual([{ plan: "enterprise" }]));
    expect(screen.queryByRole("list", { name: "What changes" })).toBeNull();
    fireEvent.click(await screen.findByRole("button", { name: "Continue" }));
    expect(upgradeSheet).toMatchObject({ plan: "enterprise" });
  });

  it("a higher plan that keeps recordings for fewer days asks for the box too", async () => {
    respondWith("plan_change_preview", () => preview("enterprise", { needs_confirm: true,
      retention_days: { now: 365, new: 90, shorter: true, scope: "audio", recordings: 2, bytes: 100, warn_days: 3, trash_days: 7, message: "The audio of recordings older than 90 days will move to Trash." } }));
    respondWith("plan_change_request", ({ confirmRetention }) => ({ result: "made", request: { id: "01JK", plan: "enterprise", status: "pending", message: null, payment_instructions: null,
      created_at: FEB, decided_at: null, reply: null, change: "higher", starts_at: null, confirm: confirmRetention } }));
    show(onBusiness(), "enterprise");
    expect(await screen.findByText("The audio of recordings older than 90 days will move to Trash.")).toBeInTheDocument();
    const ask = screen.getByRole("button", { name: "Request Enterprise" });
    expect(ask).toBeDisabled();
    fireEvent.click(screen.getByRole("checkbox"));
    fireEvent.click(ask);
    await waitFor(() => expect(callsOf("plan_change_request")).toEqual([{ plan: "enterprise", confirmRetention: true }]));
  });

  it("someone who may not change the plan is told who can, and has nothing to press", async () => {
    respondWith("plan_change_preview", ({ plan }) => preview(String(plan), { allowed: false }));
    show(onBusiness(), "pro");
    expect(await screen.findByText("Only the owner or an admin can change this workspace's plan.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Request Pro" })).toBeNull();
    expect(screen.queryByRole("checkbox")).toBeNull();
    // The plans to read: no radios, none marked chosen, each with its price.
    const dialog = screen.getByRole("dialog", { name: "Change plan" });
    expect(within(dialog).queryByRole("radio")).toBeNull();
    expect(within(dialog).queryByRole("radiogroup")).toBeNull();
    expect(dialog.querySelector(".el-plan-pick--chosen, .el-plan-pick")).toBeNull();
    expect(within(dialog).getAllByTestId("change-plan-read").flatMap((l) => within(l).getAllByRole("listitem"))).toHaveLength(3);
    expect(within(dialog).getByTestId("plan-row-free")).toHaveTextContent("FreeTranscripts use your own free Groq key.");
    fireEvent.click(screen.getAllByRole("button", { name: "Close" }).at(-1)!);
    expect(screen.queryByRole("dialog", { name: "Change plan" })).toBeNull();
  });

  it("a member (said by their role) reads the plans from the start, never a radio while the server is asked", async () => {
    respond("account_get", { name: "Ayesha", email: "ayesha@example.test", email_verified: true, two_factor: false, google: false, created_at: null, deletes_at: null,
      workspace: { id: "w1", name: "Acme", role: "member" } });
    respondWith("plan_change_preview", () => new Promise(() => undefined));
    show(onBusiness(), "pro");
    expect(await screen.findByText("Only the owner or an admin can change this workspace's plan.")).toBeInTheDocument();
    const dialog = screen.getByRole("dialog", { name: "Change plan" });
    expect(within(dialog).queryByRole("radio")).toBeNull();
    expect(within(dialog).getByTestId("plan-row-pro")).toBeInTheDocument();
    expect(within(dialog).queryByText("Loading what changes")).toBeNull();
    expect(within(dialog).getAllByRole("button").map((b) => b.textContent || b.getAttribute("aria-label"))).not.toContain("Request Pro");
  });

  it("the server's refusals: the box first, then a change already waiting", async () => {
    const answers = [
      { result: "needs_confirm", message: "x", retention_days: null },
      { result: "waiting", plan: "free", starts_at: FEB, message: "x" },
    ];
    respondWith("plan_change_preview", ({ plan }) => preview(String(plan), { needs_confirm: false }));
    respondWith("plan_change_request", () => answers.shift());
    show(onBusiness(), "pro");
    const ask = await screen.findByRole("button", { name: "Request Pro" });
    fireEvent.click(ask);
    const box = await screen.findByRole("checkbox", { name: "I understand that older recordings will move to Trash." });
    // The keyboard goes to the box, and what to do is under it, read with it (not a line at the foot of the list).
    await waitFor(() => expect(document.activeElement).toBe(box));
    const tick = "Tick the box to say you have read what happens to older recordings.";
    expect(box).toHaveAccessibleDescription(tick);
    expect(box.closest("[data-testid=change-plan-confirm]")).toHaveTextContent(tick);
    expect(screen.queryByRole("alert")).toBeNull();
    expect(ask).toBeDisabled();
    // The box sits in the footer, over the button it holds back: it never scrolls away from it.
    const foot = box.closest(".el-dialog__actions") as HTMLElement;
    expect(foot).not.toBeNull();
    expect(foot.contains(ask)).toBe(true);
    expect(box.compareDocumentPosition(ask) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.getByTestId("change-plan").contains(box)).toBe(false);
    fireEvent.click(box);
    // Ticked: the line has done its work.
    expect(screen.queryByText(tick)).toBeNull();
    expect(box).not.toHaveAccessibleDescription(tick);
    fireEvent.click(ask);
    await waitFor(() => expect(screen.getByRole("alert")).toHaveTextContent("Your plan moves to Free on 1 February 2027. To choose another plan, cancel that change on Plan & usage first."));
    expect(callsOf("plan_change_request")).toEqual([{ plan: "pro", confirmRetention: false }, { plan: "pro", confirmRetention: true }]);
    expect(screen.queryByRole("button", { name: "Request Pro" })).toBeNull();
  });

  it("the server's refusal of someone who may not change the plan", async () => {
    respondWith("plan_change_preview", ({ plan }) => preview(String(plan), { needs_confirm: false }));
    respondWith("plan_change_request", () => ({ result: "not_allowed", message: "x" }));
    show(onBusiness(), "pro");
    fireEvent.click(await screen.findByRole("button", { name: "Request Pro" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Only the owner or an admin can change this workspace's plan.");
    expect(screen.queryByRole("button", { name: "Request Pro" })).toBeNull();
  });

  it("a change already waiting (said by the preview) is said before asking, and nothing more can be asked", async () => {
    respondWith("plan_change_preview", ({ plan }) => preview(String(plan), { waiting: { key: "free", name: "Free", starts_at: FEB, until: null } }));
    show(onBusiness(), "pro");
    const dialog = await screen.findByRole("dialog", { name: "Change plan" });
    await waitFor(() => expect(dialog).toHaveTextContent("Your plan moves to Free on 1 February 2027. To choose another plan, cancel that change on Plan & usage first."));
    expect(within(dialog).queryByRole("button", { name: "Request Pro" })).toBeNull();
  });

  it("a change waiting without its day is still said, naming Plan & usage, and nothing more can be asked", async () => {
    respondWith("plan_change_preview", ({ plan }) => preview(String(plan), { waiting: { key: "free", name: "Free", starts_at: null, until: null } }));
    show(onBusiness(), "pro");
    const dialog = await screen.findByRole("dialog", { name: "Change plan" });
    await waitFor(() => expect(dialog).toHaveTextContent("Your plan moves to Free. To choose another plan, cancel that change on Plan & usage first."));
    expect(within(dialog).queryByRole("button", { name: "Request Pro" })).toBeNull();
  });

  it("an older server has no preview: the request goes as before", async () => {
    respond("plan_change_preview", null);
    respondWith("plan_change_request", () => ({ result: "made", request: { id: "01JL", plan: "free", status: "approved", message: null, payment_instructions: null,
      created_at: FEB, decided_at: FEB, reply: null } }));
    show(onBusiness(), "free");
    fireEvent.click(await screen.findByRole("button", { name: "Request Free" }));
    await waitFor(() => expect(callsOf("plan_change_request")).toEqual([{ plan: "free", confirmRetention: false }]));
    expect(await screen.findByText("You're on Free.")).toBeInTheDocument();
  });

  it("in Urdu, right to left", async () => {
    await setLanguage("ur", { root: false });
    show(onBusiness(), "free");
    const dialog = await screen.findByRole("dialog", { name: "پلان تبدیل کریں" });
    expect(within(dialog).getByRole("radiogroup", { name: "چھوٹے پلان" })).toBeInTheDocument();
    expect(await within(dialog).findByRole("list", { name: "کیا بدلے گا" })).toBeInTheDocument();
    expect(within(dialog).getByRole("checkbox", { name: "ٹھیک ہے، پرانی ریکارڈنگز ردی میں چلی جائیں گی۔" })).toBeInTheDocument();
    expect(within(dialog).getByRole("button", { name: /^\u2068?Free\u2069? پر جائیں$/ })).toBeInTheDocument();
    expect(dialog.textContent).not.toMatch(/Higher plans|Lower plans|What changes|Nothing is deleted/);
  });
});

describe("Call Assistant on the sheet (ca_tiers)", () => {
  it("a Business account looking at Pro: its own counts under Call Assistant on your plan, Pro's Screen help, Best model and Project folder under Call Assistant on Pro", async () => {
    const base = onBusiness();
    const e = onBusiness({
      limits: { ...base.limits, get_ready: { limit: 100, used: 4 }, go_deeper: { limit: null, used: 2 } },
      call_assistant: { tiers: ["light", "standard", "best"], features: ["screen_help", "project_folder"], trial: null },
      plans: base.plans.map((p) => (p.key === "pro" ? { ...p, limits: { get_ready: 30 }, call_assistant: { tiers: ["light", "standard"], features: ["screen_help"] } } : p)),
    });
    respond("entitlements_get", e);
    act(() => resetEntitlementsForTests(e));
    render(<ChangePlanSheet assistantRows />);
    act(() => openChangePlan("pro"));
    const section = await screen.findByTestId("change-plan-assistant");
    const yours = within(section).getByRole("list", { name: "Call Assistant on your plan" });
    expect(within(yours).getAllByRole("listitem").map((li) => li.textContent)).toEqual(["Get readyOn Pro: 30 a month4 of 100 used", "Go deeperNo limit"]);
    const pros = within(section).getByRole("list", { name: "Call Assistant on Pro" });
    expect(within(pros).getAllByRole("listitem").map((li) => li.textContent)).toEqual(["Screen helpIncluded", "Best modelNot included", "Project folderNot included"]);
    // Nothing of Pro's is said under the plan in use's heading.
    expect(yours).not.toHaveTextContent(/Best model|Screen help|Project folder/);
    cleanup();
    // In Urdu: the plan's name kept as it is, in its own isolate.
    await setLanguage("ur", { root: false });
    render(<ChangePlanSheet assistantRows />);
    act(() => openChangePlan("pro"));
    const urdu = await screen.findByTestId("change-plan-assistant");
    expect(within(urdu).getByRole("list", { name: "آپ کے پلان میں کال اسسٹنٹ" })).toBeInTheDocument();
    expect(within(urdu).getByRole("list", { name: /^\u2068?Pro\u2069? پلان میں کال اسسٹنٹ$/ })).toBeInTheDocument();
  });
});

describe("where Change plan opens from", () => {
  it("Settings › Storage › Change plan opens the list with both groups", () => {
    act(() => resetEntitlementsForTests(onBusiness()));
    render(<><ChangePlanSheet /><SheetSpy /></>);
    act(() => openChangePlanFrom(onBusiness()));
    expect(screen.getByRole("radiogroup", { name: "Lower plans" })).toBeInTheDocument();
    expect(upgradeSheet).toBeNull();
  });

  it("an older server's Storage › Change plan opens the upgrade as before", () => {
    const e = makeEntitlements();
    act(() => resetEntitlementsForTests(e));
    render(<><ChangePlanSheet /><SheetSpy /></>);
    act(() => openChangePlanFrom(e));
    expect(screen.queryByRole("dialog", { name: "Change plan" })).toBeNull();
    expect(upgradeSheet).toMatchObject({ plan: "pro" });
  });

  it("a lower Free with minutes included says them on its card and in Change plan, not the own key", async () => {
    const free = { ...plan("free", "Free", "lower", 0), features: ["platform_transcription"], limits: { monthly_minutes: 120 } };
    const e = onBusiness({ plans: [free, plan("pro", "Pro", "lower", 2999), plan("business", "Business", "current", 12499), plan("enterprise", "Enterprise", "higher", 24999)] });
    act(() => resetEntitlementsForTests(e));
    render(<PlanPageV2 e={e} role="owner" workspace="Acme" onKey={vi.fn()} />);
    expect(within(screen.getByRole("region", { name: "Lower plans" })).getByText("120 transcription minutes a month, free\u2060.")).toBeInTheDocument();
    cleanup();
    respondWith("plan_change_preview", ({ plan: key }) => preview(String(key), { allowed: false }));
    show(e, "pro");
    expect(await screen.findByText("Only the owner or an admin can change this workspace's plan.")).toBeInTheDocument();
    const row = within(screen.getByRole("dialog", { name: "Change plan" })).getByTestId("plan-row-free");
    expect(row).toHaveTextContent("Free120 transcription minutes a month, free.");
    expect(row).not.toHaveTextContent("Groq");
  });

  it("Plan & usage lists the lower plans; Choose opens Change plan on that plan", () => {
    const e = onBusiness();
    act(() => resetEntitlementsForTests(e));
    render(<><PlanPageV2 e={e} role="owner" workspace="Acme" onKey={vi.fn()} /><ChangePlanSheet /></>);
    const lower = screen.getByRole("region", { name: "Lower plans" });
    // Its full stop held to the word before it (never alone on a line).
    expect(within(lower).getByText("Transcripts use your own free Groq key\u2060.")).toBeInTheDocument();
    expect(screen.getByRole("region", { name: "Higher plans" })).toBeInTheDocument();
    fireEvent.click(within(lower).getByRole("button", { name: "Choose Free" }));
    expect(screen.getByRole("dialog", { name: "Change plan" })).toBeInTheDocument();
    expect(screen.getByRole("radio", { name: /^Free/ })).toBeChecked();
  });

  it("Plan & usage, while a change waits: only the line and Cancel this change, a quiet red button, one date style", () => {
    const next = { key: "pro", name: "Pro", starts_at: FEB, until: null };
    const e = onBusiness({ plan: { key: "business", name: "Business", badge: null, color: null, expires_at: FEB, trial_minutes_left: null, next } });
    render(<PlanPageV2 e={e} role="owner" workspace="Acme" onKey={vi.fn()} />);
    expect(screen.getByText("Your plan moves to Pro on 1 February 2027.")).toBeInTheDocument();
    expect(screen.getByText("Paid until 1 February 2027")).toBeInTheDocument();
    expect(screen.queryByText(/There is nothing to cancel/)).toBeNull();
    expect(screen.queryByRole("region", { name: "Lower plans" })).toBeNull();
    expect(screen.queryByRole("region", { name: "Higher plans" })).toBeNull();
    expect(screen.queryByRole("region", { name: "Plans" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Change plan" })).toBeNull();
    expect(screen.queryByRole("button", { name: /^Upgrade/ })).toBeNull();
    const cancel = screen.getByRole("button", { name: "Cancel this change" });
    expect(cancel).toHaveClass("el-button--quiet", "el-button--quiet-danger");
    expect(cancel).not.toHaveClass("el-button--danger");
  });

  it("Change plan from Storage, while a change waits: the line and Cancel this change, no plans to pick", async () => {
    const next = { key: "free", name: "Free", starts_at: FEB, until: null };
    show(onBusiness({ plan: { key: "business", name: "Business", badge: null, color: null, expires_at: FEB, trial_minutes_left: null, next } }));
    const dialog = await screen.findByRole("dialog", { name: "Change plan" });
    expect(within(dialog).queryByRole("radiogroup")).toBeNull();
    expect(dialog).toHaveTextContent("Your plan moves to Free on 1 February 2027.");
    expect(within(dialog).getByRole("button", { name: "Cancel this change" })).toHaveClass("el-button--quiet-danger");
    expect(callsOf("plan_change_preview")).toEqual([]);
  });

  it("Plan & usage offers no plan change to anyone but the owner or an admin", () => {
    const next = { key: "pro", name: "Pro", starts_at: FEB, until: null };
    const e = onBusiness({ plan: { key: "business", name: "Business", badge: null, color: null, expires_at: FEB, trial_minutes_left: null, next } });
    act(() => resetEntitlementsForTests(e));
    for (const role of ["member", "viewer"]) {
      const { unmount } = render(<PlanPageV2 e={e} role={role} workspace="Acme" onKey={vi.fn()} />);
      expect(screen.queryByRole("region", { name: "Lower plans" })).toBeNull();
      expect(screen.queryByRole("region", { name: "Higher plans" })).toBeNull();
      expect(screen.queryByRole("button", { name: "Change plan" })).toBeNull();
      expect(screen.queryByRole("button", { name: "Cancel this change" })).toBeNull();
      expect(screen.getByText("Your plan moves to Pro on 1 February 2027.")).toBeInTheDocument();
      unmount();
    }
    render(<PlanPageV2 e={e} role="admin" workspace="Acme" onKey={vi.fn()} />);
    expect(screen.getByRole("button", { name: "Cancel this change" })).toBeInTheDocument();
  });
});

describe("cancelling a change waiting to start", () => {
  const next = { key: "free", name: "Free", starts_at: FEB, until: null };
  const waiting = () => onBusiness({ plan: { key: "business", name: "Business", badge: null, color: null, expires_at: FEB, trial_minutes_left: null, next } });

  it("asks Stay on Business?, then cancels, says so and reads the plan again", async () => {
    const run = vi.fn(async (fn: () => Promise<unknown>) => fn());
    respondWith("plan_change_cancel", () => ({ result: "cancelled", request: { id: "01JG", plan: "free", status: "declined", message: null, payment_instructions: null,
      created_at: FEB, decided_at: FEB, reply: "Cancelled by you", change: "lower", starts_at: FEB } }));
    const e = waiting();
    act(() => resetEntitlementsForTests(e));
    render(<PlanPageV2 e={e} role="owner" workspace="Acme" onKey={vi.fn()} run={run} />);
    expect(screen.queryByRole("button", { name: "Change plan" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Cancel this change" }));
    const ask = screen.getByRole("alertdialog", { name: "Stay on Business?" });
    expect(ask).toHaveTextContent("The change is cancelled and nothing else changes. If you paid for it, write to us and we will refund it.");
    fireEvent.click(within(ask).getByRole("button", { name: "Keep the change" }));
    expect(screen.queryByRole("alertdialog")).toBeNull();
    expect(callsOf("plan_change_cancel")).toEqual([]);
    fireEvent.click(screen.getByRole("button", { name: "Cancel this change" }));
    fireEvent.click(within(screen.getByRole("alertdialog")).getByRole("button", { name: "Cancel this change" }));
    await waitFor(() => expect(callsOf("plan_change_cancel")).toHaveLength(1));
    await waitFor(() => expect(screen.queryByRole("alertdialog")).toBeNull());
    expect(run).toHaveBeenCalledWith(expect.any(Function), "Change cancelled");
    expect(callsOf("entitlements_get").length).toBeGreaterThan(0);
  });

  it("says why it could not: started already, nothing waiting, not allowed", async () => {
    const answers = [{ result: "started" }, { result: "none_waiting" }, { result: "not_allowed", message: "x" }];
    respondWith("plan_change_cancel", () => answers.shift());
    const e = waiting();
    act(() => resetEntitlementsForTests(e));
    render(<PlanPageV2 e={e} role="owner" workspace="Acme" onKey={vi.fn()} />);
    fireEvent.click(screen.getByRole("button", { name: "Cancel this change" }));
    const press = () => fireEvent.click(within(screen.getByRole("alertdialog")).getByRole("button", { name: "Cancel this change" }));
    press();
    expect(await screen.findByText("This change has started already.")).toBeInTheDocument();
    press();
    expect(await screen.findByText("No plan change is waiting.")).toBeInTheDocument();
    press();
    expect(await screen.findByText("Only the owner or an admin can change this workspace's plan.")).toBeInTheDocument();
  });

  it("the request card says the move waiting, and a move cancelled", () => {
    // A fixed day before the change starts: from that day on no move is waiting.
    vi.useFakeTimers({ toFake: ["Date"], now: new Date(2027, 0, 18, 15, 0) });
    onTestFinished(() => void vi.useRealTimers());
    const approved = { id: "01JG", plan: "free", status: "approved", message: null, payment_instructions: null, created_at: FEB,
      decided_at: new Date().toISOString(), reply: null, change: "lower", starts_at: FEB, approved_plan: "free" };
    const e = { ...waiting(), upgrade_request: approved };
    const { unmount } = render(<PlanPageV2 e={e} role="owner" workspace="Acme" onKey={vi.fn()} />);
    const card = screen.getByTestId("upgrade-request");
    expect(card).toHaveTextContent("You move to Free on 1 February 2027");
    expect(card).toHaveTextContent("Your plan stays as it is until then. Nothing is deleted.");
    unmount();

    const cancelled = { ...approved, status: "declined", reply: "Cancelled by you" };
    const { unmount: gone } = render(<PlanPageV2 e={{ ...onBusiness(), upgrade_request: cancelled }} role="owner" workspace="Acme" onKey={vi.fn()} />);
    const after = screen.getByTestId("upgrade-request");
    expect(after).toHaveTextContent("Your move to Free is cancelled");
    expect(after).toHaveTextContent("You stay on your plan. Nothing is deleted.");
    expect(after).not.toHaveTextContent("couldn't confirm your payment");
    gone();

    const byStaff = { ...cancelled, reply: "Our team changed your plan, so the change you asked for no longer applies." };
    render(<PlanPageV2 e={{ ...onBusiness(), upgrade_request: byStaff }} role="owner" workspace="Acme" onKey={vi.fn()} />);
    expect(screen.getByTestId("upgrade-request")).toHaveTextContent("Our team changed your plan, so the change you asked for no longer applies.");
  });

  it("in Urdu", async () => {
    await setLanguage("ur", { root: false });
    const e = waiting();
    act(() => resetEntitlementsForTests(e));
    render(<PlanPageV2 e={e} role="owner" workspace="Acme" onKey={vi.fn()} />);
    fireEvent.click(screen.getByRole("button", { name: "یہ تبدیلی منسوخ کریں" }));
    const ask = screen.getByRole("alertdialog");
    expect(ask.textContent?.replace(/[\u2066-\u2069]/g, "")).toContain("Business پر ہی رہیں؟");
    expect(within(ask).getByRole("button", { name: "تبدیلی برقرار رکھیں" })).toBeInTheDocument();
  });
});
