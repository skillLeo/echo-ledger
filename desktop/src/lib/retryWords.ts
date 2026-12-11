// What Retry all says (Activity's failed uploads, and the panel's status line, UX-05): this computer tries again, and
// asks the person's other devices to try theirs; or only here, or nothing at all, when the server couldn't be asked
// (offline: a network error; or it didn't answer as it should). "On this computer" only when something here was tried
// again. In the window's language (the status line's), or the one given (Activity's English).
import type { RetryAllAnswer } from "./ipc";
import { wordsIn, type Lang } from "../i18n/locale";

export function retryAllWords(answer: Pick<RetryAllAnswer, "retry_requested_at" | "here" | "others">, lang?: Lang): string {
  const { t } = wordsIn(lang);
  if (!answer.retry_requested_at) {
    if (answer.others === "offline") {
      return answer.here > 0 ? t("Trying again on this computer. You're offline, so your other devices weren't asked.")
        : t("You're offline, so your other devices weren't asked. Try again when you're online.");
    }
    return answer.here > 0 ? t("Trying again on this computer. Couldn't reach your other devices. Try again.") : t("Couldn't reach your other devices. Try again.");
  }
  return answer.here > 0 ? t("Trying again. Your other devices try theirs too.") : t("Asked your other devices to try again.");
}
