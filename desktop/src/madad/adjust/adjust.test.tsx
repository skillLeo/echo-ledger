import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { word, type WindowLang } from "../words";
import { CallFrame } from "../frame";
import { AdjustPanel, type AdjustPanelProps } from "./AdjustPanel";
import { KEPT_KEY, NORMAL, readChoices } from "./choices";
import { DragLine } from "./DragLine";

const sizeTo = (width: number, height: number) => {
  Object.defineProperty(window, "innerWidth", { value: width, configurable: true });
  Object.defineProperty(window, "innerHeight", { value: height, configurable: true });
};
const base: AdjustPanelProps = { lang: "en", captionLang: "ar", choices: NORMAL, onChange: () => {}, hidden: null, onTop: null, onSideView: null, side: false, onClose: null };
const draw = (props: Partial<AdjustPanelProps> = {}) => render(<AdjustPanel {...base} {...props} />);
const group = (name: string) => screen.getByRole("radiogroup", { name });
const radio = (name: string, value: string) => within(group(name)).getByRole<HTMLButtonElement>("radio", { name: value });

beforeEach(() => { localStorage.clear(); sizeTo(1440, 900); });
afterEach(() => { vi.restoreAllMocks(); document.documentElement.dir = ""; });

describe("Adjust", () => {
  it("reports each choice at once", () => {
    const onChange = vi.fn();
    draw({ onChange });
    fireEvent.click(radio("Layout", "Focus"));
    fireEvent.change(screen.getByRole("slider", { name: /Caption size/ }), { target: { value: "38" } });
    fireEvent.click(screen.getByRole("switch", { name: "Check" }));
    fireEvent.click(radio("Theme", "Light"));
    fireEvent.click(radio("Numbers", "١٢٣"));
    fireEvent.click(radio("Side panel", "Hidden"));
    expect(onChange.mock.calls.map(([change]) => change)).toEqual([{ layout: "focus" }, { letters: 38 }, { check: false }, { theme: "light" }, { digits: "local" }, { panel: false }]);
  });

  it("shows the size a line really has, also before anybody chose one", () => {
    const says = (props: Partial<AdjustPanelProps>) => {
      const { unmount } = draw(props);
      const slider = screen.getByRole<HTMLInputElement>("slider", { name: /Caption size/ });
      const text = [slider.value, slider.getAttribute("aria-valuetext")];
      unmount();
      return text;
    };
    expect(says({})).toEqual(["30", "30 px"]);
    expect(says({ captionLang: "ur" })).toEqual(["26", "26 px"]);
    expect(says({ choices: { ...NORMAL, letters: 44 } })).toEqual(["44", "44 px"]);
  });

  it("fills the slider up to its knob, for the eye only", () => {
    const { container } = draw({ choices: { ...NORMAL, letters: 33 } });
    const [bar, slider] = [container.querySelector("progress")!, screen.getByRole<HTMLInputElement>("slider", { name: /Caption size/ })];
    expect(bar.value / bar.max).toBeCloseTo((Number(slider.value) - Number(slider.min)) / (Number(slider.max) - Number(slider.min)));
    expect(screen.queryByRole("progressbar")).toBeNull();
  });

  it("offers the digits of the captions' language", () => {
    const { rerender } = draw();
    expect(within(group("Numbers")).getAllByRole("radio").map((r) => r.textContent)).toEqual(["123", "١٢٣"]);
    rerender(<AdjustPanel {...base} captionLang="ur" />);
    expect(within(group("Numbers")).getAllByRole("radio").map((r) => r.textContent)).toEqual(["123", "۱۲۳"]);
  });

  it("is one stop for Tab in each group, and the arrows follow the eye in both directions", () => {
    const onChange = vi.fn();
    const { container } = draw({ onChange });
    for (const g of screen.getAllByRole("radiogroup")) expect(within(g).getAllByRole("radio").filter((r) => r.tabIndex === 0), g.getAttribute("aria-label")!).toHaveLength(1);
    const first = radio("Layout", "Two sides");
    fireEvent.keyDown(first, { key: "ArrowRight" });
    fireEvent.keyDown(first, { key: "End" });
    expect(onChange.mock.calls.map(([c]) => c.layout)).toEqual(["column", "focus"]);
    container.style.direction = "rtl";
    first.style.direction = "rtl";
    fireEvent.keyDown(first, { key: "ArrowLeft" });
    expect(onChange).toHaveBeenLastCalledWith({ layout: "column" });
  });

  it("shows nothing as chosen that the core has not said, says why, and a press does nothing", () => {
    draw();
    const why = screen.getByText(word("adjust.notYet", "en")).id;
    for (const name of ["In screen sharing", "Keep on top"]) {
      expect(within(group(name)).getAllByRole("radio").map((r) => r.getAttribute("aria-checked")), name).toEqual(["false", "false"]);
      expect([group(name).getAttribute("aria-disabled"), group(name).getAttribute("aria-describedby")]).toEqual(["true", why]);
      fireEvent.click(within(group(name)).getAllByRole("radio")[0]);
    }
    expect(screen.getByRole("button", { name: "Side view next to your call" }).getAttribute("aria-describedby")).toBe(why);
  });

  it("shows what the core reads back, and asks the core for a change", () => {
    const [hide, top, side] = [vi.fn(), vi.fn(), vi.fn()];
    draw({ hidden: { on: false, set: hide }, onTop: { on: true, set: top }, onSideView: side });
    expect([radio("In screen sharing", "Shown").getAttribute("aria-checked"), radio("Keep on top", "On").getAttribute("aria-checked")]).toEqual(["true", "true"]);
    fireEvent.click(radio("In screen sharing", "Hidden"));
    fireEvent.click(radio("Keep on top", "Off"));
    fireEvent.click(screen.getByRole("button", { name: "Side view next to your call" }));
    expect([hide.mock.calls, top.mock.calls, side.mock.calls.length]).toEqual([[[true]], [[false]], 1]);
    expect(screen.queryByText(word("adjust.notYet", "en"))).toBeNull();
  });

  it("leaves out what a window never has, and gives the reason only for a row that is there", () => {
    draw({ hidden: undefined, onTop: undefined, onSideView: undefined });
    expect(screen.getAllByRole("radiogroup").map((g) => g.getAttribute("aria-label"))).toEqual(["Layout", "Theme", "Numbers", "Side panel"]);
    expect(screen.queryByRole("button", { name: /Side view/ })).toBeNull();
    expect(screen.queryByText(word("adjust.notYet", "en"))).toBeNull();
    draw({ hidden: undefined, onTop: null, onSideView: undefined });
    expect(group("Keep on top").getAttribute("aria-describedby")).toBe(screen.getByText(word("adjust.notYet", "en")).id);
  });

  it("has nothing about the big window's layout in the side view", () => {
    draw({ side: true });
    expect(screen.getAllByRole("radiogroup").map((g) => g.getAttribute("aria-label"))).toEqual(["Theme", "Numbers", "In screen sharing", "Keep on top"]);
    expect(screen.queryByRole("button", { name: /Side view/ })).toBeNull();
  });

  it("has the switches of the call that runs only in the side view, and only while one runs", () => {
    const turn = [vi.fn(), vi.fn()];
    const inCall = [{ label: "Your voice", on: true, turn: turn[0] }, { label: "Captions", on: false, turn: turn[1] }];
    draw({ side: true, inCall });
    const its = within(screen.getByRole("group", { name: word("adjust.inCall", "en") })).getAllByRole("switch");
    expect(its.map((one) => [one.textContent, one.getAttribute("aria-checked")])).toEqual([["Your voice", "true"], ["Captions", "false"]]);
    its.forEach((one) => fireEvent.click(one));
    expect(turn.map((one) => one.mock.calls.length)).toEqual([1, 1]);
    for (const props of [{ side: false, inCall }, { side: true, inCall: [] }, { side: true }]) {
      cleanup();
      draw(props);
      expect(screen.queryByRole("group", { name: word("adjust.inCall", "en") }), JSON.stringify(Object.keys(props))).toBeNull();
    }
  });

  it("has how much help comes only in the side view, whose strip has no head, and paints what the core says", () => {
    const set = vi.fn();
    draw({ side: true, level: { now: "captions", set } });
    expect(radio("How much help", "Captions only").getAttribute("aria-checked")).toBe("true");
    fireEvent.click(radio("How much help", "When needed"));
    expect(set.mock.calls).toEqual([["needed"]]);
    expect(radio("How much help", "Captions only").getAttribute("aria-checked")).toBe("true");
    for (const props of [{ side: false, level: { now: "captions", set } }, { side: true, level: null }] satisfies Partial<AdjustPanelProps>[]) {
      cleanup();
      draw(props);
      expect(screen.queryByRole("radiogroup", { name: "How much help" })).toBeNull();
    }
  });

  it("never draws the translated voice, which is not built", () => {
    for (const lang of ["en", "ar", "ur"] as const satisfies readonly WindowLang[]) {
      const { container, unmount } = draw({ lang });
      expect(container.textContent).not.toMatch(/Translated voice|الصوت المترجم|ترجمے کی آواز/);
      unmount();
    }
  });
});

