import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { NEEDS_NATIVE_CHECK, NOTICE_LANGUAGES, RECORDING_NOTICE, noticeLanguage } from "./noticeText";
import { RecordingNotice } from "./RecordingNotice";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import ur from "../../i18n/ur.json";

const EN = "I use an assistant that records and translates this call. Is that okay?";
const AR = "أستخدم مساعدًا يسجل هذه المكالمة ويترجمها. هل توافق؟";
const UR = "میں ایک اسسٹنٹ استعمال کرتا ہوں جو کال ریکارڈ اور ترجمہ کرتا ہے۔ ٹھیک ہے؟";

let writeText: ReturnType<typeof vi.fn>;

beforeEach(() => {
  writeText = vi.fn(async () => undefined);
  Object.assign(navigator, { clipboard: { writeText } });
});

afterEach(() => {
  cleanup();
  resetLanguageForTests();
});

describe("the recording notice", () => {
  it("is the design's sentence in Arabic, Urdu and English, Arabic first", () => {
    expect(RECORDING_NOTICE).toEqual({ en: EN, ar: AR, ur: UR });
    expect(NOTICE_LANGUAGES).toEqual(["ar", "ur", "en"]);
    // Read by a native speaker before anybody sees it (plan/00-START.md section 5).
    expect(NEEDS_NATIVE_CHECK).toEqual(["ar", "ur"]);
  });

  it("goes in the other person's language, English while it is not known", () => {
    expect(noticeLanguage("ar")).toBe("ar");
    expect(noticeLanguage("ar-SA")).toBe("ar");
    expect(noticeLanguage("arabic")).toBe("ar");
    expect(noticeLanguage("ur")).toBe("ur");
    expect(noticeLanguage("ur-PK")).toBe("ur");
    expect(noticeLanguage("urdu")).toBe("ur");
    expect(noticeLanguage("en")).toBe("en");
    expect(noticeLanguage("de")).toBe("en");
    expect(noticeLanguage(null)).toBe("en");
    expect(noticeLanguage(undefined)).toBe("en");
    expect(noticeLanguage("auto")).toBe("en");
  });

  it("copies the sentence in their language with one tap, and never sends anything itself", async () => {
    render(<RecordingNotice theirLanguage="ar" />);
    const shown = screen.getByText(AR);
    expect(shown).toHaveAttribute("lang", "ar");
    expect(shown).toHaveAttribute("dir", "rtl");
    // What it says, for a person who does not read Arabic.
    expect(screen.getByText(EN)).toHaveAttribute("lang", "en");
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "Copy" }));
    });
    expect(writeText).toHaveBeenCalledTimes(1);
    expect(writeText).toHaveBeenCalledWith(AR);
    expect(screen.getByRole("status")).toHaveTextContent("Copied. Paste it into your chat with them.");
  });

  it("lets the person choose another language before copying", async () => {
    render(<RecordingNotice theirLanguage={null} />);
    expect(screen.getByRole("radio", { name: "English" })).toHaveAttribute("aria-checked", "true");
    expect(screen.queryByText(AR)).toBeNull();
    fireEvent.click(screen.getByRole("radio", { name: "اردو" }));
    expect(screen.getByText(UR)).toHaveAttribute("lang", "ur");
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "Copy" }));
    });
    expect(writeText).toHaveBeenCalledWith(UR);
    // The choices name their own language, in its own script.
    expect(screen.getByRole("radio", { name: "العربية" }).querySelector("[lang]")).toHaveAttribute("lang", "ar");
  });

  it("says so when the copy fails, so the person can select the text", async () => {
    writeText.mockRejectedValueOnce(new Error("denied"));
    render(<RecordingNotice theirLanguage="en" />);
    await act(async () => {
      fireEvent.click(screen.getByRole("button", { name: "Copy" }));
    });
    expect(screen.getByRole("status")).toHaveTextContent("Couldn't copy. Select the text and copy it.");
  });

  it("speaks Urdu in an Urdu app, and every word it shows is in the catalogue", async () => {
    const words = ["Send this before the call", "Their language", "Copy", "Copied. Paste it into your chat with them.", "Couldn't copy. Select the text and copy it."];
    for (const w of words) expect((ur as Record<string, string>)[w], w).toBeTruthy();
    await act(async () => setLanguage("ur", { root: false }));
    const { container } = render(<RecordingNotice theirLanguage="en" />);
    expect(stripIsolates(container.textContent ?? "")).toContain((ur as Record<string, string>)["Send this before the call"]);
    // The notice itself is for the other person: English stays English in an Urdu app.
    expect(screen.getByText(EN)).toHaveAttribute("dir", "ltr");
  });
});
