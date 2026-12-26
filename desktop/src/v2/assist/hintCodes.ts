// Screen help's error codes as the card says them (services/assist-relay/PROTOCOL.md "Screen help", the plan's limits
// and V23-16's Go deeper): one sentence each, in English here and in Urdu through the catalogue, and what the line offers.
// The core sends the same sentence with each `screen_error` (src-tauri/src/assist/card.rs, screen_error_sentence); a
// test keeps the two lists equal. A code not listed reads the core's sentence as it came.

export type ScreenCode = {
  /** The sentence, in English (the catalogue key). */
  line: string;
  /** The line ends with See plans (a limit or something the plan doesn't have). */
  plans?: boolean;
  /** Screen help can't be used now: the Look at screen row goes, and the line stays in its place. */
  hide?: boolean;
};

export const SCREEN_CODES: Readonly<Record<string, ScreenCode>> = {
  screen_help_limit: { line: "You've used this month's screen looks.", plans: true },
  screen_help_not_in_plan: { line: "Screen help isn't in your plan.", plans: true },
  tier_locked: { line: "Screen help isn't in your plan.", plans: true },
  deeper_locked: { line: "Go deeper on the screen isn't in your plan.", plans: true },
  folder_locked: { line: "Connect project folder isn't in your plan.", plans: true },
  deeper_used_up: { line: "Go deeper is used up for now. Plain looks still work." },
  deeper_unavailable_in_grace: { line: "Go deeper is paused while you use your extra minutes. Plain looks still work." },
  frame_invalid: { line: "That picture couldn't be read. Press Look at screen to take a new one." },
  frame_skipped: { line: "Press Look at screen to send the window." },
  nothing_to_answer: { line: "Ask a question or pick a window first." },
  project_too_large: { line: "The pinned files are too large. Unpin some, then try again." },
  screen_help_unavailable: { line: "Screen help isn't available yet.", hide: true },
  bad_message: { line: "Screen help isn't available yet.", hide: true },
  screen_http_unavailable: { line: "Screen help can't look at your screen on this connection.", hide: true },
  rate_limited: { line: "Still looking at the last one." },
  model_declined: { line: "Screen help couldn't help with this one." },
  turned_off: { line: "Screen help is paused for now. Your recording and captions go on." },
};

/** An error's line and what it offers: its code's, else the core's sentence as it came (pure). */
export function screenCode(code: string, message: string): ScreenCode {
  return SCREEN_CODES[code] ?? { line: message };
}
