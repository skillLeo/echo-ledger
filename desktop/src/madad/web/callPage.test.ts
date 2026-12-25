// @vitest-environment node
// The page as the website gets it (scripts/callPage.mjs): one script and its files, each with its hash.
import { appendFile, mkdtemp, readFile, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { afterAll, beforeAll, expect, it } from "vitest";
import { buildCallPage, checkCallPage, ENTRY } from "../../../scripts/callPage.mjs";

let above: string;
let folder: string;
beforeAll(async () => {
  above = await mkdtemp(join(tmpdir(), "call-page-"));
  folder = join(above, "call-page");
  await buildCallPage(folder);
}, 120_000);
afterAll(() => rm(above, { recursive: true, force: true }));

it("is one script with its look, and holds nothing of the computer app and nothing the website's policy forbids", async () => {
  const list = JSON.parse(await readFile(join(folder, "manifest.json"), "utf8"));
  expect(list[ENTRY]).toMatchObject({ isEntry: true, integrity: expect.stringMatching(/^sha384-/), css: [expect.stringMatching(/\.css$/)] });
  const [look] = list[ENTRY].css;
  // The website finds a file's hash by its name.
  expect(list[look]).toEqual({ file: look, integrity: expect.stringMatching(/^sha384-/) });
  const script = await readFile(join(folder, list[ENTRY].file), "utf8");
  expect(script).not.toMatch(/__TAURI|\beval\(|new Function\(/);
  // Its files are asked for beside it, wherever the website puts the folder.
  expect(await readFile(join(folder, look), "utf8")).not.toMatch(/url\(["']?(?:\/|https?:)/);
});

it("is found wrong when a file was changed, is missing or came from elsewhere", async () => {
  expect(await checkCallPage(folder)).toEqual([]);
  const { file } = JSON.parse(await readFile(join(folder, "manifest.json"), "utf8"))[ENTRY];
  await writeFile(join(folder, "assets", "other.js"), "");
  expect(await checkCallPage(folder)).toEqual(["assets/other.js: not one of the page's files"]);
  await rm(join(folder, "assets", "other.js"));
  await appendFile(join(folder, file), " ");
  expect(await checkCallPage(folder)).toEqual([`${file}: not the file that was built`]);
  await rm(join(folder, file));
  expect(await checkCallPage(folder)).toEqual([`${file}: missing`]);
  await rm(join(folder, "manifest.json"));
  expect(await checkCallPage(folder)).toHaveLength(1);
});

it("empties no folder but its own", async () => {
  await writeFile(join(above, "kept.txt"), "kept");
  await expect(buildCallPage(above)).rejects.toThrow("call-page");
  expect(await readFile(join(above, "kept.txt"), "utf8")).toBe("kept");
});
