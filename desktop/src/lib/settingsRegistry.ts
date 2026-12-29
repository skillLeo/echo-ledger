// Every setting of the desktop app in one list (v1.7 Settings): its id, title, page, kind, options and the words search
// knows it by. Settings renders its rows from these entries (titles are never written twice), the search box and the
// command palette search them (lib/settingsIndex.ts), and SettingsView.test.tsx keeps rows and entries equal both ways.
// Ids, titles, options and keywords follow the shared settings registry, so the phone, the console and this app use
// the same names in the same order.
//
// The entries' words are English data (search, ids and tests read them as they are). In the window's language they are
// shown through the accessors below: setting(), titleV2(), titleOf(), pathOf(), breadcrumbOf() and optionLabel() give
// them through t() (desktop Urdu, D3), so English is exactly as before and Urdu reads the catalogue's lines.

import { language, t } from "../i18n";
import { newNames } from "../i18n/names";

export type SettingKind = "page" | "switch" | "choice" | "segmented" | "slider" | "action" | "link" | "info" | "list" | "help";
/** The headers of the Settings root, in order. */
export type RootSection = "Recording" | "Transcription" | "App" | "Account" | "Support" | "";
export const ROOT_SECTIONS: readonly RootSection[] = ["Recording", "Transcription", "App", "Account", "Support", ""];

export interface SettingOption {
  value: string;
  label: string;
  default?: boolean;
  /** The label's own language when it isn't the window's (a language's name in that language). */
  lang?: string;
}

export interface SettingRequires {
  /** Only on this computer's system. */
  os?: "macos" | "windows";
  /** Only when signed in to an account. */
  account?: boolean;
  /** Only while the server sends plans (entitlements). */
  plans?: boolean;
  /** Only in a window with the rail (the rail · panel · page layout). */
  rail?: boolean;
  /** Only with zoom (UX-07, v21_zoom). */
  zoom?: boolean;
  /** Only where the app speaks Urdu too (v21_urdu). */
  urdu?: boolean;
  /** Only while the account's call rules are on (contract 2.0.0-w, the call_rules flag). */
  callRules?: boolean;
  /** Only with ca_privacy_v2 (CA-A4: every window private in calls, each with its own switch). */
  privacyV2?: boolean;
  /** Only with ca_screen_help (the Call Assistant's screen help, and its keys during calls). */
  screenHelp?: boolean;
  /** Only with ca_phone_view (V23-33: Show on my phone, and Let my phone press Help me now). */
  phoneView?: boolean;
  /** Only with ui_compact_floating (RD-1: the captions and the card small by default, and their size keys). */
  compactFloating?: boolean;
  /** Only with md_window (the call window), in the new design's Settings. */
  mdWindow?: boolean;
  /** Only with md_window (the call window), and where its "Hear it" plays into a headset. */
  callWindow?: boolean;
  /** Only with labels_v2 (contract 2.0.0-ce: Settings › Labels, the label editor and the suggested labels). */
  labelsV2?: boolean;
  /** Only while the person's own sidebar is on (sidebar_custom, contract 2.0.0-cg). */
  sidebar?: boolean;
}

export interface SettingEntry {
  id: string;
  title: string;
  /** The page the row is on; for a page, the page it opens from (null: the Settings root). */
  page: string | null;
  /** The root header a root row or root page sits under. */
  root?: RootSection;
  /** The header inside the page. */
  section?: string;
  kind: SettingKind;
  description?: string;
  options?: readonly SettingOption[];
  /** The title in the new look when it differs from the classic one; searched like the title. */
  titleV2?: string;
  /** Extra titles searched like the title, never shown ("Transcription language"). */
  aliases?: readonly string[];
  keywords?: readonly string[];
  /** Roman Urdu spellings. */
  ru?: readonly string[];
  /** Urdu script. */
  ur?: readonly string[];
  requires?: SettingRequires;
  /** Shown in the upgrade flow rather than as a row of its page. */
  flow?: boolean;
  /** "Reset to defaults" on its page puts it back. */
  resettable?: boolean;
  /** Help entries: the whole answer (its first sentence is the result's second line) and the setting it opens. */
  answer?: string;
  target?: string;
}

const opts = (...pairs: (readonly [string, string, boolean?])[]): SettingOption[] => pairs.map(([value, label, isDefault]) => ({ value, label, ...(isDefault ? { default: true } : {}) }));

/** The call apps Calls & meetings lists, in order (CaptureSettings' AUTO_RECORD_APPS). */
export const CALL_APPS: readonly (readonly [string, string])[] = [
  ["whatsapp", "WhatsApp"], ["whatsapp_business", "WhatsApp Business"], ["whatsapp_web", "WhatsApp Web"],
  ["google_meet", "Google Meet"], ["zoom", "Zoom"], ["microsoft_teams", "Microsoft Teams"],
];

/** Notification kinds (the 11 of the core, plus Plan & payments), in the phone's channel order. */
export const NOTIFICATION_KINDS: readonly (readonly [string, string, string])[] = [
  ["recording", "Recording", "A recording that could not start or was not saved."],
  ["transcription", "Transcription", "A transcript is ready, or could not be made."],
  ["enhancement", "Enhancement", "Transcript views, briefs, call notes and answers that are ready."],
  ["uploads", "Uploads", "An upload that needs you."],
  ["call_capture", "Call capture & readiness", "Calls that won't be recorded fully. Quiet hours never hold these back."],
  ["sharing", "Sharing", "Something shared with you."],
  ["account", "Account & security", "A new device signed in to your account."],
  ["usage", "Usage & limits", "The monthly transcription limit."],
  ["plan_payments", "Plan & payments", "Your upgrade requests, receipts and when your plan ends."],
  ["live_translate", "Live Translate", "Live Translate news."],
  ["app_updates", "App updates", "A new version is ready to install."],
  ["other", "Other", "Anything else."],
];

/** The global shortcuts, in Settings' order. */
export const SHORTCUT_ACTIONS: readonly (readonly [string, string])[] = [
  ["record_now", "Record now"],
  ["toggle_captions", "Show or hide captions"],
  ["toggle_saving", "Start or stop saving"],
  ["copy_last2_min", "Copy the last 2 minutes"],
  ["dictation", "Dictation"],
  ["voice_note", "Capture a voice note"],
  ["mark", "Bookmark this moment"],
  ["hide_all", "Hide EchoLedger windows"],
  ["capture_screen", "Capture screen now"],
  // The Call Assistant's keys: held only during a call with screen help on.
  ["help_now", "Help me now"],
  ["look_at_screen", "Look at screen"],
  // RD-1: the captions' and the card's size, held only while one of them shows small by default.
  ["small_window", "Small window"],
  ["medium_window", "Medium window"],
  ["large_window", "Large window"],
];

/** The shortcuts that work during calls only (held while a call's screen help is on), shown with that line. */
export const DURING_CALLS: ReadonlySet<string> = new Set(["help_now", "look_at_screen"]);
/** Their line in Settings. */
export const DURING_CALLS_LINE = "Works during calls only";
/** The window size keys (shortcuts.rs WINDOW_SIZES): held while the captions or the card show small by default. */
export const WINDOW_SIZE_KEYS: ReadonlySet<string> = new Set(["small_window", "medium_window", "large_window"]);
/** Their line in Settings and Help. */
export const WINDOW_SIZE_LINE = "Works while the captions or the Assistant show";
/** The line under a shortcut that is held only some of the time; none for the others. */
export function shortcutWhen(action: string): string | null {
  return DURING_CALLS.has(action) ? DURING_CALLS_LINE : WINDOW_SIZE_KEYS.has(action) ? WINDOW_SIZE_LINE : null;
}