describe("Adjust in the window", () => {
  const open = () => fireEvent.click(screen.getByRole("button", { name: "Adjust" }));
  const window_ = () => render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);

  it("changes the window behind it, and is still so after a restart", () => {
    const { unmount } = window_();
    expect(screen.getByRole("complementary", { name: "Side panel" })).toBeTruthy();
    open();
    fireEvent.click(radio("Side panel", "Hidden"));
    fireEvent.click(radio("Layout", "One column"));
    expect(screen.queryByRole("complementary")).toBeNull();
    unmount();
    window_();
    expect(screen.queryByRole("complementary")).toBeNull();
    expect(readChoices()).toMatchObject({ panel: false, layout: "column" });
    // Put away, it is still one press from here.
    fireEvent.click(screen.getByRole("button", { name: "Side panel" }));
    expect(screen.getByRole("dialog", { name: "Side panel" })).toBeTruthy();
  });

  it("closes on Esc and on its own button, and gives the focus back", () => {
    window_();
    open();
    fireEvent.keyDown(document.activeElement!, { key: "Escape" });
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(document.activeElement).toBe(screen.getByRole("button", { name: "Adjust" }));
    open();
    open();
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("covers a small window, so it has an X there; Start stays in reach", () => {
    sizeTo(512, 350);
    window_();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Adjust" }));
    expect(screen.getByRole("dialog", { name: "Make it yours" })).toBeTruthy();
    expect(screen.getByRole("button", { name: "Start" })).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Close Adjust" }));
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("gives this window its own theme, and the app's again when that is chosen", () => {
    localStorage.setItem("echoledger-theme", "dark");
    const { unmount } = window_();
    const theme = () => document.documentElement.dataset.theme;
    open();
    fireEvent.click(radio("Theme", "Light"));
    expect(theme()).toBe("light");
    // The main window changes the app's theme: this window keeps its own.
    document.documentElement.dataset.theme = "dark";
    act(() => void window.dispatchEvent(new StorageEvent("storage", { key: "echoledger-theme" })));
    expect(theme()).toBe("light");
    fireEvent.click(radio("Theme", "Same as app"));
    expect(theme()).toBe("dark");
    unmount();
  });

  it("follows a change made in another window of this computer", () => {
    window_();
    localStorage.setItem(KEPT_KEY, JSON.stringify({ ...NORMAL, panel: false }));
    act(() => void window.dispatchEvent(new StorageEvent("storage", { key: KEPT_KEY })));
    expect(screen.queryByRole("complementary")).toBeNull();
  });
});

describe("the line between the two sides", () => {
  const box = { left: 100, right: 1100, width: 1000, top: 0, bottom: 600, height: 600, x: 100, y: 0, toJSON: () => ({}) };
  const line = (split = 0.36, dir: "ltr" | "rtl" = "ltr") => {
    const [onMove, onLetGo] = [vi.fn(), vi.fn()];
    render(<main><DragLine label="Width of the two sides" split={split} onMove={onMove} onLetGo={onLetGo} /></main>);
    vi.spyOn(screen.getByRole("main"), "getBoundingClientRect").mockReturnValue(box);
    const el = screen.getByRole("separator", { name: "Width of the two sides" });
    el.style.direction = dir;
    return { el, onMove, onLetGo };
  };
  // jsdom has no PointerEvent with a place: a MouseEvent of that name has one.
  const pointer = (el: Element, type: string, clientX: number) => act(() => void el.dispatchEvent(new MouseEvent(type, { bubbles: true, clientX, button: 0 })));
  const paint = () => act(async () => { await new Promise((done) => requestAnimationFrame(() => done(null))); });

  it("gives one new share for each painted picture, and is kept once, when it is let go", async () => {
    const { el, onMove, onLetGo } = line();
    pointer(el, "pointerdown", 460);
    for (const x of [470, 500, 540, 600]) pointer(el, "pointermove", x);
    await paint();
    expect(onMove.mock.calls).toEqual([[0.5]]);
    expect(onLetGo).not.toHaveBeenCalled();
    pointer(el, "pointerup", 550);
    expect(onLetGo.mock.calls).toEqual([[0.45]]);
  });

  it("never makes a side too narrow, and counts from the right in Arabic and Urdu", async () => {
    const { el, onMove } = line(0.36, "rtl");
    pointer(el, "pointerdown", 740);
    pointer(el, "pointermove", 700);
    await paint();
    pointer(el, "pointermove", 1090);
    await paint();
    pointer(el, "pointermove", 110);
    await paint();
    expect(onMove.mock.calls.map(([v]) => v)).toEqual([0.4, 0.25, 0.6]);
  });

  it("works with the keyboard and with a double click, and a press alone changes nothing", () => {
    const { el, onLetGo } = line();
    for (const key of ["ArrowRight", "ArrowLeft", "Home", "End", "Enter"]) fireEvent.keyDown(el, { key });
    fireEvent.doubleClick(el);
    expect(onLetGo.mock.calls.map(([v]) => Number(v.toFixed(2)))).toEqual([0.38, 0.34, 0.25, 0.6, 0.5, 0.5]);
    onLetGo.mockClear();
    pointer(el, "pointerdown", 460);
    pointer(el, "pointerup", 463);
    expect(onLetGo).not.toHaveBeenCalled();
    expect([el.getAttribute("aria-valuenow"), el.tabIndex]).toEqual(["36", 0]);
  });
});
