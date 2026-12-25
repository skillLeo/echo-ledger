// Builds the web page that follows a call (src/madad/web/site.tsx) for the website, which has no React of its own.
//   node scripts/callPage.mjs ../web/public/call-page           builds it into this folder, and empties the folder first
//   node scripts/callPage.mjs ../web/public/call-page --check   builds nothing: every file is there, is the one that was
//     built, and there is no other one. A deploy runs this on the folder it copied.
// The folder's manifest.json names each file with its SHA-384. The website puts it beside the script's address, so the
// browser refuses a file that somebody changed.
import { createHash } from "node:crypto";
import { readdir, readFile } from "node:fs/promises";
import { basename, dirname, join, resolve, sep } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
export const ENTRY = "src/madad/web/site.tsx";
const MANIFEST = "manifest.json";
const hash = (bytes) => `sha384-${createHash("sha384").update(bytes).digest("base64")}`;

/** The manifest in the form that Laravel's `@vite` reads: the script under its source, and each other file by itself. */
function manifest() {
  return {
    name: "call-page-manifest",
    enforce: "post",
    generateBundle(_, bundle) {
      const files = Object.values(bundle);
      const script = files.find((one) => one.type === "chunk" && one.isEntry);
      const others = files.filter((one) => one !== script).map((one) => one.fileName).sort();
      const loose = files.filter((one) => one.type === "chunk" && one !== script);
      if (!script || loose.length > 0) this.error("the page is one script, so that its hash covers all of it");
      const of = (file) => ({ file, integrity: hash(bundle[file].type === "chunk" ? bundle[file].code : bundle[file].source) });
      const list = Object.fromEntries([
        [ENTRY, { ...of(script.fileName), src: ENTRY, isEntry: true, css: others.filter((file) => file.endsWith(".css")) }],
        ...others.map((file) => [file, of(file)]),
      ]);
      this.emitFile({ type: "asset", fileName: MANIFEST, source: `${JSON.stringify(list, null, 2)}\n` });
    },
  };
}

export async function buildCallPage(folder) {
  const { build } = await import("vite");
  const { default: react } = await import("@vitejs/plugin-react");
  // The folder is emptied: a wrong word on the command line must not empty another one.
  if (basename(folder) !== "call-page") throw new Error("the folder's name is call-page");
  await build({
    root: desktop,
    configFile: false,
    logLevel: "warn",
    base: "./",
    publicDir: false,
    plugins: [react(), manifest()],
    build: { outDir: folder, emptyOutDir: true, sourcemap: false, modulePreload: false, assetsInlineLimit: 0, rolldownOptions: { input: join(desktop, ENTRY), output: { codeSplitting: false } } },
  });
}

/** What is wrong with a built folder; nothing when it is right. */
export async function checkCallPage(folder) {
  const list = await readFile(join(folder, MANIFEST), "utf8").then(JSON.parse, () => undefined);
  if (!list?.[ENTRY]) return [`${MANIFEST} is not there or does not name the script`];
  const named = new Map(Object.values(list).map(({ file, integrity }) => [file, integrity]));
  const there = (await readdir(folder, { recursive: true, withFileTypes: true })).filter((one) => !one.isDirectory())
    .map((one) => join(one.parentPath, one.name).slice(folder.length + 1).split(sep).join("/")).filter((file) => file !== MANIFEST);
  const wrong = there.filter((file) => !named.has(file)).map((file) => `${file}: not one of the page's files`);
  for (const [file, integrity] of named) {
    const bytes = await readFile(join(folder, file)).catch(() => undefined);
    if (!bytes) wrong.push(`${file}: missing`);
    else if (hash(bytes) !== integrity) wrong.push(`${file}: not the file that was built`);
  }
  return wrong;
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  const [given, ...rest] = process.argv.slice(2);
  if (!given || given.startsWith("--") || rest.some((one) => one !== "--check")) throw new Error("node scripts/callPage.mjs <…/call-page> [--check]");
  const folder = resolve(given);
  if (!rest.includes("--check")) await buildCallPage(folder);
  const wrong = await checkCallPage(folder);
  wrong.forEach((one) => console.error(one));
  console.log(wrong.length === 0 ? `the page is right: ${folder}` : `${wrong.length} wrong in ${folder}`);
  process.exitCode = wrong.length === 0 ? 0 : 1;
}
