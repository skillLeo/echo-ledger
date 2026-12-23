import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { CheckReport, PermissionsStatus, ReadyReport } from "../../lib/ipc";
import { callsOf, fail, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { SetupHealth, currentStep, permissionKinds } from "./SetupHealth";
import { ALLOWED_BEFORE, CANNOT_TELL, SWITCH_OFF_ON, WINDOWS_CANNOT_TELL, WINDOWS_OFF, stepPlan } from "../../views/main/Permissions";
import MainApp from "../../views/main/MainApp";
import { makeItem, makeSettings, makeStatus } from "../../test/fixtures";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const MAC_PERMS: PermissionsStatus = { microphone: "allowed", systemAudio: "unknown", screen: "denied", browserAutomation: true, platform: "macos" };
const READY: ReadyReport = {
  ready: false,
  checkedAt: "2026-11-17T10:00:00Z",
  checks: [
    { id: "account", label: "Signed in", ok: true, detail: null, fix: null, advisory: false },
    { id: "other_side", label: "The other side of calls", ok: false, detail: "System audio is off, so a recording has only your voice.", fix: { label: "Allow system audio", action: "allow_system_audio" }, advisory: false },
    { id: "shortcuts", label: "Shortcuts", ok: false, detail: "Another app holds the keys of: Record now.", fix: { label: "Change shortcuts", action: "open_shortcuts" }, advisory: true },
  ],
};
const MAC: CheckReport = {
  items: [
    { key: "mic", title: "Microphone", state: "ok", detail: "MacBook Pro Microphone works.", fix: null },
    { key: "screen", title: "Screen recording", state: "off", detail: "Screen moments are paused.", fix: { label: "Open Screen Recording", settings: "screen" } },
  ],
  stopped: null, finishedAt: "2026-11-17T09:00:00Z", appVersion: "2.0.0", osVersion: "macOS 15.2", model: "MacBook Pro", sentAt: null,
};

beforeEach(() => {
  resetTauriMock();
  respond("permissions_status", MAC_PERMS);
  respond("ready_last", READY);
  respond("mac_check_last", MAC);
  respond("open_privacy_settings", null);
});

const show = async (platform: PermissionsStatus["platform"] = "macos") => {
  render(<SetupHealth platform={platform} />);
  await act(flushAsync);
};

describe("the permissions wizard", () => {
  it("asks for three permissions on a Mac and the microphone on Windows; the current step is the first not allowed", () => {
    expect(permissionKinds("macos")).toEqual(["microphone", "system_audio", "screen"]);
    expect(permissionKinds("windows")).toEqual(["microphone"]);
    expect(currentStep(MAC_PERMS, permissionKinds("macos"))).toBe("system_audio");
    expect(currentStep({ ...MAC_PERMS, systemAudio: "allowed", screen: "allowed" }, permissionKinds("macos"))).toBeNull();
  });

  it("shows the steps in order, done ones checked, and the current one with what it is for and Allow", async () => {
    respond("permission_request", { ...MAC_PERMS, systemAudio: "allowed" });
    await show();
    expect(screen.getByRole("status")).toHaveTextContent("1 thing to fix before calls are recorded");
    const steps = within(screen.getByRole("list", { name: "Permissions" })).getAllByRole("listitem");
    expect(steps).toHaveLength(3);
    expect(steps[0]).toHaveTextContent("MicrophoneAllowed");
    expect(steps[1]).toHaveAttribute("aria-current", "step");
    expect(within(steps[1]).getByText(/record the other side of a call/)).toBeInTheDocument();
    fireEvent.click(within(steps[1]).getByRole("button", { name: "Allow" }));
    await act(flushAsync);
    expect(callsOf("permission_request")).toEqual([{ kind: "system_audio" }]);
    const after = within(screen.getByRole("list", { name: "Permissions" })).getAllByRole("listitem");
    expect(after[2]).toHaveAttribute("aria-current", "step");
    fireEvent.click(within(after[2]).getByRole("button", { name: "Open System Settings" }));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "screen" }]);
  });

  it("a step that is not current opens on a press", async () => {
    await show();
    const steps = within(screen.getByRole("list", { name: "Permissions" })).getAllByRole("listitem");
    const head = within(steps[2]).getByRole("button", { expanded: false });
    fireEvent.click(head);
    expect(within(steps[2]).getByText(/Only for screen moments/)).toBeInTheDocument();
  });
});

