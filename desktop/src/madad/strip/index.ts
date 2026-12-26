// The strip of the call window: the open check, the sentence to say, their buttons, and the deal so far.
import "../styles";
// Its buttons are the pages' (pages/Act.tsx); what the strip says about them comes after.
import "../pages/pages.css";
import "./strip.css";

export { CallStrip, stripOpen, ASK_LETTERS, type CallStripProps } from "./CallStrip";
export { NO_ACTIONS, ProofButton, type StripActions } from "./actions";
export { DealTiles, tileOf, type Tile } from "./DealTiles";
export { callFor, cardFor, inDigits, placesFor, noneCome, noneComeWords, resting, sayFor, usedUp, whyNoAsk } from "./shown";
