// A field's direction (fieldDir): typed, it reads as its words do (dir="auto"); empty in Urdu, it reads right to left as
// the window does, so its Urdu placeholder starts at the right edge and a mixed one ("کیز کا انتظار ہے۔ API مثلاً…")
// keeps its parts in order (dir="auto" took an empty field as left to right). A placeholder of Latin letters only reads
// left to right; in English every field stays "auto", as before.
import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { act, render, screen } from "@testing-library/react";
import { readdirSync, readFileSync, statSync } from "node:fs";
import { dirname, join, relative } from "node:path";
import { fileURLToPath } from "node:url";
import { fieldDir, resetLanguageForTests, setLanguage } from "./index";
import { SearchField, TextArea, TextField } from "../v2/components/fields";

const src = join(dirname(fileURLToPath(import.meta.url)), "..");
const urdu = () => act(() => setLanguage("ur", { root: false }));

beforeEach(() => resetLanguageForTests({}));
afterEach(() => resetLanguageForTests());

describe("fieldDir", () => {
  it("in English always auto", () => {
    expect([fieldDir("", "مثلاً", "en"), fieldDir("", "e.g. March", "en"), fieldDir("hi", undefined, "en")]).toEqual(["auto", "auto", "auto"]);
  });

  it("in Urdu, empty: right to left, unless its placeholder is Latin letters only", () => {
    expect(fieldDir("", "کیز کا انتظار ہے۔ API مثلاً", "ur")).toBe("rtl");
    expect(fieldDir("", "API: e.g. Stripe", "ur")).toBe("ltr");
    expect(fieldDir("", undefined, "ur")).toBe("rtl");
    expect(fieldDir("", "", "ur")).toBe("rtl");
  });

  it("typed, or not held by the screen (no value given), its words decide: auto", () => {
    expect(fieldDir("Imran", "مثلاً", "ur")).toBe("auto");
    expect(fieldDir("عمران", "e.g.", "ur")).toBe("auto");
    expect(fieldDir(undefined, "مثلاً", "ur")).toBe("auto");
    expect(fieldDir(0, "مثلاً", "ur")).toBe("auto");
  });
});

describe("the shared fields", () => {
  it("empty in Urdu with an Urdu placeholder: right to left; typed: auto", async () => {
    await urdu();
    const { rerender } = render(<>
      <TextField label="نام" value="" placeholder="مثلاً عائشہ" onChange={() => {}} />
      <SearchField label="تلاش" value="" onChange={() => {}} />
      <TextArea label="نوٹ" value="" placeholder="کل کی میٹنگ کے لیے" onChange={() => {}} />
    </>);
    expect(screen.getByLabelText("نام")).toHaveAttribute("dir", "rtl");
    expect(screen.getByRole("searchbox", { name: "تلاش" })).toHaveAttribute("dir", "rtl");
    expect(screen.getByLabelText("نوٹ")).toHaveAttribute("dir", "rtl");
    rerender(<>
      <TextField label="نام" value="Ayesha" placeholder="مثلاً عائشہ" onChange={() => {}} />
      <SearchField label="تلاش" value="cv" onChange={() => {}} />
      <TextArea label="نوٹ" value="Monday" placeholder="کل کی میٹنگ کے لیے" onChange={() => {}} />
    </>);
    expect(screen.getByLabelText("نام")).toHaveAttribute("dir", "auto");
    expect(screen.getByRole("searchbox", { name: "تلاش" })).toHaveAttribute("dir", "auto");
    expect(screen.getByLabelText("نوٹ")).toHaveAttribute("dir", "auto");
  });

  it("a direction the screen gives still wins", async () => {
    await urdu();
    render(<TextField label="ای میل" value="" placeholder="مثلاً" dir="ltr" onChange={() => {}} />);
    expect(screen.getByLabelText("ای میل")).toHaveAttribute("dir", "ltr");
  });

  it("in English: auto, as before", () => {
    render(<TextField label="Name" value="" placeholder="e.g. Ayesha" onChange={() => {}} />);
    expect(screen.getByLabelText("Name")).toHaveAttribute("dir", "auto");
  });
});

/** Every .tsx under src but the tests. */
function sources(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name);
    if (statSync(path).isDirectory()) return sources(path);
    return /\.tsx$/.test(name) && !/\.test\.tsx$/.test(name) ? [path] : [];
  });
}

it('no field with a placeholder is drawn dir="auto": an empty one goes by fieldDir', () => {
  const found = sources(src).flatMap((file) => {
    const code = readFileSync(file, "utf8");
    return [...code.matchAll(/<(input|textarea|TextField|TextArea|SearchField)\b[\s\S]*?\/>/g)]
      .filter((m) => /\bplaceholder=/.test(m[0]) && /\bdir="auto"/.test(m[0]))
      .map((m) => `${relative(src, file)}:${code.slice(0, m.index).split("\n").length}`);
  });
  expect(found).toEqual([]);
});
