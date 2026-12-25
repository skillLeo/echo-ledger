// What the privacy sign says. The core reads back seven states and only what it proved is green. Every other state is amber with
// its own true words, never more than is known. A web page is always seen when the screen is shared, and nothing can hide it.
import type { CallFacts, ShareLineKind } from "../../lib/ipc";
import type { WordKey } from "../words";

export type PrivacyKind = ShareLineKind | "web";

/** What cards go by that are only for the user (a limit, a rule). The sign says how the window is now; such a card needs more: that nothing
 *  outside the window can show it to others while the card stands there, as the start of the next call can. */
export const privacyOfCards = (facts: CallFacts | null): PrivacyKind => (!facts || (facts.line === "private" && facts.staysPrivate !== true) ? "not_checked" : facts.line);

export interface PrivacyLook {
  tone: "private" | "care";
  /** On the sign. */
  sign: WordKey;
  /** The sentence that a press on the sign opens. */
  about: WordKey;
}

const look = (kind: ShareLineKind): PrivacyLook => ({ tone: kind === "private" ? "private" : "care", sign: `window.privacy.${kind}`, about: `window.privacy.${kind}.more` });

export const PRIVACY: Record<PrivacyKind, PrivacyLook> = {
  private: look("private"),
  not_checked: look("not_checked"),
  may_show: look("may_show"),
  black_box: look("black_box"),
  remote_desktop: look("remote_desktop"),
  could_not_hide: look("could_not_hide"),
  visible: look("visible"),
  web: { tone: "care", sign: "web.seen", about: "web.seen.more" },
};
