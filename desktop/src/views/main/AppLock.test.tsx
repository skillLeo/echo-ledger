import { beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import MainApp from "./MainApp";
import { activityReporter, LockScreen, SYSTEM_LABEL, systemUnlockName } from "./LockScreen";
import { DevicesPage, LockPage, SignInActivityPage, eventLine } from "./SecuritySettings";
import type { LockStatus } from "../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makeSettings, makeStatus } from "../../test/fixtures";
import { answerConfirm, confirmAsked } from "../../test/confirm";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const lockStatus = (overrides: Partial<LockStatus> = {}): LockStatus => ({ enabled: true, locked: true, hasPin: true, osMethod: null, retryAfterSeconds: 0, ...overrides });

beforeEach(() => resetTauriMock());

describe("activity reporting", () => {
  it("tells the core at most every 30 seconds", () => {
    let t = 0;
    const send = vi.fn();
    const report = activityReporter(send, 30_000, () => t);
    report();
    t = 10_000;
    report();
    t = 30_000;
    report();
    expect(send).toHaveBeenCalledTimes(2);
  });
});

describe("lock screen (B16)", () => {
  it("unlocks with the PIN and keeps digits only", async () => {
    respond("lock_unlock_pin", lockStatus({ locked: false }));
    const onUnlocked = vi.fn();
    render(<LockScreen status={lockStatus()} onUnlocked={onUnlocked} onForgotten={vi.fn()} />);
    expect(screen.getByRole("heading", { name: "EchoLedger is locked" })).toBeInTheDocument();
    expect(screen.getByText("Recording and uploads keep running while the app is locked.")).toBeInTheDocument();
    const box = screen.getByLabelText("PIN");
    fireEvent.change(box, { target: { value: "12a34" } });
    expect(box).toHaveValue("1234");
    fireEvent.click(screen.getByRole("button", { name: "Unlock" }));
    await waitFor(() => expect(onUnlocked).toHaveBeenCalledWith(lockStatus({ locked: false })));
    expect(callsOf("lock_unlock_pin")).toEqual([{ pin: "1234" }]);
  });

  it("says when the PIN is wrong or tries must wait, and clears the box", async () => {
    fail("lock_unlock_pin", "That PIN is not right.");
    render(<LockScreen status={lockStatus()} onUnlocked={vi.fn()} onForgotten={vi.fn()} />);
    fireEvent.change(screen.getByLabelText("PIN"), { target: { value: "9999" } });
    fireEvent.click(screen.getByRole("button", { name: "Unlock" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("That PIN is not right.");
    expect(screen.getByLabelText("PIN")).toHaveValue("");
  });

  it("asks Windows Hello straight away and offers it again", async () => {
    let answers = [lockStatus(), lockStatus({ locked: false })];
    respondWith("lock_unlock_os", () => answers.shift());
    const onUnlocked = vi.fn();
    render(<LockScreen status={lockStatus({ osMethod: "windows_hello" })} onUnlocked={onUnlocked} onForgotten={vi.fn()} />);
    expect(await screen.findByRole("alert")).toHaveTextContent("Not verified. Try again or use your PIN.");
    fireEvent.click(screen.getByRole("button", { name: "Use Windows Hello" }));
    await waitFor(() => expect(onUnlocked).toHaveBeenCalled());
    expect(callsOf("lock_unlock_os")).toHaveLength(2);
    answers = [];
  });

  it("offers Touch ID by name on a Mac", async () => {
    respond("lock_unlock_os", lockStatus());
    render(<LockScreen status={lockStatus({ osMethod: "touch_id", hasPin: false })} onUnlocked={vi.fn()} onForgotten={vi.fn()} />);
    expect(screen.getByRole("button", { name: "Use Touch ID" })).toBeInTheDocument();
    expect(screen.queryByLabelText("PIN")).not.toBeInTheDocument();
    await flushAsync();
  });
});

describe("a forgotten PIN", () => {
  const FORGOT = "You will be signed out. Sign in again, then set a new PIN. Recordings that wait for their upload stay on this computer.";

  it("says what it costs, and signs out only after that", async () => {
    const out = makeStatus({ paired: false });
    respond("lock_forgotten", out);
    const onForgotten = vi.fn();
    // Also where the PIN can't be read and the computer has no check of its own: there is always a way in.
    render(<LockScreen status={lockStatus({ hasPin: false })} onUnlocked={vi.fn()} onForgotten={onForgotten} />);
    expect(screen.queryByText(FORGOT)).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Forgot your PIN?" }));
    expect(screen.getByText(FORGOT)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    expect(screen.queryByText(FORGOT)).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Forgot your PIN?" }));
    expect(callsOf("lock_forgotten")).toHaveLength(0);
    fireEvent.click(screen.getByRole("button", { name: "Sign out" }));
    await waitFor(() => expect(onForgotten).toHaveBeenCalledWith(out));
  });

  it("a sign-out that fails says why, and the app stays locked", async () => {
    fail("lock_forgotten", "The keychain is busy.");
    const onForgotten = vi.fn();
    render(<LockScreen status={lockStatus()} onUnlocked={vi.fn()} onForgotten={onForgotten} />);
    fireEvent.click(screen.getByRole("button", { name: "Forgot your PIN?" }));
    fireEvent.click(screen.getByRole("button", { name: "Sign out" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("The keychain is busy.");
    expect(onForgotten).not.toHaveBeenCalled();
  });
});

describe("the main window follows the lock", () => {
  beforeEach(() => {
    respond("app_status", makeStatus());
    respond("library_list", [makeItem("a", { title: "Zoom with Acme" })]);
    respond("library_refresh", [makeItem("a", { title: "Zoom with Acme" })]);
    respond("get_settings", makeSettings());
    respond("list_clients", { data: [] });
    respond("mic_users", []);
    respond("lock_touch", undefined);
  });

  it("shows only the lock screen while locked and the app again once unlocked", async () => {
    respond("lock_status", lockStatus());
    render(<MainApp />);
    expect(await screen.findByRole("heading", { name: "EchoLedger is locked" })).toBeInTheDocument();
    expect(screen.queryByText("Zoom with Acme")).not.toBeInTheDocument();

    await emitEvent("lock:changed", lockStatus({ locked: false }));
    expect(await screen.findByText("Zoom with Acme")).toBeInTheDocument();
    await emitEvent("lock:changed", lockStatus({ locked: true }));
    expect(await screen.findByRole("heading", { name: "EchoLedger is locked" })).toBeInTheDocument();
  });

  it("a forgotten PIN leads to the sign-in page", async () => {
    respond("lock_status", lockStatus());
    respond("lock_forgotten", makeStatus({ paired: false }));
    render(<MainApp />);
    fireEvent.click(await screen.findByRole("button", { name: "Forgot your PIN?" }));
    respond("lock_status", lockStatus({ enabled: false, locked: false, hasPin: false }));
    respond("app_status", makeStatus({ paired: false }));
    fireEvent.click(screen.getByRole("button", { name: "Sign out" }));
    await flushAsync();
    await emitEvent("lock:changed", lockStatus({ enabled: false, locked: false, hasPin: false }));
    expect(screen.queryByRole("heading", { name: "EchoLedger is locked" })).not.toBeInTheDocument();
    expect(screen.queryByText("Zoom with Acme")).not.toBeInTheDocument();
    expect(await screen.findByRole("button", { name: "Continue" })).toBeInTheDocument();
  });

  it("reports use to reset the lock timer", async () => {
    respond("lock_status", lockStatus({ locked: false }));
    render(<MainApp />);
    await screen.findByText("Zoom with Acme");
    fireEvent.keyDown(window, { key: "a" });
    fireEvent.pointerDown(window);
    expect(callsOf("lock_touch")).toHaveLength(1);
  });
});

describe("privacy & security settings", () => {
  const run = vi.fn(async <T,>(fn: () => Promise<T>) => {
    try {
      return await fn();
    } catch {
      return undefined;
    }
  });
  const overview = {
    devices: [
      { id: "d1", name: "Work laptop", platform: "windows", app_version: "1.1.0", last_seen_at: "2026-10-28T09:00:00Z", paired_at: null, current: true },
      { id: "d2", name: "Old phone", platform: "android", app_version: "1.0.0", last_seen_at: null, paired_at: null, current: false },
    ],
    events: [{ id: 2, event: "session_deleted", label: "Recording deleted", summary: "Recording deleted: Acme kickoff", actor: "device" as const, device: "Old phone", at: "2026-10-28T09:00:00Z" }],
  };

  beforeEach(() => {
    run.mockClear();
    respond("security_overview", overview);
  });

  it("describes who did each audited action", () => {
    expect(eventLine({ summary: "Signed in", actor: "web", device: null })).toBe("Signed in, Console");
    expect(eventLine({ summary: "Recording deleted", actor: "device", device: null })).toBe("Recording deleted, A device");
    expect(eventLine({ summary: "Recording deleted", actor: "system", device: null })).toBe("Recording deleted, EchoLedger");
  });

  it("sets a PIN in its dialog, then turns the lock on and picks when it locks", async () => {
    respond("lock_status", lockStatus({ locked: false, enabled: false, hasPin: false }));
    respond("lock_set_pin", lockStatus({ locked: false, enabled: false, hasPin: true }));
    const patch = vi.fn(async () => true);
    render(<LockPage settings={makeSettings({ appLock: true })} patch={patch} run={run} platform="windows" />);
    expect(await screen.findByText(/Set a PIN first/)).toBeInTheDocument();
    expect(document.getElementById("setting-lock.pin")).toHaveTextContent("PINNot set");
    fireEvent.click(screen.getByRole("button", { name: /^PIN/ }));
    const dialog = screen.getByRole("dialog", { name: "Set PIN" });
    fireEvent.change(within(dialog).getByLabelText("PIN (4–12 digits)"), { target: { value: "2468" } });
    fireEvent.change(within(dialog).getByLabelText("Repeat the PIN"), { target: { value: "2469" } });
    expect(within(dialog).getByText("The PINs differ.")).toBeInTheDocument();
    expect(within(dialog).getByRole("button", { name: "Set PIN" })).toBeDisabled();
    fireEvent.change(within(dialog).getByLabelText("Repeat the PIN"), { target: { value: "2468" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Set PIN" }));
    await waitFor(() => expect(callsOf("lock_set_pin")).toEqual([{ pin: "2468" }]));
    await waitFor(() => expect(document.getElementById("setting-lock.pin")).toHaveTextContent("PINSet"));
    fireEvent.click(screen.getByRole("switch", { name: "App lock" }));
    fireEvent.change(screen.getByLabelText("Lock after"), { target: { value: "15" } });
    expect(patch.mock.calls).toEqual([[{ appLock: false }], [{ lockAfterMinutes: 15 }]]);
    respond("lock_now", lockStatus());
    fireEvent.click(screen.getByRole("button", { name: "Lock now" }));
    await waitFor(() => expect(callsOf("lock_now")).toHaveLength(1));
  });

  it("while it is on, off and a new PIN ask for the PIN of now or the computer's own check first", async () => {
    respond("lock_status", lockStatus({ locked: false, osMethod: "windows_hello" }));
    const patch = vi.fn(async () => true);
    render(<LockPage settings={makeSettings({ appLock: true })} patch={patch} run={run} platform="windows" />);
    await screen.findByText(/Windows Hello or your PIN unlocks it/);
    fireEvent.click(screen.getByRole("switch", { name: "App lock" }));
    fail("lock_prove", "That PIN is not right.");
    const box = () => screen.getByRole("dialog", { name: "App lock" });
    fireEvent.change(within(box()).getByLabelText("Current PIN"), { target: { value: "9999" } });
    fireEvent.click(within(box()).getByRole("button", { name: "Turn off" }));
    expect(await within(box()).findByRole("alert")).toHaveTextContent("That PIN is not right.");
    expect(patch).not.toHaveBeenCalled();
    respond("lock_prove", true);
    fireEvent.click(within(box()).getByRole("button", { name: "Use Windows Hello" }));
    await waitFor(() => expect(patch).toHaveBeenCalledWith({ appLock: false }));
    expect(callsOf("lock_prove")).toEqual([{ pin: "9999" }, { pin: null }]);
    fireEvent.click(screen.getByRole("button", { name: /^PIN/ }));
    expect(screen.queryByRole("dialog", { name: "Change PIN" })).toBeNull();
    fireEvent.change(within(box()).getByLabelText("Current PIN"), { target: { value: "2468" } });
    fireEvent.click(within(box()).getByRole("button", { name: "Change PIN" }));
    expect(await screen.findByRole("dialog", { name: "Change PIN" })).toBeInTheDocument();
  });

  it("the lines name each system unlock by its own name, so new words on its button can't change a sentence", async () => {
    const labels = SYSTEM_LABEL as Record<string, string>;
    const kept = { ...labels };
    labels.touch_id = "Unlock with Touch ID";
    labels.windows_hello = "Sign in with Windows Hello";
    try {
      expect([systemUnlockName("touch_id", "macos"), systemUnlockName(null, "macos"), systemUnlockName(null, "windows"), systemUnlockName(null, "other")])
        .toEqual(["Touch ID", "Touch ID", "Windows Hello", null]);
      respond("lock_status", lockStatus({ locked: false, enabled: true, hasPin: false, osMethod: "touch_id" }));
      render(<LockPage settings={makeSettings({ appLock: true })} patch={vi.fn(async () => true)} run={run} platform="macos" />);
      expect(await screen.findByText("Touch ID or your PIN unlocks it. Recording keeps running while it's locked.")).toBeInTheDocument();
      expect(screen.getByText("Set a PIN first. It unlocks the app whenever Touch ID isn't available.")).toBeInTheDocument();
    } finally {
      Object.assign(labels, kept);
    }
  });

  it("the PIN line names this computer's own unlock only: Touch ID on a Mac, Windows Hello on Windows", async () => {
    const patch = vi.fn(async () => true);
    for (const [platform, mine, other] of [["macos", "Touch ID", "Windows Hello"], ["windows", "Windows Hello", "Touch ID"]] as const) {
      for (const osMethod of [null, platform === "macos" ? "touch_id" : "windows_hello"] as const) {
        respond("lock_status", lockStatus({ locked: false, enabled: false, hasPin: false, osMethod }));
        render(<LockPage settings={makeSettings({ appLock: true })} patch={patch} run={run} platform={platform} />);
        expect(await screen.findByText(`Set a PIN first. It unlocks the app whenever ${mine} isn't available.`)).toBeInTheDocument();
        expect(document.body).not.toHaveTextContent(other);
        cleanup();
      }
    }
    // A system with no unlock of its own: the PIN is the way in, and no system is named.
    respond("lock_status", lockStatus({ locked: false, enabled: false, hasPin: false }));
    render(<LockPage settings={makeSettings({ appLock: true })} patch={patch} run={run} platform="other" />);
    expect(await screen.findByText("Set a PIN first. It unlocks the app.")).toBeInTheDocument();
    expect(document.body).not.toHaveTextContent(/Touch ID|Windows Hello/);
  });

  it("lists devices, signs another one out after asking, and shows recent activity", async () => {
    respond("device_revoke", undefined);
    answerConfirm().mockReturnValue(true);
    render(<DevicesPage run={run} />);
    const list = await screen.findByRole("list", { name: "Signed-in devices" });
    expect(within(list).getByText("This computer")).toBeInTheDocument();
    expect(within(list).getAllByRole("button", { name: /^Sign out/ })).toHaveLength(1);
    fireEvent.click(within(list).getByRole("button", { name: "Sign out Old phone" }));
    expect(confirmAsked).toHaveBeenCalledWith("Sign out Old phone? It will need to sign in again.");
    await waitFor(() => expect(callsOf("device_revoke")).toEqual([{ id: "d2" }]));
    cleanup();
    render(<SignInActivityPage />);
    expect(await screen.findByRole("list", { name: "Recent activity" })).toHaveTextContent("Recording deleted: Acme kickoff, Old phone");
  });

  it("names platforms plainly and renames a device in a dialog (v1.6)", async () => {
    respond("device_rename", "Studio PC");
    render(<DevicesPage run={run} />);
    const list = await screen.findByRole("list", { name: "Signed-in devices" });
    expect(list).toHaveTextContent("Android phone");
    fireEvent.click(within(list).getByRole("button", { name: "Rename Work laptop" }));
    const dialog = screen.getByRole("dialog", { name: "Rename Work laptop" });
    const field = within(dialog).getByLabelText("Name") as HTMLInputElement;
    expect(field).toHaveFocus();
    expect(within(dialog).getByRole("button", { name: "Save" })).toBeDisabled();
    fireEvent.change(field, { target: { value: " Studio PC " } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(callsOf("device_rename")).toEqual([{ id: "d1", name: "Studio PC" }]));
    await waitFor(() => expect(callsOf("security_overview")).toHaveLength(2));
    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
  });

  it("leaves a rename with Cancel without sending anything", async () => {
    render(<DevicesPage run={run} />);
    const list = await screen.findByRole("list", { name: "Signed-in devices" });
    fireEvent.click(within(list).getByRole("button", { name: "Rename Old phone" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Cancel" }));
    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
    expect(callsOf("device_rename")).toHaveLength(0);
  });
});
