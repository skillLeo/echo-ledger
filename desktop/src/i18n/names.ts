// The Call Assistant's names (PLAN_CALL_ASSISTANT D1, V23-02), behind `ca_names`: "Live Assist" is "Call Assistant", the
// rail's Coach is "Assistant" and Live is "Tools". While the flag is on, t() says each renamed line by its new key; off,
// the old words stay. The old keys stay in the catalogue (the web shares them) until they leave on both sides together.
// A window sets the flag from the ui flags it already reads, before its page draws (setNewNames).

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
