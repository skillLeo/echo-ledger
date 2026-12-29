// FIX-09 (D-295): Setup & health in the new look's Urdu (سیٹ اپ اور صحت): its own words, each permission step, and the
// Ready check's and the Mac check's lines from the core, through t() where the page shows them; a core line with values
// comes as its English line and values (readiness.rs / mac_check.rs, whose tests hold every line to having its Urdu).
// EchoLedger, macOS and the Mac stay Latin.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import type { CheckReport, PermissionsStatus, ReadyReport } from "../../lib/ipc";
import { fail, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeStatus } from "../../test/fixtures";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { MacCheckPageV2 } from "../settings/pages/MacCheckV2";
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
    { id: "other_side", label: "The other side of calls", ok: false, detail: "EchoLedger may not record this computer's sound: only your voice would be recorded.", fix: { label: "Open System Settings", action: "allow_system_audio" }, advisory: false },
    { id: "detection", label: "Meetings recorded by themselves", ok: true, detail: "Not recorded by themselves: Zoom, Google Meet.",
      sentence: { line: "Not recorded by themselves: :apps.", values: { apps: ["Zoom", "Google Meet"] } }, fix: { label: "Turn them on", action: "turn_on_apps" }, advisory: false },
    { id: "shortcuts", label: "Shortcuts", ok: false, detail: "Another app holds the keys of: Record now, Bookmark this moment. Choose other keys for them.",
      sentence: { line: "Another app holds the keys of: :shortcuts. Choose other keys for them.", values: { shortcuts: ["Record now", "Bookmark this moment"] } },
      fix: { label: "Change shortcuts", action: "open_shortcuts" }, advisory: true },
  ],
};
/** The core's own results (mac_check.rs): fixed lines as they are, lines with values as the English line and values. */
const MAC: CheckReport = {
  items: [
    { key: "macos_version", title: "macOS version", state: "ok", detail: "macOS 15.2: call audio works on this version.",
      sentence: { line: ":version: call audio works on this version.", values: { version: "macOS 15.2" } }, fix: null },
    { key: "microphone_permission", title: "Microphone permission", state: "ok", detail: "Allowed.", fix: null },
    { key: "system_audio_permission", title: "System audio permission", state: "off", detail: "Off. Without it a recording has your voice, not the other side of the call.",
      fix: { label: "Open System Settings", settings: "system_audio" } },
    { key: "microphone_test", title: "Microphone test", state: "failed", detail: "The microphone could not be opened: device busy",
      sentence: { line: "The microphone could not be opened: :error", values: { error: "device busy" } }, fix: { label: "Open System Settings", settings: "microphone" } },
    { key: "meeting_apps", title: "Meeting apps", state: "ok", detail: "Installed: Zoom. Not installed: none. EchoLedger recognises all of them.",
      sentence: { line: "Installed: :installed. Not installed: :missing. EchoLedger recognises all of them.", values: { installed: ["Zoom"], missing: [] } }, fix: null },
    { key: "overlay_windows", title: "Captions and recording controls on screen", state: "failed", detail: "The recording controls are off screen.", fix: null },
    { key: "screen_capture_test", title: "Screen moment test", state: "ok", detail: "One frame captured and thrown away. Nothing was stored.", fix: null },
  ],
  stopped: "A recording started, so the check stopped.", finishedAt: "2026-11-17T09:00:00Z", appVersion: "2.0.0", osVersion: "15.2", model: "MacBook Pro", sentAt: null,
};
/** What the Mac check says in Urdu: titles, fixed lines, and the lines with values filled in (the values isolated). */
const MAC_URDU = ["macOS ورژن", "macOS 15.2: اس ورژن پر کال کی آڈیو کام کرتی ہے۔", "مائیکروفون کی اجازت", "اجازت ہے۔", "سسٹم آڈیو کی اجازت",
  "بند ہے۔ اس کے بغیر ریکارڈنگ میں آپ کی آواز ہوتی ہے، کال کی دوسری طرف نہیں۔", "مائیکروفون ٹیسٹ", "مائیکروفون نہیں کھل سکا: device busy",
  "انسٹال ہیں: Zoom۔ انسٹال نہیں: کوئی نہیں۔ EchoLedger ان سب کو پہچانتا ہے۔", "اسکرین پر کیپشنز اور ریکارڈنگ کنٹرولز", "ریکارڈنگ کنٹرولز اسکرین سے باہر ہیں۔",
  "اسکرین کے لمحے کا ٹیسٹ", "ایک فریم کیپچر کر کے مٹا دیا گیا۔ کچھ محفوظ نہیں ہوا۔", "System Settings کھولیں", "ریکارڈنگ شروع ہو گئی، اس لیے چیک رک گیا۔"];
