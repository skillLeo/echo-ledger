import { createContext } from "react";

export type EarlierFold = {
  /**
   * The card's Earlier answers are open: what sits under the card's chips (screen help's panel) folds to its one row,
   * so the list has the card's room. Anything that asks for an answer (a password seen, an error) stays.
   */
  open: boolean;
  /** Closes the list: a look started while it was open shows in the panel, never behind the list. */
  close: () => void;
};

export const EarlierOpen = createContext<EarlierFold>({ open: false, close: () => undefined });
