import { describe, expect, it } from "vitest";
import { frameSize } from "./size";

describe("the frame's sizes", () => {
  it.each([
    ["the design pictures", 1440, 900, { panel: "beside", strip: "cards", stacked: false, side: null }],
    ["the side panel's last width", 1180, 900, { panel: "beside", strip: "cards", stacked: false, side: null }],
    ["just under it", 1179, 900, { panel: "over", strip: "cards", stacked: false, side: null }],
    ["a small laptop", 1024, 700, { panel: "over", strip: "cards", stacked: false, side: null }],
    ["the smallest window", 860, 620, { panel: "over", strip: "row", stacked: false, side: null }],
    ["1024 x 700 at 200% text", 512, 350, { panel: "over", strip: "row", stacked: true, side: null }],
    ["wide but very low", 1440, 479, { panel: "over", strip: "row", stacked: true, side: null }],
    ["the side view next to the call", 418, 860, { panel: "over", strip: "stack", stacked: true, side: "words" }],
    ["the side view on a laptop", 418, 720, { panel: "over", strip: "stack", stacked: true, side: "words", low: true }],
    ["the narrowest side view", 360, 640, { panel: "over", strip: "stack", stacked: true, side: "words", low: true, oneSign: true }],
    ["the side view at 200% text", 256, 500, { panel: "over", strip: "stack", stacked: true, side: "icons", low: true }],
    ["narrow and very low", 418, 479, { panel: "over", strip: "row", stacked: true, side: null, tight: true }],
    ["the smallest window at 200% text", 430, 310, { panel: "over", strip: "row", stacked: true, side: null, tight: true }],
    ["the side view at 200% text on a low display", 360, 430, { panel: "over", strip: "row", stacked: true, side: null, tight: true, bars: "short" }],
    ["the narrowest side view at 200% text", 180, 210, { panel: "over", strip: "row", stacked: true, side: null, tight: true, bars: "signs" }],
  ])("%s", (_, w, h, want) => expect(frameSize(w, h)).toEqual(want));

  // A laptop of 1366 x 768: with the whole strip "Send on WhatsApp" was under the edge of the page after the call.
  it("leaves more room to the page after a call than to the captions during it", () => {
    expect([frameSize(1318, 720).strip, frameSize(1318, 720, null, true).strip]).toEqual(["cards", "row"]);
    expect([frameSize(1440, 900, null, true).strip, frameSize(418, 720, null, true).strip]).toEqual(["cards", "stack"]);
  });

  it.each([
    ["the side view at 67% text", 624, 1280, true, "words"],
    ["the side view, very low", 418, 400, true, null],
    ["a large window at 200% text", 430, 500, false, null],
  ] as const)("goes by what the core says about the window: %s", (_, w, h, sideView, side) => expect(frameSize(w, h, sideView)).toMatchObject({ side, stacked: true }));
});
