// The pictures' test data (scripts/screens) is one person: a CV in it is named after the account it shows, and a prep's
// "my name" is that person's first name. The companies in it are invented (Kestrel), never a real firm's name.
import { describe, expect, it } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { sampleEntitlements } from "./fixtures";
import { badgeText, planName } from "../lib/entitlements";
import ur from "../i18n/ur.json";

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

  it("the top plan is Business by the key and name the server sends for it, and no lowest plan is remapped", () => {
    const e = sampleEntitlements("business");
    expect(e.plan).toMatchObject({ key: "business", name: "Business" });
    const top = e.plans.find((p) => p.key === "business")!;
    expect(planName(top)).toBe("Business");
    expect(badgeText(top)).toBe("Business");
    expect(e.plans.map((p) => p.key)).toEqual(["free", "pro", "business"]);
    // A feature's lowest plan is one of the plans on offer, by the same key.
    const lowest = new Set(Object.values(e.features).map((f) => f.lowest_plan).filter(Boolean));
    expect([...lowest].sort()).toEqual(["business", "pro"]);
    // The screens' plan change from the top plan says its name too (the plan dialog's "You're on Business").
    const main = readFileSync(join(scripts, "screens", "main.tsx"), "utf8");
    expect(main).toMatch(/current: \{ key: "business", name: "Business"/);
    expect(main).not.toMatch(/name: "Ultra"|key: "ultra"|"ultra" \?|\("ultra"\)/);
    // A plan that comes with no name says its key's.
    expect(planName({ key: "business", name: null })).toBe("Business");
    expect(planName({ key: "business", name: " " })).toBe("Business");
    // Nothing the app says calls it Ultra, in English or in Urdu.
    expect(Object.entries(ur).filter(([en, said]) => /\bUltra\b/i.test(en) || /\bUltra\b/i.test(said))).toEqual([]);
  });

  it("the server's Urdu keeping line holds its size in an isolate (970 MB, never MB 970), and the screens' copy of it says the same", () => {
    const web = JSON.parse(readFileSync(join(scripts, "..", "..", "web", "lang", "ur.json"), "utf8")) as Record<string, string>;
    const line = web["Today that is :count recording, :size.|Today that is :count recordings, :size."];
    expect(line.split("|")).toHaveLength(2);
    for (const form of line.split("|")) expect(form).toContain("\u2068:size\u2069");
    const main = readFileSync(join(scripts, "screens", "main.tsx"), "utf8");
    expect(main).toContain("آج یہ 5 ریکارڈنگز ہیں، \\u2068970 MB\\u2069۔");
  });

  it("the Call Assistant's counts a month are Admin › Plans' defaults, as the contract's table has them (CA-A10)", () => {
    // docs/API_ASSIST.md "Tiers and counts per person": Free, Pro and Business.
    const table = readFileSync(join(scripts, "..", "..", "docs", "API_ASSIST.md"), "utf8").split("\n");
    const row = (name: string) => table.find((line) => line.startsWith(`| ${name}`))!.split("|").slice(2, 5).map((cell) => Number.parseInt(cell.trim(), 10));
    const [ready, deeper, looks] = [row("Get ready"), row("Go deeper"), row("Screen help looks")];
    const contract = [0, 1, 2].map((plan) => [ready[plan], deeper[plan], looks[plan]]);
    expect(contract).toEqual([[3, 0, 5], [30, 30, 60], [100, 100, 200]]);
    const main = readFileSync(join(scripts, "screens", "main.tsx"), "utf8");
    const from = main.indexOf("const counts = (key: string) =>");
    expect(from).toBeGreaterThan(0);
    const counts = main.slice(from, main.indexOf("commands.entitlements_get", from));
    const fixture = [...counts.matchAll(/\{ get_ready: (\d+), go_deeper: (\d+), screen_looks: (\d+) \}/g)].map((m) => m.slice(1).map(Number));
    expect(fixture).toEqual(contract);
  });
});
