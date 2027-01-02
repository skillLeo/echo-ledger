// Why an upload stopped, as the core tells it (src-tauri/src/net/uploader.rs): sentences for the one who runs the server as
// much as for the person. The window knows them by these, in English or in its own language, and says what happened in a
// customer's words (lib/progress.ts stoppedLine).
import { says } from "./connection";

/** UNVERIFIABLE and NOT_THERE: what the server has isn't the whole file. */
const INCOMPLETE: readonly string[] = [
  "The server could not verify this upload.",
  "The server doesn't have all of its audio. Press Try again to upload it.",
];
/** DELETED_THERE: its recording was deleted at the server before all of its sound was there. */
const DELETED: readonly string[] = ["This recording was deleted. Press Try again to upload it."];
/** The system's own words follow it, in the system's language: a file of it can't be found here (a call has up to three). */
const GONE = /^I\/O error\b/;

/** An answer without a word for people (a proxy's page): its number says what it was. */
const NUMBER = /^Server returned (\d{3})\b/;

/** What stopped an upload, by the core's text for it; null for any other reason (the server's own, written for people). */
export function uploadFault(why: string | null | undefined): "incomplete" | "deleted" | "gone" | "too large" | "refused" | null {
  if (!why) return null;
  const status = NUMBER.exec(why)?.[1];
  if (status) return status === "413" ? "too large" : "refused";
  return says(INCOMPLETE, why) ? "incomplete" : says(DELETED, why) ? "deleted" : GONE.test(why) ? "gone" : null;
}
