// Every size the desktop shows, against the cases the server, the console and the phone check too
// (web/tests/Fixtures/sizes.json): one 1024-based rule, MB under 1 GB, else GB. A recording's file size, a project's
// file, a receipt and the storage figures all go through fileSize; storage's sizeText is the same function.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";
import { fileSize } from "./format";
import { sizeText } from "./storage";

const file = join(dirname(fileURLToPath(import.meta.url)), "..", "..", "..", "web", "tests", "Fixtures", "sizes.json");
const { cases } = JSON.parse(readFileSync(file, "utf8")) as { cases: { bytes: number; text: string }[] };

describe("one size rule in every app", () => {
  it.each(cases)("$bytes bytes are $text", ({ bytes, text }) => {
    expect(fileSize(bytes)).toBe(text);
    expect(sizeText(bytes)).toBe(text);
  });
  it("storage's sizeText is fileSize itself, not a second copy of the rule", () => {
    expect(sizeText).toBe(fileSize);
  });
});
