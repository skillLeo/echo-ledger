// The first day (PR-H06): at the top of the Library, one question (what EchoLedger is for: calls, meetings or
// interviews), then Get started, a checklist that ticks itself and follows the answer, with a sample recording to
// explore and, while the account is on its free Pro trial, the days left.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeEntitlements, makeItem, makeStatus } from "../../test/fixtures";
import { LibraryTop } from "./LibraryTop";
import { checklist } from "../home/HomeV2";
import { firstDay, markFirstDay, resetFirstDayForTests } from "../home/firstDay";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { PrepScreen } from "../assist/PrepScreen";
import { resetLanguageForTests, setLanguage } from "../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOT_DONE = { permissionsOk: false, ready: false, recordings: 0 };
const titles = (items: ReturnType<typeof checklist>) => (items ?? []).map((i) => i.id);

beforeEach(() => {
  resetTauriMock();
  window.localStorage.clear();
  resetFirstDayForTests();
  resetEntitlementsForTests(null);
  resetLanguageForTests();
  respond("ready_last", { ready: false, checkedAt: "2026-12-18T10:00:00Z", checks: [] });
  respond("permissions_status", { microphone: "allowed", systemAudio: "unknown", screen: "allowed", browserAutomation: true, platform: "macos" });
});

describe("the checklist follows what EchoLedger is for", () => {
  it("Home's three steps stay as they were when nothing more is asked", () => {
    expect(titles(checklist(NOT_DONE))).toEqual(["permissions", "ready", "first"]);
  });

  it("calls and meetings: recording them by themselves; interviews: a practice first (when Coach is there); the sample always", () => {
    const base = { ...NOT_DONE, autoRecord: false, sample: false, practice: false, coach: true };
    expect(titles(checklist({ ...base, useCase: "calls" }))).toEqual(["permissions", "ready", "auto", "first", "sample"]);
    expect(titles(checklist({ ...base, useCase: "meetings" }))).toEqual(["permissions", "ready", "auto", "first", "sample"]);
    expect(titles(checklist({ ...base, useCase: "interviews" }))).toEqual(["practice", "permissions", "ready", "first", "sample"]);
    expect(titles(checklist({ ...base, useCase: "interviews", coach: false }))).toEqual(["permissions", "ready", "first", "sample"]);
    expect(titles(checklist({ ...base, useCase: null }))).toEqual(["permissions", "ready", "first", "sample"]);
  });

  it("ticks itself, and is gone once everything is done", () => {
    const done = { permissionsOk: true, ready: true, recordings: 1, autoRecord: true, sample: true, practice: true, coach: true };
    expect(checklist({ ...done, useCase: "calls" })).toBeNull();
    const items = checklist({ ...done, autoRecord: false, useCase: "calls" })!;
    expect(items.find((i) => i.id === "auto")).toMatchObject({ done: false, title: "Record calls and meetings by themselves" });
    expect(items.filter((i) => i.done)).toHaveLength(4);
  });
});

