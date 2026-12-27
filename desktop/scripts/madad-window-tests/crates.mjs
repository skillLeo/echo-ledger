// The two parts of the tests that are about the core: small crates that take the app's own files and need no window
// (core/, keeper/). A mistake goes into a copy, never into the files themselves.
import { execFile } from "node:child_process";
import { cp, mkdtemp, readFile, rm, writeFile } from "node:fs/promises";
import { existsSync } from "node:fs";
import { tmpdir } from "node:os";
import { basename, dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const top = join(dirname(fileURLToPath(import.meta.url)), "../../..");
const own = "desktop/scripts/madad-window-tests";

export const CRATES = [
  {
    number: 4,
    name: "The screen the window is on goes away: it stands completely on one that is left",
    crate: `${own}/core`,
    needs: ["desktop/src-tauri/src/overlay/compact.rs", "desktop/src-tauri/src/overlay/geometry.rs", "desktop/src-tauri/src/overlay/call/place.rs"],
    missing: "the call window's own files are not in this branch",
    mistakes: [
      {
        what: "it is put on the other screen as large as it was",
        file: "desktop/src-tauri/src/overlay/call/place.rs",
        from: "want.max(least).min(room.max(0.0)).round()",
        to: "want.max(least).round()",
      },
      {
        what: "it stays where its screen was",
        file: "desktop/src-tauri/src/overlay/call/place.rs",
        from: "    area_for(areas, middle)\n",
        to: "    area_for(areas, middle).filter(|_| false)\n",
      },
    ],
  },
  {
    number: 14,
    name: "The computer's clock jumps by an hour: what the core writes down stays right",
    crate: `${own}/keeper`,
    needs: ["services/madad-record", "services/madad-core", "services/madad-translate"],
    missing: "the core's keeper (services/madad-record) is not in this branch",
    mistakes: [
      {
        what: "the time of day is counted with the computer's clock",
        file: "services/madad-record/src/keeper/call.rs",
        from: "self.now.steady_ms.saturating_sub(self.wall_at)",
        to: "std::time::SystemTime::now().duration_since(std::time::UNIX_EPOCH).map_or(0, |t| t.as_millis() as u64).saturating_sub(self.wall_at)",
      },
    ],
  },
];

const cargo = (args) => new Promise((done) => {
  const env = { ...process.env, CARGO_TERM_COLOR: "never", CARGO_TARGET_DIR: process.env.CARGO_TARGET_DIR ?? join(tmpdir(), "window-tests-target") };
  execFile("cargo", args, { env, maxBuffer: 64 * 1024 * 1024 }, (error, stdout, stderr) => done({ code: error ? (error.code ?? 1) : 0, text: `${stdout}\n${stderr}` }));
});

/** Runs one of them, as it is or with a mistake in a copy. */
export async function runCrate({ crate, needs, missing }, mistake) {
  if (needs.some((path) => !existsSync(join(top, path)))) return { result: "not tested", number: missing, problems: [] };
  let from = top;
  if (mistake) {
    from = await mkdtemp(join(tmpdir(), "window-core-"));
    for (const path of [crate, ...needs]) await cp(join(top, path), join(from, path), { recursive: true, filter: (file) => basename(file) !== "target" });
    const file = join(from, mistake.file);
    const code = (await readFile(file, "utf8")).replaceAll("\r\n", "\n");
    if (code.split(mistake.from).length !== 2) throw new Error(`the mistake "${mistake.what}" does not fit ${mistake.file} any more`);
    await writeFile(file, code.replace(mistake.from, () => mistake.to));
  }
  try {
    const { code, text } = await cargo(["test", "--manifest-path", join(from, crate, "Cargo.toml"), "--", "--nocapture"]);
    if (code === "ENOENT") return { result: "not tested", number: "there is no cargo on this computer", problems: [] };
    const number = text.match(/^number: (.+)$/m)?.[1] ?? "";
    const problems = [...text.matchAll(/^problem: (.+)$/gm)].map(([, problem]) => problem);
    if (code === 0 && number) return { result: "passed", number, problems: [] };
    // Without a problem of its own it did not come so far: it was not built, or it broke down.
    if (problems.length === 0) return { result: "BROKEN", number, problems: [text.split("\n").find((row) => /^error|panicked/.test(row)) ?? `cargo ended with ${code}`] };
    return { result: "FAILED", number, problems };
  } finally {
    if (mistake) await rm(from, { recursive: true, force: true });
  }
}
