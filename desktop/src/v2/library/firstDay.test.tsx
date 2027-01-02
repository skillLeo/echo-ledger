// The first day (PR-H06): at the top of the Library, one question (what EchoLedger is for: calls, meetings or
// interviews), then Get started, a checklist that ticks itself and follows the answer, with a sample recording to
// explore and, while the account is on its free Pro trial, the days left.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeEntitlements, makeItem, makeSettings, makeStatus } from "../../test/fixtures";
import { LibraryTop } from "./LibraryTop";
import { LibraryV2 } from "./LibraryV2";
import { resetSyncClock } from "./syncClock";
import { checklist } from "../home/HomeV2";
import { FIRST_DAY_PREFIX, activateFirstDay, askAboutLogin, decideFirstDay, firstDay, firstDayAccount, markFirstDay, resetFirstDayForTests } from "../home/firstDay";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { PrepScreen } from "../assist/PrepScreen";
import { resetLanguageForTests, setLanguage } from "../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ACCOUNT = firstDayAccount("https://ledger.example.com/", "Ayesha@Example.test")!;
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

  it("recording by themselves is done only when calls really can be recorded; its button opens what is missing", () => {
    const calls = { permissionsOk: true, ready: true, recordings: 0, autoRecord: true, sample: false, useCase: "calls" as const };
    const auto = (over: Partial<Parameters<typeof checklist>[0]>) => checklist({ ...calls, ...over })!.find((i) => i.id === "auto");
    expect(auto({})).toMatchObject({ done: true });
    // The switch alone is no tick: the microphone is not allowed, or the Ready check found something.
    expect(auto({ permissionsOk: false })).toMatchObject({ done: false, action: "Set up" });
    expect(auto({ ready: false })).toMatchObject({ done: false, action: "Check" });
    expect(auto({ autoRecord: false, permissionsOk: false })).toMatchObject({ done: false, action: "Turn on" });
    // Not known yet whether the Ready check passes: the switch and the permissions count.
    expect(auto({ ready: null })).toMatchObject({ done: true });
  });
});

describe("who skipped the setup is asked once whether EchoLedger opens with the computer (MX-213)", () => {
  const OPENS = "Open EchoLedger at login (recommended, so calls are recorded automatically)";
  const step = () => screen.queryByText(OPENS)?.closest("li") ?? null;
  const show = async (keeps = true, platform: "macos" | "windows" = "macos") => {
    respond("get_settings", makeSettings({ autostart: false }));
    respondWith("update_settings", () => makeSettings({ autostart: keeps }));
    const view = render(<LibraryTop synced status={makeStatus({ platform })} items={[]} onSetup={vi.fn()} onReadyCheck={vi.fn()} account={ACCOUNT} />);
    await act(flushAsync);
    return view;
  };
  const press = async (name: string) => {
    fireEvent.click(within(step()!).getByRole("button", { name }));
    await act(flushAsync);
  };

  it("nobody else is: not who answered on the setup's last page, nor anybody whose setup was done before this version", async () => {
    const first = await show();
    expect(step()).toBeNull();
    first.unmount();
    askAboutLogin(true);
    askAboutLogin(false);
    await show();
    expect(step()).toBeNull();
  });

  it("nor an account that used the app before", async () => {
    askAboutLogin(true);
    decideFirstDay(ACCOUNT, false);
    await show();
    expect(step()).toBeNull();
  });

  it.each([["Turn on", [{ patch: { autostart: true } }]], ["Not now", []]] as const)("%s is an answer for good", async (answer, saved) => {
    askAboutLogin(true);
    const first = await show();
    await press(answer);
    expect(callsOf("update_settings")).toEqual(saved);
    if (answer === "Turn on") expect(step()).toHaveClass("el-step--done");
    else expect(step()).toBeNull();
    first.unmount();
    await show();
    expect(step()).toBeNull();
  });

  it("turned on in the settings meanwhile, that was the yes: turned off again there, nobody is asked", async () => {
    askAboutLogin(true);
    respond("get_settings", makeSettings({ autostart: true }));
    const first = render(<LibraryTop synced status={makeStatus()} items={[]} onSetup={vi.fn()} onReadyCheck={vi.fn()} account={ACCOUNT} />);
    await act(flushAsync);
    expect(step()).toHaveClass("el-step--done");
    first.unmount();
    await show();
    expect(step()).toBeNull();
  });

  it("when Windows keeps it off, or it can't be saved, the step stays and says so", async () => {
    askAboutLogin(true);
    await show(false, "windows");
    await press("Turn on");
    expect(step()).not.toHaveClass("el-step--done");
    expect(within(step()!).getByRole("alert")).toHaveTextContent("Off: turn on EchoLedger in Windows Settings");
    fail("update_settings", "No.");
    await press("Turn on");
    expect(within(step()!).getByRole("alert")).toHaveTextContent("No.");
  });
});

