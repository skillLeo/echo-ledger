// What the privacy sign says. The core reads back seven states and only what it proved is green. Every other state is amber with
// its own true words, never more than is known.
import type { ShareLineKind } from "../../lib/ipc";
import type { WordKey } from "../words";

export interface PrivacyLook {
  tone: "private" | "care";
  /** On the sign. */
  sign: WordKey;
  /** The sentence that a press on the sign opens. */
  about: WordKey;
}

const look = (kind: ShareLineKind): PrivacyLook => ({ tone: kind === "private" ? "private" : "care", sign: `window.privacy.${kind}`, about: `window.privacy.${kind}.more` });

export const PRIVACY: Record<ShareLineKind, PrivacyLook> = {
  private: look("private"),
  not_checked: look("not_checked"),
  may_show: look("may_show"),
  black_box: look("black_box"),
  remote_desktop: look("remote_desktop"),
  could_not_hide: look("could_not_hide"),
  visible: look("visible"),
};
