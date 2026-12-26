// What the strip's buttons do in a real call: a press becomes one command of the contract (docs/MADAD_CONTRACT.md, section 7), and nothing
// is painted for it. What changes comes back as messages, like everything else of the call.
import { api } from "../../lib/ipc";
import { uuidV4 } from "../../lib/sites";
import type { CallState, Command, CommandData, Level } from "../store/events";
import { NO_ACTIONS, type StripActions } from "./actions";
import { resting } from "./shown";

/** Sends one command and gives back its `command_id`: an answer that comes later names it. */
export type Send = <C extends keyof CommandData>(command: C, data: CommandData[C]) => string;

/** The presses in one call. One that comes after the next call began still names its own call, and the core leaves it out. What the user
 *  asks can be words of the call: when a command does not arrive, nothing says or writes which one it was. */
export function sender(call: string, tell = (command: Command) => api.madadCommand(command)): Send {
  return (command, data) => {
    const command_id = `k-${uuidV4()}`;
    tell({ v: 1, command, command_id, call, data } as Command).catch(() => undefined);
    return command_id;
  };
}

const copy = (text: string) => void navigator.clipboard?.writeText(text).catch(() => undefined);

/** What can be done now. The core itself closes a card and settles a question, for as long as it takes messages. Another day and every new
 *  sentence come from the relay: without it, and after the call, they would be asked for in vain. A question needs something that was said:
 *  before the first settled line (`said`) none is sent.
 *
 *  Not here: a sound (`onHear`, `onHearAgain`) and an opened proof (`onOpen`), which are no commands. */
export function stripActions(state: CallState | undefined, send: Send | null, said: boolean): StripActions {
  if (!state || !send || state.state === "ended") return { ...NO_ACTIONS, onCopy: copy };
  const own: StripActions = {
    ...NO_ACTIONS,
    onCopy: copy,
    onNotImportant: ({ id }) => void send("card.not_important", { card_id: id }),
    onWrong: ({ id }) => void send("card.wrong", { card_id: id }),
    onPick: ({ line_id, fact_id }, reading) => void (fact_id !== undefined && send("fact.pick", { line_id, fact_id, reading })),
  };
  if (state.state === "after" || state.checks !== "on") return own;
  const checked: StripActions = { ...own, onDay: ({ id }, date) => void send("card.day", { card_id: id, date }) };
  // What was missed is chosen by code when no model answers.
  const onMissed = said ? () => void send("say.missed", {}) : null;
  // A question in words too: what is in the file or was said in this call needs no model. "Any good answer" does.
  const onKnown = said ? (text: string) => void (text && send("say.ask", { text })) : null;
  if (state.sentences === "off") return resting(state) ? { ...checked, onAsk: onKnown, onMissed } : checked;
  return {
    ...checked,
    onAnother: ({ id }) => void send("say.another", { id }),
    // Without words: any good answer to their newest line.
    onAsk: said ? (text) => void send("say.ask", { text }) : null,
    onMissed,
  };
}

/** How often help comes. After the call none does. */
export const levelOf = (state: CallState | undefined, send: Send | null): ((level: Level) => void) | null =>
  state && send && state.state !== "after" && state.state !== "ended" ? (level) => void send("level.set", { level }) : null;
