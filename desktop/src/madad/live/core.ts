// The call this computer records, as a source for the follower of the web page (web/follow.ts): the same store, the same
// asking again. The core sends every message in order; what the window misses it asks for once more.
//
// A core that does not answer is no fault of the call: the page then knows of no call, and says nothing about it.
import { followCall, type CallMessage } from "../../lib/ipc";
import type { CallEvent } from "../store/events";
import type { CallSource } from "../web/source";

/** The form of `followCall`. A second one of the same window takes the place of the first. */
export type FollowCore = (onMessage: (message: CallMessage) => void, from?: number) => Promise<void>;

/** What has the form of a message goes to the store, which skips what it does not know. Anything else is no message. */
const isMessage = (message: unknown): message is CallEvent => {
  const { v, seq, type, call, data } = (message ?? {}) as Partial<CallMessage>;
  return v === 1 && Number.isSafeInteger(seq) && typeof type === "string" && typeof call === "string" && typeof data === "object" && data !== null;
};

/** Called by its name: tests/window_commands.rs reads from that which commands this window needs, and one that is handed on
 *  without a call would be refused in the app while every test stays green. */
const askCore: FollowCore = (onMessage, from) => followCall(onMessage, from);

/** It is never lost and never over: the core follows the next call by itself, and that one's first message begins it. */
export function coreCall(followCore: FollowCore = askCore): CallSource {
  return {
    open(from, { message: give }) {
      let open = true;
      const hear = (message: unknown) => {
        if (open && isMessage(message)) give(message);
      };
      // What the core says about a failure is not shown and not written down. It is not asked again either: this command
      // refuses nobody. When the switch goes off the window goes with its page, and the next one asks anew.
      followCore(hear, from).catch(() => undefined);
      return () => void (open = false);
    },
  };
}
