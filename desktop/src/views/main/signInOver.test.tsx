// Somebody signs in over the account that is there, without a sign-out (a link, a code): the core says the new status and sends no new
// lists, so the window itself has to forget the one before.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, renderHook, screen } from "@testing-library/react";
import MainApp from "./MainApp";
import { openChangePlan } from "../../lib/planChange";
import { openUpgradeSheet, useEntitlements } from "../../lib/entitlements";
import { SYNC_NOW_EVENT } from "../../lib/nativeFeel";
import { openFreeUp } from "../../lib/storage";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeEntitlements, makeItem, makePendingItem, makeSettings, makeStatus, makeTranscript, makeUploadItem } from "../../test/fixtures";
import { forgetUnsavedLines } from "../../v2/library/unsavedLines";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const V2 = { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true }, ui_classic: false, ui_design: null, ui_heard: true };
const LOOKS: [string, unknown][] = [["new", V2], ["classic", { ui_flags: {}, ui_classic: true, ui_design: null, ui_heard: true }]];

async function open(flags: unknown) {
  respond("app_status", makeStatus());
  respond("ui_flags", flags);
  respond("library_list", [makeItem("a", { title: "Zoom with Acme" })]);
  respond("library_refresh", [makeItem("a", { title: "Zoom with Acme" })]);
  respond("get_settings", makeSettings());
  respond("list_clients", { data: [{ id: "c1", name: "Acme, unpaid", sessions_count: 2, parent_id: null, pinned: true, archived_at: null }] });
  respond("bin_list", { data: [] });
  respond("mic_users", []);
  respond("session_detail", {});
  respond("pending_list", [makePendingItem("p1", { title: "Call with Bilal's wife" })]);
  respond("upload_list", [makeUploadItem("u1", { imported: true, title: "Salary of Bilal", state: "failed", lastError: "x" })]);
  render(<MainApp />);
  await screen.findByText("Salary of Bilal", undefined, { timeout: 20_000 });
}

const width = window.innerWidth;
const wide = (to: number) => Object.defineProperty(window, "innerWidth", { configurable: true, value: to });
beforeEach(() => { resetTauriMock(); window.localStorage.clear(); });
afterEach(() => wide(width));

/** The core's status from now on, told and asked for. */
const becomes = (status: ReturnType<typeof makeStatus>) => {
  respond("app_status", status);
  return act(() => emitEvent("app:status", status));
};

/** As the core answers from now on: no title, and whom it waits for. It sends no "uploads:changed" for a sign-in. */
async function signsInOver({ said = "App lock is off after a new sign-in. You can set a PIN in Settings.", slow = false }: { said?: string | null; slow?: boolean } = {}) {
  respond("upload_list", [makeUploadItem("u1", { imported: true, title: null, state: "failed", heldFor: "ayesha@example.test" })]);
  respond("pending_list", [makePendingItem("p1", { title: null, someoneElses: true })]);
  // `slow`: the new one's list doesn't come for a while, and nothing puts right what should not be there.
  for (const list of ["library_list", "library_refresh"]) respondWith(list, () => (slow ? new Promise(() => undefined) : []));
  respond("list_clients", { data: [] });
  if (said) await act(() => emitEvent("app:toast", { text: said, ofSignIn: true }));
  await becomes(makeStatus({ signIn: "sign-in-2" }));
}
const LAST_ONES = /Salary of Bilal|Bilal's wife|Zoom with Acme|Acme, unpaid/;

