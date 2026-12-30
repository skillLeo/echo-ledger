// FIX-09 (D-294): Help in the new look's Urdu: its title and tabs, the guides' list and messages, the window's and the
// computer's shortcuts (classic's shared list, said through t() here), What's new and Contact support.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { join } from "node:path";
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

  it("keeps its four tabs on one line in a narrow window: the tabs tighten there (measured by the sweep at 200 %)", () => {
    const css = readFileSync(join(__dirname, "..", "styles", "v2.css"), "utf8");
    const narrow = css.match(/@media \(width < 780px\) \{\s*\.el-tabs__list \{[^}]*\}\s*\.el-tab \{([^}]*)\}/)?.[1] ?? "";
    expect(narrow).toContain("padding-inline: var(--el-space-8)");
  });

  it("shows Back as the place it goes, which the caller already says in the window's language", async () => {
    render(<HelpV2 platform="windows" onBack={() => undefined} backLabel="Library" />);
    await act(flushAsync);
    expect(document.querySelector(".el-page__back")?.textContent).toBe("Library");
    cleanup();
    render(<HelpV2 platform="windows" onBack={() => undefined} />);
    await act(flushAsync);
    expect(document.querySelector(".el-page__back")?.textContent).toBe("ترتیبات");
  });

  it("says above the guides that they are in English only; an English window has no such line", async () => {
    respondWith("help_guides", () => ({ data: [{ id: "g1", title: "Your first recording", excerpt: "Press Record." }] }));
    render(<HelpV2 platform="windows" onBack={() => undefined} />);
    await act(flushAsync);
    const said = screen.getByText("یہ تحریریں ابھی صرف انگریزی میں ہیں۔");
    expect(said.compareDocumentPosition(screen.getByText("Your first recording")) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    await act(() => setLanguage("en", { root: false }));
    expect(screen.getByText("Your first recording")).toBeInTheDocument();
    expect(screen.queryByText("These texts are only in English for now.")).toBeNull();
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
    expect(shortcuts).not.toContain("ابھی مدد کریں");

    fireEvent.click(screen.getByRole("tab", { name: "نیا کیا ہے" }));
    await act(flushAsync);
    expect(screen.getByRole("region", { name: /^ورژن\s*\S*2\.0\.1/ })).toBeInTheDocument();
    // The notes themselves are the server's English: the page says so.
    expect(screen.getByText("یہ تحریریں ابھی صرف انگریزی میں ہیں۔")).toBeInTheDocument();

    fireEvent.click(screen.getByRole("tab", { name: "سپورٹ سے رابطہ کریں" }));
    await act(flushAsync);
    expect(screen.getByRole("textbox", { name: "موضوع" })).toBeInTheDocument();
    expect(screen.getByRole("checkbox", { name: "اس کمپیوٹر کی رپورٹ شامل کریں" })).toBeInTheDocument();
    const contact = stripIsolates(document.body.textContent ?? "");
    expect(contact).toContain("اس کمپیوٹر سے ابھی کوئی رپورٹ نہیں");
    expect(contact).not.toMatch(/Tell us what happened|Include a report|No report from this computer/);
  });

  it("with screen help, says the Call Assistant's keys and that they work during calls only in Urdu", async () => {
    render(<HelpV2 platform="windows" onBack={() => undefined} start={{ tab: "shortcuts", seq: 1 }} screenHelp />);
    await act(flushAsync);
    const anywhere = document.querySelector('dl[aria-label="اس کمپیوٹر پر کہیں بھی"]') as HTMLElement;
    const text = stripIsolates(anywhere.textContent ?? "");
    for (const words of ["ابھی مدد کریں", "اسکرین دیکھیں", "صرف کال کے دوران کام کرتا ہے"]) expect(text).toContain(words);
    expect(text).not.toMatch(/Help me now|Look at screen|Works during calls only/);
  });
});
