import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { before } from "../../../scripts/screens/madadPagesData";
import { word } from "../words";
import { FRESH_MS } from "./AskFirst";
import { Before, type BeforeProps } from "./Before";
import type { BeforeData } from "./data";

beforeEach(() => { vi.useFakeTimers(); });
afterEach(() => { vi.useRealTimers(); });
const props = (more: Partial<BeforeProps>): BeforeProps => ({ lang: "en", assistant: "Madad", data: before("en", "which"), goal: "", onGoal: () => {}, onCheck: () => {}, onPick: () => {}, onHear: null, ...more });
const prices = word("before.twoPrices", "en");
/** Everything that can be asked, at once. */
const all: BeforeData = { ...before("en", "confirm"), which: before("en", "which").which, where: before("en", "where").where };
const handlers = () => ({ onWhich: vi.fn(), onConfirm: vi.fn(), onWhere: vi.fn(), findPlaces: () => [] });
const asked = () => [screen.queryByText(prices), screen.queryByRole("button", { name: /^Right: / }), screen.queryByRole("button", { name: word("before.whereYes", "en") })].map(Boolean);

describe("what is asked before a call", () => {
  it("asks which of two prices is right, each with where it was said, and tells the one that was pressed", () => {
    const on = handlers();
    render(<Before {...props(on)} />);
    const question = within(screen.getByRole("region", { name: prices }));
    expect(question.getAllByRole("button").map((b) => b.textContent)).toEqual([word("before.later", "en"), "5,000 SARJames · 1 Dec, minute 14:32", "4,500 SARJames · 15 Dec, minute 3:10"]);
    fireEvent.click(question.getByRole("button", { name: /^4,500 SAR/ }));
    fireEvent.click(question.getByRole("button", { name: word("before.later", "en") }));
    expect(on.onWhich.mock.calls).toEqual([["website", { fact: "f1" }], ["website", "later"]]);
  });

  it("asks one question at a time: the deal first, then a yes nobody confirmed, then the place", () => {
    const on = handlers();
    const { rerender } = render(<Before {...props({ ...on, data: all })} />);
    expect(asked()).toEqual([true, false, false]);
    rerender(<Before {...props({ ...on, data: { ...all, which: [] } })} />);
    expect(asked()).toEqual([false, true, false]);
    rerender(<Before {...props({ ...on, data: { ...all, which: [], confirm: all.confirm!.map((one) => ({ ...one, answer: "right" })) } })} />);
    expect(asked()).toEqual([false, false, true]);
  });

  it("asks nothing whose answer cannot be kept, and then says what waits among what is open", () => {
    const { rerender } = render(<Before {...props({ data: all })} />);
    const open = () => within(screen.getByRole("region", { name: word("L.openT", "en") })).queryByText(/^First payment: 50%/);
    expect([asked(), !!open()]).toEqual([[false, false, false], true]);
    // Asked above, it does not stand there twice.
    rerender(<Before {...props({ ...handlers(), data: { ...all, which: [] } })} />);
    expect([asked(), !!open()]).toEqual([[false, true, false], false]);
  });

  it("tells the answer to a yes that waited, and the keyboard stays at the heading", () => {
    const on = handlers();
    render(<Before {...props({ ...on, data: before("en", "confirm") })} />);
    const right = screen.getByRole("button", { name: /^Right: / });
    right.focus();
    fireEvent.click(right);
    expect(on.onConfirm.mock.calls).toEqual([["y1", { answer: "right" }]]);
    expect(document.activeElement?.tagName).toBe("H2");
  });

  it("the second click of a double click does not answer the next question", async () => {
    const on = handlers();
    const { rerender } = render(<Before {...props({ ...on, data: all })} />);
    await act(() => vi.advanceTimersByTimeAsync(FRESH_MS));
    fireEvent.click(screen.getByRole("button", { name: /^5,000 SAR/ }), { detail: 1 });
    rerender(<Before {...props({ ...on, data: { ...all, which: [] } })} />);
    const right = () => screen.getByRole("button", { name: /^Right: / });
    fireEvent.click(right(), { detail: 2 });
    expect([on.onWhich.mock.calls.length, on.onConfirm.mock.calls.length]).toEqual([1, 0]);
    // A key goes to what has the focus, so it is never early.
    fireEvent.click(right(), { detail: 0 });
    expect(on.onConfirm).toHaveBeenCalledTimes(1);
    await act(() => vi.advanceTimersByTimeAsync(FRESH_MS));
    fireEvent.click(right(), { detail: 1 });
    expect(on.onConfirm).toHaveBeenCalledTimes(2);
  });
});

describe("what counts as a known name", () => {
  const says = (lang: "en" | "ar" | "ur", more: object = {}) => {
    const { container, unmount } = render(<Before {...props(handlers())} lang={lang} data={before(lang, "ready")} {...more} />);
    const own = before(lang, "ready").them!.name;
    const count = container.textContent!.replace(/[\u2066-\u2069\u200e\u200f\u061c]/g, "").split(word("before.names", lang, { name: own })).length - 1;
    unmount();
    return count;
  };
  it.each(["en", "ar", "ur"] as const)("is said in one sentence, with the name of the person whose list it is: %s", (lang) => {
    expect(says(lang)).toBe(1);
  });
  it("is not said while nobody is picked, and not before a call that keeps nothing", () => {
    expect(says("en", { keepsNothing: true })).toBe(0);
    const { container } = render(<Before {...props({ ...handlers(), data: before("en", "nobody") })} />);
    expect(container.textContent).not.toContain("fine dotted line");
  });
});