describe("somebody signs in over the account that is there, with the Library open", () => {
  it.each(LOOKS)("%s look: nothing names a file, a call, a project or a recording of the one before", async (_, flags) => {
    await open(flags);
    expect(document.body.textContent).toMatch(LAST_ONES);
    await signsInOver();
    expect(document.body.textContent, "not for one moment under the new name").not.toMatch(LAST_ONES);
    await act(flushAsync);
    await act(flushAsync);
    expect(document.body.textContent).not.toMatch(LAST_ONES);
    expect(screen.getByText("App lock is off after a new sign-in. You can set a PIN in Settings."), "what was just said stays").toBeInTheDocument();
  });

  it.each(LOOKS)("%s look: the recording that stood open, kept for the window's next opening too, is not asked for", async (_, flags) => {
    respond("main_view_get", JSON.stringify({ tab: "library", recordingId: "a", scroll: {} }));
    await open(flags).catch(() => undefined);
    await vi.waitFor(() => expect(callsOf("session_detail").map(({ id }) => id)).toContain("a"));
    const before = callsOf("session_detail").length;
    await signsInOver({ slow: true });
    await act(flushAsync);
    await act(flushAsync);
    expect(callsOf("session_detail")).toHaveLength(before);
    await vi.waitFor(() => expect(JSON.parse(callsOf("main_view_set").at(-1)!.view as string)).toMatchObject({ tab: "library", recordingId: null }));
  });

  it("what was said of one of its recordings goes with it, and so does what the status line counts", async () => {
    wide(1440);
    await open(V2);
    const now = new Date().toISOString();
    respond("library_list", [makeItem("b", { title: "Zoom with Acme", status: "processing", started_at: now, updated_at: now, transcript: { final_status: "processing", final_transcript_id: null, live_available: false, preview: null } })]);
    await act(() => emitEvent("library:updated", 1));
    await act(flushAsync);
    respond("upload_list", []);
    await act(() => emitEvent("uploads:changed", null));
    await screen.findByText("Transcribing 1 recording…");
    await act(() => emitEvent("app:toast", "Your call with Bilal is ready"));
    screen.getByText("Your call with Bilal is ready");
    await signsInOver({ said: null, slow: true });
    for (let i = 0; i < 4; i++) {
      expect(document.body.textContent).not.toMatch(/Your call with Bilal|Transcribing/);
      await act(flushAsync);
    }
  });

  it("neither the sheets that were open nor the plan are the next one's", async () => {
    respond("entitlements_get", makeEntitlements());
    await open(V2);
    const plan = renderHook(() => useEntitlements()).result;
    await vi.waitFor(() => expect(plan.current).toBeTruthy());
    await act(() => { openUpgradeSheet("views"); openChangePlan("free"); openFreeUp(); });
    await act(flushAsync);
    expect(screen.queryAllByRole("dialog").length).toBeGreaterThan(0);
    respondWith("entitlements_get", () => new Promise(() => undefined));
    await signsInOver({ said: null });
    await act(flushAsync);
    expect(screen.queryAllByRole("dialog")).toEqual([]);
    expect(plan.current, "not read yet").toBeUndefined();
  });

  it("a list that was on its way for the one before is not the next one's, who asks for their own", async () => {
    await open(V2);
    const answers: ((v: unknown) => void)[] = [];
    const asksAgain = () => respondWith("library_refresh", () => new Promise((resolve) => answers.push(resolve)));
    asksAgain();
    act(() => void window.dispatchEvent(new Event(SYNC_NOW_EVENT)));
    await act(flushAsync);
    expect(answers).toHaveLength(1);
    respond("upload_list", []);
    respond("pending_list", []);
    respond("library_list", []);
    respond("list_clients", { data: [] });
    await becomes(makeStatus({ signIn: "sign-in-2" }));
    await act(flushAsync);
    await vi.waitFor(() => expect(answers.length, "their own").toBeGreaterThan(1));
    await act(async () => answers[0]!([makeItem("a", { title: "Zoom with Acme" })]));
    await act(flushAsync);
    expect(document.body.textContent).not.toMatch(LAST_ONES);
  });

  it("labels that were asked for before the sign-in are not the next one's", async () => {
    wide(1440);
    await open({ ...V2, ui_flags: { ...V2.ui_flags, labels_v2: true } });
    const answers: ((v: unknown) => void)[] = [];
    respondWith("lists_get", () => new Promise((resolve) => answers.push(resolve)));
    await act(() => emitEvent("library:updated", 1));
    await act(flushAsync);
    const before = answers.length;
    await signsInOver({ said: null });
    await act(flushAsync);
    await act(async () => answers.slice(0, before).forEach((a) => a([{ key: "secret label", name: "Secret label", color: "red", count: 1 }])));
    expect(before).toBeGreaterThan(0);
    expect(document.body.textContent).not.toContain("Secret label");
  });

  it("does not start anew for the same sign-in, nor for the first one", async () => {
    await open(V2);
    const row = screen.getByText("Salary of Bilal");
    await becomes(makeStatus({ pendingUploads: 1 }));
    await act(flushAsync);
    expect(screen.getByText("Salary of Bilal")).toBe(row);
  });
});

