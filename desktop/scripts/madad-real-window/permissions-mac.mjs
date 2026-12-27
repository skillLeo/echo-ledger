// On a Mac of GitHub's: a test program may use the microphone and record the computer's sound, as if a person had said yes. Those
// machines are thrown away after the run and leave the file with the answers open to change. On a person's own Mac this does nothing.
import { execFileSync } from "node:child_process";
import { homedir } from "node:os";
import { join } from "node:path";

const run = (file, args) => execFileSync(file, args, { encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] }).trim();
const attempt = (file, args) => { try { return run(file, args); } catch { return ""; } };
const NAME = "com.apple.TCC/TCC.db";

/** Of the files with a person's answers that macOS 27 may have, the one it uses: the only one, else the one it has open. */
export function theOne(found, open) {
  if (found.length === 1) return found[0];
  const used = found.filter((path) => open.includes(path));
  if (used.length !== 1) throw new Error(`${found.length} files with a person's answers, ${used.length} of them in use`);
  return used[0];
}

/** Until macOS 26 the person's answers were in their own library, since 27 in a folder of the system's (runner-images, configure-tccdb-macos-27.sh). */
function answers() {
  if (Number(run("sw_vers", ["-productVersion"]).split(".")[0]) < 27) return join(homedir(), "Library", "Application Support", NAME);
  const found = run("sudo", ["-n", "find", "/private/var/containers/Data/ProtectedSystem", "-maxdepth", "7", "-type", "f", "-path", `*/Data/Library/Application Support/${NAME}`]);
  const open = attempt("sudo", ["-n", "lsof", "-c", "tccd", "-Fn"]).split("\n").filter((line) => line.startsWith("n")).map((line) => line.slice(1));
  return theOne(found.split("\n").filter(Boolean), open);
}

/** `requirement`: the program's own signature, as `csreq -b` writes it, in hex. `env` says where this runs. */
export function allow(identifier, requirement, env = process.env) {
  if (env.GITHUB_ACTIONS !== "true" || env.RUNNER_ENVIRONMENT !== "github-hosted") throw new Error("Permissions are only written on a machine of GitHub's.");
  if (!/^[\w.-]+$/.test(identifier) || !/^[0-9a-f]+$/i.test(requirement)) throw new Error("This is no program's name or no signature.");
  for (const database of [answers(), join("/Library/Application Support", NAME)]) {
    for (const service of ["kTCCServiceMicrophone", "kTCCServiceAudioCapture"]) {
      run("sudo", ["-n", "sqlite3", database, `INSERT OR REPLACE INTO access (service, client, client_type, auth_value, auth_reason, auth_version, csreq, flags) VALUES ('${service}', '${identifier}', 0, 2, 2, 1, X'${requirement}', 0)`]);
    }
  }
  attempt("killall", ["tccd"]);
  attempt("sudo", ["-n", "killall", "tccd"]);
}