/** The English of the core's lines that must not be left on an Urdu page. */
const MAC_ENGLISH = /call audio works|Allowed\.|Without it|could not be opened|Installed:|recognises|off screen|thrown away|Microphone test|Meeting apps|Screen moment test|check stopped/;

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
      "EchoLedger کو اس کمپیوٹر کی آواز ریکارڈ کرنے کی اجازت نہیں", "کالز ریکارڈ ہونے سے پہلے 1 چیز ٹھیک کرنی ہے", "سپورٹ کے لیے رپورٹ",
      // The Ready check's lines with lists: each app or shortcut said by itself, joined with the Urdu comma.
      "ان کی کالز خودبخود ریکارڈ نہیں ہوتیں: Zoom، Google Meet۔", "کسی اور ایپ نے ان کی کیز لے رکھی ہیں: ابھی ریکارڈ کریں، یہ لمحہ بُک مارک کریں۔",
      ...MAC_URDU]) {
      expect(page).toContain(words);
    }
    // No English left but the names that stay Latin (EchoLedger, macOS, Mac, System Settings, the numbers).
    const left = page.replace(/EchoLedger|macOS|Mac|System Settings|Windows Settings|Privacy & Security|Screen & System Audio Recording|Microphone(?= →)/g, "");
    expect(left).not.toMatch(/\b(Setup|Permissions|Ready check|Check again|Allowed|Signed in|The other side|Report for support|Copy the report|Not recorded|Another app|Record now)\b/);
    expect(left).not.toMatch(MAC_ENGLISH);
  });

  it("says the Mac check page's results, buttons and stop line in Urdu too", async () => {
    await setLanguage("ur", { root: false });
    render(<MacCheckPageV2 status={makeStatus({ platform: "macos" })} />);
    for (let i = 0; i < 4; i++) await act(flushAsync);
    const page = stripIsolates(document.body.textContent ?? "");
    for (const words of MAC_URDU) expect(page).toContain(words);
    expect(page).not.toMatch(MAC_ENGLISH);
  });

  it("says the core's refusals in Urdu: a test already running, and Quit & reopen during a recording", async () => {
    await setLanguage("ur", { root: false });
    fail("mac_check_run", "A test is already running.");
    render(<SetupHealth platform="macos" onBack={() => undefined} />);
    for (let i = 0; i < 4; i++) await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "دوبارہ چلائیں" }));
    for (let i = 0; i < 2; i++) await act(flushAsync);
    expect(stripIsolates(screen.getByRole("alert").textContent ?? "")).toBe("ایک ٹیسٹ پہلے سے چل رہا ہے۔");
    cleanup();

    render(<MacCheckPageV2 status={makeStatus({ platform: "macos" })} />);
    for (let i = 0; i < 4; i++) await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Mac چیک دوبارہ چلائیں" }));
    for (let i = 0; i < 2; i++) await act(flushAsync);
    expect(stripIsolates(screen.getByRole("alert").textContent ?? "")).toBe("ایک ٹیسٹ پہلے سے چل رہا ہے۔");
    cleanup();

    const reopen = { key: "screen_permission", title: "Screen Recording permission", state: "limited", detail: "Allowed in System Settings. Quit and reopen EchoLedger to finish.",
      fix: { label: "Quit & reopen", settings: "screen", reopen: true } } as const;
    respond("mac_check_last", { ...MAC, items: [reopen] });
    fail("quit_and_reopen", "Stop the recording first: EchoLedger quits and reopens to finish.");
    render(<MacCheckPageV2 status={makeStatus({ platform: "macos" })} />);
    for (let i = 0; i < 4; i++) await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "بند کر کے دوبارہ کھولیں" }));
    for (let i = 0; i < 2; i++) await act(flushAsync);
    expect(stripIsolates(screen.getByRole("alert").textContent ?? "").trim()).toBe("پہلے ریکارڈنگ بند کریں: مکمل کرنے کے لیے EchoLedger بند ہو کر دوبارہ کھلتا ہے۔");
  });

  it("keeps the core's English in English", async () => {
    render(<SetupHealth platform="macos" onBack={() => undefined} />);
    for (let i = 0; i < 4; i++) await act(flushAsync);
    const page = document.body.textContent ?? "";
    for (const line of ["Not recorded by themselves: Zoom, Google Meet.", "macOS 15.2: call audio works on this version.", "Installed: Zoom. Not installed: none. EchoLedger recognises all of them."]) {
      expect(page).toContain(line);
    }
  });
});