describe("signed out first, then somebody else signs in", () => {
  const signsOut = async () => {
    await becomes(makeStatus({ paired: false, signIn: null }));
    await act(flushAsync);
  };
  const nextSignsIn = async () => {
    for (const list of ["upload_list", "pending_list", "library_list", "library_refresh"]) respond(list, []);
    respondWith("list_clients", () => Promise.reject("You're offline."));
    await becomes(makeStatus({ signIn: "sign-in-2" }));
  };

  it.each(LOOKS)("%s look: nothing of the one before, also while the new one's own can't be read", async (_, flags) => {
    wide(1440);
    await open(flags);
    await signsOut();
    expect(document.body.textContent).not.toMatch(LAST_ONES);
    await nextSignsIn();
    for (let i = 0; i < 4; i++) {
      expect(document.body.textContent).not.toMatch(LAST_ONES);
      await act(flushAsync);
    }
  });

  it("an answer that was on its way says nothing to the next one", async () => {
    await open(V2);
    const nobodyAsked: (v: unknown) => void = () => undefined;
    let answer = nobodyAsked;
    respondWith("list_clients", () => new Promise((resolve) => { answer = resolve; }));
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      await act(() => emitEvent("library:updated", 1));
      await act(() => vi.advanceTimersByTimeAsync(5_000));
    } finally {
      vi.useRealTimers();
    }
    const late = answer;
    expect(late, "the projects were asked for again").not.toBe(nobodyAsked);
    await signsOut();
    await nextSignsIn();
    await act(async () => late({ data: [{ id: "c1", name: "Acme, unpaid", sessions_count: 2, parent_id: null, pinned: true, archived_at: null }] }));
    await act(flushAsync);
    expect(document.body.textContent).not.toMatch(LAST_ONES);
  });

  it.each([["before the core's status", true], ["after it", false]])("the sign-in page's own word is read in the app (said %s)", async (_, first) => {
    await open(V2);
    await signsOut();
    for (const list of ["upload_list", "pending_list", "library_list", "library_refresh"]) respond(list, []);
    const next = makeStatus({ signIn: "sign-in-2" });
    let answer: (v: unknown) => void = () => undefined;
    respond("auth_start", { account: "existing", methods: ["password"], signUp: true });
    respondWith("sign_in_password", () => new Promise((resolve) => { answer = resolve; }));
    fireEvent.change(await screen.findByLabelText(/^Email/), { target: { value: "ayesha@example.test" } });
    fireEvent.click(screen.getByRole("button", { name: "Continue" }));
    await act(flushAsync);
    fireEvent.change(await screen.findByLabelText(/^Password/), { target: { value: "a long password" } });
    fireEvent.click(screen.getByRole("button", { name: "Sign in" }));
    await act(flushAsync);
    if (!first) await becomes(next);
    respond("app_status", next);
    await act(async () => answer({ result: "signed_in", status: next }));
    await act(flushAsync);
    if (first) await becomes(next);
    await act(flushAsync);
    expect(screen.getByText("Signed in. Your library will sync now.")).toBeInTheDocument();
  });

  it("the last words stay on the sign-in page, and are gone once somebody is signed in; what the sign-in itself says stays", async () => {
    await open(V2);
    await act(() => emitEvent("app:error", "Salary of Bilal could not be sent"));
    await signsOut();
    screen.getByText("Salary of Bilal could not be sent");
    await nextSignsIn();
    expect(document.body.textContent).not.toMatch(LAST_ONES);
    await act(() => emitEvent("app:toast", { text: "App lock is off after a new sign-in.", ofSignIn: true }));
    await becomes(makeStatus({ signIn: "sign-in-3" }));
    await act(flushAsync);
    screen.getByText("App lock is off after a new sign-in.");
  });
});

describe("what is being typed, and what is said on the sign-in page, when the account goes", () => {
  const typing = async () => {
    forgetUnsavedLines();
    wide(1440);
    const item = makeItem("a", { title: "Salary of Bilal" });
    respond("app_status", makeStatus());
    respond("ui_flags", V2);
    for (const list of ["library_list", "library_refresh"]) respond(list, [item]);
    respond("get_settings", makeSettings());
    respond("list_clients", { data: [] });
    respond("bin_list", { data: [] });
    respond("mic_users", []);
    respond("pending_list", []);
    respond("upload_list", []);
    respond("session_detail", item);
    respond("transcript_detail", makeTranscript({ id: "tr-a", segments: [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 4_000, text: "Hello, this is Sam." }] }));
    render(<MainApp />);
    const title = (await screen.findAllByText("Salary of Bilal", undefined, { timeout: 20_000 }))[0]!;
    fireEvent.click(title.closest("li, tr")!.querySelector<HTMLElement>(".el-rec__hit, [data-row-id]") ?? title);
    fireEvent.click(await screen.findByRole("button", { name: "Edit text" }));
    await act(flushAsync);
    const line = screen.queryAllByRole("button", { name: /^Edit line/ })[0];
    if (line) fireEvent.click(line);
    const box = screen.getAllByRole("textbox").find((b) => (b as HTMLTextAreaElement).value === "Hello, this is Sam.")!;
    act(() => box.focus());
    fireEvent.change(box, { target: { value: "Pay Bilal 90,000" } });
    respondWith("transcript_edit", () => Promise.reject("This computer isn't signed in."));
    for (const list of ["library_list", "library_refresh"]) respond(list, []);
  };
  it.each(["over", "after a sign-out"])("a line that is being typed names its recording to nobody else (%s)", async (way) => {
    await typing();
    if (way !== "over") await becomes(makeStatus({ paired: false, signIn: null }));
    await act(flushAsync);
    await becomes(makeStatus({ signIn: "sign-in-2" }));
    for (let i = 0; i < 4; i++) await act(flushAsync);
    expect(document.body.textContent).not.toMatch(LAST_ONES);
  });
  it("what was said of the one before while nobody was signed in is gone once somebody is", async () => {
    await open(V2);
    await becomes(makeStatus({ paired: false, signIn: null }));
    await act(flushAsync);
    await act(() => emitEvent("app:error", "Salary of Bilal could not be sent"));
    for (const list of ["upload_list", "pending_list", "library_list", "library_refresh"]) respond(list, []);
    respond("list_clients", { data: [] });
    await becomes(makeStatus({ signIn: "sign-in-2" }));
    await act(flushAsync);
    expect(document.body.textContent).not.toMatch(LAST_ONES);
  });
});
