// The profile card's meter (Settings in the new look): the month's minutes left with a bar ("free" only on Free), Live
// Assist's minutes left when the plan limits them, when they start again, and Upgrade on the card; without a limit, only
// what was used. In English and Urdu.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeEntitlements, trialEntitlements } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { rowDate } from "../../lib/format";
import { FSI, PDI, resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { AccountCard, assistLeftLine, minutesLeftLine } from "./AccountCard";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ACCOUNT = { name: "Ayesha Siddiqui", email: "ayesha@qureshitextiles.pk", email_verified: true, two_factor: false, google: false, created_at: null, workspace: null, deletes_at: null };
const iso = (value: string | number) => `${FSI}${value}${PDI}`;
const PRO = { key: "pro", name: "Pro", badge: "PRO", color: "#7c3aed", expires_at: null, trial_minutes_left: null };

beforeEach(() => {
  resetTauriMock();
  resetLanguageForTests();
  respond("account_get", ACCOUNT);
});
afterEach(() => {
  cleanup();
  resetLanguageForTests();
});

const card = async () => {
  render(<AccountCard />);
  await act(flushAsync);
  return screen.getByRole("region", { name: "Ayesha Siddiqui" });
};

describe("the profile card's meter", () => {
  it("speaks as Account & plan's meter does: amber from 80 %, red with transcription paused once used up (and over)", async () => {
    const at = async (used: number) => {
      cleanup();
      resetEntitlementsForTests(makeEntitlements({ limits: { monthly_minutes: { limit: 120, used, resets_at: "2027-01-01" } } }));
      const c = await card();
      return { c, bar: within(c).getByRole("progressbar", { name: "Minutes used this month" }) };
    };
    let { c, bar } = await at(60);
    expect(bar).toHaveClass("el-progress");
    expect(bar).not.toHaveClass("el-progress--warn");
    expect(within(c).getByText(`Resets ${rowDate("2027-01-01")}`)).toBeInTheDocument();
    ({ c, bar } = await at(96));
    expect(bar).toHaveClass("el-progress--warn");
    expect(within(c).getByText("24 of 120 free minutes left this month")).toBeInTheDocument();
    for (const used of [120, 135]) {
      ({ c, bar } = await at(used));
      expect(bar).toHaveClass("el-progress--full");
      expect(within(c).getByText("0 of 120 free minutes left this month")).toBeInTheDocument();
      expect(within(c).getByText(`Transcription is paused until ${rowDate("2027-01-01")}.`)).toBeInTheDocument();
      expect(within(c).queryByText(/^Resets /)).toBeNull();
    }
  });

  it("Free: minutes left of the free 120 with the bar, Live Assist's minutes left, when they start again, and Upgrade", async () => {
    resetEntitlementsForTests(makeEntitlements({ limits: {
      monthly_minutes: { limit: 120, used: 68, resets_at: "2027-01-01" },
      assist_seconds: { limit: 1800, used: 1080, resets_at: "2027-01-01" },
    } }));
    const c = await card();
    expect(within(c).getByText("52 of 120 free minutes left this month")).toBeInTheDocument();
    const bar = within(c).getByRole("progressbar", { name: "Minutes used this month" });
    expect(bar).toHaveAttribute("aria-valuenow", "68");
    expect(bar).toHaveAttribute("aria-valuemax", "120");
    expect(within(c).getByText("Live Assist: 12 of 30 minutes left")).toBeInTheDocument();
    expect(within(c).getByText(`Resets ${rowDate("2027-01-01")}`)).toBeInTheDocument();
    expect(within(c).getByRole("button", { name: "Upgrade" })).toBeInTheDocument();
  });

  it("a new account from the app: Start your free trial first, Upgrade beside it, and the trial page opens on its own server", async () => {
    resetEntitlementsForTests(makeEntitlements({ plan: { ...makeEntitlements().plan!, trial_offer: { url: "https://ledger.example.com/app/trial", days: 7, plan: "pro" } } }));
    respond("server_page_open", null);
    const c = await card();
    expect(within(c).getByTestId("trial-offer")).toHaveTextContent("Everything in Pro for 7 days. No payment needed.");
    const buttons = within(c).getAllByRole("button").map((b) => b.textContent);
    expect(buttons.slice(-2)).toEqual(["Start your free trial", "Upgrade"]);
    expect(within(c).getByRole("button", { name: "Start your free trial" })).toHaveClass("el-button--primary");
    expect(within(c).getByRole("button", { name: "Upgrade" })).not.toHaveClass("el-button--primary");
    fireEvent.click(within(c).getByRole("button", { name: "Start your free trial" }));
    await act(flushAsync);
    expect(callsOf("server_page_open")).toEqual([{ page: "app/trial", serverUrl: null }]);
  });

  it("the free Pro trial while it runs: its days left under the plan, and Upgrade", async () => {
    resetEntitlementsForTests(trialEntitlements());
    let c = await card();
    expect(within(c).getByTestId("trial-line")).toHaveTextContent("5 days left in your free Pro trial");
    expect(within(c).getByRole("button", { name: "Upgrade" })).toHaveClass("el-button--primary");
    cleanup();
    await act(() => setLanguage("ur"));
    resetEntitlementsForTests(trialEntitlements(1));
    c = await card();
    expect(stripIsolates(within(c).getByTestId("trial-line").textContent!)).toBe("آپ کی مفت پرو آزمائش کا 1 دن باقی ہے");
  });

  it("a paid plan: no word free, and no Live Assist line when it isn't in the plan or the server sends none", async () => {
    resetEntitlementsForTests(makeEntitlements({ plan: PRO, limits: {
      monthly_minutes: { limit: 600, used: 230, resets_at: "2027-01-01" },
      assist_seconds: { limit: 0, used: 0, resets_at: "2027-01-01" },
    } }));
    const c = await card();
    expect(within(c).getByText("370 of 600 minutes left this month")).toBeInTheDocument();
    expect(within(c).getByRole("progressbar", { name: "Minutes used this month" })).toBeInTheDocument();
    expect(within(c).queryByText(/Live Assist/)).toBeNull();
    cleanup();
    resetEntitlementsForTests(makeEntitlements({ plan: PRO, limits: { monthly_minutes: { limit: 600, used: 230, resets_at: "2027-01-01" } } }));
    expect(within(await card()).queryByText(/Live Assist/)).toBeNull();
  });

  it("the super admin (no limit sent): Live Assist has no time limit, with no bar for it", async () => {
    resetEntitlementsForTests(makeEntitlements({ plan: PRO, limits: {
      monthly_minutes: { limit: 600, used: 230, resets_at: "2027-01-01" },
      assist_seconds: { limit: null, used: 11700, resets_at: "2027-01-01" },
    } }));
    const c = await card();
    expect(within(c).getByText("Live Assist: No time limit")).toBeInTheDocument();
    expect(within(c).queryByText(/180 of 180/)).toBeNull();
    expect(within(c).getAllByRole("progressbar")).toHaveLength(1);
    expect(assistLeftLine(11700, null)).toBe("Live Assist: No time limit");
    expect(assistLeftLine(0, 0)).toBeNull();
    expect(assistLeftLine(undefined, undefined)).toBeNull();
  });

  it("unlimited: no bar, only what was used", async () => {
    resetEntitlementsForTests(makeEntitlements({ plan: PRO, limits: { monthly_minutes: { limit: null, used: 651, resets_at: "2027-01-01" } } }));
    const c = await card();
    expect(within(c).getByText("651 minutes used this month")).toBeInTheDocument();
    expect(within(c).queryByRole("progressbar")).toBeNull();
  });

  it("the lines: never below zero, Live Assist in whole minutes left", () => {
    expect(minutesLeftLine(130, 120, true)).toBe("0 of 120 free minutes left this month");
    expect(minutesLeftLine(0.4, 120, false)).toBe("120 of 120 minutes left this month");
    expect(assistLeftLine(1080, 1800)).toBe("Live Assist: 12 of 30 minutes left");
    expect(assistLeftLine(1830, 1800)).toBe("Live Assist: 0 of 30 minutes left");
    expect(assistLeftLine(30, 1800)).toBe("Live Assist: 29 of 30 minutes left");
    expect(assistLeftLine(0, 0)).toBeNull();
  });

  it("in Urdu", async () => {
    await act(() => setLanguage("ur", { root: false }));
    expect(minutesLeftLine(68, 120, true)).toBe(`اس مہینے ${iso(120)} میں سے ${iso(52)} مفت منٹ باقی ہیں`);
    expect(minutesLeftLine(599, 600, false)).toBe(`اس مہینے ${iso(600)} میں سے ${iso(1)} منٹ باقی ہے`);
    expect(assistLeftLine(1080, 1800)).toBe(`لائیو اسسٹ: ${iso(30)} میں سے ${iso(12)} منٹ باقی ہیں`);
    expect(assistLeftLine(11700, null)).toBe("لائیو اسسٹ: وقت کی کوئی حد نہیں");
    resetEntitlementsForTests(makeEntitlements({ limits: {
      monthly_minutes: { limit: 120, used: 68, resets_at: "2027-01-01" },
      assist_seconds: { limit: 1800, used: 1080, resets_at: "2027-01-01" },
    } }));
    const c = await card();
    expect(within(c).getByRole("progressbar", { name: "اس مہینے استعمال شدہ منٹ" })).toBeInTheDocument();
    expect(stripIsolates(c.textContent ?? "")).toContain("اس مہینے 120 میں سے 52 مفت منٹ باقی ہیں");
    expect(within(c).getByRole("button", { name: "اپ گریڈ کریں" })).toBeInTheDocument();
  });
});