/** The questions Help answers (desktop wording). */
export const HELP_ARTICLES: readonly SettingEntry[] = [
  { id: "help.article.pay", title: "How do I pay for Pro or Business?", page: "help", kind: "help", target: "plan.upgrade", requires: { plans: true },
    answer: "Click Upgrade, choose a plan and send the amount to the account shown (bank transfer or JazzCash). Then add a screenshot of the receipt." },
  { id: "help.article.approval_time", title: "How long does approval take?", page: "help", kind: "help", target: "plan.request", requires: { plans: true },
    answer: "We check receipts every day. Most are done within a few hours." },
  { id: "help.article.receipt", title: "How do I send my payment screenshot?", page: "help", kind: "help", target: "plan.receipt", requires: { plans: true },
    answer: "Open Settings › Plan & usage, open your request and choose Add receipt. You can also paste a screenshot or drop the file on the window." },
  { id: "help.article.free_key", title: "When do transcripts use my own Groq key?", page: "help", kind: "help", target: "key", requires: { plans: true },
    answer: "On Free once this month's minutes are used up, and always on a plan without included transcription. Create a free key at console.groq.com and paste it in Settings › Transcription key." },
  { id: "help.article.minutes_reset", title: "When do my minutes reset?", page: "help", kind: "help", target: "plan.usage.minutes", requires: { plans: true },
    answer: "Your minutes reset on the 1st of each month. Unused minutes don't carry over." },
  { id: "help.article.dark_mode", title: "How do I turn on dark mode?", page: "help", kind: "help", target: "appearance.theme",
    answer: "Go to Settings › Appearance › Theme and choose Dark." },
  { id: "help.article.delete", title: "How do I delete my account?", page: "help", kind: "help", target: "privacy.delete_account", requires: { account: true },
    answer: "Go to Settings › Privacy & data › Delete my account. We erase your recordings and data." },
];

