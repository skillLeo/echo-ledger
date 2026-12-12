// FIX-09 (D-295): Setup & health in the new look's Urdu (سیٹ اپ اور صحت): its own words, each permission step, and the
// Ready check's lines from the core, through t() where the page shows them. EchoLedger, macOS and the Mac stay Latin.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, render, screen } from "@testing-library/react";
import type { CheckReport, PermissionsStatus, ReadyReport } from "../../lib/ipc";
import { flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { SetupHealth } from "./SetupHealth";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const PERMS: PermissionsStatus = { microphone: "allowed", systemAudio: "unknown", screen: "denied", browserAutomation: true, platform: "macos" };
const READY: ReadyReport = {
  ready: false,
  checkedAt: "2026-11-17T10:00:00Z",
  checks: [
    { id: "account", label: "Signed in", ok: true, detail: null, fix: null, advisory: false },
    { id: "microphone_permission", label: "Microphone allowed", ok: true, detail: null, fix: null, advisory: false },
    { id: "other_side", label: "The other side of calls", ok: false, detail: "EchoLedger may not record this computer's sound: only your voice would be recorded.", fix: { label: "Open System Settings", action: "open_privacy" }, advisory: false },
  ],
};
const MAC: CheckReport = {
  items: [{ key: "mic", title: "Microphone", state: "ok", detail: "", fix: null }],
  stopped: null, finishedAt: "2026-11-17T09:00:00Z", appVersion: "2.0.0", osVersion: "macOS 15.2", model: "MacBook Pro", sentAt: null,
} as CheckReport;

describe("Setup & health in Urdu", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("permissions_status", PERMS);
    respond("ready_last", READY);
    respond("mac_check_last", MAC);
  });
  afterEach(() => {
    cleanup();
    resetLanguageForTests();
  });

  it("says the page, the permission steps and the Ready check in Urdu", async () => {
    await setLanguage("ur", { root: false });
    render(<SetupHealth platform="macos" onBack={() => undefined} />);
    for (let i = 0; i < 4; i++) await act(flushAsync);
    expect(screen.getByRole("heading", { level: 1, name: "سیٹ اپ اور صحت" })).toBeInTheDocument();
    expect(screen.getByRole("heading", { name: "اجازتیں" })).toBeInTheDocument();
    expect(screen.getByRole("heading", { name: "تیاری کی جانچ" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "دوبارہ جانچیں" })).toBeInTheDocument();
    const page = stripIsolates(document.body.textContent ?? "");
    for (const words of ["مائیکروفون", "سسٹم آڈیو", "اسکرین ریکارڈنگ", "سائن اِن", "مائیکروفون کی اجازت", "کالز کی دوسری طرف",
      "EchoLedger کو اس کمپیوٹر کی آواز ریکارڈ کرنے کی اجازت نہیں", "کالز ریکارڈ ہونے سے پہلے 1 چیز ٹھیک کرنی ہے", "سپورٹ کے لیے رپورٹ"]) {
      expect(page).toContain(words);
    }
    // No English left but the names that stay Latin (EchoLedger, macOS, Mac, System Settings, the numbers).
    const left = page.replace(/EchoLedger|macOS|Mac|System Settings|Windows Settings|Privacy & Security|Screen & System Audio Recording|Microphone(?= →)/g, "");
    expect(left).not.toMatch(/\b(Setup|Permissions|Ready check|Check again|Allowed|Signed in|The other side|Report for support|Copy the report)\b/);
  });
});
