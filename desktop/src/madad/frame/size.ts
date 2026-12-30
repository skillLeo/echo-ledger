// How the call window shares out its room. Each step has fixed places, so a card or a line that comes never moves another
// line. The newest caption always keeps its room: the side panel gives way first, then the strip, then the bottom bar.
import tokens from "../../../../tokens/component/call.json";

const px = (token: { $value: string }) => Number.parseFloat(token.$value);
/** From this width the side panel stands beside the page; under it, it opens over the page from a button. */
export const PANEL_BESIDE_FROM = px(tokens.call.window["side-panel-from"]);
/** Under this width everything stands in one column. */
export const STACK_BELOW = px(tokens.call.window["stack-below"]);
/** Under this height the strip is one row: with it whole, two rows of big captions would not fit any more. */
export const STRIP_ROW_BELOW = 700;
/** After the call sooner: with the whole strip the button that sends the agreement was under the edge on a small laptop. */
export const STRIP_ROW_AFTER_BELOW = 800;
/** Under this height, too, one column: a 1024 x 700 window at 200% text is 512 x 350. */
export const STACK_BELOW_HEIGHT = 480;

/** Under this width, and high enough: the side view, a narrow window next to the call. */
export const SIDE_BELOW = 480;
/** The side view on a laptop: its strip has no room for a whole card and what to say, so the card is told in two lines. */
export const SIDE_LOW_BELOW = 840;
/** The side view at large text: its five buttons keep their icons and lose their words. */
export const SIDE_ICONS_BELOW = 360;

/** One column under this width: how the call stands is told by its colour, and the small bar opens with the close button alone.
 *  The side view under it: no room for the words of two signs. */
export const BARS_SHORT_BELOW = 400;
/** The narrowest window at large text: no clock either, and the bottom bar's buttons keep only their icons. */
export const BARS_SIGNS_BELOW = 300;

export interface FrameSize {
  panel: "beside" | "over";
  /** `stack`: the cards one under the other, in the side view. */
  strip: "cards" | "row" | "stack";
  stacked: boolean;
  side: "words" | "icons" | null;
  /** The strip's one row has no room for more than its two places: the smallest window at 200% text. */
  tight?: true;
  /** The two bars of the one column have no room for every word. */
  bars?: "short" | "signs";
  /** The side view's strip has no room for a whole card and a whole sentence. */
  low?: true;
  /** The side view's top bar has room for the words of one sign, not of two. */
  oneSign?: true;
}

/** `sideView`: what the core says about the window. Until it has said it, the width decides; at 67% text a narrow window has
 *  room for more, and at 200% a large one for less, and neither changes what it is. */
export function frameSize(width: number, height: number, sideView: boolean | null = null, isAfter = false): FrameSize {
  const stacked = sideView === true || width < STACK_BELOW || height < STACK_BELOW_HEIGHT;
  const side = !(sideView ?? width < SIDE_BELOW) || height < STACK_BELOW_HEIGHT ? null : width < SIDE_ICONS_BELOW ? "icons" : "words";
  const strip = side ? "stack" : stacked || height < (isAfter ? STRIP_ROW_AFTER_BELOW : STRIP_ROW_BELOW) ? "row" : "cards";
  const bars = stacked && !side && width < BARS_SHORT_BELOW ? (width < BARS_SIGNS_BELOW ? "signs" : "short") : undefined;
  return { panel: width >= PANEL_BESIDE_FROM && !stacked ? "beside" : "over", strip, stacked, side, ...(side && height < SIDE_LOW_BELOW && { low: true as const }), ...(strip === "row" && width < SIDE_BELOW && { tight: true as const }), ...(bars && { bars }), ...(side === "words" && width < BARS_SHORT_BELOW && { oneSign: true as const }) };
}

export const sameSize = (a: FrameSize, b: FrameSize) => a.panel === b.panel && a.strip === b.strip && a.stacked === b.stacked && a.side === b.side && a.low === b.low && a.tight === b.tight && a.bars === b.bars && a.oneSign === b.oneSign;
