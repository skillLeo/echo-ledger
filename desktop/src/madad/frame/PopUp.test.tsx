import { createRef, StrictMode } from "react";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { people } from "../../../scripts/screens/madadPagesData";
import { FilePicker } from "../pages";
import { FrameView, type FrameViewProps } from "./FrameView";
import { PopUp } from "./PopUp";

const sizeTo = (width: number, height: number) => {
  Object.defineProperty(window, "innerWidth", { value: width, configurable: true });
  Object.defineProperty(window, "innerHeight", { value: height, configurable: true });
};
const base: FrameViewProps = {
  lang: "en", moment: "live", time: { ms: 0, running: false }, assistant: "Madad", file: { name: "James" }, them: "James", privacy: "private", layout: "split", onLayout: () => {}, onAction: () => {},
  captionsOn: true, ownButtons: true, children: <p>lines</p>, panel: () => null,
  picker: (close) => <FilePicker lang="en" assistant="Madad" people={people("en")} picked={null} onPick={close} onAdd={null} />,
  adjust: ({ onClose }) => <div><button type="button" onClick={onClose ?? undefined}>Close Adjust</button></div>,
};
const button = (name: string | RegExp) => screen.getByRole("button", { name });
const escape = () => fireEvent.keyDown(document.activeElement ?? document.body, { key: "Escape" });

beforeEach(() => sizeTo(1440, 900));

describe("the focus and a pop-up", () => {
  it("starts in the search field of the choice of a person, and goes back to its button after a choice", () => {
    render(<FrameView {...base} />);
    fireEvent.click(button("James"));
    expect(document.activeElement).toBe(screen.getByRole("combobox"));
    fireEvent.click(screen.getAllByRole("option")[1]);
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(document.activeElement).toBe(button("James"));
  });

  it("starts there in strict mode too, so the arrow keys and Enter choose a person", () => {
    const onPick = vi.fn();
    render(<StrictMode><FrameView {...base} picker={(close) => <FilePicker lang="en" assistant="Madad" people={people("en")} picked={null} onPick={(id) => { onPick(id); close(); }} onAdd={null} />} /></StrictMode>);
    fireEvent.click(button("James"));
    expect(document.activeElement).toBe(screen.getByRole("combobox"));
    fireEvent.keyDown(document.activeElement!, { key: "ArrowDown" });
    fireEvent.keyDown(document.activeElement!, { key: "Enter" });
    expect(onPick).toHaveBeenCalledExactlyOnceWith(people("en")[0].id);
    expect([screen.queryByRole("dialog"), document.activeElement]).toEqual([null, button("James")]);
  });

  it("goes back to More after one of its presses, and to the button of Adjust after its X", () => {
    sizeTo(512, 350);
    render(<FrameView {...base} />);
    fireEvent.click(button("More"));
    const mark = within(screen.getByRole("dialog")).getByRole("button", { name: "Mark" });
    act(() => mark.focus());
    fireEvent.click(mark);
    expect(document.activeElement).toBe(button("More"));
    // Adjust opens from More too: it takes the focus over, and gives it back to More.
    fireEvent.click(button("More"));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Adjust" }));
    expect(screen.getByRole("dialog").contains(document.activeElement)).toBe(true);
    act(() => button("Close Adjust").focus());
    fireEvent.click(button("Close Adjust"));
    expect(document.activeElement).toBe(button("More"));
  });

  it("stays where it is when a press outside took it away", () => {
    render(<><FrameView {...base} /><input aria-label="outside" /></>);
    fireEvent.click(button("James"));
    const outside = screen.getByLabelText("outside");
    act(() => outside.focus());
    fireEvent.pointerDown(outside);
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(document.activeElement).toBe(outside);
  });

  it("closes when the Tab key goes on to the page, and lets the keyboard stay there", () => {
    render(<><FrameView {...base} /><input aria-label="outside" /></>);
    const tabTo = (el: HTMLElement) => { act(() => el.focus()); fireEvent.keyUp(el, { key: "Tab" }); };
    fireEvent.click(button("James"));
    tabTo(screen.getByRole("combobox"));
    expect(screen.getByRole("dialog")).toBeTruthy();
    // Its own button lies beside it, not under it.
    tabTo(button("James"));
    expect(screen.getByRole("dialog")).toBeTruthy();
    tabTo(screen.getByLabelText("outside"));
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(document.activeElement).toBe(screen.getByLabelText("outside"));
  });
});

it("closes only the newest of two with Esc, one at a time", () => {
  const closed = vi.fn();
  const from = createRef<HTMLSpanElement>();
  const both = (names: string[]) => <><span ref={from}><button type="button">Open</button></span>{names.map((name) => <PopUp key={name} id={name} label={name} from={from} className="" onClose={() => closed(name)}>{name}</PopUp>)}</>;
  const { rerender } = render(both(["first"]));
  rerender(both(["first", "second"]));
  escape();
  expect(closed.mock.calls).toEqual([["second"]]);
  rerender(both(["first"]));
  escape();
  expect(closed.mock.calls).toEqual([["second"], ["first"]]);
});
