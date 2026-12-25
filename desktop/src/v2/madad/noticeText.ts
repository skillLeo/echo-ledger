// The recording notice the person sends into their chat before a call (Madad, MM-17): one sentence in the other person's
// language, so they can say yes before anything is recorded. The person copies it and sends it; the app never sends
// anything by itself. The sentences are the design's (plan/design/source/Main.dc.html), not translated by the app.

export type NoticeLanguage = "ar" | "ur" | "en";

/** The choices, in the order of the plan's languages: Arabic, Urdu, English. */
export const NOTICE_LANGUAGES: readonly NoticeLanguage[] = ["ar", "ur", "en"];

/** The notice in each language. */
export const RECORDING_NOTICE: Readonly<Record<NoticeLanguage, string>> = {
  en: "I use an assistant that records and translates this call. Is that okay?",
  ar: "أستخدم مساعدًا يسجل هذه المكالمة ويترجمها. هل توافق؟",
  ur: "میں ایک اسسٹنٹ استعمال کرتا ہوں جو کال ریکارڈ اور ترجمہ کرتا ہے۔ ٹھیک ہے؟",
};

/** The sentences a native speaker has not read yet: they wait for that check before anybody sees them. */
export const NEEDS_NATIVE_CHECK: readonly NoticeLanguage[] = ["ar", "ur"];

/** Each language's own name, in its own script, for the choice. */
export const NOTICE_LANGUAGE_NAMES: Readonly<Record<NoticeLanguage, string>> = { ar: "العربية", ur: "اردو", en: "English" };

/** The words around the notice and their Urdu. They live here until Madad's own language file exists, which takes them
 *  over; "Copy" is in the app's catalogue already. */
export const NOTICE_WORDS_UR = {
  "Send this before the call": "کال سے پہلے یہ بھیجیں",
  "Their language": "ان کی زبان",
  "Copied. Paste it into your chat with them.": "کاپی ہو گیا۔ اسے ان کے ساتھ اپنی چیٹ میں پیسٹ کریں۔",
  "Couldn't copy. Select the text and copy it.": "کاپی نہیں ہو سکا۔ متن منتخب کر کے کاپی کریں۔",
} as const;

/** One of those words in the app's language. */
export function noticeWord(word: keyof typeof NOTICE_WORDS_UR, app: string): string {
  return app === "ur" ? NOTICE_WORDS_UR[word] : word;
}

/** The notice's language for the language the other person speaks (a code such as "ar-SA", or a name such as "urdu"):
 *  Arabic or Urdu when it is one of them, English for any other language and while it is not known. */
export function noticeLanguage(their: string | null | undefined): NoticeLanguage {
  const code = (their ?? "").trim().toLowerCase();
  if (code === "ar" || code.startsWith("ar-") || code.startsWith("ar_") || code === "arabic") return "ar";
  if (code === "ur" || code.startsWith("ur-") || code.startsWith("ur_") || code === "urdu") return "ur";
  return "en";
}
