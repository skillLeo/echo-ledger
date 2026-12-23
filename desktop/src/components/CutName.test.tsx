import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { render } from "@testing-library/react";
import { CutName, cutName } from "./CutName";

const NAME = "Headset (Jabra Evolve2)";

describe("cutName", () => {
  it("cuts at a length and ends with the ellipsis, never a space, a bracket or a dash before it", () => {
    expect(cutName(NAME, 7)).toBe("Headset…");
    expect(cutName(NAME, 8), "a cut after the space").toBe("Headset…");
    expect(cutName(NAME, 9), "a cut after the bracket").toBe("Headset…");
    expect(cutName(NAME, 10)).toBe("Headset (J…");
    expect(cutName("Speakers - Realtek", 11)).toBe("Speakers…");
    expect(cutName("Echo Cancelling Speakerphone", 5)).toBe("Echo…");
    expect(cutName(NAME, 0)).toBe("…");
    // Characters, not UTF-16 units: a name with a character outside the basic plane is never split inside it.
    expect(cutName("🎧 Headset", 1)).toBe("🎧…");
  });
});

describe("CutName", () => {
  // jsdom draws nothing: each element is 7 px a character, the name's own element as wide as its row lets it be.
  const PER_CHARACTER = 7;
  let room = 70;
  const saved: [string, PropertyDescriptor | undefined][] = [];
  const width = (el: Element) => [...(el.textContent ?? "")].length * PER_CHARACTER;
  const drawn = (el: Element) => (el instanceof HTMLElement && el.style.position === "absolute" ? width(el) : Math.min(width(el), room));
  beforeEach(() => {
    room = 70;
    for (const [key, get] of [
      ["scrollWidth", function (this: Element) { return width(this); }],
      ["clientWidth", function (this: Element) { return drawn(this); }],
    ] as const) {
      saved.push([key, Object.getOwnPropertyDescriptor(Element.prototype, key)]);
      Object.defineProperty(Element.prototype, key, { configurable: true, get });
    }
    saved.push(["getBoundingClientRect", Object.getOwnPropertyDescriptor(Element.prototype, "getBoundingClientRect")]);
    Object.defineProperty(Element.prototype, "getBoundingClientRect", {
      configurable: true,
      value(this: Element) {
        return { width: drawn(this), height: 16, top: 0, left: 0, right: drawn(this), bottom: 16, x: 0, y: 0, toJSON: () => ({}) };
      },
    });
  });
  afterEach(() => {
    for (const [key, descriptor] of saved.splice(0)) {
      if (descriptor) Object.defineProperty(Element.prototype, key, descriptor);
      else delete (Element.prototype as unknown as Record<string, unknown>)[key];
    }
  });

  it("is the whole name, isolated, when it fits", () => {
    room = 300;
    const { container } = render(<p><CutName name={NAME} className="mark-name" hidden="sr-only" /></p>);
    const bdi = container.querySelector("bdi")!;
    expect(bdi).toHaveTextContent(NAME);
    expect(bdi).toHaveClass("mark-name");
    expect(bdi).not.toHaveAttribute("aria-hidden");
    expect(container.querySelector(".sr-only")).toBeNull();
  });

  it("cut, ends at a whole word's end with the ellipsis, and screen readers hear the whole name", () => {
    const { container } = render(<p><CutName name={NAME} className="el-pill-news__name" hidden="el-visually-hidden" /></p>);
    const bdi = container.querySelector("bdi")!;
    // 70 px hold ten characters: "Headset (J…" is eleven, so the cut goes back to the last word, without the bracket.
    expect(bdi.textContent).toBe("Headset…");
    expect(bdi).toHaveAttribute("aria-hidden", "true");
    expect(container.querySelector(".el-visually-hidden")).toHaveTextContent(NAME);
    expect(container.querySelectorAll("[style*='absolute']"), "the measuring copy is gone").toHaveLength(0);
    // More room, more of the name.
    room = 84;
    const wider = render(<p><CutName name={NAME} className="el-pill-news__name" hidden="el-visually-hidden" /></p>);
    expect(wider.container.querySelector("bdi")!.textContent).toBe("Headset (Ja…");
  });

  it("measures a new name again, whole first", () => {
    const { container, rerender } = render(<p><CutName name={NAME} className="mark-name" hidden="sr-only" /></p>);
    expect(container.querySelector("bdi")!.textContent).toBe("Headset…");
    rerender(<p><CutName name="Speakers" className="mark-name" hidden="sr-only" /></p>);
    expect(container.querySelector("bdi")!.textContent).toBe("Speakers");
    expect(container.querySelector(".sr-only")).toBeNull();
  });
});
