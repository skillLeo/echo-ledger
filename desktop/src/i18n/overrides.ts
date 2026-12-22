// Desktop-only Urdu (desktop Urdu): the catalogue's keys whose Urdu here deliberately differs from the web's
// lang/ur.json, each with its reason (a word that reads differently in the app's place, a shorter line for a narrow
// control, a term decided before the web has it). i18n.test.tsx lets exactly these differ from the web's, and fails
// once one no longer does (drop it then); scripts/i18nExtract.mjs --seed=web keeps them. The UX terms (Trash ردی,
// Organise منظم کریں, layout انداز) are the web's since fix/W-urdu-terms.
export const DESKTOP_OVERRIDES: Readonly<Record<string, string>> = {
  "You'll be signed out on every phone, computer and browser, including this one.":
    "This computer, not this browser: in the app \"this one\" is the computer it runs on (اس کمپیوٹر سے بھی), where the web's line says this browser (اس براؤزر سے بھی).",
  ":count recordings":
    "Two forms: the account card's count of recordings (one English form, given to tc() alone) says ریکارڈنگ for 1, where the web's line has the plural only.",
  "Improve":
    "A button here (RTX-01: the quick transcript's Improve, as the phone's بہتر بنائیں), and the recording's step beside Upload (اپ لوڈ کریں) and Transcribe (ٹرانسکرائب کریں); the web's بہتری names its progress step only.",
  "Storage full":
    "STO-C: the storage words are the phone's on both apps (اسٹوریج بھر گئی, a title on its own, as the phone's full sheet and the tray's line), where the web says بھر چکی ہے.",
  "Storage almost full":
    "STO-C: the phone's words (اسٹوریج تقریباً بھر گئی) on the Record button and the pill, where the web says بھر چکی ہے.",
  "About":
    "The app's About page (its version and licences: معلومات), where the web's About is the site's page about the company (ہمارے بارے میں).",
  ":time total":
    "The waiting calls' line ends in their time beside a date (· سب سے پرانی 21 دسمبر · مجموعی 2:00): مجموعی, where the web's کل could read as yesterday or tomorrow next to a day.",
  "Recordings kept":
    "A setting's name here (how long recordings are to be kept: رہیں), where the web's line describes its plans (رہتی ہیں).",
  ":used minutes used this month":
    "Two forms: the profile card's minutes (given to tc() alone) say ہوا for 1, where the web's line has the plural only.",
  ":left of :limit free minutes left this month":
    "Two forms: the profile card's meter (given to tc() alone) says باقی ہے for 1, where the web's line has the plural only.",
  ":left of :limit minutes left this month":
    "Two forms: the profile card's meter (given to tc() alone) says باقی ہے for 1, where the web's line has the plural only.",
  "Live Assist: :left of :limit minutes left":
    "Two forms: the profile card's Live Assist line (given to tc() alone) says باقی ہے for 1, where the web's line has the plural only. The old name: remove when ca_names is on for everyone.",
  "Call Assistant: :left of :limit minutes left":
    "Two forms, as the line it renames (V23-02); the web has the same key since V23-04. Both names stay while the flag does: remove the old key when ca_names is on for everyone.",
  "Report":
    "A verb here (the Live Assist card's Report: tell us about a bad answer, شکایت کریں), where the web's Report is a document (رپورٹ).",
  "Try:":
    "A tip to try here (a practice answer's feedback: یہ آزمائیں), where the web's Try: is a phrasing to say (the report's better answer: یوں کہیں).",
  ":time total":
    "The calls-waiting line puts it right after a date (… · 22 دسمبر · مجموعی 0:36): مجموعی can only mean in all, where the web's کل there also reads as tomorrow or yesterday.",
};
