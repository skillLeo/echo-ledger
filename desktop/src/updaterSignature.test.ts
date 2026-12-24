// scripts/check-updater-signature.mjs (desktop/RELEASE.md "Release day", step 4): a signature passes only as installed
// apps would take it: the key they trust, this very file, an intact trusted comment, this version.
import { afterAll, describe, expect, it } from "vitest";
import { generateKeyPairSync, createHash, sign } from "node:crypto";
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join, resolve } from "node:path";
// @ts-expect-error a plain script, no types
import { fetchable, parsePublicKey, problems, readFeed } from "../scripts/check-updater-signature.mjs";
import { createServer } from "node:http";
import type { AddressInfo } from "node:net";

// Made by `tauri signer sign --app-version 2.3.0` with a throwaway key made for this test (key id 1381B0CC64656F36):
// the private half was never kept. The package is the line below.
const PACKAGE = "EchoLedger updater signature test package\n";
const CLI_PUBLIC_KEY = "dW50cnVzdGVkIGNvbW1lbnQ6IG1pbmlzaWduIHB1YmxpYyBrZXk6IDEzODFCMENDNjQ2NTZGMzYKUldRMmIyVmt6TENCRTBKMTVkOFdMZzBXMmN3dGRjUmp4VWJkcG50YVBXT2tqejVFRUdoRzN6REIK";
const CLI_SIGNATURE = "dW50cnVzdGVkIGNvbW1lbnQ6IHNpZ25hdHVyZSBmcm9tIHRhdXJpIHNlY3JldCBrZXkKUlVRMmIyVmt6TENCRTVPaTZxVlFMWW91TUd6L1VRWXZmWDBRV2Fsdk81N2dpOHZEY21UaXJOMEs5Y0hSWWNITk5lbEp2M0txbjRDRWQ1bGZTNzBCc0lEdm1VZzgweVlEendnPQp0cnVzdGVkIGNvbW1lbnQ6IHRpbWVzdGFtcDoxNzk4MTA5ODgxCWZpbGU6Zml4dHVyZS50eHQJdmVyc2lvbjoyLjMuMAowNnVMN0VWYjRjTmdrMlArYkR1Q3R4M0JjWTBMdFFGaDhKQlRFUE82TGVmZlFYbElTYTFlUTJxNzJ0S3FPNmhnZXBybGRmYXN0SkYvUDVKTitDV1lEQT09Cg==";

const dir = mkdtempSync(join(tmpdir(), "updater-signature-"));
afterAll(() => rmSync(dir, { recursive: true, force: true }));
const file = (name: string, contents: string) => {
  const path = join(dir, name);
  writeFileSync(path, contents);
  return path;
};

/** A minisign key pair and signer as tauri signer makes them (ED: Ed25519 over the file's BLAKE2b-512). */
function keyPair(id: Buffer) {
  const { publicKey, privateKey } = generateKeyPairSync("ed25519");
  const raw = publicKey.export({ format: "der", type: "spki" }).subarray(-32);
  const publicText = `untrusted comment: minisign public key: ${Buffer.from(id).reverse().toString("hex").toUpperCase()}\n${Buffer.concat([Buffer.from("Ed"), id, raw]).toString("base64")}\n`;
  const signFile = (contents: string, trusted: string, { tamper = false } = {}) => {
    const signature = sign(null, createHash("blake2b512").update(contents).digest(), privateKey);
    const global = sign(null, Buffer.concat([signature, Buffer.from(trusted)]), privateKey);
    const said = tamper ? trusted.replace(/version:[^\t]+/, "version:9.9.9") : trusted;
    const text = `untrusted comment: signature from tauri secret key\n${Buffer.concat([Buffer.from("ED"), id, signature]).toString("base64")}\ntrusted comment: ${said}\n${global.toString("base64")}\n`;
    return Buffer.from(text).toString("base64");
  };
  return { publicKey: parsePublicKey(Buffer.from(publicText).toString("base64")), signFile };
}

