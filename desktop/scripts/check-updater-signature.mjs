// Checks an updater signature the way installed apps will, before it goes to the server (desktop/RELEASE.md "Release
// day", step 4): made with the key the apps trust (src-tauri/tauri.conf.json plugins.updater.pubkey, or --pubkey), a
// signature of this very file (minisign: Ed25519 over the file's BLAKE2b-512), its trusted comment intact, and naming
// this version (requireSignedVersion). A signature that fails here would be refused by every installed app.
//   node scripts/check-updater-signature.mjs --version 2.3.0 <package> <package>.sig [<package> <package>.sig …]
//   node scripts/check-updater-signature.mjs --manifest <server>/downloads/desktop.json   every platform it lists
// --pubkey <file or base64> checks against another public key (a rehearsal's throwaway one). Exit 0 when all pass.
// Dependency-free.

import { createHash, createPublicKey, verify } from "node:crypto";
import { createReadStream, existsSync, readFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
/** DER prefix of an Ed25519 public key (SubjectPublicKeyInfo), before its 32 bytes. */
const SPKI_ED25519 = Buffer.from("302a300506032b6570032100", "hex");

/** The key id as minisign prints it (its 8 bytes, little-endian, in hex). */
const keyIdText = (id) => Buffer.from(id).reverse().toString("hex").toUpperCase();

/** A public key in tauri.conf.json's form (base64 of minisign's two-line key file) or the key file's text. */
export function parsePublicKey(value) {
  const text = value.includes("minisign public key") ? value : Buffer.from(value.trim(), "base64").toString("utf8");
  const blob = Buffer.from(text.trim().split(/\r?\n/).at(-1) ?? "", "base64");
  if (blob.length !== 42 || blob.subarray(0, 2).toString() !== "Ed") throw new Error("not a minisign public key");
  return { id: blob.subarray(2, 10), key: createPublicKey({ key: Buffer.concat([SPKI_ED25519, blob.subarray(10)]), format: "der", type: "spki" }) };
}

/** A .sig's text (base64 of minisign's four-line signature, as tauri signer writes it and desktop.json carries it). */
export function parseSignature(value) {
  const lines = Buffer.from(value.trim(), "base64").toString("utf8").trim().split(/\r?\n/);
  if (lines.length !== 4 || !lines[0].startsWith("untrusted comment:") || !lines[2].startsWith("trusted comment: ")) {
    throw new Error("not an updater signature (tauri signer sign writes a base64 minisign signature)");
  }
  const blob = Buffer.from(lines[1], "base64");
  const global = Buffer.from(lines[3], "base64");
  if (blob.length !== 74 || global.length !== 64) throw new Error("not an updater signature (wrong length)");
  return { algorithm: blob.subarray(0, 2).toString(), id: blob.subarray(2, 10), signature: blob.subarray(10), trusted: lines[2].slice("trusted comment: ".length), global };
}

async function blake2b(path) {
  const hash = createHash("blake2b512");
  for await (const chunk of createReadStream(path)) hash.update(chunk);
  return hash.digest();
}

/** Why the signature isn't the apps' signature of `path` at `version`, or [] when it is. */
export async function problems({ path, signature, version, publicKey }) {
  let sig;
  try {
    sig = parseSignature(signature);
  } catch (e) {
    return [e.message];
  }
  const found = [];
  if (!sig.id.equals(publicKey.id)) found.push(`made with another key (${keyIdText(sig.id)}); the apps trust only ${keyIdText(publicKey.id)}`);
  const named = /(?:^|\t)version:([^\t]+)/.exec(sig.trusted)?.[1];
  if (named !== version) found.push(named ? `made for version ${named}, not ${version}` : `names no version (the apps need version:${version})`);
  if (found.length) return found;
  if (sig.algorithm !== "ED") return [`not a prehashed signature (${sig.algorithm}); tauri signer sign makes ED`];
  if (!verify(null, await blake2b(path), publicKey.key, sig.signature)) found.push("not a signature of this file");
  if (!verify(null, Buffer.concat([sig.signature, Buffer.from(sig.trusted)]), publicKey.key, sig.global)) found.push("its trusted comment was changed");
  return found;
}

/** An https address, or http on this computer (a rehearsal's local server). */
export function fetchable(url) {
  try {
    const { protocol, hostname } = new URL(String(url));
    return protocol === "https:" || (protocol === "http:" && ["127.0.0.1", "localhost", "[::1]"].includes(hostname));
  } catch {
    return false;
  }
}

/** The feed at `url`, or what is wrong with its answer: a release check says why, never with a stack trace. */
export async function readFeed(url) {
  let answer;
  try {
    answer = await fetch(url);
  } catch (e) {
    return { problem: `the feed can't be read (${e?.cause?.code ?? e?.message ?? e})` };
  }
  if (!answer.ok) return { problem: `the feed answers ${answer.status}` };
  const feed = await answer.json().catch(() => undefined);
  if (!feed || typeof feed !== "object" || typeof feed.version !== "string") return { problem: "the answer is no update feed (no JSON with a version)" };
  return { feed };
}

function appPublicKey() {
  const conf = JSON.parse(readFileSync(join(here, "..", "src-tauri", "tauri.conf.json"), "utf8"));
  return conf.plugins.updater.pubkey;
}

async function main(args) {
  const option = (name) => {
    const at = args.indexOf(`--${name}`);
    if (at < 0) return undefined;
    const [value] = args.splice(at, 2).slice(1);
    return value;
  };
  const keyOption = option("pubkey");
  const publicKey = parsePublicKey(keyOption === undefined ? appPublicKey() : existsSync(keyOption) ? readFileSync(keyOption, "utf8") : keyOption);
  const manifest = option("manifest");
  const checks = [];
  if (manifest) {
    if (!fetchable(manifest)) {
      console.error("check-updater-signature: the feed's address must be https (or http on this computer)");
      return 2;
    }
    const { feed, problem } = await readFeed(manifest);
    if (problem) {
      console.log(`REFUSED ${manifest}: ${problem}`);
      return 1;
    }
    const { mkdtempSync, writeFileSync } = await import("node:fs");
    const { tmpdir } = await import("node:os");
    const dir = mkdtempSync(join(tmpdir(), "updater-check-"));
    let index = 0;
    for (const [platform, entry] of Object.entries(feed.platforms ?? {})) {
      // The feed's words name nothing on this computer: each package is saved under a fixed name of its own.
      const path = join(dir, `package-${index++}`);
      if (!fetchable(entry?.url)) {
        checks.push({ name: platform, found: [`its URL is not https (or http on this computer): ${String(entry?.url).slice(0, 200)}`] });
        continue;
      }
      const answer = await fetch(entry.url).catch((e) => ({ ok: false, status: `nothing (${e?.cause?.code ?? e?.message ?? e})` }));
      if (!answer.ok) {
        checks.push({ name: platform, found: [`its package answers ${answer.status}`] });
        continue;
      }
      writeFileSync(path, Buffer.from(await answer.arrayBuffer()));
      checks.push({ name: `${platform} ${feed.version} ${entry.url}`, found: await problems({ path, signature: entry.signature ?? "", version: feed.version, publicKey }) });
    }
    if (checks.length === 0) checks.push({ name: manifest, found: ["lists no platform"] });
  } else {
    const version = option("version");
    if (!version || args.length === 0 || args.length % 2) {
      console.error("usage: check-updater-signature.mjs --version <v> <package> <package>.sig [...] | --manifest <url> [--pubkey <key>]");
      return 2;
    }
    for (let i = 0; i < args.length; i += 2) {
      const [path, sigPath] = [resolve(args[i]), resolve(args[i + 1])];
      checks.push({ name: args[i], found: await problems({ path, signature: readFileSync(sigPath, "utf8"), version, publicKey }) });
    }
  }
  for (const { name, found } of checks) console.log(found.length ? `REFUSED ${name}: ${found.join("; ")}` : `ok      ${name}`);
  return checks.every((c) => c.found.length === 0) ? 0 : 1;
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) process.exitCode = await main(process.argv.slice(2));
