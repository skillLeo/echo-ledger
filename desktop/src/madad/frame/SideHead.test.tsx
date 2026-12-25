import { render } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { languageName, SideHead } from "./SideHead";

describe("the head of a side", () => {
  it("says who it is and what they speak, in the window's language", () => {
    const says = (props: Partial<Parameters<typeof SideHead>[0]>) => {
      const { container, unmount } = render(<SideHead lang="en" side="them" name="James" speaks="en" talking={false} {...props} />);
      const text = [container.querySelector(".mdf-side-face")!.textContent, container.querySelector("h2")!.textContent, container.querySelector(".mdf-side-speaks")?.textContent];
      unmount();
      return text;
    };
    expect(says({})).toEqual(["J", "James", "speaking English"]);
    expect(says({ side: "me", name: "Khalid", speaks: "ar" })).toEqual(["K", "You", "speaking Arabic"]);
    expect(says({ lang: "ar", name: "جيمس" })).toEqual(["ج", "جيمس", "يتحدث الإنجليزية"]);
    expect(says({ lang: "ur", side: "me", name: "خالد", speaks: "ur" })).toEqual(["خ", "آپ", "اردو بول رہے ہیں"]);
    expect(says({ speaks: undefined })[2]).toBeUndefined();
  });

  it("does not add or take away anything while somebody speaks, so no line below moves", () => {
    const { container, rerender } = render(<SideHead lang="en" side="them" name="James" speaks="en" talking={false} />);
    const parts = () => [...container.querySelectorAll("*")].map((e) => e.tagName).join();
    const still = parts();
    rerender(<SideHead lang="en" side="them" name="James" speaks="en" talking />);
    expect(parts()).toBe(still);
    expect(container.querySelector("header")!.hasAttribute("data-talking")).toBe(true);
  });

  it("names a language that carries its letters or its country, and never fails on one it does not know", () => {
    expect([languageName("ur-Latn", "en"), languageName("ar-SA", "en"), languageName("not a code", "en")]).toEqual(["Urdu", "Arabic", "not a code"]);
  });
});
