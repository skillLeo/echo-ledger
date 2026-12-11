// What Retry all says (Activity's failed uploads, and the panel's status line, UX-05): this computer tries again, and
// asks the person's other devices to try theirs.
import type { RetryAllAnswer } from "./ipc";

export function retryAllWords(answer: Pick<RetryAllAnswer, "retry_requested_at" | "here" | "others">): string {
  if (!answer.retry_requested_at) {
    const here = answer.here > 0 ? "Trying again on this computer. " : "";
    return answer.others === "offline" ? `${here}You're offline, so your other devices weren't asked.${here ? "" : " Try again when you're online."}`
      : `${here}Couldn't reach your other devices. Try again.`;
  }
  return answer.here > 0 ? "Trying again. Your other devices try theirs too." : "Asked your other devices to try again.";
}
