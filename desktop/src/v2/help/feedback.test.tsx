// Settings › Help › Contact support: Send feedback (a sheet with its kind, the words and Send; what it says when it went,
// when too much was sent, and offline) and WhatsApp support (the server's own link, hidden without one), in English and Urdu.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { FEEDBACK_MAX, HelpV2 } from "./HelpV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const SUPPORT = { whatsapp: "+92 310 1111571", whatsappUrl: "https://wa.me/923101111571" };

beforeEach(() => {
  resetTauriMock();
  resetLanguageForTests();
  respond("help_guides", { data: [] });
  respond("last_device_report", { sentAt: null });
  respond("support_contact", SUPPORT);
  respond("support_whatsapp_open", null);
  respond("app_feedback", { id: "fb_1" });
});
afterEach(() => {
  cleanup();
  resetLanguageForTests();
});

const contact = async () => {
  render(<div className="el-root"><HelpV2 platform="windows" onBack={() => undefined} /></div>);
  await act(flushAsync);
  fireEvent.click(screen.getByRole("tab", { name: /Contact support|سپورٹ/ }));
  await act(flushAsync);
};
const openSheet = async () => {
  fireEvent.click(screen.getByRole("button", { name: /^(Send feedback|رائے بھیجیں)$/ }));
  await act(flushAsync);
  return screen.getByRole("dialog");
};
const write = (sheet: HTMLElement, text: string) => fireEvent.change(within(sheet).getByRole("textbox"), { target: { value: text } });

describe("Help's WhatsApp support", () => {
  it("shows the number and opens the server's own link through the core", async () => {
    await contact();
    const row = screen.getByRole("button", { name: "WhatsApp support" });
    expect(row).toHaveAccessibleDescription("+92 310 1111571");
    fireEvent.click(row);
    await act(flushAsync);
    expect(callsOf("support_whatsapp_open")).toEqual([{}]);
  });

  it("is hidden when the server has no WhatsApp link, and on an older core", async () => {
    respond("support_contact", null);
    await contact();
    expect(screen.queryByRole("button", { name: "WhatsApp support" })).toBeNull();
    expect(screen.getByRole("button", { name: "Send feedback" })).toBeInTheDocument();
    cleanup();
    respondWith("support_contact", () => Promise.reject("command support_contact not found"));
    await contact();
    expect(screen.queryByRole("button", { name: "WhatsApp support" })).toBeNull();
  });
});

describe("Help's Send feedback", () => {
  it("sends the chosen kind and the words, then says thanks", async () => {
    await contact();
    const sheet = await openSheet();
    expect(within(sheet).getByRole("heading", { name: "Send feedback" })).toBeInTheDocument();
    const kinds = within(sheet).getByRole("group", { name: "What's it about?" });
    expect(within(kinds).getAllByRole("button").map((b) => b.textContent)).toEqual(["Idea", "Problem", "Other"]);
    expect(within(kinds).getByRole("button", { name: "Idea" })).toHaveAttribute("aria-pressed", "true");
    const send = within(sheet).getByRole("button", { name: "Send" });
    expect(send).toBeDisabled();
    expect(within(sheet).getByRole("textbox")).toHaveAttribute("maxlength", String(FEEDBACK_MAX));
    fireEvent.click(within(kinds).getByRole("button", { name: "Problem" }));
    expect(within(kinds).getByRole("button", { name: "Problem" })).toHaveAttribute("aria-pressed", "true");
    write(sheet, "  Upload stops at 90% on hotel Wi-Fi.  ");
    fireEvent.click(send);
    await act(flushAsync);
    expect(callsOf("app_feedback")).toEqual([{ message: "Upload stops at 90% on hotel Wi-Fi.", kind: "problem" }]);
    expect(within(sheet).getByRole("status")).toHaveTextContent("Thanks. Your feedback went straight to the team.");
    expect(within(sheet).queryByRole("textbox")).toBeNull();
  });

  it("too much at once: says when to try again and keeps the words", async () => {
    respondWith("app_feedback", () => Promise.reject({ code: "too_many_attempts", message: "x", retry_after: 300 }));
    await contact();
    const sheet = await openSheet();
    write(sheet, "Dark pill please");
    fireEvent.click(within(sheet).getByRole("button", { name: "Send" }));
    await act(flushAsync);
    expect(within(sheet).getByRole("alert")).toHaveTextContent("You've sent a lot of feedback. Try again in 5 minutes.");
    expect(within(sheet).getByRole("textbox")).toHaveValue("Dark pill please");
  });

  it("offline: says so and keeps the words; another refusal in its own words", async () => {
    respondWith("app_feedback", () => Promise.reject({ code: "offline", message: "x" }));
    await contact();
    const sheet = await openSheet();
    write(sheet, "Dark pill please");
    fireEvent.click(within(sheet).getByRole("button", { name: "Send" }));
    await act(flushAsync);
    expect(within(sheet).getByRole("alert")).toHaveTextContent("You're offline. Send it again when you're back online.");
    expect(within(sheet).getByRole("textbox")).toHaveValue("Dark pill please");
    respondWith("app_feedback", () => Promise.reject("The message may not be greater than 2000 characters."));
    fireEvent.click(within(sheet).getByRole("button", { name: "Send" }));
    await act(flushAsync);
    expect(within(sheet).getByRole("alert")).toHaveTextContent("The message may not be greater than 2000 characters.");
  });

  it("in Urdu: the rows, the sheet's kinds and its messages", async () => {
    await act(() => setLanguage("ur", { root: false }));
    respondWith("app_feedback", () => Promise.reject({ code: "too_many_attempts", message: "x", retry_after: 60 }));
    await contact();
    expect(screen.getByRole("button", { name: "WhatsApp سپورٹ" })).toBeInTheDocument();
    const sheet = await openSheet();
    expect(within(sheet).getByRole("heading", { name: "رائے بھیجیں" })).toBeInTheDocument();
    expect(within(sheet).getAllByRole("button").map((b) => b.textContent).filter((w) => ["آئیڈیا", "مسئلہ", "دیگر"].includes(w ?? ""))).toEqual(["آئیڈیا", "مسئلہ", "دیگر"]);
    write(sheet, "اچھی ایپ");
    fireEvent.click(within(sheet).getByRole("button", { name: "بھیجیں" }));
    await act(flushAsync);
    expect(stripIsolates(within(sheet).getByRole("alert").textContent ?? "")).toBe("آپ نے بہت زیادہ رائے بھیجی ہے۔ 1 منٹ بعد دوبارہ کوشش کریں۔");
  });
});
