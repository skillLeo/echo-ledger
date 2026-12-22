// The Call Assistant's names (PLAN_CALL_ASSISTANT D1, V23-02), behind `ca_names`: "Live Assist" is "Call Assistant", the
// rail's Coach is "Assistant" and Live is "Tools". While the flag is on, t() says each renamed line by its new key; off,
// the old words stay. The old keys stay in the catalogue (the web shares them) until they leave on both sides together.
// A window sets the flag from the ui flags it already reads, before its page draws (setNewNames). The core's own lines
// follow the same flag through words::named (V23-34). The old keys, and RENAMED, go when ca_names is on for everyone.

/** Every old line the person can see, and its new line (each new key has its Urdu in ur.json). */
export const RENAMED: Readonly<Record<string, string>> = {
  "Live Assist": "Call Assistant",
  "Coach": "Assistant",
  "Show Live Assist card": "Show the assistant card",
  "Live Assist didn't start": "Call Assistant didn't start",
  "Live Assist will start when your call starts.": "Call Assistant will start when your call starts.",
  "Live Assist is on for this call": "Call Assistant is on for this call",
  "Live Assist: No time limit": "Call Assistant: No time limit",
  "Live Assist: :left of :limit minutes left": "Call Assistant: :left of :limit minutes left",
  "Live Assist, interview and meeting coach": "Call Assistant: help in interviews and client meetings",
  "Live Assist · your interview and meeting coach": "Call Assistant",
  "Live Assist card": "Call Assistant card",
  ":count Live Assist minute left this month|:count Live Assist minutes left this month": ":count Call Assistant minute left this month|:count Call Assistant minutes left this month",
  "Live words (Live Assist, captions, translation) are hidden from screen shares. To show one, use its own window's menu.":
    "Live words (Call Assistant, captions, translation) are hidden from screen shares. To show one, use its own window's menu.",
  "On Windows, EchoLedger's windows (the pill, captions and Live Assist too) are also hidden from your own screen shares for the whole recording.":
    "On Windows, EchoLedger's windows (the pill, captions and Call Assistant too) are also hidden from your own screen shares for the whole recording.",
  "Interview or big meeting? Practice with Coach": "Interview or client meeting? Call Assistant helps you speak.",
  "Starts Live Assist on every call that records by itself, with no prep. Each call uses your plan's Live Assist minutes.":
    "Starts Call Assistant on every call that records by itself, with no prep. Each call uses your plan's Call Assistant minutes.",
  "Live Assist, Live Translate and Dictation will have their place here. Until then, start them from Home or the tray.":
    "Call Assistant, Live Translate and Dictation will have their place here. Until then, start them from Home or the tray.",
  "EchoLedger's windows show in your screenshots; only the live words (Live Assist, captions, translation) are hidden from them. For support, send Copy diagnostics (Settings › Screen-share privacy).":
    "EchoLedger's windows show in your screenshots; only the live words (Call Assistant, captions, translation) are hidden from them. For support, send Copy diagnostics (Settings › Screen-share privacy).",
  // V23-34: the card, its prep and Record's menu (the card's window says ca_names too, AssistApp).
  "Start with Live Assist": "Start with Call Assistant",
  "Connecting to Live Assist…": "Connecting to Call Assistant…",
  "New Live Assist session": "New Call Assistant session",
  "Start now records the call and starts Live Assist together; it is saved without the after-call card. A scheduled session gets ready 2 minutes early and waits 10 minutes for the meeting.":
    "Start now records the call and starts Call Assistant together; it is saved without the after-call card. A scheduled session gets ready 2 minutes early and waits 10 minutes for the meeting.",
  "Live Assist isn't in your plan. Captions go on.": "Call Assistant isn't in your plan. Captions go on.",
  "Live Assist isn't set up on this server yet.": "Call Assistant isn't set up on this server yet.",
  "Another Live Assist session is running.": "Another Call Assistant session is running.",
  "This month's live captions time is used up, so Live Assist can't hear the call.":
    "This month's live captions time is used up, so Call Assistant can't hear the call.",
  "Live captions are off on this server, so Live Assist can't hear the call.":
    "Live captions are off on this server, so Call Assistant can't hear the call.",
  "Live Assist can't hear the call right now. Your recording is safe.": "Call Assistant can't hear the call right now. Your recording is safe.",
  "Live Assist stopped: sign in again to start a new session.": "Call Assistant stopped: sign in again to start a new session.",
  "Something went wrong with Live Assist.": "Something went wrong with Call Assistant.",
  "Start Live Assist for :title with :caller?": "Start Call Assistant for :title with :caller?",
  "Start Live Assist for :title?": "Start Call Assistant for :title?",
  "Start Live Assist for this call with :caller?": "Start Call Assistant for this call with :caller?",
  "Start Live Assist for this call?": "Start Call Assistant for this call?",
  // The card's ⋯ (AssistCardV2): the minutes line says the name, never "assist".
  ":count minute of assist left this month|:count minutes of assist left this month":
    ":count minute of Call Assistant left this month|:count minutes of Call Assistant left this month",
  // The card's notes on its time (card.ts modeNote): Call Assistant's time, never "assist hours" or "Assist is paused".
  "This month's assist hours are used. Assist is paused; captions go on.": "This month's Call Assistant time is used up. Captions go on.",
  "Switched to :mode to stay within your assist hours.": "Switched to :mode to stay within your Call Assistant time.",
  // Settings' group for captions, the assistant and share privacy, in the side bar's word: Live is Tools.
  "Live & overlays": "Tools & overlays",
};

/** The 30 days after the rename, people who used Live Assist read this once on its page. */
export const RENAME_NOTICE = "Live Assist is now Call Assistant. It works the same.";
export const RENAME_NOTICE_DAYS = 30;
/** What search still finds the assistant by, for two releases. */
export const OLD_NAME_ALIAS = "Live Assist";

let on = false;

/** `ca_names` from the window's flags: the new names from now on (each window, before its page draws). */
export function setNewNames(value: boolean): void {
  on = value;
}

/** The new names are on in this window. */
export function newNames(): boolean {
  return on;
}

/** The key t() says for `text`: its new one while the new names are on. */
export function renamedKey(text: string): string {
  return on ? RENAMED[text] ?? text : text;
}