export const SETTINGS: readonly SettingEntry[] = [
  // ---- Recording ----------------------------------------------------------------------------------------------------
  { id: "calls", title: "Calls & meetings", page: null, root: "Recording", kind: "page",
    keywords: ["call recording", "auto record", "meeting", "whatsapp call", "call"], ru: ["call", "kol", "call record", "mulaqat"], ur: ["کال", "ریکارڈنگ", "میٹنگ"] },
  ...CALL_APPS.map(([app, name]): SettingEntry => ({ id: `calls.app.${app}`, title: name, page: "calls", section: "Record automatically", kind: "switch", resettable: true,
    keywords: [name.toLowerCase(), "auto record"] })),
  { id: "calls.ask_unknown", title: "Ask about unknown apps", page: "calls", section: "Record automatically", kind: "switch", resettable: true,
    description: "When an app EchoLedger doesn't know starts using the microphone, a small prompt asks whether to record it.",
    keywords: ["unknown app", "unrecognised app", "prompt", "ask me"] },
  { id: "calls.browser_tabs", title: "Read browser tab addresses", page: "calls", section: "Record automatically", kind: "switch", requires: { os: "macos" }, resettable: true,
    keywords: ["google meet browser", "tab", "url"] },
  // The call choice (docs/v2/copy/call-choice.md): one choice of four, each with its help line. Don't record calls is the
  // one switch for recording calls by themselves (autoMode off, afterEachCallOf); there is no separate Auto-record row.
  { id: "calls.after", title: "After each call", page: "calls", section: "After each call", kind: "choice", resettable: true, aliases: ["After a call", "Auto-record calls"],
    options: opts(["ask", "Ask me", true], ["always_transcribe", "Transcribe every call"], ["always_audio", "Save audio only"], ["off", "Don't record calls"]),
    keywords: ["save", "save audio", "audio only", "transcribe", "delete", "ask before saving", "card after the call", "don't record", "automatic", "record calls", "auto record"],
    ru: ["baad mein", "save karo", "khud record"], ur: ["ہر کال کے بعد", "کال کے بعد", "خودکار ریکارڈ"] },
  { id: "calls.ask_when", title: "When to ask", page: "calls", section: "After each call", kind: "choice", resettable: true,
    options: opts(["after", "After the call (recommended)", true], ["start", "At the start of the call"]),
    keywords: ["ask at the start", "banner", "start of the call", "after the call"], ru: ["kab poochen"], ur: ["کب پوچھیں"] },
  { id: "calls.reminder", title: "Recording reminder", page: "calls", section: "Recording reminder", kind: "choice", resettable: true,
    options: opts(["remind", "Remind me", true], ["off", "Don't remind me"]),
    keywords: ["consent", "let them know", "tell them", "recording notice", "recording law"], ru: ["yaad dihani"], ur: ["ریکارڈنگ کی یاد دہانی"] },
  { id: "calls.skip_short", title: "Skip calls shorter than", page: "calls", section: "After each call", kind: "choice", resettable: true,
    options: opts(["0", "Never"], ["5", "5 seconds"], ["10", "10 seconds", true], ["20", "20 seconds"], ["30", "30 seconds"]),
    keywords: ["short calls", "skip", "minimum length"], ru: ["chhoti call"], ur: ["مختصر کال"] },
  { id: "calls.sites", title: "Call sites", page: "calls", section: "Websites", kind: "page", keywords: ["never record", "website rules", "browser"] },
  { id: "calls.rules", title: "Call rules", page: "calls", section: "Call rules", kind: "page", requires: { callRules: true },
    keywords: ["rule", "contact", "per app", "don't record", "always transcribe"], ru: ["call ke qawaid"], ur: ["کال کے قواعد"] },
  // "Always … for <name>?" turned down or ignored, on any device, offered again (contract 2.0.0-x).
  { id: "calls.offers_reset", title: "Show these offers again", page: "calls", section: "Call rules", kind: "action", requires: { callRules: true },
    keywords: ["offer", "always for", "turned down", "declined", "ask again"], ru: ["dobara poochen"], ur: ["پیشکشیں دوبارہ"] },

  { id: "mic", title: "Microphone & audio", page: null, root: "Recording", kind: "page",
    keywords: ["microphone", "mic", "audio", "sound", "input"], ru: ["awaz", "aawaz", "mike", "mic"], ur: ["آواز", "مائیک"] },
  { id: "mic.device", title: "Microphone", page: "mic", kind: "choice", resettable: true,
    keywords: ["input device", "record from", "bluetooth", "headset", "earbuds", "usb mic"], ru: ["mike"], ur: ["مائیک"] },
  { id: "mic.levels", title: "Microphone level", page: "mic", kind: "info", keywords: ["level", "meter", "volume", "computer sound"], ru: ["awaz ki satah"] },
  { id: "mic.test", title: "Test recording", page: "mic", kind: "action", keywords: ["test", "try", "check mic"], ru: ["test karo"], ur: ["ٹیسٹ"] },
  { id: "mic.far_side_warning", title: "Silent caller warning", page: "mic", kind: "switch", resettable: true,
    description: "Warns you on the recording controls when a call hasn't heard the other side for 30 seconds.",
    keywords: ["silent", "other side silent", "other person not heard", "far side", "warn me"], ru: ["dusri taraf", "khamosh"], ur: ["خاموش"] },
  { id: "mic.headsets", title: "Headset or speakers", page: "mic", kind: "list", requires: { callWindow: true },
    description: "Hear it plays words of a call into a headset only, so nobody else hears them.",
    keywords: ["headphones", "earphones", "hear it", "speaker", "play", "jack"], ru: ["headphone", "speaker"], ur: ["ہیڈفون", "اسپیکر"] },
  { id: "mic.perm.microphone", title: "Microphone", page: "mic", section: "Permissions", kind: "info", keywords: ["permission", "allow", "access"], ru: ["ijazat"], ur: ["اجازت"] },
  { id: "mic.perm.system_audio", title: "Screen and system audio", page: "mic", section: "Permissions", kind: "info", requires: { os: "macos" },
    keywords: ["permission", "allow", "access", "system audio", "other side"], ru: ["ijazat"], ur: ["اجازت"] },

  { id: "captions", title: "Captions", page: null, root: "Recording", kind: "page", keywords: ["captions", "live text", "overlay", "bubble"], ru: ["caption", "likhai"], ur: ["کیپشن"] },
  { id: "captions.enabled", title: "Live captions while recording", page: "captions", kind: "switch", resettable: true, keywords: ["live captions", "subtitles while recording"] },
  { id: "captions.call_window", title: "Open the call window", page: "captions", kind: "choice", resettable: true, requires: { mdWindow: true },
    description: "It always opens to ask if everybody said yes. Then it stays, or a small bar takes its place.",
    options: opts(["always", "For every call", true], ["with_file", "Only for calls with a person or project"], ["never", "Never"]),
    keywords: ["call window", "opens by itself", "small bar", "madad", "project"], ru: ["window kholo", "khud khule"], ur: ["کال ونڈو", "خود کھلے"] },
  { id: "captions.style", title: "Style", page: "captions", kind: "page", keywords: ["caption style", "look"] },
  { id: "captions.size", title: "Text size", page: "captions.style", kind: "segmented", resettable: true,
    options: opts(["small", "Small"], ["medium", "Medium", true], ["large", "Large"]), keywords: ["font size", "bigger text", "smaller"], ru: ["bara", "chhota"], ur: ["سائز"] },
  { id: "captions.lines", title: "Lines", page: "captions.style", kind: "segmented", resettable: true,
    options: opts(["2", "2"], ["3", "3", true], ["5", "5"]), keywords: ["rows", "how many lines"], ru: ["lines"] },
  { id: "captions.position", title: "Position", page: "captions.style", kind: "choice", resettable: true,
    // With the pill on the screen the captions are in its stack (PILL-06); this corner is theirs without it.
    description: "Where captions sit when the pill is hidden.",
    options: opts(["bottom_right", "Bottom right", true], ["top_right", "Top right"], ["bottom_left", "Bottom left"], ["top_left", "Top left"]),
    keywords: ["top", "bottom", "place", "corner"], ru: ["upar", "neeche"], ur: ["اوپر", "نیچے"] },
  { id: "captions.width", title: "Width", page: "captions.style", kind: "segmented", resettable: true,
    options: opts(["narrow", "Narrow"], ["normal", "Normal", true], ["wide", "Wide"]), keywords: ["wide", "narrow"] },
  { id: "captions.autohide", title: "Hide when nobody speaks", page: "captions.style", kind: "choice", resettable: true,
    options: opts(["0", "Never", true], ["5", "After 5 seconds"], ["10", "After 10 seconds"], ["30", "After 30 seconds"]), keywords: ["auto hide", "fade"], ru: ["chupao"] },
  { id: "captions.opacity", title: "Background opacity", page: "captions.style", kind: "slider", resettable: true, keywords: ["transparency", "see through"] },
  { id: "captions.compact", title: "Compact captions", page: "captions.style", kind: "switch", resettable: true,
    description: "Shows speakers by colour instead of the Me and Client labels.", keywords: ["small", "compact"] },
  { id: "captions.me_colour", title: "Colour for Me", page: "captions.style", kind: "choice", resettable: true, keywords: ["color", "my colour", "speaker colour"], ru: ["mera rang"], ur: ["رنگ"] },
  { id: "captions.client_colour", title: "Colour for Client", page: "captions.style", kind: "choice", resettable: true, keywords: ["color", "other person", "client colour"], ru: ["client ka rang"], ur: ["رنگ"] },

  { id: "screen", title: "Screen moments", page: null, root: "Recording", kind: "page", keywords: ["screenshots", "shared screen", "capture"], ru: ["screenshot"], ur: ["اسکرین"] },
  { id: "screen.enabled", title: "Keep screen moments", page: "screen", kind: "switch", resettable: true,
    description: "The recording controls turn screens on or off for each recording.", keywords: ["screen moments", "screenshots"] },
  // SCR-01: off for voice notes, dictation and meetings started by hand; on during calls, unless every meeting is chosen.
  { id: "screen.during", title: "Screens on during", page: "screen", kind: "choice", resettable: true,
    options: opts(["calls", "Calls", true], ["all_meetings", "Calls and meetings you start"]), keywords: ["calls only", "meetings", "by default", "voice notes"] },
  { id: "screen.target", title: "Capture", page: "screen", kind: "choice", resettable: true,
    options: opts(["meeting_window", "The meeting window", true], ["whole_screen", "The whole screen"]), keywords: ["meeting window", "whole screen"] },
  { id: "screen.border", title: "Capture border", page: "screen", kind: "info", requires: { os: "windows" }, keywords: ["yellow border", "windows"] },
  { id: "screen.permission", title: "Screen Recording", page: "screen", kind: "info", requires: { os: "macos" }, keywords: ["macos permission", "screen recording"] },
  { id: "screen.excluded", title: "Never capture these apps", page: "screen", kind: "page", keywords: ["excluded apps", "password managers", "private apps"] },

  { id: "voice", title: "Voice notes & dictation", page: null, root: "Recording", kind: "page",
    keywords: ["voice note", "dictation", "voice typing"], ru: ["awaz se likhna", "voice note"], ur: ["وائس نوٹ"] },
  { id: "voice.shortcut_mode", title: "How the shortcut works", page: "voice", section: "Dictation", kind: "choice", resettable: true,
    options: opts(["toggle", "Press to start, press again to insert", true], ["push_to_talk", "Hold the shortcut while speaking"]), keywords: ["hotkey", "push to talk", "toggle"] },
  { id: "voice.output", title: "Dictation output", page: "voice", section: "Dictation", kind: "choice", resettable: true,
    options: opts(["type", "Type into the focused app", true], ["clipboard", "Copy to clipboard"]), keywords: ["paste", "type", "clipboard"] },
  { id: "voice.cleanup", title: "Clean up the text", page: "voice", section: "Dictation", kind: "switch", resettable: true,
    description: "Removes “um” and repeated words, and adds capitals and a full stop.", keywords: ["punctuation", "filler words", "um"], ru: ["saaf"] },
  { id: "voice.sounds", title: "Start and stop sounds", page: "voice", section: "Dictation", kind: "switch", resettable: true, keywords: ["beep", "sound", "chime"], ru: ["awaz", "beep"], ur: ["آواز"] },
  { id: "voice.replacements", title: "Replacements", page: "voice", section: "Dictation", kind: "page", keywords: ["dictionary", "when i say", "replace"], ru: ["badlo"] },
  { id: "voice.snippets", title: "Snippets", page: "voice", section: "Dictation", kind: "page", keywords: ["text expansion", "phrase", "template"] },
  { id: "voice.history", title: "Recent dictations", page: "voice", section: "Dictation", kind: "page", keywords: ["history", "clear history"], ru: ["purani"], ur: ["تاریخ"] },

  // ---- Transcription ------------------------------------------------------------------------------------------------
  { id: "transcription.language", title: "Language", page: null, root: "Transcription", kind: "choice", aliases: ["Transcription language"], resettable: true,
    keywords: ["language", "roman urdu", "english", "urdu"], ru: ["zuban", "zaban", "boli", "angrezi", "arabi", "roman"], ur: ["زبان", "اردو", "انگریزی"] },
  { id: "words", title: "Custom words", page: null, root: "Transcription", kind: "page",
    keywords: ["vocabulary", "keyterms", "names", "jargon", "spelling", "project terms"], ru: ["alfaz", "lafz", "naam", "hijje"], ur: ["الفاظ", "نام"] },
  { id: "words.project", title: "Use terms from project", page: "words", kind: "choice", resettable: true, keywords: ["client", "project keyterms"], ru: ["project"], ur: ["پروجیکٹ"] },
  { id: "key", title: "Transcription key", page: null, root: "Transcription", kind: "page", requires: { plans: true },
    keywords: ["groq", "api key", "own key", "whisper", "free transcription"], ru: ["chabi", "key"], ur: ["چابی"] },
  { id: "key.saved", title: "Saved key", page: "key", kind: "info", requires: { plans: true }, keywords: ["remove key", "ending in"] },

  // ---- App ----------------------------------------------------------------------------------------------------------
  // Screen-share privacy (since v1.8.1; it replaces Captions › "Show during screen share").
  // V23-18: the Call Assistant's screen help, with ca_screen_help. The switch and Looks at stay on this computer
  // (call_prefs::DEVICE_ONLY); Apps never captured is screen moments' own list. V23-33: Show on my phone's switch, with
  // ca_phone_view. The page is there with either (settingsAvailability).
  { id: "assistant", title: "Call Assistant", page: null, root: "App", kind: "page",
    keywords: ["live assist", "assistant", "screen help", "look at screen", "show on my phone"], ru: ["assistant", "screen help", "phone"], ur: ["اسسٹنٹ", "اسکرین مدد", "فون"] },
  { id: "assistant.screen_help", title: "Screen help", page: "assistant", kind: "switch", requires: { screenHelp: true },
    description: "Call Assistant sends a picture of a window only when you press Look at screen, Look closer, Help me now or a button under its answer. It is saved only if you press Keep.",
    keywords: ["look at screen", "explain code", "screen help"], ru: ["screen dekho"], ur: ["اسکرین دیکھیں"] },
  { id: "assistant.screen_target", title: "Looks at", page: "assistant", kind: "choice", requires: { screenHelp: true },
    options: opts(["auto", "Automatic", true], ["meeting", "The meeting window"], ["mine", "My screen"], ["ask", "Ask me each call"]),
    keywords: ["meeting window", "my screen", "which window"] },
  { id: "assistant.excluded", title: "Apps never captured", page: "assistant", kind: "link", requires: { screenHelp: true },
    keywords: ["excluded apps", "password managers", "private apps"] },
  { id: "assistant.phone_actions", title: "Let my phone press Help me now", page: "assistant", kind: "switch", requires: { phoneView: true },
    description: "While your phone shows Call Assistant, it can press Help me now and the answer's buttons.",
    keywords: ["show on my phone", "phone", "second screen", "companion"], ru: ["phone", "mobile"], ur: ["فون", "موبائل"] },
  { id: "share_privacy", title: "Screen-share privacy", page: null, root: "App", kind: "page",
    keywords: ["privacy", "screen sharing", "screen share", "hide from screen sharing", "presentation", "private notes", "zoom", "teams", "meet"], ru: ["screen share", "chupao"], ur: ["اسکرین شیئر"] },
  // V23-11 (ca_privacy_v2): the account's switch, which decides the four windows' default during calls only (a call keeps
  // it as it was when the call started), and the Learn more under the rows. Live Translate follows it, with no row of its
  // own then, so Live Translate's words find it.
  { id: "share_privacy.calls", title: "Private during calls", page: "share_privacy", kind: "switch", requires: { privacyV2: true },
    description: "People watching your screen share or recording don't see the assistant card, captions or controls. You can show any window from the window itself.",
    // Titles stay short (31 characters); the switch's whole sentence is found by search too.
    aliases: ["During calls, keep EchoLedger windows private", "Hide live words", "Hide EchoLedger from screen sharing"],
    keywords: ["screen share", "screen sharing", "private", "during calls", "recording", "hide from screen shares", "account", "live translate"], ru: ["screen share", "private rakho", "tarjuma"], ur: ["اسکرین شیئر", "نجی رکھیں", "ترجمہ"] },
  { id: "share_privacy.main_timed", title: "Hide main window for a while", page: "share_privacy", kind: "info", requires: { privacyV2: true },
    keywords: ["hide for", "15 minutes", "1 hour", "until i quit", "main window", "screen share"], ru: ["main window chupao"], ur: ["مین ونڈو چھپائیں"] },
  { id: "share_privacy.learn", title: "Learn more", page: "share_privacy", kind: "info", requires: { privacyV2: true },
    description: "Private means EchoLedger keeps its own windows out of screen shares, screen recordings and screenshots made on this computer. It does not change what people in the room, or monitoring and exam software, can see.",
    keywords: ["learn more", "private", "screen share", "exam software", "monitoring"], ru: ["private ka matlab"], ur: ["نجی کا مطلب"] },
  // Since v2.0 each window has its own: the main window shown unless hidden for a while, the Live Assist card and the
  // captions hidden unless shown on that window; the other floating windows follow "Other floating windows".
  { id: "share_privacy.main", title: "Main window", page: "share_privacy", kind: "info",
    keywords: ["hide from screen shares", "show in screen shares", "main window", "hide for", "until this call ends"], ru: ["main window chupao"], ur: ["مین ونڈو"] },
  { id: "share_privacy.card", title: "Live Assist card", page: "share_privacy", kind: "info",
    keywords: ["assist card", "answer card", "show this card in screen shares"], ru: ["card dikhao"], ur: ["کارڈ"] },
  { id: "share_privacy.captions", title: "Captions", page: "share_privacy", kind: "info",
    keywords: ["captions in screen share", "show captions in screen shares"], ru: ["captions dikhao"], ur: ["کیپشن"] },
  // Since 2.0.14 (FIX-01) the setting covers Live Translate only: the recording controls, the after-call card and the
  // dictation box always show; the captions and the Live Assist card are shown only from their own window.
  // FIX-01: the windows that always show in screen shares and screenshots (the dictation box is decision 8's exception).
  { id: "share_privacy.always", title: "Recording controls", page: "share_privacy", kind: "info",
    aliases: ["Recording controls & after-call card", "After-call card"],
    keywords: ["always shown", "screenshots", "screen recording"], ru: ["hamesha dikhe"], ur: ["ہمیشہ دکھائی دے"] },
  // CA-A4 (ca_privacy_v2): the recording controls have their own switch, so the after-call card has its own row.
  { id: "share_privacy.after_call", title: "After-call card", page: "share_privacy", kind: "info", requires: { privacyV2: true },
    keywords: ["always shown", "after-call card", "screenshots", "screen recording"], ru: ["hamesha dikhe"], ur: ["کال کے بعد کا کارڈ"] },
  { id: "share_privacy.dictation", title: "Dictation box", page: "share_privacy", kind: "info",
    keywords: ["always shown", "dictation", "your own words", "screenshots"], ru: ["dictation hamesha dikhe"], ur: ["ڈکٹیشن"] },
  { id: "share_privacy.hiding", title: "Live Translate", page: "share_privacy", kind: "choice", resettable: true,
    aliases: ["Other floating windows", "Hide live words", "Hide from screen sharing", "Hide EchoLedger from screen sharing"],
    options: opts(["all", "Hidden from screen shares", true], ["off", "Shown in screen shares"]),
    // The help line (a decision of the call choice plan): the OS has one flag for screen sharing and screenshots.
    description: "Also hidden from your own screenshots",
    keywords: ["live translate", "translation", "live words", "show during screen share", "screenshot", "screen capture"], ru: ["screen share mein chupao", "chupana", "tarjuma"], ur: ["اسکرین شیئر میں چھپائیں", "ترجمہ"] },
  { id: "share_privacy.status", title: "Status", page: "share_privacy", kind: "info", keywords: ["private", "badge", "black box"], ru: ["haalat", "private"], ur: ["حالت", "نجی"] },
  { id: "share_privacy.old_windows", title: "On this Windows version", page: "share_privacy", kind: "choice", requires: { os: "windows" }, resettable: true,
    options: opts(["black_box", "Black box", true], ["show", "Show normally"]), keywords: ["black box", "older windows", "windows 10"], ru: ["purani windows", "kala dabba"], ur: ["پرانی ونڈوز"] },
  { id: "share_privacy.check", title: "Check screen-share privacy", page: "share_privacy", section: "Check", kind: "page", aliases: ["Share Check", "See what others see"],
    keywords: ["test", "share check", "what others see", "check now", "last check"], ru: ["check karo", "jaanch"], ur: ["جانچ", "چیک کریں"] },
  { id: "share_privacy.zoom", title: "Set up Zoom", page: "share_privacy", section: "Meeting apps", kind: "action", requires: { os: "macos" },
    keywords: ["zoom", "window filtering", "advanced capture", "screen capture mode"], ru: ["zoom setting"], ur: ["زوم"] },
  { id: "share_privacy.one_window", title: "I share one window or a tab", page: "share_privacy", section: "Meeting apps", kind: "switch", requires: { os: "macos" }, resettable: true,
    description: "EchoLedger stays on screen when you share your whole screen.",
    keywords: ["one window", "tab", "whole screen", "safety net"], ru: ["ek window", "tab"], ur: ["ایک ونڈو", "ٹیب"] },
  { id: "share_privacy.demo", title: "Show Live Translate for 10 min", page: "share_privacy", section: "Sharing", kind: "action", keywords: ["demo", "show echoledger"], ru: ["dikhao", "demo"], ur: ["دکھائیں"] },
  { id: "share_privacy.hide_all", title: "Hide EchoLedger windows", page: "share_privacy", section: "Sharing", kind: "info",
    keywords: ["shortcut", "hide windows", "hide echoledger windows now", "show echoledger windows", "hidden"], ru: ["windows chupao", "chupao", "windows dikhao"], ur: ["ونڈوز چھپائیں", "چھپائیں", "ونڈوز دکھائیں"] },
  { id: "share_privacy.displays", title: "Move to the other display", page: "share_privacy", section: "Sharing", kind: "action", keywords: ["second monitor", "display", "sidecar", "ipad"], ru: ["doosri screen"], ur: ["دوسری اسکرین"] },
  { id: "share_privacy.diagnostics", title: "Send diagnostics", page: "share_privacy", section: "Diagnostics", kind: "switch", resettable: true,
    description: "Sends each check's result with your system and app version to EchoLedger, never a picture or a window title.",
    keywords: ["diagnostics", "report", "share check results"], ru: ["report bhejo"], ur: ["رپورٹ"] },
  { id: "share_privacy.copy", title: "Copy diagnostics", page: "share_privacy", section: "Diagnostics", kind: "action", keywords: ["diagnostics", "copy", "support"], ru: ["copy karo"], ur: ["کاپی"] },
  { id: "appearance", title: "Appearance", page: null, root: "App", kind: "page", keywords: ["look", "display", "theme"], ru: ["shakal", "rang"], ur: ["ظاہری شکل"] },
  { id: "appearance.theme", title: "Theme", page: "appearance", kind: "segmented", resettable: true,
    options: opts(["light", "Light"], ["dark", "Dark"], ["system", "System", true]), keywords: ["dark mode", "night mode", "light mode", "black"], ru: ["raat", "andhera", "roshni", "kala"], ur: ["ڈارک", "تھیم"] },
  { id: "appearance.sidebar", title: "Sidebar style", page: "appearance", kind: "segmented", resettable: true,
    options: opts(["light", "Light", true], ["dark", "Dark"], ["grey", "Soft grey"]), keywords: ["sidebar colour", "menu"] },
  { id: "appearance.density", title: "Density", page: "appearance", kind: "segmented", resettable: true,
    options: opts(["comfortable", "Comfortable", true], ["compact", "Compact"]), keywords: ["spacing", "compact", "dense"] },
  { id: "appearance.compact_rail", title: "Compact rail (icons only)", page: "appearance", kind: "switch", requires: { rail: true }, resettable: true,
    description: "The rail shows its icons without their names. Point at an icon to see its name.",
    keywords: ["rail", "icons only", "hide names", "hide labels", "labels", "compact", "smaller"], ru: ["sirf icons", "naam chhupao"], ur: ["صرف آئیکن"] },
  // The person's own sidebar (sidebar_custom, contract 2.0.0-cg): its items, names, Customize mode and Reset, the same on
  // every device. With it, Show names under icons takes the compact rail's place.
  { id: "appearance.sidebar_items", title: "Sidebar items", page: "appearance", section: "Sidebar", kind: "list", requires: { rail: true, sidebar: true },
    description: "Hide, show and reorder the sidebar's items.",
    keywords: ["sidebar", "rail", "reorder", "order", "move", "hide", "show", "customize", "customise", "menu", "items", "left bar"], ru: ["sidebar", "tarteeb", "chhupao", "dikhao"], ur: ["سائیڈ بار", "ترتیب"] },
  { id: "appearance.sidebar_names", title: "Show names under icons", page: "appearance", section: "Sidebar", kind: "switch", requires: { rail: true, sidebar: true },
    description: "Off: the sidebar shows its icons only. Point at an icon to see its name.",
    keywords: ["sidebar", "rail", "icons only", "names", "labels", "compact", "hide names"], ru: ["sirf icons", "naam"], ur: ["صرف آئیکن", "نام"] },
  { id: "appearance.sidebar_customize", title: "Customize on the sidebar", page: "appearance", section: "Sidebar", kind: "action", requires: { rail: true, sidebar: true },
    description: "Drag and hide items right on the sidebar, or right-click the sidebar.",
    keywords: ["customize sidebar", "edit sidebar", "drag", "rearrange"], ru: ["sidebar badlo"], ur: ["سائیڈ بار"] },
  { id: "appearance.sidebar_reset", title: "Reset the sidebar", page: "appearance", section: "Sidebar", kind: "action", requires: { rail: true, sidebar: true },
    description: "The original order, with every item shown.", keywords: ["reset sidebar", "default sidebar", "original order", "show all"], ru: ["wapas"], ur: ["ری سیٹ"] },
  { id: "appearance.language", title: "Language", page: "appearance", kind: "segmented", requires: { urdu: true, account: true },
    description: "The same on the web and the phone.", options: opts(["en", "English", true], ["ur", "اردو"]).map((o) => ({ ...o, lang: o.value })),
    keywords: ["language", "urdu", "english", "translate", "right to left"], ru: ["zaban", "urdu", "angrezi"], ur: ["زبان", "اردو", "انگریزی"] },
  { id: "appearance.zoom", title: "Zoom", page: "appearance", kind: "slider", requires: { zoom: true }, resettable: true,
    description: "Zoom in and out, or back to 100%.",
    keywords: ["zoom", "zoom in", "zoom out", "bigger", "smaller", "scale", "magnify", "actual size"], ru: ["bara karo", "chhota karo"], ur: ["زوم", "بڑا کریں"] },
  { id: "appearance.clock", title: "Times", page: "appearance", kind: "segmented", resettable: true,
    options: opts(["12", "12-hour", true], ["24", "24-hour"]), keywords: ["clock", "time format", "am pm"], ru: ["waqt", "ghanta"], ur: ["وقت"] },
  { id: "appearance.design", title: "Design", page: "appearance", kind: "action",
    description: "Classic, or the new design: try it and come back whenever you like.",
    keywords: ["new design", "new look", "classic", "old look", "v2", "switch back", "try the new design", "redesign"], ru: ["naya design", "purana design"], ur: ["نیا ڈیزائن"] },

  { id: "labels", title: "Labels", page: null, root: "App", kind: "page", requires: { labelsV2: true }, description: "Your labels' names, colours and icons, and the suggested ones.",
    keywords: ["label", "tags", "tag", "lists", "colours", "icons", "suggested labels", "default labels", "restore default labels"], ru: ["label", "labels"], ur: ["لیبل", "لیبلز"] },
  { id: "notifications", title: "Notifications", page: null, root: "App", kind: "page", keywords: ["alerts", "push", "notification"], ru: ["ittila", "ittilaat", "alert", "ghanti"], ur: ["اطلاع", "اطلاعات"] },
  { id: "notifications.enabled", title: "Show notifications", page: "notifications", kind: "switch", resettable: true, keywords: ["turn off notifications", "mute", "silence"], ru: ["band karo"] },
  { id: "notifications.sounds", title: "Play sounds", page: "notifications", kind: "switch", resettable: true, keywords: ["sound", "silent", "chime"], ru: ["awaz"], ur: ["آواز"] },
  { id: "notifications.quiet", title: "Quiet hours", page: "notifications", kind: "switch", resettable: true, keywords: ["do not disturb", "dnd", "night", "sleep", "silent"], ru: ["khamosh", "neend", "raat"], ur: ["خاموش"] },
  { id: "notifications.quiet_from", title: "From", page: "notifications", kind: "choice", resettable: true, keywords: ["start time"] },
  { id: "notifications.quiet_to", title: "To", page: "notifications", kind: "choice", resettable: true, keywords: ["end time"] },
  ...NOTIFICATION_KINDS.map(([key, title, description]): SettingEntry => ({ id: `notifications.kind.${key}`, title, page: "notifications", section: "Notify me about", kind: "switch", resettable: true,
    description, keywords: ["vibration", "sound", "test"], ru: ["awaz"] })),
  { id: "notifications.test", title: "Send a test notification", page: "notifications", kind: "action", keywords: ["test"] },

  { id: "lock", title: "App lock", page: null, root: "App", kind: "page", keywords: ["lock", "fingerprint", "face unlock", "pin", "password", "security"], ru: ["tala", "taala", "angootha", "chehra"], ur: ["تالا", "پاس ورڈ"] },
  { id: "lock.enabled", title: "App lock", page: "lock", kind: "switch", resettable: true, keywords: ["lock app", "lock echoledger", "biometric", "touch id", "windows hello"], ru: ["tala lagao"] },
  { id: "lock.after", title: "Lock after", page: "lock", kind: "choice", resettable: true,
    options: opts(["1", "After 1 minute"], ["5", "After 5 minutes", true], ["15", "After 15 minutes"], ["60", "After 1 hour"], ["0", "Only when the app starts"]),
    keywords: ["timeout", "auto lock", "lock when not used"] },
  { id: "lock.pin", title: "PIN", page: "lock", kind: "action", keywords: ["pin code", "passcode", "unlock"] },
  { id: "lock.now", title: "Lock now", page: "lock", kind: "action", keywords: ["lock immediately"] },

  { id: "storage", title: "Storage", page: null, root: "App", kind: "page", keywords: ["space", "storage", "disk", "full", "gb"], ru: ["jagah", "memory"], ur: ["جگہ", "اسٹوریج"] },
  { id: "storage.used", title: "Your storage", page: "storage", kind: "info", keywords: ["used space", "quota"] },
  { id: "storage.count", title: "Recordings", page: "storage", kind: "info", keywords: ["number of recordings"] },
  { id: "storage.bin", title: "Trash", page: "storage", kind: "info", keywords: ["trash", "bin", "recently deleted", "deleted", "restore"], ru: ["kachra", "mitaya hua"] },
  // STO-A: kept on the server for the person, the same on the phone, the computer and the web.
  // On an older server (no retention) the row says the days only, as "Recordings kept" did.
  { id: "storage.retention", title: "Keep recordings for", page: "storage", kind: "choice", aliases: ["Recordings kept"],
    keywords: ["retention", "auto delete", "how long", "days", "delete old recordings", "keep recordings", "never delete"], ru: ["kitne din", "kitne din rakhein", "purani recordings"],
    ur: ["ریکارڈنگز کتنے دن رکھیں", "کتنے دن"] },
  { id: "storage.retention_scope", title: "What to delete", page: "storage", kind: "choice", requires: { account: true },
    keywords: ["audio only", "delete audio", "keep transcripts", "everything"], ru: ["sirf audio"], ur: ["کیا حذف ہو", "صرف آڈیو"] },

  { id: "shortcuts", title: "Keyboard shortcuts", page: null, root: "App", kind: "page", keywords: ["hotkeys", "keys", "keyboard"] },
  ...SHORTCUT_ACTIONS.map(([action, title]): SettingEntry => ({
    id: `shortcuts.global.${action}`, title, page: "shortcuts", section: "Global shortcuts", kind: "action", resettable: true, keywords: ["shortcut", "hotkey"],
    ...(DURING_CALLS.has(action) ? { description: DURING_CALLS_LINE, requires: { screenHelp: true } } : {}),
    ...(WINDOW_SIZE_KEYS.has(action) ? { description: WINDOW_SIZE_LINE, requires: { compactFloating: true }, keywords: ["shortcut", "hotkey", "window size", "captions", "assistant"] } : {}),
  })),
  { id: "shortcuts.app", title: "In the app", page: "shortcuts", section: "In the app", kind: "list", keywords: ["keys", "search", "play pause", "find"] },
  { id: "app.autostart", title: "Start when I sign in", page: null, root: "App", kind: "switch", resettable: true, keywords: ["launch at login", "startup", "autostart", "open at login"] },
  // FIX-11: the Mac's menu bar icon, its timer, and the Dock icon's number.
  { id: "app.menu_bar_icon", title: "Show EchoLedger in the menu bar", description: "Shown while recording", page: null, root: "App", kind: "switch", requires: { os: "macos" }, resettable: true,
    keywords: ["menu bar", "status bar", "icon", "tray"], ru: ["menu bar icon"], ur: ["مینو بار"] },
  { id: "app.menu_bar_timer", title: "Show timer in the menu bar", page: null, root: "App", kind: "switch", requires: { os: "macos" }, resettable: true,
    keywords: ["menu bar", "timer", "recording time", "clock"], ru: ["timer"], ur: ["ٹائمر"] },
  // PARITY 38-39: the same two settings on Windows, for its notification area icon (the time is in the icon's tooltip:
  // Windows draws no words beside it).
  { id: "app.tray_icon", title: "Show in the notification area", description: "Shown while recording", page: null, root: "App", kind: "switch", requires: { os: "windows" }, resettable: true,
    keywords: ["notification area", "system tray", "tray", "taskbar", "icon"], ru: ["tray icon"], ur: ["نوٹیفکیشن ایریا"] },
  { id: "app.tray_timer", title: "Show timer on the icon", description: "When you point at it in the notification area", page: null, root: "App", kind: "switch", requires: { os: "windows" }, resettable: true,
    keywords: ["notification area", "tray", "timer", "recording time", "clock", "tooltip"], ru: ["timer"], ur: ["ٹائمر"] },
  // FIX-12: Windows' ✕.
  { id: "app.on_close", title: "When I close the window", page: null, root: "App", kind: "choice", requires: { os: "windows" }, resettable: true,
    keywords: ["close", "quit", "exit", "background", "tray", "notification area"], ru: ["band karo"], ur: ["بند کریں"] },
  { id: "app.dock_badge", title: "Show count on the app icon", page: null, root: "App", kind: "switch", requires: { os: "macos" }, resettable: true,
    keywords: ["dock", "badge", "count", "number", "app icon"], ru: ["dock ginti"], ur: ["ڈاک", "گنتی"] },
  // PARITY 37: the same setting on Windows, for the taskbar icon's count (the recording dot takes its place while recording).
  { id: "app.taskbar_badge", title: "Show count on the taskbar icon", page: null, root: "App", kind: "switch", requires: { os: "windows" }, resettable: true,
    keywords: ["taskbar", "badge", "count", "number", "app icon", "overlay"], ru: ["taskbar ginti"], ur: ["ٹاسک بار", "گنتی"] },

  // ---- Account ------------------------------------------------------------------------------------------------------
  { id: "profile", title: "Profile", page: null, root: "Account", kind: "page", requires: { account: true }, keywords: ["name", "email", "account", "me"], ru: ["naam", "mera account"], ur: ["پروفائل", "نام"] },
  { id: "profile.picture", title: "Picture", page: "profile", kind: "action", requires: { account: true }, keywords: ["photo", "avatar", "profile picture", "change photo"], ru: ["tasveer", "photo"], ur: ["تصویر"] },
  { id: "profile.name", title: "Name", page: "profile", kind: "info", requires: { account: true }, keywords: ["change name"], ru: ["naam"], ur: ["نام"] },
  { id: "profile.email", title: "Email", page: "profile", kind: "info", requires: { account: true }, keywords: ["change email"], ru: ["email"], ur: ["ای میل"] },
  { id: "profile.spoken_to_as", title: "Man or woman", page: "profile", kind: "choice", requires: { account: true, mdWindow: true },
    description: "Arabic and Urdu have different words for each.", options: opts(["", "Not said", true], ["him", "Man"], ["her", "Woman"]),
    keywords: ["gender", "arabic", "urdu", "translation"], ru: ["mard", "aurat"], ur: ["مرد", "خاتون"] },
  { id: "profile.workspace", title: "Workspace", page: "profile", kind: "info", requires: { account: true }, keywords: ["team", "role"], ru: ["team"], ur: ["ٹیم"] },
  { id: "profile.since", title: "Member since", page: "profile", kind: "info", requires: { account: true }, keywords: ["joined"] },
  { id: "profile.edit", title: "Edit profile", page: "profile", kind: "link", requires: { account: true }, keywords: ["edit", "change"] },

  { id: "plan", title: "Plan & usage", page: null, root: "Account", kind: "page", requires: { plans: true },
    keywords: ["plan", "package", "subscription", "billing", "usage", "limits", "minutes"], ru: ["package", "pakage", "plan", "qeemat", "keemat"], ur: ["پلان", "پیکج"] },
  { id: "plan.current", title: "Current plan", page: "plan", kind: "info", requires: { plans: true }, keywords: ["free", "pro", "business", "ultra", "my plan"], ru: ["mera plan"] },
  { id: "plan.upgrade", title: "Upgrade", page: "plan", kind: "action", requires: { plans: true },
    keywords: ["upgrade", "buy", "premium", "pro", "business", "ultra", "price", "pricing", "subscribe"], ru: ["khareedo", "upgrade"], ur: ["اپ گریڈ", "خریدیں"] },
  { id: "plan.usage.minutes", title: "Transcription", page: "plan", section: "This month", kind: "info", requires: { plans: true }, aliases: ["Transcription minutes"], keywords: ["minutes left", "limit", "usage", "quota"], ru: ["minute", "had"], ur: ["منٹ"] },
  { id: "plan.usage.storage", title: "Storage", page: "plan", section: "This month", kind: "info", requires: { plans: true }, keywords: ["storage limit", "gb"], ru: ["jagah"] },
  { id: "plan.usage.devices", title: "Devices", page: "plan", section: "This month", kind: "info", requires: { plans: true }, keywords: ["device limit"] },
  { id: "plan.usage.members", title: "Team members", page: "plan", section: "This month", kind: "info", requires: { plans: true }, keywords: ["seats", "people"], ru: ["log"] },
  { id: "plan.usage.uploads", title: "Uploads in the last 24 hours", page: "plan", section: "This month", kind: "info", requires: { plans: true }, flow: true, keywords: ["uploads", "daily limit"] },
  { id: "plan.included.retention_days", title: "Recordings kept", page: "plan", section: "Included in your plan", kind: "info", requires: { plans: true }, keywords: ["retention", "how long"] },
  { id: "plan.included.max_file_minutes", title: "Longest recording", page: "plan", section: "Included in your plan", kind: "info", requires: { plans: true }, keywords: ["file length", "hours"] },
  { id: "plan.included.uploads_per_day", title: "Uploads a day", page: "plan", section: "Included in your plan", kind: "info", requires: { plans: true }, keywords: ["uploads", "daily limit"] },
  { id: "plan.included.seats", title: "Team members", page: "plan", section: "Included in your plan", kind: "info", requires: { plans: true }, keywords: ["seats", "people"] },
  { id: "plan.compare", title: "See every feature", page: "plan", section: "Included in your plan", kind: "action", requires: { plans: true }, aliases: ["Compare plans"],
    keywords: ["features", "difference", "all features", "what's included"], ru: ["farq"], ur: ["موازنہ"] },
  { id: "plan.promo", title: "Promo code", page: "plan", section: "Payments", kind: "action", requires: { plans: true }, keywords: ["discount", "coupon", "voucher", "offer"], ru: ["discount", "riayat", "code"], ur: ["رعایت", "کوڈ"] },
  { id: "plan.request", title: "Upgrade request", page: "plan", kind: "info", requires: { plans: true }, flow: true, keywords: ["request", "pending", "status", "approval", "waiting"], ru: ["darkhwast", "intezar"], ur: ["درخواست"] },
  { id: "plan.payment_details", title: "Payment details", page: "plan", kind: "action", requires: { plans: true }, flow: true,
    keywords: ["bank", "iban", "account number", "raast", "jazzcash", "jazz cash", "jazzcash number", "mobile wallet", "easypaisa", "nayapay", "sadapay", "transfer", "pay"],
    ru: ["bank", "adaigi", "paisay bhejo"], ur: ["بینک", "ادائیگی", "جاز کیش"] },
  { id: "plan.receipt", title: "Payment receipt", page: "plan", kind: "action", requires: { plans: true }, flow: true,
    keywords: ["screenshot", "proof", "receipt", "transaction id", "tid", "slip"], ru: ["raseed", "rasid", "saboot", "screenshot"], ur: ["رسید", "ثبوت"] },
  { id: "plan.history", title: "Payments", page: "plan", section: "Payments", kind: "list", requires: { plans: true }, flow: true, keywords: ["history", "past payments", "invoice"] },

  { id: "security", title: "Sign-in & security", page: null, root: "Account", kind: "page", requires: { account: true }, keywords: ["security", "sign in", "login", "password", "2fa"], ru: ["hifazat", "login"], ur: ["سیکیورٹی"] },
  { id: "security.password", title: "Password", page: "security", kind: "link", requires: { account: true }, keywords: ["change password", "reset password"], ru: ["password badlo"], ur: ["پاس ورڈ"] },
  { id: "security.two_step", title: "Two-step sign-in", page: "security", kind: "link", requires: { account: true },
    keywords: ["2fa", "two factor", "authenticator", "otp", "mfa", "2 step", "two step", "verification code"] },
  { id: "security.google", title: "Google sign-in", page: "security", kind: "info", requires: { account: true }, keywords: ["google", "gmail", "link google"], ru: ["google"] },
  { id: "security.passkeys", title: "Passkeys", page: "security", section: "Passkeys", kind: "link", requires: { account: true }, keywords: ["passkey", "fingerprint", "face id", "webauthn"] },
  { id: "security.activity", title: "Sign-in activity", page: "security", kind: "page", requires: { account: true }, keywords: ["audit log", "recent activity", "history"] },
  { id: "security.signout_all", title: "Sign out everywhere", page: "security", kind: "action", requires: { account: true }, keywords: ["log out all devices", "logout everywhere"], ru: ["sab se logout"] },

  { id: "devices", title: "Devices", page: null, root: "Account", kind: "page", keywords: ["phone", "laptop", "computer", "paired", "signed in"], ru: ["mobile", "laptop"], ur: ["ڈیوائس"] },
  { id: "privacy", title: "Privacy & data", page: null, root: "Account", kind: "page", keywords: ["privacy", "data", "gdpr"], ru: ["raazdari"], ur: ["رازداری"] },
  { id: "privacy.consent", title: "Recording consent", page: "privacy", kind: "page", keywords: ["consent", "law", "legal", "permission to record"], ru: ["ijazat", "qanoon"], ur: ["اجازت"] },
  { id: "privacy.error_reports", title: "Send error reports", page: "privacy", kind: "switch",
    description: "When something in EchoLedger fails, it sends the kind of error and where in the app it happened. Never your recordings, transcripts, names or files.",
    keywords: ["crash", "crash reports", "error reports", "diagnostics", "bug", "sentry"], ru: ["kharabi", "error report", "crash"], ur: ["خرابی", "رپورٹ"] },
  { id: "privacy.export", title: "Export my data", page: "privacy", kind: "action", requires: { account: true }, keywords: ["download my data", "backup", "zip"], ru: ["data download"], ur: ["ڈیٹا"] },
  { id: "privacy.cancel_deletion", title: "Cancel deletion", page: "privacy", kind: "link", requires: { account: true }, keywords: ["keep my account", "undo delete", "stop deletion"] },
  { id: "privacy.delete_account", title: "Delete my account", page: "privacy", kind: "action", requires: { account: true },
    keywords: ["close account", "remove account", "delete account"], ru: ["account khatam", "account delete", "hatao"], ur: ["اکاؤنٹ ختم"] },

  // ---- Support ------------------------------------------------------------------------------------------------------
  { id: "help", title: "Help", page: null, root: "Support", kind: "page", description: "Guides, keyboard shortcuts, what's new and contact support",
    keywords: ["support", "help", "problem", "not working"], ru: ["madad", "masla"], ur: ["مدد"] },
  { id: "help.mac_check", title: "Mac check", page: "help", kind: "page", requires: { os: "macos" }, keywords: ["macos permissions", "diagnostics", "report"] },
  { id: "help.windows_check", title: "Windows check", page: "help", kind: "page", requires: { os: "windows" }, keywords: ["windows permissions", "diagnostics", "report"] },
  { id: "about", title: "About", page: null, root: "Support", kind: "page", keywords: ["version", "app info"] },
  { id: "about.version", title: "Version", page: "about", kind: "info", keywords: ["version", "build"] },
  { id: "about.updates", title: "Check for updates", page: "about", kind: "action", keywords: ["update", "new version", "download"], ru: ["update", "naya"], ur: ["اپ ڈیٹ"] },
  { id: "about.device_name", title: "Device name", page: "about", kind: "link", keywords: ["computer name", "this computer"] },
  { id: "about.server", title: "Server", page: "about", kind: "info", keywords: ["server", "host"] },
  { id: "about.technical", title: "Technical details", page: "about", kind: "page", keywords: ["api", "certificate", "pinning", "secure connection"] },
  { id: "about.technical.secure", title: "Secure connection", page: "about.technical", kind: "info", keywords: ["certificate", "pinning", "verified"] },
  { id: "about.technical.address", title: "Server address", page: "about.technical", kind: "info", keywords: ["url", "host"] },
  { id: "about.export_settings", title: "Export settings", page: "about", kind: "action", keywords: ["backup settings", "json", "file"] },
  { id: "about.import_settings", title: "Import settings", page: "about", kind: "action", keywords: ["restore settings"] },
  { id: "about.privacy", title: "Privacy policy", page: "about", kind: "link", keywords: ["legal"] },
  { id: "about.terms", title: "Terms", page: "about", kind: "link", keywords: ["legal"] },

  { id: "signout", title: "Sign out", page: null, root: "", kind: "action", keywords: ["log out", "logout", "sign off", "exit", "unpair"], ru: ["logout", "bahar niklo"], ur: ["لاگ آؤٹ"] },
  ...HELP_ARTICLES,
];

