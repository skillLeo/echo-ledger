import { render } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import { word, type WindowLang } from "../words";
import { Halves } from "./Halves";
import { PRIVACY, type PrivacyKind } from "./privacy";

const LANGS: WindowLang[] = ["en", "ar", "ur"];

const lines = (text: string) => render(<p><Halves>{text}</Halves></p>).container.firstElementChild!.innerHTML.split("<br>");

describe("the words of a sign in a narrow window", () => {
  it("break where both lines are about as long, and one word stays one line", () => {
    expect(lines("Others may see this")).toEqual(["Others may ", "see this"]);
    expect(lines("Seen if you share this screen")).toEqual(["Seen if you ", "share this screen"]);
    expect(lines("They said yes")).toEqual(["They ", "said yes"]);
    expect(lines("Private")).toEqual(["Private"]);
  });

  it("are never lost or changed, in no language", () => {
    for (const kind of Object.keys(PRIVACY) as PrivacyKind[]) for (const lang of LANGS) {
      const text = word(PRIVACY[kind].sign, lang);
      expect(lines(text).join("")).toBe(text);
    }
  });
});