describe("the top of the Library on the first day", () => {
  const show = async (over: Partial<Parameters<typeof LibraryTop>[0]> = {}) => {
    const props = {
      synced: true,
      status: makeStatus({ platform: "macos", autoMode: false }), items: [] as ReturnType<typeof makeItem>[],
      onSetup: vi.fn(), onReadyCheck: vi.fn(), onRecord: vi.fn(), onAutoRecord: vi.fn(), onCoach: vi.fn(), onPlan: vi.fn(), account: ACCOUNT as string | null, ...over,
    };
    const view = render(<LibraryTop {...props} />);
    await act(flushAsync);
    return Object.assign(props, view);
  };

  it("an account already using the app (set up, with recordings) sees no card after the update, and never the question", async () => {
    respond("ready_last", { ready: true, checkedAt: "2026-12-18T10:00:00Z", checks: [] });
    respond("permissions_status", { microphone: "allowed", systemAudio: "allowed", screen: "allowed", browserAutomation: true, platform: "macos" });
    const done = await show({ items: [makeItem("a")] });
    expect(screen.queryByRole("region", { name: "Get started" })).toBeNull();
    expect(screen.queryByRole("group", { name: "What will you use EchoLedger for?" })).toBeNull();
    expect(firstDay(ACCOUNT).eligible).toBe(false);
    done.unmount();
    // Later, with setup broken again (a permission taken back): the old three steps only, no question, no sample.
    respond("permissions_status", { microphone: "denied", systemAudio: "allowed", screen: "allowed", browserAutomation: true, platform: "macos" });
    await show({ items: [makeItem("a")] });
    expect(screen.queryByRole("group", { name: "What will you use EchoLedger for?" })).toBeNull();
    expect(within(screen.getByRole("list", { name: "Get started" })).getAllByRole("listitem").map((li) => li.querySelector(".el-step__title")?.textContent))
      .toEqual(["Allow the microphone and system audio", "Pass the Ready check", "Make a test recording"]);
  });

  it("an account with a recording but setup not finished is not on its first day either", async () => {
    await show({ items: [makeItem("a")] });
    expect(screen.queryByRole("group", { name: "What will you use EchoLedger for?" })).toBeNull();
    expect(screen.queryByText("Explore a sample recording")).toBeNull();
    expect(firstDay(ACCOUNT).eligible).toBe(false);
  });

  it("on Windows, where the microphone is allowed from the start, a new account is asked too; one that passed the Ready check is not", async () => {
    respond("permissions_status", { microphone: "allowed", browserAutomation: false, platform: "windows", missing: [] });
    const status = makeStatus({ platform: "windows", autoMode: false });
    const fresh = await show({ status });
    expect(screen.getByRole("group", { name: "What will you use EchoLedger for?" })).toBeInTheDocument();
    expect(firstDay(ACCOUNT).eligible).toBe(true);
    fresh.unmount();
    respond("ready_last", { ready: true, checkedAt: "2026-12-18T10:00:00Z", checks: [] });
    const used = firstDayAccount("https://ledger.example.com", "bilal@example.test");
    await show({ status, account: used });
    expect(screen.queryByRole("group", { name: "What will you use EchoLedger for?" })).toBeNull();
    expect(firstDay(used).eligible).toBe(false);
  });

  it("is kept for each account: another account on this computer gets its own first day", async () => {
    const first = await show();
    fireEvent.click(screen.getByRole("button", { name: /^Calls/ }));
    expect(localStorage.getItem(`${FIRST_DAY_PREFIX}:${ACCOUNT}`)).toContain("calls");
    first.unmount();
    const other = firstDayAccount("https://ledger.example.com", "bilal@example.test");
    await show({ account: other });
    expect(screen.getByRole("group", { name: "What will you use EchoLedger for?" })).toBeInTheDocument();
    expect(firstDay(other).useCase).toBeNull();
    expect(ACCOUNT).toBe("https://ledger.example.com|ayesha@example.test");
  });

  it("nothing of the first day until the account is known", async () => {
    await show({ account: null });
    expect(screen.queryByRole("group", { name: "What will you use EchoLedger for?" })).toBeNull();
    expect(screen.queryByText("Explore a sample recording")).toBeNull();
  });

  it("asks once what EchoLedger is for; the answer shapes Get started and is kept", async () => {
    const { unmount } = await show();
    const question = screen.getByRole("group", { name: "What will you use EchoLedger for?" });
    expect(within(question).getAllByRole("button").map((b) => b.querySelector(".el-first-day__choice-title")?.textContent)).toEqual(["Calls", "Meetings", "Interviews"]);
    fireEvent.click(within(question).getByRole("button", { name: /^Interviews/ }));
    expect(screen.queryByRole("group", { name: "What will you use EchoLedger for?" })).toBeNull();
    const steps = within(screen.getByRole("list", { name: "Get started" })).getAllByRole("listitem");
    expect(steps[0]).toHaveTextContent("Practice an interview");
    expect(firstDay(ACCOUNT).useCase).toBe("interviews");
    unmount();
    await show();
    expect(screen.queryByRole("group", { name: "What will you use EchoLedger for?" })).toBeNull();
  });

  it("Not now leaves the question for good and keeps Get started", async () => {
    await show();
    fireEvent.click(screen.getByRole("button", { name: "Not now" }));
    expect(screen.queryByRole("group", { name: "What will you use EchoLedger for?" })).toBeNull();
    expect(screen.getByRole("list", { name: "Get started" })).toBeInTheDocument();
    expect(firstDay(ACCOUNT).useCase).toBe("skipped");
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
    // As long as its transcript (the last line at 0:22), as on the phone.
    expect(dialog).toHaveTextContent("WhatsApp call with Bilal · 1 min");
    expect(dialog).toHaveTextContent("It isn't in your library");
    expect(callsOf("library_list")).toHaveLength(0);
    fireEvent.click(within(dialog).getByRole("button", { name: "Close" }));
    expect(step()).toHaveTextContent("Done");
    expect(firstDay(ACCOUNT).sample).toBe(true);
    // Done, it can still be opened again while the card shows.
    fireEvent.click(within(step()).getByRole("button", { name: "Open" }));
    expect(screen.getByRole("dialog", { name: "Sample recording" })).toBeInTheDocument();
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

  it("a new account from the app may start its free trial: the offer's line, and its button opens the console's trial page", async () => {
    const offer = { url: "https://ledger.example.com/app/trial", days: 7, plan: "pro" };
    const plans = [{ ...makeEntitlements().plans[0], key: "pro", name: "Pro" }];
    resetEntitlementsForTests(makeEntitlements({ plan: { ...makeEntitlements().plan!, trial_offer: offer }, plans }));
    respond("server_page_open", null);
    respond("entitlements_get", makeEntitlements());
    const p = await show();
    expect(screen.getByTestId("trial-offer-line")).toHaveTextContent("Everything in Pro for 7 days. No payment needed.");
    fireEvent.click(screen.getByRole("button", { name: "Start your free trial" }));
    await act(flushAsync);
    // Its own server's page, never an address the answer carried.
    expect(callsOf("server_page_open")).toEqual([{ page: "app/trial", serverUrl: null }]);
    // Back from the browser: the plan is read again, so a started trial shows.
    await act(async () => { window.dispatchEvent(new Event("focus")); await flushAsync(); });
    expect(callsOf("entitlements_get").length).toBeGreaterThan(0);
    p.unmount();
    // No offer while a trial runs (its days-left line instead), after one, or from an older server.
    resetEntitlementsForTests(makeEntitlements({ plan: { ...makeEntitlements().plan!, key: "pro", name: "Pro", trial: { days_left: 5, after: "free" }, trial_offer: offer } }));
    const running = await show();
    expect(screen.queryByTestId("trial-offer-line")).toBeNull();
    expect(screen.getByTestId("trial-line")).toBeInTheDocument();
    running.unmount();
    resetEntitlementsForTests(makeEntitlements({ plan: { ...makeEntitlements().plan!, trial_offer: null } }));
    await show();
    expect(screen.queryByTestId("trial-offer-line")).toBeNull();
  });

  it("the trial offer in Urdu", async () => {
    await act(() => setLanguage("ur"));
    resetEntitlementsForTests(makeEntitlements({ plan: { ...makeEntitlements().plan!, trial_offer: { url: "https://ledger.example.com/app/trial", days: 7, plan: "pro" } } }));
    await show();
    expect(screen.getByTestId("trial-offer-line").textContent?.replace(/[\u2066-\u2069]/g, "")).toContain("کی ہر سہولت 7 دن کے لیے۔ کوئی ادائیگی نہیں چاہیے۔");
    expect(screen.getByRole("button", { name: "اپنی مفت آزمائش شروع کریں" })).toBeInTheDocument();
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

describe("the first day waits for the server's list", () => {
  const top = () => ({ status: makeStatus({ platform: "macos", autoMode: false }), onSetup: vi.fn(), onReadyCheck: vi.fn(), onActivity: vi.fn(), account: ACCOUNT });
  const QUESTION = { name: "What will you use EchoLedger for?" };
  beforeEach(() => {
    resetSyncClock();
    respond("skipped_list", []);
    respond("library_folder", []);
    respond("clients_list", { data: [] });
  });

  it("a new computer whose local list is empty, then the server's recordings come: not a first day, never the question", async () => {
    respond("library_list", []);
    let answer: (items: unknown) => void = () => undefined;
    respondWith("library_refresh", () => new Promise((resolve) => { answer = resolve; }));
    render(<LibraryV2 top={top()} />);
    await act(flushAsync);
    await act(flushAsync);
    // Empty here, and the server not heard yet: nothing decided, nothing asked.
    expect(screen.queryByRole("group", QUESTION)).toBeNull();
    expect(screen.queryByText("Explore a sample recording")).toBeNull();
    expect(firstDay(ACCOUNT).eligible).toBeNull();
    await act(async () => answer([makeItem("server-1")]));
    await act(flushAsync);
    expect(firstDay(ACCOUNT).eligible).toBe(false);
    expect(screen.queryByRole("group", QUESTION)).toBeNull();
  });

  it("a sync that fails decides nothing", async () => {
    respond("library_list", []);
    fail("library_refresh", "The server can't be reached.");
    render(<LibraryV2 top={top()} />);
    await act(flushAsync);
    await act(flushAsync);
    expect(firstDay(ACCOUNT).eligible).toBeNull();
    expect(screen.queryByRole("group", QUESTION)).toBeNull();
  });

  it("an empty server list on a new account: its first day", async () => {
    respond("library_list", []);
    respond("library_refresh", []);
    render(<LibraryV2 top={top()} />);
    await act(flushAsync);
    await act(flushAsync);
    expect(firstDay(ACCOUNT).eligible).toBe(true);
    expect(screen.getByRole("group", QUESTION)).toBeInTheDocument();
  });
});

describe("a practice interview ticks its step", () => {
  it("starting one from Practice an interview", async () => {
    respond("assist_prep_save", { id: "pr1", status: "draft", documents: [] });
    respond("assist_start", { session_id: "s1" });
    respond("assist_preps_list", []);
    activateFirstDay(ACCOUNT);
    render(<PrepScreen projects={[]} practice onBack={vi.fn()} onStarted={vi.fn()} />);
    await act(flushAsync);
    expect(firstDay(ACCOUNT).practice).toBe(false);
    fireEvent.click(screen.getByRole("button", { name: "Start now" }));
    await act(flushAsync);
    await act(flushAsync);
    expect(firstDay(ACCOUNT).practice).toBe(true);
    markFirstDay("practice");
    expect(firstDay(ACCOUNT).practice).toBe(true);
  });
});