const BY_ID = new Map(SETTINGS.map((e) => [e.id, e]));

/** Titles that read differently in their place: their context key (i18n/context.ts), whose English is the title. */
const TITLE_KEYS: Readonly<Record<string, string>> = {
  "notifications.quiet_from": "settings_context.quiet_from",
  "notifications.quiet_to": "settings_context.quiet_to",
  // The app's own zoom (زوم); "Zoom" alone is the call app's name, the same in every language.
  "appearance.zoom": "actions_context.zoom",
};
/** Entries whose title is a name (a call app): the same in every language, as the app's own name is. */
const NAMED = new Set(CALL_APPS.map(([app]) => `calls.app.${app}`));

/** An entry's title in the window's language: a name as it is, a title read in its place by its context key. */
export function shownTitle(entry: SettingEntry): string {
  const own = BY_ID.get(entry.id) ?? entry;
  return NAMED.has(own.id) ? own.title : t(TITLE_KEYS[own.id] ?? own.title);
}

/**
 * An entry as the window shows it: in English the entry itself (but with the assistant's new name, ca_names: "Live
 * Assist card" is t()'s "Call Assistant card"); in another language a copy whose title, title in the new look,
 * description and options' labels are the catalogue's. An option named in its own language (lang: "اردو", "English")
 * keeps its words. The id, page, kind, keywords and the rest stay as they are.
 */
