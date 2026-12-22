// The pictures' test data (scripts/screens) is one person: a CV in it is named after the account it shows, and a prep's
// "my name" is that person's first name. The companies in it are invented (Kestrel), never a real firm's name.
import { describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const scripts = join(dirname(fileURLToPath(import.meta.url)), "..", "..", "scripts");
const account = /export const ACCOUNT = \{\s*name: "([^"]+)"/.exec(readFileSync(join(scripts, "screens", "data.ts"), "utf8"))![1];

describe("the pictures' test data", () => {
  it("names the CV after the person whose account it is (Ayesha Khan), in the screens and the Assistant pictures' checks", () => {
    expect(account).toBe("Ayesha Khan");
    const cvs = ["screens/main.tsx", "assistantHub.mjs"].flatMap((file) =>
      [...readFileSync(join(scripts, file), "utf8").matchAll(/"([^"]*\bCV\.pdf)"/g)].map((m) => [file, m[1]] as const));
    expect(cvs.length).toBeGreaterThanOrEqual(5);
    for (const [file, name] of cvs) expect(name, file).toBe(`${account} CV.pdf`);
  });

  it("a prep's my name is the account's first name (Ayesha), the person on Ayesha Khan's prep", () => {
    const names = [...readFileSync(join(scripts, "screens", "main.tsx"), "utf8").matchAll(/\bmy_name: "([^"]*)"/g)].map((m) => m[1]);
    expect(names.length).toBeGreaterThanOrEqual(1);
    for (const name of names) expect(name).toBe(account.split(" ")[0]);
  });

  it("a prep's company is an invented one (Kestrel), never a real firm's", () => {
    const companies = [...readFileSync(join(scripts, "screens", "main.tsx"), "utf8").matchAll(/\bcompany: "([^"]+)"/g)].map((m) => m[1]);
    expect(companies.length).toBeGreaterThanOrEqual(1);
    for (const company of companies) expect(company).toMatch(/^Kestrel\b/);
  });
});
