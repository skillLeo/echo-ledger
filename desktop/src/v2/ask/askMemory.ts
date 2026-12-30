// What Ask holds outlives its page: who opens a source of the answer, or looks into the Library, comes back to the same
// question and answer. One memory is one question; "New question" and another sign-in begin the next one.
import type { AnswerLanguage, ClientAnswer } from "../../lib/ipc";

export type AskState = { kind: "idle" } | { kind: "asking" } | { kind: "answer"; answer: ClientAnswer } | { kind: "failed"; words: string };

export type AskHeld = {
  /** The project asked about; null: none picked, the first one stands there. */
  projectId: string | null;
  question: string;
  language: AnswerLanguage;
  state: AskState;
};

export type AskMemory = { read: () => AskHeld; put: (change: Partial<AskHeld>) => void; watch: (heard: () => void) => () => void };

export function createAskMemory(first: Partial<AskHeld> = {}): AskMemory {
  let held: AskHeld = { projectId: null, question: "", language: "en", state: { kind: "idle" }, ...first };
  const watchers = new Set<() => void>();
  return {
    read: () => held,
    put(change) {
      held = { ...held, ...change };
      for (const heard of watchers) heard();
    },
    watch(heard) {
      watchers.add(heard);
      return () => void watchers.delete(heard);
    },
  };
}