function shown(entry: SettingEntry): SettingEntry {
  if (language() === "en" && !newNames()) return entry;
  return {
    ...entry,
    title: shownTitle(entry),
    ...(entry.titleV2 ? { titleV2: t(entry.titleV2) } : {}),
    ...(entry.description ? { description: t(entry.description) } : {}),
    ...(entry.options ? { options: entry.options.map((o) => (o.lang ? o : { ...o, label: t(o.label) })) } : {}),
  };
}

/** One entry by id, in the window's language (throws for an id that is not in the registry, so a typo fails at once). */
export function setting(id: string): SettingEntry {
  const entry = BY_ID.get(id);
  if (!entry) throw new Error(`No setting "${id}" in the registry`);
  return shown(entry);
}

/** The title the new look shows, in the window's language: its own when it has one ("Trash"), else the title. */
export function titleV2(entry: SettingEntry): string {
  // From the registry's own entry (a copy setting() gave is already in the window's language).
  const own = BY_ID.get(entry.id) ?? entry;
  return own.titleV2 ? t(own.titleV2) : shownTitle(own);
}

/** The entry, or none for an id that is not in the registry. */
export function findSetting(id: string): SettingEntry | undefined {
  return BY_ID.get(id);
}

/** The title of a setting, in the window's language: rows read it from here. */
export function titleOf(id: string): string {
  return setting(id).title;
}

