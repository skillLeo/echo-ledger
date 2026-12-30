// What somebody is typing under "Fix" on the page after a call. The cards stand in the strip, in a low window in the page, and nowhere
// while a question has the place or the window is hidden, so the words stand above all of that: they go when they are saved or put away,
// and when the page of another call opens. In memory only, and no state of the page: with every key it would read the whole call again.
import { createContext, useContext, useState } from "react";
import type { Given } from "./useAfter";

function memory() {
  const texts = new Map<string, string>();
  const all = new Set<() => void>();
  /** The field that had the keyboard when it went with its place, for the one that comes in its stead. */
  let left: { id: string; from: number; to: number } | null = null;
  /** Null: Save was pressed, or it was put away. */
  const type = (id: string, text: string | null) => {
    if (text === null) texts.delete(id);
    else texts.set(id, text);
    all.forEach((run) => run());
  };
  return {
    /** Undefined: nobody is correcting this point. */
    text: (id: string) => texts.get(id),
    listen: (run: () => void) => { all.add(run); return () => void all.delete(run); },
    type,
    /** "Fix": the keyboard goes into the field, and the first letter takes the place of the whole value. */
    begin: (id: string, text: string) => { left = { id, from: 0, to: text.length }; type(id, text); },
    /** For the field's ref. One that comes in the place of another goes on at the same letter, unless the keyboard is somewhere else by now,
     *  and its card comes into sight with it, down to Save. */
    field: (id: string, own: HTMLInputElement) => {
      const at = left?.id === id ? left : null;
      if (at) left = null;
      if (at && document.activeElement?.contains(own)) { own.focus(); own.setSelectionRange(at.from, at.to); own.closest("section")?.scrollIntoView?.({ block: "nearest" }); }
      return () => { if (document.activeElement === own) left = { id, from: own.selectionStart ?? 0, to: own.selectionEnd ?? 0 }; };
    },
    /** Corrections that could not be saved, by the same ids. */
    lost: new Map<string, Given>(),
  };
}
export type Typed = ReturnType<typeof memory>;

/** Of the last call whose page was open. Kept as long as this page of the window lives, so closing and opening it loses no word. */
let last: { call: string; typed: Typed } | null = null;

/** What is typed on the page of `call`. */
export function typedFor(call: string): Typed {
  if (last?.call !== call) last = { call, typed: memory() };
  return last.typed;
}

const Above = createContext<Typed | null>(null);
/** Around a page and its strip. */
export const TypedOf = Above.Provider;

/** Where nothing stands above, as before a call, each card holds its own. */
export function useTyped(): Typed {
  const [own] = useState(memory);
  return useContext(Above) ?? own;
}