describe("the one rule for a permission step (shared with the classic step)", () => {
  const steps = () => within(screen.getByRole("list", { name: "Permissions" })).getAllByRole("listitem");
  const buttonsOf = (el: HTMLElement) => within(el).getAllByRole("button").filter((b) => !b.hasAttribute("aria-expanded")).map((b) => b.textContent);

  it("when macOS cannot say: no guess, System Settings first", async () => {
    expect(stepPlan({ ...MAC_PERMS, canTellNotAsked: false }, "system_audio")).toMatchObject({ words: CANNOT_TELL, actions: ["settings", "allow"], main: "settings" });
    respond("permissions_status", { ...MAC_PERMS, canTellNotAsked: false });
    await show();
    const step = steps()[1];
    expect(step).toHaveTextContent(CANNOT_TELL);
    expect(step).not.toHaveTextContent(/Not asked/);
    expect(buttonsOf(step)).toEqual(["Open System Settings", "Allow"]);
    expect(within(step).getByRole("button", { name: "Open System Settings" })).toHaveClass("el-button--primary");
  });

  it("stuck after reopening: switch it off and on, never Quit & reopen again", async () => {
    expect(stepPlan({ ...MAC_PERMS, screen: "reopen", reopenDidNotApply: true }, "screen")).toMatchObject({ words: SWITCH_OFF_ON, actions: ["settings"] });
    expect(stepPlan({ ...MAC_PERMS, screen: "reopen" }, "screen")).toMatchObject({ actions: ["reopen"] });
    respond("permissions_status", { ...MAC_PERMS, systemAudio: "allowed", screen: "reopen", reopenDidNotApply: true });
    await show();
    const step = steps()[2];
    expect(step).toHaveTextContent(SWITCH_OFF_ON);
    expect(within(step).queryByRole("button", { name: /Quit/ })).toBeNull();
    expect(buttonsOf(step)).toEqual(["Open System Settings"]);
  });

  it("allowed before: says so and offers Allow, with System Settings as the main button", async () => {
    respond("permissions_status", { ...MAC_PERMS, allowedBefore: ["system_audio"] });
    respond("permission_request", { ...MAC_PERMS, systemAudio: "allowed" });
    await show();
    const step = steps()[1];
    expect(step).toHaveTextContent(ALLOWED_BEFORE);
    expect(buttonsOf(step)).toEqual(["Open System Settings", "Allow"]);
    expect(within(step).getByRole("button", { name: "Open System Settings" })).toHaveClass("el-button--primary");
    fireEvent.click(within(step).getByRole("button", { name: "Allow" }));
    await act(flushAsync);
    expect(callsOf("permission_request")).toEqual([{ kind: "system_audio" }]);
  });

  it("Windows: no Allow, Windows Settings by name, and no guess when Windows doesn't say", async () => {
    const win: PermissionsStatus = { microphone: "unknown", browserAutomation: false, platform: "windows" };
    expect(stepPlan(win, "microphone")).toMatchObject({ words: WINDOWS_CANNOT_TELL, actions: ["settings"], settingsLabel: "Open Windows Settings", showWhere: false });
    expect(stepPlan({ ...win, microphone: "denied" }, "microphone").words).toBe(WINDOWS_OFF);
    respond("permissions_status", win);
    await show("windows");
    const step = steps()[0];
    expect(step).toHaveTextContent("Windows doesn't say whether EchoLedger may use this. Check it in Windows Settings.");
    expect(step).not.toHaveTextContent(/Not asked|System Settings/);
    expect(buttonsOf(step)).toEqual(["Open Windows Settings"]);
    expect(within(step).queryByRole("button", { name: "Allow" })).toBeNull();
    fireEvent.click(within(step).getByRole("button", { name: "Open Windows Settings" }));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "microphone" }]);
  });
});

