import { act, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { word, type WindowLang } from "../words";
import { STAYS_OFF_MS, SwitchedOff, type SwitchedOffProps } from "./SwitchedOff";

const onTurnOn = vi.fn();
const Off = (props: Partial<SwitchedOffProps>) => <SwitchedOff lang="en" them="James" voicesOff={null} captionsOff={false} recorded onTurnOn={onTurnOn} {...props} />;
const lines = () => [...document.querySelectorAll(".mdf-off > p")].map((p) => p.textContent);
const later = (ms: number) => act(() => { vi.advanceTimersByTime(ms); });

beforeEach(() => { vi.useFakeTimers(); onTurnOn.mockClear(); });
afterEach(() => vi.useRealTimers());

describe("what is switched off in a call", () => {
  it("says nothing while all is on, or nothing is known", () => {
    const { rerender } = render(<Off />);
    expect(lines()).toEqual([]);
    rerender(<Off voicesOff={{ me: false, them: false }} />);
    expect(screen.getByRole("status").childElementCount).toBe(0);
  });

  it.each<WindowLang>(["en", "ar", "ur"])("names each voice that is off in %s, and gives each its own way back", (lang) => {
    render(<Off lang={lang} voicesOff={{ me: true, them: true }} />);
    const goesOn = word("voice.recorded", lang);
    expect(lines()).toEqual([`${word("voice.offMe", lang)} ${goesOn}`, `${word("voice.offThem", lang, { name: "James" })} ${goesOn}`]);
    const [mine, theirs] = screen.getAllByRole("button");
    expect(new Set([mine, theirs].map((b) => b.getAttribute("aria-label"))).size).toBe(2);
    for (const b of [mine, theirs]) {
      expect(b.getAttribute("aria-label")).toContain(b.textContent);
      fireEvent.click(b);
    }
    expect(onTurnOn.mock.calls).toEqual([["your_voice"], ["their_voice"]]);
  });

  it("does not say that the recording goes on where it does not", () => {
    render(<Off voicesOff={{ me: true, them: false }} recorded={false} />);
    expect(lines()).toEqual([word("voice.offMe", "en")]);
  });

  it("says one thing when the captions are off, and only when they stay off: a call begins a moment before them", () => {
    const { rerender } = render(<Off captionsOff voicesOff={{ me: true, them: true }} />);
    later(STAYS_OFF_MS - 1);
    expect(lines()).not.toContain(word("window.captionsOff", "en"));
    rerender(<Off />);
    rerender(<Off captionsOff voicesOff={{ me: true, them: true }} />);
    later(STAYS_OFF_MS - 1);
    expect(lines()).not.toContain(word("window.captionsOff", "en"));
    later(1);
    expect(lines()).toEqual([word("window.captionsOff", "en")]);
    fireEvent.click(screen.getByRole("button", { name: word("window.captionsOn", "en") }));
    expect(onTurnOn.mock.calls).toEqual([["captions"]]);
    rerender(<Off voicesOff={{ me: true, them: true }} />);
    expect(lines()).toHaveLength(2);
  });

  it("leaves the keyboard at the captions when the pressed button goes with its line, and takes it from nowhere else", () => {
    const page = (off: boolean) => <div className="mdf"><main className="mdf-middle" tabIndex={-1} /><button type="button">Pause</button><Off voicesOff={{ me: off, them: false }} /></div>;
    const { rerender } = render(page(true));
    const press = () => { const b = screen.getByRole("button", { name: /^Turn on/ }); b.focus(); fireEvent.click(b); };
    press();
    rerender(page(false));
    expect(document.activeElement!.className).toBe("mdf-middle");
    rerender(page(true));
    press();
    screen.getByRole("button", { name: "Pause" }).focus();
    rerender(page(false));
    expect(document.activeElement!.textContent).toBe("Pause");
  });
});
