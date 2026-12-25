import { fireEvent, render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { NORMAL } from "./choices";
import { StripChoices } from "./StripChoices";

const radio = (name: string) => screen.getByRole("radio", { name });

describe("the choices in the strip's head", () => {
  it("paints the level the core says, not the one that was pressed", () => {
    const onLevel = vi.fn();
    const { rerender } = render(<StripChoices lang="en" level="needed" onLevel={onLevel} choices={NORMAL} onChange={() => {}} />);
    fireEvent.click(radio("Every line"));
    expect(onLevel).toHaveBeenCalledWith("every_line");
    expect([radio("When needed"), radio("Every line")].map((r) => r.getAttribute("aria-checked"))).toEqual(["true", "false"]);
    rerender(<StripChoices lang="en" level="every_line" onLevel={onLevel} choices={NORMAL} onChange={() => {}} />);
    expect(radio("Every line").getAttribute("aria-checked")).toBe("true");
  });

  it("shows no level as chosen before the core has said one, and says why a press does nothing", () => {
    render(<StripChoices lang="en" level={null} onLevel={null} choices={NORMAL} onChange={() => {}} />);
    expect(screen.getAllByRole("radio").map((r) => r.getAttribute("aria-checked"))).toEqual(["false", "false", "false"]);
    fireEvent.click(radio("Every line"));
    expect(screen.getByRole("tooltip").textContent).toBe("Works when you are in a call");
  });

  it("holds the same four switches as Adjust", () => {
    const onChange = vi.fn();
    render(<StripChoices lang="en" level="needed" onLevel={() => {}} choices={{ ...NORMAL, say: false }} onChange={onChange} />);
    expect(screen.getAllByRole("switch").map((s) => [s.textContent, s.getAttribute("aria-checked")])).toEqual([["Original", "true"], ["Translation", "true"], ["Check", "true"], ["What to say", "false"]]);
    fireEvent.click(screen.getByRole("switch", { name: "What to say" }));
    expect(onChange).toHaveBeenCalledWith({ say: true });
  });
});
