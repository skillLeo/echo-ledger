import { render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { FrameView } from "./FrameView";

const base = { lang: "en", moment: "live", time: { ms: 256_000, running: false }, assistant: "Madad", file: { name: "James · Harbor Foods", about: "Client" }, them: "James", app: "Google Meet", privacy: "private", layout: "split", onLayout: () => {}, onAction: () => {}, captionsOn: true, ownButtons: true, panel: () => <p>panel</p> } as const;
const at = () => (document.activeElement === document.body ? "nowhere" : document.activeElement!.getAttribute("aria-label") || document.activeElement!.className || document.activeElement!.textContent);
const lines = <div role="region" aria-label="James" tabIndex={0} />;
const by = (name: RegExp) => screen.getAllByRole("button").find((b) => name.test(b.getAttribute("aria-label") || b.textContent || ""))!;

describe("the keyboard after the two buttons that change the page", () => {
  for (const width of [1440, 430]) {
    it(`Start, ${width} wide`, () => {
      Object.defineProperty(window, "innerWidth", { value: width, configurable: true });
      const { rerender } = render(<FrameView {...base} moment="before"><p>before</p></FrameView>);
      by(/^Start/).focus();
      rerender(<FrameView {...base} moment="live">{lines}</FrameView>);
      expect(at()).not.toBe("nowhere");
    });
    it(`Stop, ${width} wide`, () => {
      Object.defineProperty(window, "innerWidth", { value: width, configurable: true });
      const { rerender } = render(<FrameView {...base} moment="live">{lines}</FrameView>);
      by(/^(Stop|End)/).focus();
      rerender(<FrameView {...base} moment="after"><p>after</p></FrameView>);
      expect(at()).not.toBe("nowhere");
    });
    it(`the lines, when the call ends, ${width} wide`, () => {
      const { rerender } = render(<FrameView {...base} moment="live">{lines}</FrameView>);
      screen.getByRole("region", { name: "James" }).focus();
      rerender(<FrameView {...base} moment="after"><p>after</p></FrameView>);
      expect(at()).not.toBe("nowhere");
    });
  }
});