describe("the health checks", () => {
  it("lists the Ready check with words for each state and runs a fix", async () => {
    respond("ready_fix", { ...READY, ready: true, checks: READY.checks.map((c) => ({ ...c, ok: true, fix: null })) });
    await show();
    const ready = screen.getByRole("list", { name: "Ready check" });
    expect(within(ready).getAllByRole("listitem")[1]).toHaveAccessibleDescription(/Needs a fix System audio is off/);
    // An advisory row (calls are recorded whatever it says) is worth a look, not a fix the computer needs.
    expect(within(ready).getAllByRole("listitem")[2]).toHaveAccessibleDescription(/Worth a look Another app holds the keys of: Record now/);
    fireEvent.click(within(ready).getByRole("button", { name: "Allow system audio" }));
    await act(flushAsync);
    expect(callsOf("ready_fix")).toEqual([{ action: "allow_system_audio" }]);
    expect(screen.getByRole("status")).toHaveTextContent(/^Ready to record calls$/);
    expect(within(screen.getByRole("list", { name: "Ready check" })).queryByRole("button")).toBeNull();
  });

  it("shows the last Mac check with its fixes, and runs it again", async () => {
    respond("mac_check_run", { ...MAC, items: MAC.items.map((i) => ({ ...i, state: "ok" as const, fix: null })) });
    await show();
    const mac = screen.getByRole("list", { name: "Mac check" });
    expect(within(mac).getAllByRole("listitem")[1]).toHaveAccessibleDescription(/^Off Screen moments are paused\.$/);
    fireEvent.click(within(mac).getByRole("button", { name: "Open Screen Recording" }));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "screen" }]);
    fireEvent.click(screen.getByRole("button", { name: "Run again" }));
    await act(flushAsync);
    expect(callsOf("mac_check_run")).toHaveLength(1);
    expect(within(screen.getByRole("list", { name: "Mac check" })).queryByRole("button")).toBeNull();
  });

  it("Copy the report copies the diagnostic report on a Mac and on Windows, says so, and says why when it can't", async () => {
    respond("diagnostic_report_copy", null);
    await show();
    fireEvent.click(screen.getByRole("button", { name: "Copy the report" }));
    await act(flushAsync);
    expect(callsOf("diagnostic_report_copy")).toHaveLength(1);
    expect(within(screen.getByRole("region", { name: "Report for support" })).getByRole("status")).toHaveTextContent("Copied");
    expect(screen.getByRole("button", { name: "Copy the Mac check" })).toBeInTheDocument();
    document.body.innerHTML = "";
    respond("permissions_status", { ...MAC_PERMS, platform: "windows" });
    fail("diagnostic_report_copy", "The clipboard is busy.");
    await show("windows");
    fireEvent.click(screen.getByRole("button", { name: "Copy the report" }));
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("The clipboard is busy.");
    expect(screen.queryByRole("button", { name: "Copy the Mac check" })).toBeNull();
  });

  it("without a Mac check yet it offers to run one; Windows offers the Windows check", async () => {
    respond("mac_check_last", null);
    await show();
    expect(screen.getByRole("region", { name: "Run the Mac check" })).toBeInTheDocument();
    resetTauriMock();
    respond("permissions_status", { ...MAC_PERMS, platform: "windows", microphone: "denied" });
    respond("ready_last", READY);
    respond("mac_check_last", null);
    respond("mac_check_run", { ...MAC, platform: "windows", items: [{ key: "windows_version", title: "Windows version", state: "ok", detail: "Windows 11, build 26100.", fix: null }] });
    document.body.innerHTML = "";
    await show("windows");
    expect(screen.queryByRole("region", { name: "Mac check" })).toBeNull();
    expect(screen.getByRole("region", { name: "Windows check" })).toBeInTheDocument();
    expect(callsOf("mac_check_last")).toHaveLength(1);
    expect(within(screen.getByRole("list", { name: "Permissions" })).getAllByRole("listitem")).toHaveLength(1);
    fireEvent.click(screen.getByRole("button", { name: "Run Windows check" }));
    await act(flushAsync);
    expect(within(screen.getByRole("list", { name: "Windows check" })).getByText("Windows 11, build 26100.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Copy the Windows check" })).toBeInTheDocument();
  });
});

describe("the app with ui_v2.setup_health", () => {
  it("Settings › Setup & health opens the new page, and its back link returns to Settings", async () => {
    respond("app_status", makeStatus({ platform: "macos" }));
    respond("library_list", [makeItem("a")]);
    respond("library_refresh", [makeItem("a")]);
    respond("get_settings", makeSettings());
    respond("list_clients", { data: [] });
    respond("mic_users", []);
    respond("account_get", null);
    respond("storage_info", null);
    respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.settings": true, "ui_v2.setup_health": true } });
    render(<MainApp />);
    await act(flushAsync);
    await act(flushAsync);
    fireEvent.click(within(await screen.findByRole("navigation", { name: "Main" })).getByRole("button", { name: "Settings" }));
    await act(flushAsync);
    await act(flushAsync);
    fireEvent.click(await screen.findByRole("button", { name: "Setup & health" }));
    await act(flushAsync);
    await act(flushAsync);
    expect(await screen.findByRole("heading", { level: 1, name: "Setup & health" })).toBeInTheDocument();
    expect(screen.getByRole("list", { name: "Permissions" })).toBeInTheDocument();
    fireEvent.click(document.querySelector("[data-v2=setup-health] .el-page__back")!);
    expect(await screen.findByRole("heading", { level: 1, name: "Settings" })).toBeInTheDocument();
  });
});
