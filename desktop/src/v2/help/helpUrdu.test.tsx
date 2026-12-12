// FIX-09 (D-294): Help in the new look's Urdu: its title and tabs, the guides' list and messages, the window's and the
// computer's shortcuts (classic's shared list, said through t() here), What's new and Contact support.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeSettings } from "../../test/fixtures";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { HelpV2 } from "./HelpV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

describe("Help in Urdu", () => {
  beforeEach(async () => {
    resetTauriMock();
    respondWith("help_guides", () => ({ data: [] }));
    respond("help_whats_new", { data: [{ version: "2.0.1", platform: "windows", released_at: "2026-11-15T10:00:00Z", notes: "- Faster sign-in" }] });
    respond("last_device_report", { sentAt: null });
    respond("get_settings", makeSettings());
    await setLanguage("ur", { root: false });
  });
  afterEach(() => {
    cleanup();
    resetLanguageForTests();
  });

  it("says its title, tabs, shortcuts, What's new and Contact support in Urdu", async () => {
    render(<HelpV2 platform="windows" onBack={() => undefined} onSettings={() => undefined} threeLevels />);
    await act(flushAsync);
    expect(screen.getByRole("heading", { level: 1, name: "مدد" })).toBeInTheDocument();
    const tabs = screen.getAllByRole("tab").map((tab) => tab.textContent);
    expect(tabs).toEqual(["گائیڈز", "شارٹ کٹس", "نیا کیا ہے", "سپورٹ سے رابطہ کریں"]);
    expect(screen.getByText("ابھی کوئی گائیڈ نہیں")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "ترتیبات" })).toBeInTheDocument();

    fireEvent.click(screen.getByRole("tab", { name: "شارٹ کٹس" }));
    await act(flushAsync);
    // The window's keys, named and described in Urdu.
    const keys = document.querySelector('dl[aria-label="اس ونڈو میں"]') as HTMLElement;
    expect(within(keys).getByText("ریکارڈنگ کھولیں")).toBeInTheDocument();
    const shortcuts = stripIsolates(document.body.textContent ?? "");
    for (const words of ["اس ونڈو میں", "اس کمپیوٹر پر کہیں بھی", "یہ فہرست", "ابھی ریکارڈ کریں", "اسکرین شاٹس اور سپورٹ"]) expect(shortcuts).toContain(words);

    fireEvent.click(screen.getByRole("tab", { name: "نیا کیا ہے" }));
    await act(flushAsync);
    expect(screen.getByRole("region", { name: /^ورژن\s*\S*2\.0\.1/ })).toBeInTheDocument();

    fireEvent.click(screen.getByRole("tab", { name: "سپورٹ سے رابطہ کریں" }));
    await act(flushAsync);
    expect(screen.getByRole("textbox", { name: "موضوع" })).toBeInTheDocument();
    expect(screen.getByRole("checkbox", { name: "اس کمپیوٹر کی رپورٹ شامل کریں" })).toBeInTheDocument();
    const contact = stripIsolates(document.body.textContent ?? "");
    expect(contact).toContain("اس کمپیوٹر سے ابھی کوئی رپورٹ نہیں");
    expect(contact).not.toMatch(/Tell us what happened|Include a report|No report from this computer/);
  });
});