describe("the top of the Library on the first day", () => {
  const show = async (over: Partial<Parameters<typeof LibraryTop>[0]> = {}) => {
    const props = {
      status: makeStatus({ platform: "macos", autoMode: false }), items: [] as ReturnType<typeof makeItem>[],
      onSetup: vi.fn(), onReadyCheck: vi.fn(), onRecord: vi.fn(), onAutoRecord: vi.fn(), onCoach: vi.fn(), onPlan: vi.fn(), ...over,
    };
    const view = render(<LibraryTop {...props} />);
    await act(flushAsync);
    return Object.assign(props, view);
  };

  it("asks once what EchoLedger is for; the answer shapes Get started and is kept", async () => {
    const { unmount } = await show();
    const question = screen.getByRole("group", { name: "What will you use EchoLedger for?" });
    expect(within(question).getAllByRole("button").map((b) => b.querySelector(".el-first-day__choice-title")?.textContent)).toEqual(["Calls", "Meetings", "Interviews"]);
    fireEvent.click(within(question).getByRole("button", { name: /^Interviews/ }));
    expect(screen.queryByRole("group", { name: "What will you use EchoLedger for?" })).toBeNull();
    const steps = within(screen.getByRole("list", { name: "Get started" })).getAllByRole("listitem");
    expect(steps[0]).toHaveTextContent("Practice an interview");
    expect(firstDay().useCase).toBe("interviews");
    unmount();
    await show();
    expect(screen.queryByRole("group", { name: "What will you use EchoLedger for?" })).toBeNull();
  });

  it("Not now leaves the question for good and keeps Get started", async () => {
    await show();
    fireEvent.click(screen.getByRole("button", { name: "Not now" }));
    expect(screen.queryByRole("group", { name: "What will you use EchoLedger for?" })).toBeNull();
    expect(screen.getByRole("list", { name: "Get started" })).toBeInTheDocument();
    expect(firstDay().useCase).toBe("skipped");
  });

  it("each step's button does what it says: Coach for a practice, calls settings for recording by themselves", async () => {
    const p = await show();
    fireEvent.click(screen.getByRole("button", { name: /^Calls/ }));
    fireEvent.click(within(screen.getByRole("list", { name: "Get started" })).getByRole("button", { name: "Turn on" }));
    expect(p.onAutoRecord).toHaveBeenCalledTimes(1);
    p.unmount();
    resetFirstDayForTests();
    const q = await show();
    fireEvent.click(screen.getByRole("button", { name: /^Interviews/ }));
    fireEvent.click(screen.getByRole("button", { name: "Start" }));
    expect(q.onCoach).toHaveBeenCalledTimes(1);
  });

  it("the sample recording opens to explore, is not in the library, and ticks its step", async () => {
    await show();
    fireEvent.click(screen.getByRole("button", { name: /^Meetings/ }));
    const step = () => within(screen.getByRole("list", { name: "Get started" })).getAllByRole("listitem").find((li) => li.textContent?.includes("Explore a sample recording"))!;
    fireEvent.click(within(step()).getByRole("button", { name: "Open" }));
    const dialog = screen.getByRole("dialog", { name: "Sample recording" });
    for (const part of ["Summary", "Action items", "Transcript"]) expect(within(dialog).getByRole("heading", { name: part })).toBeInTheDocument();
    expect(dialog).toHaveTextContent("It isn't in your library");
    expect(callsOf("library_list")).toHaveLength(0);
    fireEvent.click(within(dialog).getByRole("button", { name: "Close" }));
    expect(step()).toHaveTextContent("Done");
    expect(firstDay().sample).toBe(true);
  });

  it("the Pro trial's days left, with the plans, while there is a trial; nothing otherwise", async () => {
    resetEntitlementsForTests(makeEntitlements({ plan: { ...makeEntitlements().plan!, key: "pro", name: "Pro", trial: { days_left: 5, after: "free" } } }));
    const p = await show();
    expect(screen.getByTestId("trial-line")).toHaveTextContent("5 days left in your free Pro trial");
    fireEvent.click(screen.getByRole("button", { name: "See plans" }));
    expect(p.onPlan).toHaveBeenCalledTimes(1);
    p.unmount();
    resetEntitlementsForTests(makeEntitlements({ plan: { ...makeEntitlements().plan!, key: "pro", name: "Pro", trial: { days_left: 0, after: "free" } } }));
    const last = await show();
    expect(screen.getByTestId("trial-line")).toHaveTextContent("Your free Pro trial ends today");
    last.unmount();
    resetEntitlementsForTests(makeEntitlements());
    await show();
    expect(screen.queryByTestId("trial-line")).toBeNull();
  });

  it("the trial line stays once Get started is done or hidden", async () => {
    resetEntitlementsForTests(makeEntitlements({ plan: { ...makeEntitlements().plan!, key: "pro", name: "Pro", trial: { days_left: 1, after: "free" } } }));
    await show();
    fireEvent.click(screen.getByRole("button", { name: "Hide Get started" }));
    expect(screen.queryByRole("list", { name: "Get started" })).toBeNull();
    expect(screen.getByTestId("trial-line")).toHaveTextContent("1 day left in your free Pro trial");
  });

  it("in Urdu: the question, its answers and the new steps", async () => {
    await act(() => setLanguage("ur"));
    await show();
    const question = screen.getByRole("group", { name: "آپ EchoLedger کس کام کے لیے استعمال کریں گے؟" });
    expect(within(question).getAllByRole("button").map((b) => b.querySelector(".el-first-day__choice-title")?.textContent)).toEqual(["کالز", "میٹنگز", "انٹرویوز"]);
    fireEvent.click(within(question).getAllByRole("button")[0]);
    const list = screen.getByRole("list", { name: "شروع کریں" });
    expect(list).toHaveTextContent("کالز اور میٹنگز خود بخود ریکارڈ کریں");
    expect(list).toHaveTextContent("نمونے کی ریکارڈنگ دیکھیں");
  });
});

describe("a practice interview ticks its step", () => {
  it("starting one from Practice an interview", async () => {
    respond("assist_prep_save", { id: "pr1", status: "draft", documents: [] });
    respond("assist_start", { session_id: "s1" });
    respond("assist_preps_list", []);
    render(<PrepScreen projects={[]} practice onBack={vi.fn()} onStarted={vi.fn()} />);
    await act(flushAsync);
    expect(firstDay().practice).toBe(false);
    fireEvent.click(screen.getByRole("button", { name: "Start now" }));
    await act(flushAsync);
    await act(flushAsync);
    expect(firstDay().practice).toBe(true);
    markFirstDay("practice");
    expect(firstDay().practice).toBe(true);
  });
});