/** The root header an entry sits under. */
export function rootOf(entry: SettingEntry): RootSection {
  if (entry.page === null) return entry.root ?? "";
  let current: SettingEntry | undefined = BY_ID.get(entry.page);
  while (current && current.page !== null) current = BY_ID.get(current.page);
  return current?.root ?? "";
}

/**
 * `[root header, page title, sub-page title]`: where the entry lives, in the window's language; a page's own path ends
 * with its title.
 */
export function pathOf(given: SettingEntry, say: (words: string) => string = t): string[] {
  const entry = BY_ID.get(given.id) ?? given;
  const chain: string[] = [];
  let current: SettingEntry | undefined = entry.kind === "page" ? entry : entry.page ? BY_ID.get(entry.page) : undefined;
  while (current) {
    chain.unshift(say(current.title));
    current = current.page ? BY_ID.get(current.page) : undefined;
  }
  const root = rootOf(entry);
  if (entry.page === null && entry.kind !== "page") chain.push(say(entry.title));
  return root ? [say(root), ...chain] : chain;
}

/** How deep an entry is: a root row or root page 1, a row on a page 2, a row on a sub-page 3. */
export function depthOf(entry: SettingEntry): number {
  let depth = 1;
  let current = entry.page ? BY_ID.get(entry.page) : undefined;
  while (current) {
    depth++;
    current = current.page ? BY_ID.get(current.page) : undefined;
  }
  return depth;
}

/**
 * The breadcrumb a search result shows: the path without its last segment when that is the title ("App › Appearance"),
 * in the window's language (`say`: the English, for the search index).
 */
export function breadcrumbOf(given: SettingEntry, say: (words: string) => string = t): string {
  // Which segment goes is decided on the English path and title, then the rest is said in the window's language.
  const entry = BY_ID.get(given.id) ?? given;
  const path = pathOf(entry, (english) => english);
  if (path[path.length - 1] === entry.title) path.pop();
  return path.map(say).join(" › ");
}

/** The page a result opens: the entry's own page for a page, else the page it sits on (null: the root). */
export function pageFor(entry: SettingEntry): string | null {
  return entry.kind === "page" ? entry.id : entry.page;
}

/** The entries on one page, in registry order (null: the root rows and pages). */
export function entriesOn(page: string | null): SettingEntry[] {
  return SETTINGS.filter((e) => e.page === page && e.kind !== "help");
}

/** An option's label by value. */
export function optionLabel(id: string, value: string): string {
  return setting(id).options?.find((o) => o.value === value)?.label ?? value;
}
