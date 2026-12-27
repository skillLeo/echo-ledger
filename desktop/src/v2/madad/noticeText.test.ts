import { describe, expect, it } from "vitest";
import { NEEDS_NATIVE_CHECK, NOTICE_LANGUAGES, NOTICE_WORDS_UR, RECORDING_NOTICE, noticeLanguage } from "./noticeText";

const EN = "I use an assistant that records and translates this call. Is that okay?";
const AR = "أستخدم مساعدًا يسجل هذه المكالمة ويترجمها. هل توافق؟";
const UR = "میں ایک اسسٹنٹ استعمال کرتا ہوں جو کال ریکارڈ اور ترجمہ کرتا ہے۔ ٹھیک ہے؟";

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

  it("has an Urdu text for every word around it, and none is left in English", () => {
    for (const [en, ur] of Object.entries(NOTICE_WORDS_UR)) expect(ur, en).toMatch(/^[^A-Za-z]+$/);
  });
});
