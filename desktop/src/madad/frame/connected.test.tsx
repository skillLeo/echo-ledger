import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { callsOf, Channel, flushAsync, resetTauriMock, respondAll } from "../../test/tauri";
import { KEPT_KEY } from "../adjust/choices";
import { cardOf, fastCall } from "../store/testCall";
import { word } from "../words";
import { CallFrame, SmallBar } from "./index";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

/** The page follows the call once, whichever test here opens the window first, and `resetTauriMock` forgets how. */
let line: (typeof Channel.instances)[number] | undefined;
const theLine = () => (line ??= Channel.instances[0]);

beforeEach(() => {
  resetTauriMock();
  respondAll({ madad_follow: undefined, call_facts: null });
});

const button = (name: string | RegExp) => screen.getByRole("button", { name });
afterEach(() => { theLine(); vi.unstubAllGlobals(); delete document.documentElement.dataset.platform; });

describe("the parts that the call window's pages load", () => {
  it("close and small bar only close the window, and the middle button enlarges it", () => {
    const [onClose, onEnlarge] = [vi.fn(), vi.fn()];
    render(<CallFrame onClose={onClose} onEnlarge={onEnlarge} />);
    fireEvent.click(button("Close this window"));
    fireEvent.click(button("Small bar"));
    expect([onClose.mock.calls.length, onEnlarge.mock.calls.length]).toEqual([2, 0]);
    fireEvent.click(button("Make bigger"));
    expect([onClose.mock.calls.length, onEnlarge.mock.calls.length]).toEqual([2, 1]);
  });

  it("says of every button whose work is not connected that it does not work yet, and names both sides", () => {
    const { container } = render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    for (const name of ["Your voice", "Their voice", "Languages", "Start", "No file"]) {
      const b = button(name);
      expect(b.getAttribute("aria-disabled"), name).toBe("true");
      expect(document.getElementById(b.getAttribute("aria-describedby")!)!.textContent, name).toBe(word("after.notYet", "en"));
      fireEvent.click(b);
    }
    // A call has to come first for these, and that is what they say.
    expect(document.getElementById(button("Mark").getAttribute("aria-describedby")!)!.textContent).toBe(word("L.needCall", "en"));
    expect(screen.queryByRole("dialog")).toBeNull();
    fireEvent.click(button("Adjust"));
    expect(screen.getByRole("dialog")).toBeTruthy();
    expect(container.querySelectorAll('button[aria-disabled="true"]').length).toBeGreaterThan(5);
  });

  it("wears the window's own theme on the small bar too", () => {
    localStorage.setItem(KEPT_KEY, JSON.stringify({ theme: "light" }));
    document.documentElement.dataset.theme = "dark";
    const { unmount } = render(<SmallBar news={{ paused: false, why: "closed" }} onOpen={() => {}} />);
    expect(document.documentElement.dataset.theme).toBe("light");
    unmount();
    localStorage.clear();
  });

  it("draws no window buttons on a Mac, where the system's own stand above the page", () => {
    document.documentElement.dataset.platform = "macos";
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    for (const name of [/^Close this window/, "Small bar", "Make bigger"]) expect(screen.queryByRole("button", { name })).toBeNull();
  });

  it("never says private before the core has proved it", () => {
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    expect(button("Not checked yet")).toBeTruthy();
    expect(screen.queryByText("Only you can see this")).toBeNull();
  });

  it("says on the small bar what the recording does, also after the window failed while paused", () => {
    const says = (paused: boolean, why: "closed" | "failed") => {
      const { unmount } = render(<SmallBar news={{ paused, why }} onOpen={() => {}} />);
      const text = screen.getByRole("status").textContent;
      unmount();
      return text;
    };
    expect(says(false, "closed")).toBe("Window closed. Recording continues.");
    expect(says(true, "closed")).toBe("Window closed. Recording is paused.");
    expect(says(false, "failed")).toBe("Recording continues. Open the window again to see the captions.");
    expect(says(true, "failed")).toBe("Window closed. Recording is paused.");
  });
});

