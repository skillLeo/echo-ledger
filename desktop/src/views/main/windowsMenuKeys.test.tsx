// PARITY 45: on Windows (no menu bar) the main window answers the menu bar's Ctrl+, (Settings, as the avatar menu's),
// Ctrl+/ (Keyboard shortcuts), F11 (full screen) and Ctrl+W (Close window, as the title row's Close); a Mac's menu bar
// has its own keys for them (⌘, ⌘/ ⌃⌘F ⌘W), so Ctrl's do nothing there.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import MainApp from "./MainApp";
import { flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeEntitlements, makeItem, makeSettings, makeStatus } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { resetSyncClock } from "../../v2/library/syncClock";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
const win = vi.hoisted(() => ({
  full: false,
  isFullscreen: vi.fn(async () => win.full),
  setFullscreen: vi.fn(async (on: boolean) => { win.full = on; }),
  close: vi.fn(async () => undefined),
}));
vi.mock("@tauri-apps/api/window", () => ({ getCurrentWindow: () => win }));

const unlocked = { enabled: false, locked: false, hasPin: false, osMethod: null, retryAfterSeconds: 0 };
const settle = async () => {
  await screen.findByTestId("title-row", undefined, { timeout: 10_000 });
  for (let i = 0; i < 3; i++) await act(flushAsync);
};
function app(platform: "macos" | "windows", lock = unlocked) {
  respond("app_status", makeStatus({ platform }));
  respond("get_settings", makeSettings());
  respond("lock_status", lock);
  respond("library_list", [makeItem("a", { title: "Bilal Usmani" })]);
  respond("library_refresh", [makeItem("a", { title: "Bilal Usmani" })]);
  respond("list_clients", { data: [] });
  respond("mic_users", []);
  respond("bin_list", { data: [] });
  respond("app_menu_set", null);
  respond("account_get", { name: "Sara Ahmed", email: "sara@example.test", email_verified: true, two_factor: false, google: false, created_at: null,
    workspace: { id: 1, name: "Acme team", role: "owner" }, deletes_at: null });
  respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true, "ui_v2.settings": true }, ui_classic: false });
  render(<MainApp />);
}
const press = async (key: string, init: KeyboardEventInit = {}) => {
  await act(async () => void fireEvent.keyDown(window, { key, ...init }));
  await act(flushAsync);
};
const rail = () => within(screen.getByRole("navigation", { name: /^(Main|Places)/ }));
const current = () => rail().queryAllByRole("button").filter((b) => b.getAttribute("aria-current") === "page").map((b) => b.getAttribute("aria-label") ?? b.textContent);

beforeEach(() => {
  localStorage.clear();
  resetTauriMock();
  resetSyncClock();
  resetEntitlementsForTests(makeEntitlements());
  win.full = false;
  win.isFullscreen.mockClear();
  win.setFullscreen.mockClear();
  win.close.mockClear();
});
afterEach(() => cleanup());

describe("the menu bar's keys on Windows (PARITY 45)", () => {
  it("Ctrl+, opens Settings and Ctrl+/ Keyboard shortcuts; F11 turns full screen on and off; Ctrl+W closes the window", async () => {
    app("windows");
    await settle();
    expect(current().join()).not.toMatch(/Settings/);
    await press(",", { code: "Comma", ctrlKey: true });
    expect(current().join()).toMatch(/Settings/);
    await press("/", { code: "Slash", ctrlKey: true });
    expect(screen.getByRole("heading", { level: 1, name: "Help" })).toBeInTheDocument();
    expect(screen.getByRole("tab", { name: "Shortcuts", selected: true })).toBeInTheDocument();
    await press("F11", { code: "F11" });
    expect(win.setFullscreen).toHaveBeenLastCalledWith(true);
    await press("F11", { code: "F11" });
    expect(win.setFullscreen).toHaveBeenLastCalledWith(false);
    await press("w", { code: "KeyW", ctrlKey: true });
    expect(win.close).toHaveBeenCalledTimes(1);
  });

  it("a Mac's menu bar has its own keys: Ctrl's do nothing there", async () => {
    app("macos");
    await settle();
    await press(",", { code: "Comma", ctrlKey: true });
    await press("F11", { code: "F11" });
    await press("w", { code: "KeyW", ctrlKey: true });
    expect(current().join()).not.toMatch(/Settings/);
    expect(win.setFullscreen).not.toHaveBeenCalled();
    expect(win.close).not.toHaveBeenCalled();
  });
});
