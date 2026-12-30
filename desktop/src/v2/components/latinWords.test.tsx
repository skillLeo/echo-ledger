// Latin words and numbers alone in an Urdu window's control ("1:35 Budget" on a bookmark, a project's name, the plan
// "Pro", a count): the box that makes their line says "ltr", so they stand in the middle of the sans face's line and
// not 4 px lower on Urdu's own (v2.css, "EL Urdu Line"). Urdu words, and everything in English, stay without it.
import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { act, render, screen } from "@testing-library/react";
import { latinDir, resetLanguageForTests, setLanguage } from "../../i18n";
import { Badge } from "./Badge";
import { Button } from "./Button";
import { SplitButton } from "./SplitButton";
import { Segmented, Tabs } from "./Tabs";

const none = () => undefined;
const urdu = () => act(() => setLanguage("ur", { root: false }));

beforeEach(() => resetLanguageForTests({}));
afterEach(() => resetLanguageForTests());

describe("latinDir", () => {
  it("in Urdu, \"ltr\" for words without one right-to-left letter", () => {
    for (const words of ["Acme Holdings", "1:35 Budget", "Ctrl+K", "⌘K", "Pro", "3", 3, "100%", "US$49", "report.pdf", ["1:35", " ", "Budget"]]) {
      expect(latinDir(words, "ur"), String(words)).toBe("ltr");
    }
  });

  it("nothing for Urdu words, also with a name or a number among them, for a picture and for no words", () => {
    for (const words of ["شیئر", "‏WhatsApp پر بھیجیں", "7 دن میں", "\u2068Acme\u2069 کھولیں", "·", "", null, undefined, false, <b key="b">Acme</b>]) {
      expect(latinDir(words, "ur"), String(words)).toBeUndefined();
    }
  });

  it("nothing in English", () => {
    for (const words of ["Acme Holdings", "3", "شیئر"]) expect(latinDir(words, "en")).toBeUndefined();
  });
});

describe("the shared controls", () => {
  const controls = (words: string) => (<>
    <Button title="button">{words}</Button>
    <Button title="busy" loading loadingLabel={words}>شیئر</Button>
    <SplitButton label={words} mainLabel="split" menuLabel="more" items={[]} onClick={none} />
    <Badge>{words}</Badge>
    <Segmented label="choice" options={[{ value: "a", label: words }, { value: "b", label: "نجی" }]} value="b" onChange={none} />
    <Tabs label="tabs" tabs={[{ value: "a", label: words, count: 2 }, { value: "b", label: "نجی" }]} value="b" onChange={none} />
  </>);
  /** The box that makes the line of the words, in each control. */
  const lines = () => [
    screen.getByTitle("button").querySelector("span"), screen.getByTitle("busy").querySelector("span"),
    screen.getByRole("button", { name: "split" }).querySelector("span"), document.querySelector(".el-badge"), screen.getAllByRole("radio")[0], screen.getAllByRole("tab")[0],
  ].map((box) => box!.getAttribute("dir"));

  it.each(["1:35 Budget", "Acme Holdings", "3"])("in Urdu say that \"%s\" is Latin", async (words) => {
    await urdu();
    render(controls(words));
    expect(lines()).toEqual(["ltr", "ltr", "ltr", "ltr", "ltr", "ltr"]);
  });

  it("say nothing for Urdu words, and nothing in English", async () => {
    const { unmount } = render(controls("1:35 Budget"));
    expect(lines()).toEqual([null, null, null, null, null, null]);
    unmount();
    await urdu();
    render(controls("محفوظ کریں"));
    expect(lines()).toEqual([null, null, null, null, null, null]);
  });
});