describe("an updater signature, checked as installed apps check it", () => {
  it("fetches a feed and its packages only over https (http only on this computer)", () => {
    expect(["https://ledger.example.com/downloads/desktop.json", "http://127.0.0.1:8791/downloads/desktop.json", "http://localhost/x"].map(fetchable)).toEqual([true, true, true]);
    expect(["http://ledger.example.com/x", "file:///etc/passwd", "../../x", "", undefined].map(fetchable)).toEqual([false, false, false, false, false]);
    // A feed's platform names never become paths: each package is saved as package-<n>.
    expect(readFileSync(resolve(__dirname, "../scripts/check-updater-signature.mjs"), "utf8")).not.toMatch(/join\(dir, platform\)/);
  });

  it("says why a feed address gives no feed: a wrong path, a page that is no feed, nothing listening", async () => {
    const server = createServer((request, response) => {
      if (request.url === "/downloads/desktop.json") response.writeHead(200, { "content-type": "application/json" }).end('{"version":"2.3.0","platforms":{}}');
      else if (request.url === "/page") response.writeHead(200, { "content-type": "text/html" }).end("<!doctype html><p>EchoLedger</p>");
      else response.writeHead(404).end("<!doctype html>");
    });
    await new Promise<void>((done) => server.listen(0, "127.0.0.1", done));
    const base = `http://127.0.0.1:${(server.address() as AddressInfo).port}`;
    try {
      expect(await readFeed(`${base}/downloads/desktop.json`)).toEqual({ feed: { version: "2.3.0", platforms: {} } });
      expect(await readFeed(`${base}/updates/desktop.json`)).toEqual({ problem: "the feed answers 404" });
      expect(await readFeed(`${base}/page`)).toEqual({ problem: "the answer is no update feed (no JSON with a version)" });
    } finally {
      await new Promise((done) => server.close(done));
    }
    expect((await readFeed(`${base}/downloads/desktop.json`)).problem).toMatch(/^the feed can't be read \(/);
  });

  it("takes the Tauri CLI's own signature with its key, for its version and file", async () => {
    const key = parsePublicKey(CLI_PUBLIC_KEY);
    const path = file("package.txt", PACKAGE);
    expect(await problems({ path, signature: CLI_SIGNATURE, version: "2.3.0", publicKey: key })).toEqual([]);
    expect(await problems({ path, signature: CLI_SIGNATURE, version: "2.3.1", publicKey: key })).toEqual(["made for version 2.3.0, not 2.3.1"]);
    expect(await problems({ path: file("other.txt", `${PACKAGE}!`), signature: CLI_SIGNATURE, version: "2.3.0", publicKey: key })).toEqual(["not a signature of this file"]);
  });

  it("refuses a signature made with another key than the apps trust (the app's own key by default)", async () => {
    const app = JSON.parse(readFileSync(resolve(__dirname, "../src-tauri/tauri.conf.json"), "utf8")).plugins.updater.pubkey;
    const found = await problems({ path: file("p.txt", PACKAGE), signature: CLI_SIGNATURE, version: "2.3.0", publicKey: parsePublicKey(app) });
    expect(found).toEqual(["made with another key (1381B0CC64656F36); the apps trust only FBF4156A0A9B5B35"]);
  });

  it("refuses a changed trusted comment, a signature naming no version, and text that is no signature", async () => {
    const { publicKey, signFile } = keyPair(Buffer.from("0102030405060708", "hex"));
    const path = file("q.txt", "package");
    const good = signFile("package", "timestamp:1\tfile:q.txt\tversion:2.3.0");
    expect(await problems({ path, signature: good, version: "2.3.0", publicKey })).toEqual([]);
    const tampered = signFile("package", "timestamp:1\tfile:q.txt\tversion:2.3.0", { tamper: true });
    expect(await problems({ path, signature: tampered, version: "9.9.9", publicKey })).toEqual(["its trusted comment was changed"]);
    expect(await problems({ path, signature: signFile("package", "timestamp:1\tfile:q.txt"), version: "2.3.0", publicKey })).toEqual(["names no version (the apps need version:2.3.0)"]);
    expect(await problems({ path, signature: "sig-win-150", version: "2.3.0", publicKey })).toEqual([expect.stringMatching(/^not an updater signature/)]);
  });
});
