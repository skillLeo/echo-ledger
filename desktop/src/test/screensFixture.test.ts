// The pictures' test data (scripts/screens) is one person: a CV in it is named after the account it shows.
import { describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const scripts = join(dirname(fileURLToPath(import.meta.url)), "..", "..", "scripts");

describe("the pictures' test data", () => {
  it("names the CV after the person whose account it is (Ayesha Khan), in the screens and the Assistant pictures' checks", () => {
    const account = /export const ACCOUNT = \{\s*name: "([^"]+)"/.exec(readFileSync(join(scripts, "screens", "data.ts"), "utf8"))![1];
    expect(account).toBe("Ayesha Khan");
    const cvs = ["screens/main.tsx", "assistantHub.mjs"].flatMap((file) =>
      [...readFileSync(join(scripts, file), "utf8").matchAll(/"([^"]*\bCV\.pdf)"/g)].map((m) => [file, m[1]] as const));
    expect(cvs.length).toBeGreaterThanOrEqual(5);
    for (const [file, name] of cvs) expect(name, file).toBe(`${account} CV.pdf`);
  });
});
