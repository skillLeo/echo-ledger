// Desktop-only Urdu (desktop Urdu): the catalogue's keys whose Urdu here deliberately differs from the web's
// lang/ur.json, each with its reason (a word that reads differently in the app's place, a shorter line for a narrow
// control, a term decided before the web has it). i18n.test.tsx lets exactly these differ from the web's, and fails
// once one no longer does (drop it then); scripts/i18nExtract.mjs --seed=web keeps them. The UX terms (Trash ردی,
// Organise منظم کریں, layout انداز) are the web's since fix/W-urdu-terms.
const PHONE_UPGRADE =
  "The upgrade sheet's words are the phone's on both apps (mobile's values-ur/strings_v2_upgrade.xml, the same English), where the web's page words it otherwise.";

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
  "You'll see our payment details on the next screen.": PHONE_UPGRADE,
  "Apply": PHONE_UPGRADE,
  "Pay for :plan": PHONE_UPGRADE,
  "Paid? Add a screenshot of the receipt so we can check it.": PHONE_UPGRADE,
  "Send exactly this amount. A different amount can slow down your upgrade.": PHONE_UPGRADE,
  "You can add up to 3 files at a time. Remove one to add another.": PHONE_UPGRADE,
  "On your receipt as Transaction ID, TID or Reference no.": PHONE_UPGRADE,
  "Paid from (optional)": PHONE_UPGRADE,
  "The name on the account you paid from, if it isn't yours.": PHONE_UPGRADE,
  "Only our payments team sees your receipt. We delete it 90 days after we decide.": PHONE_UPGRADE,
  "Receipt sent": PHONE_UPGRADE,
  "Sent :date": "A receipt's day here (رسید, so بھیجی), as the phone says it, where the web's is said of anything sent (بھیجا گیا).",
  "Checked by our team": PHONE_UPGRADE,
  "This file is over 5 MB. Try a screenshot instead.":
    "The size sits in an isolate, so right to left it reads 5 MB, never MB 5; the web's line has none.",
  ":workspace, :role":
    "The same words, behind a right-to-left mark: the line is made of inserted pieces only, so a workspace with an English name would lay it out from the left; the web's page sets the direction itself.",
};
