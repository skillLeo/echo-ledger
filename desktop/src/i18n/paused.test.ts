// While the AI answers nothing for now, the server sends these sentences as they are (web/app/Services/Usage/AiRest.php).
// The window shows them in its own language, in the same words as the website.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { expect, it, vi } from "vitest";
import { askFailureWords } from "../v2/ask/AskV2";
import { sayProblem } from "../v2/library/organise";
import { fileLine } from "../v2/workspace/FilesTab";
import { setLanguage, stripIsolates } from ".";
import ur from "./ur.json";

const web = join(dirname(fileURLToPath(import.meta.url)), "../../../web");

it("says the server's paused sentences in Urdu, in the website's words", () => {
  const server = readFileSync(join(web, "app/Services/Usage/AiRest.php"), "utf8");
  const website = JSON.parse(readFileSync(join(web, "lang/ur.json"), "utf8")) as Record<string, string>;
  const catalogue = ur as Record<string, string>;
  for (const name of ["VIEWS", "AI", "SUGGESTIONS", "PRACTICE", "GET_READY"]) {
    const line = new RegExp(`const ${name} = '([^']+)';`).exec(server)?.[1];
    expect(line, name).toBeTruthy();
    expect(catalogue[line!], line).toBeTruthy();
    expect(catalogue[line!], line).toBe(website[line!]);
  }
});

it("shows them in Urdu where they come from the server: Ask, a message, a project's file", async () => {
  const paused = "AI is paused for now. Your recordings and transcripts are safe: try again later.";
  const urdu = (ur as Record<string, string>)[paused]!;
  await setLanguage("ur");
  try {
    expect(askFailureWords(paused, true)).toBe(urdu);
    const say = vi.fn();
    sayProblem(say, paused);
    expect(say).toHaveBeenCalledWith(urdu, undefined, true);
    const file = { id: "f", name: "scope.pdf", status: "failed", error: paused, instructions: false, pages: null, size_bytes: 10 };
    expect(stripIsolates(fileLine(file as never))).toBe(`پڑھی نہیں جا سکی: ${urdu}`);
  } finally {
    await setLanguage("en");
  }
});
