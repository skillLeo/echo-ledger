import { createContext } from "react";

/**
 * The card's Earlier answers are open: what sits under the card's chips (screen help's panel) folds to its one row, so
 * the list has the card's room. Anything that asks for an answer (a password seen, an error) stays.
 */
export const EarlierOpen = createContext(false);
