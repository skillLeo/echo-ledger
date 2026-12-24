// The person's sidebar (contract 2.0.0-cg): an answer read safely, the items this app draws, and the next order or
// hidden list built from what the person did.
import { describe, expect, it } from "vitest";
import { applyChange, middleItems, movedBy, movedTo, parseLayout, railSplit, toggledHidden, withDrawnOrder } from "./sidebar";
import { SIDEBAR_DEFAULT_ORDER as DEFAULT_ORDER, sidebarAnswer as answer } from "../test/sidebar";


describe("reading the server's answer", () => {
  it("keeps a good answer as it is", () => {
    expect(parseLayout(answer())).toEqual(answer());
  });

  it("puts Record first and Settings and the account last, never hidden, whatever a kept copy says", () => {
    const read = parseLayout({ ...answer(), order: ["library", "settings", "record", "ask", "account", "library"], hidden: ["record", "settings", "help", "help"], new: ["account", "coach"] })!;
    expect(read.order).toEqual(["record", "library", "ask", "settings", "account"]);
    expect(read.hidden).toEqual(["help"]);
    expect(read.new).toEqual(["coach"]);
  });

  it("is no layout without an order, and takes the default's values for fields of the wrong type", () => {
    expect(parseLayout(null)).toBeNull();
    expect(parseLayout("[]")).toBeNull();
    expect(parseLayout({ hidden: [] })).toBeNull();
    const read = parseLayout({ order: ["record", 7, "ask", "settings", "account"], hidden: "help", names: "no", version: "3", default: { names: false } })!;
    expect(read.order).toEqual(["record", "ask", "settings", "account"]);
    expect(read).toMatchObject({ hidden: [], names: false, version: 0, updated_at: null, is_default: false });
  });
});

describe("the items this app draws", () => {
  const rail = ["library", "projects", "live", "ask", "activity", "help"];

  it("follows the person's order and skips what this app hasn't (Coach without Live Assist, an id from a newer server)", () => {
    const layout = answer({ order: ["record", "ask", "coach", "radio", "library", "help", "projects", "activity", "live", "settings", "account"] });
    expect(middleItems(layout, rail)).toEqual(["ask", "library", "help", "projects", "activity", "live"]);
  });

  it("puts an item the answer doesn't list after the one before it in this app's order (an app newer than its server)", () => {
    const layout = answer({ order: ["record", "ask", "library", "projects", "settings", "account"] });
    // The server's rule: right after the nearest item before it in the default order (Activity and Help after Ask).
    expect(middleItems(layout, rail)).toEqual(["ask", "activity", "help", "library", "projects", "live"]);
    expect(middleItems(answer({ order: ["record", "settings", "account"] }), ["library", "ask"])).toEqual(["library", "ask"]);
  });

  it("splits them into the ones shown and the ones hidden, each in order", () => {
    const layout = answer({ order: ["record", "activity", "library", "projects", "live", "ask", "help", "settings", "account"], hidden: ["help", "activity", "coach"] });
    expect(railSplit(layout, rail)).toEqual({ shown: ["library", "projects", "live", "ask"], hidden: ["activity", "help"] });
  });
});

describe("moving and hiding", () => {
  it("moves an item up or down one place, never past an end", () => {
    const drawn = ["library", "projects", "ask"];
    expect(movedBy(drawn, "projects", -1)).toEqual(["projects", "library", "ask"]);
    expect(movedBy(drawn, "projects", 1)).toEqual(["library", "ask", "projects"]);
    expect(movedBy(drawn, "library", -1)).toEqual(drawn);
    expect(movedBy(drawn, "ask", 1)).toEqual(drawn);
    expect(movedBy(drawn, "coach", 1)).toEqual(drawn);
    expect(movedTo(drawn, "ask", 0)).toEqual(["ask", "library", "projects"]);
    expect(movedTo(drawn, "library", 9)).toEqual(["projects", "ask", "library"]);
  });

  it("keeps the items this app doesn't draw where they were in the whole order", () => {
    const order = ["record", "library", "coach", "projects", "ask", "settings", "account"];
    expect(withDrawnOrder(order, ["ask", "library", "projects"])).toEqual(["record", "ask", "coach", "library", "projects", "settings", "account"]);
  });

  it("hides and shows an item, never a locked one", () => {
    expect(toggledHidden([], "help")).toEqual(["help"]);
    expect(toggledHidden(["help", "ask"], "help")).toEqual(["ask"]);
    expect(toggledHidden([], "settings")).toEqual([]);
    expect(toggledHidden([], "record")).toEqual([]);
  });
});

describe("a change drawn before the server answers", () => {
  it("takes the order, the hidden items and the names, and says whether it is the default", () => {
    const moved = applyChange(answer(), { order: ["record", "ask", "library", "projects", "live", "coach", "activity", "help", "settings", "account"], hidden: ["help", "settings"] });
    expect(moved).toMatchObject({ order: ["record", "ask", "library", "projects", "live", "coach", "activity", "help", "settings", "account"], hidden: ["help"], is_default: false });
    expect(applyChange(moved, { names: false }).names).toBe(false);
  });

  it("goes back to the default on Reset and adds what was seen", () => {
    const changed = answer({ order: ["record", "ask", "library", "settings", "account"], hidden: ["help"], names: false, is_default: false, new: ["coach", "help"] });
    expect(applyChange(changed, { reset: true })).toMatchObject({ order: DEFAULT_ORDER, hidden: [], names: true, is_default: true });
    expect(applyChange(changed, { seen: ["coach"] })).toMatchObject({ new: ["help"] });
  });
});