describe("the call that this computer records", () => {
  const CALL = fastCall({ minutes: 1, facts: true });
  const shown = () => document.querySelectorAll(".mdw-line").length;
  const paint = () => new Promise((done) => setTimeout(done, 200));

  // The page has one call for as long as it lives, so this is one test from its first message to the next call.
  it("fills the frame: the state, the time, the names and the lines; closed it goes on, and the next call leaves nothing of it", async () => {
    // Wide enough for the name of the app: a narrower frame leaves it out.
    vi.stubGlobal("innerWidth", 1440);
    const page = render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    await flushAsync();
    expect(screen.getByText(word("L.none", "en"))).toBeTruthy();
    expect(callsOf("madad_command")).toEqual([]);
    const core = theLine()!;
    const [first] = CALL;
    if (first.type !== "call.state") throw new Error("a call says first how it stands");
    const state = { ...first.data, checks: "paused" as const, app: "Google Meet", sides: { ...first.data.sides, them: { lang: "ar", name: "James" } } };
    const hear = (messages: readonly unknown[]) => act(async () => { messages.forEach((message) => core.onmessage(message)); await paint(); });
    await hear([{ ...first, data: state }, ...CALL.slice(1, 20)]);
    expect(screen.getByText(word("L.rec", "en"))).toBeTruthy();
    expect(screen.getByText("Google Meet")).toBeTruthy();
    expect(screen.getAllByText("James").length).toBeGreaterThan(0);
    expect(document.querySelector(".mdf-time")?.textContent).toMatch(/^0:\d\d$/);
    // The relay is not there: nothing is checked, and the strip says so.
    const cards = () => document.querySelector(".mdf-strip-cards")?.textContent;
    expect(cards()).toContain(word("strip.noChecks", "en"));
    await hear(CALL.slice(20, 200));
    expect(cards()).toContain("This changed in the same call");
    const lines = shown();
    expect(lines).toBeGreaterThan(5);

    page.unmount();
    await hear(CALL.slice(200, 400));
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    await hear([]);
    expect(shown()).toBeGreaterThan(lines);

    await hear([{ ...first, call: "c_next", data: { ...state, sides: { ...state.sides, them: { lang: "ar", name: "Sara" } } } }]);
    expect(shown()).toBe(0);
    expect(document.body.textContent).not.toContain("James");
    expect(screen.getAllByText("Sara").length).toBeGreaterThan(0);

    // A card that cannot be drawn takes only the strip away, until the next one comes. Both guards tell React's root, and
    // what that writes down is main.tsx's.
    const said = vi.spyOn(console, "error").mockImplementation(() => undefined);
    const next = (seq: number, type: string, data: unknown) => ({ ...first, call: "c_next", seq, type, data });
    await hear([next(2, "check.card", { card: { ...cardOf("card-1", "amber", "me-1"), vars: {} } })]);
    expect(cards()).toBe("");
    expect(button("Close this window. Recording continues.")).toBeTruthy();
    expect(screen.getAllByText("Sara").length).toBeGreaterThan(0);
    await hear([next(3, "check.gone", { card_id: "card-1", reason: "closed" })]);
    expect(cards()).toContain(word("strip.noChecks", "en"));
    said.mockRestore();

    // The sign says how the window is now. What is only for the user needs a window that stays so.
    const riyals = (value: number) => ({ kind: "amount", value, unit: "SAR" });
    await hear([next(4, "check.card", { card: { ...cardOf("card-2", "amber", "me-1"), vars: { agreed: riyals(5000), now: riyals(4000) }, proof: [{ kind: "rule", rule_id: "r-1", text: "Never under 4,500" }] } })]);
    for (const staysPrivate of [false, true]) {
      cleanup();
      respondAll({ call_facts: { side: false, onTop: false, shown: false, line: "private", lineWords: "", staysPrivate } });
      render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
      await flushAsync();
      await hear([]);
      expect(screen.getAllByText("Only you can see this").length).toBeGreaterThan(0);
      expect(cards()).not.toBe("");
      expect(/5,?000|4,?500/.test(cards()!), `${staysPrivate}: ${cards()}`).toBe(staysPrivate);
    }
  });
});
