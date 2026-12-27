// A stand-in for the EchoLedger server, for the long-recording soak test (soak-windows.ps1, the workflow
// desktop-soak.yml). The installed app is signed in against it on 127.0.0.1 (http is allowed only there,
// net/pinning.rs is_local_dev). What the app reads at start is answered from docs/api-samples, the real server's own
// answers (the server's ApiSamplesTest keeps them true). What a recording sends is taken as the real server takes it:
// `POST /api/sessions` (opened, or made with its files) and `POST /api/sessions/{id}/finish` give each declared file an
// upload of 5 MiB chunks; `POST /api/recordings/{id}/chunks` checks each chunk against its Upload-Chunk-Sha256;
// `POST /api/recordings/{id}/complete` puts the chunks together and checks the whole file's size and SHA-256 against
// what the app declared; `GET /api/recordings/{id}` says where the upload stands.
//
// The file is put together in --files (the job's own folder, never kept as an artifact) for the soak script to check,
// and --summary gets one JSON line per completed upload. Every request needs the device token the job made (SOAK_TOKEN,
// never logged or written anywhere) as its bearer. Each request is logged as one JSON line (method, path, the query's
// names, status; never a header, a body or a query value); a path with no answer here is answered 404, as an older
// server answers what it doesn't have.
// While the file named by --away exists the server is gone, as without internet: every connection is dropped unanswered
// (the update trial, update-trial.mjs). Each request's line also has the app version it came with (X-App-Version).
//   SOAK_TOKEN=… node desktop/scripts/soak-stand-in.mjs --log requests.jsonl --ready ready.json --files dir --summary uploads.jsonl
// --captions <file>: the app gets live captions too, made up here (madad-window/captions.mjs); what became of each sentence
// is noted in that file. Only the tests of the call window ask for it. Plain Node, no packages.
import { createHash, randomBytes } from "node:crypto";
import { createServer } from "node:http";
import { appendFileSync, createWriteStream, existsSync, mkdirSync, readFileSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));

/** `--name value` pairs. */
const options = {};
for (let i = 2; i < process.argv.length; i += 2) options[process.argv[i].replace(/^--/, "")] = process.argv[i + 1];

const samples = options.samples ?? resolve(here, "..", "..", "docs", "api-samples");
const log = options.log ?? join(process.cwd(), "requests.jsonl");
const ready = options.ready ?? null;
const files = options.files ?? join(process.cwd(), "uploads");
const summary = options.summary ?? join(process.cwd(), "uploads.jsonl");
const away = options.away ?? null;
const token = process.env.SOAK_TOKEN ?? "";
mkdirSync(files, { recursive: true });
const captions = options.captions ? (await import("./madad-window/captions.mjs")).captions(options.captions) : null;

/** Nothing is ever written to the console (the job starts it without one): what goes wrong goes to the log. */
const note = (entry) => appendFileSync(log, `${JSON.stringify({ at: new Date().toISOString(), ...entry })}\n`);
process.on("uncaughtException", (error) => {
  note({ error: String(error?.stack ?? error) });
  process.exit(1);
});
if (token.length < 32) {
  note({ error: "SOAK_TOKEN is missing or too short" });
  process.exit(2);
}

const cache = new Map();
/** A sample, read once. */
const sample = (name) => {
  if (!cache.has(name)) cache.set(name, JSON.parse(readFileSync(join(samples, `${name}.json`), "utf8")));
  return structuredClone(cache.get(name));
};

/** The device the job signs in as (settings.json deviceId). */
const DEVICE_ID = "01soakwindowsrunner00000";
const CHUNK = sample("config").upload?.chunk_size_bytes ?? 5_242_880;

/** A new id in the server's shape (26 lower-case base32 characters). */
const newId = () => [...randomBytes(26)].map((b) => "0123456789abcdefghjkmnpqrstvwxyz"[b % 32]).join("");

/** `GET /api/config`: the sample, this device, now, no pins, no update, no notice. */
function config() {
  return {
    ...sample("config"),
    device: { id: DEVICE_ID, name: "Windows runner", platform: "windows", source_device: "desktop" },
    server_time: new Date().toISOString(),
    pins: [],
    app_update: null,
    announcement: null,
    maintenance: null,
  };
}

/** Sessions and uploads made during the run, by id. */
const sessions = new Map();
const uploads = new Map();

/** The upload state of a recording, as the server answers it. */
const uploadState = (upload) => ({
  chunk_size_bytes: CHUNK,
  total_chunks: upload.total,
  received_chunks: [...upload.received.keys()].sort((a, b) => a - b),
  status: upload.status,
  error: upload.error,
});

/** A session's answer: the sample's shape with this session's own values, and an upload for each declared file. */
function sessionAnswer(session) {
  const base = sample("session_create");
  const recordings = session.recordings.map((id) => {
    const upload = uploads.get(id);
    return { id, role: upload.role, upload: uploadState(upload) };
  });
  return {
    ...base,
    session: {
      ...base.session,
      id: session.id,
      client_ref: session.client_ref,
      source_device: "desktop",
      source_app: session.source_app ?? base.session.source_app,
      title: session.title ?? base.session.title,
      started_at: session.started_at ?? base.session.started_at,
      ended_at: session.ended_at ?? null,
      duration_ms: session.duration_ms ?? null,
      status: session.recordings.length ? "uploading" : "recording",
      device: { id: DEVICE_ID, name: "Windows runner" },
    },
    recordings,
    required_artifacts: recordings.length ? recordings.map((r) => r.role) : [],
  };
}

/** Each declared file gets an upload (the session's earlier ones stay). */
function declare(session, artifacts) {
  for (const artifact of artifacts ?? []) {
    if (session.recordings.some((id) => uploads.get(id).role === artifact.role)) continue;
    const id = newId();
    const total = Math.max(1, Math.ceil(Number(artifact.size_bytes) / CHUNK));
    uploads.set(id, {
      id, session: session.id, role: artifact.role, mime: artifact.mime, declared: artifact,
      total, received: new Map(), status: "pending", error: null,
    });
    session.recordings.push(id);
  }
}

/** The chunks put together, and checked against what the app declared. */
async function assemble(upload) {
  const extension = /ogg|opus/.test(upload.mime) ? "ogg" : /flac/.test(upload.mime) ? "flac" : "bin";
  const path = join(files, `${upload.id}.${extension}`);
  const out = createWriteStream(path);
  const hash = createHash("sha256");
  let size = 0;
  for (let index = 0; index < upload.total; index += 1) {
    const part = readFileSync(upload.received.get(index).path);
    hash.update(part);
    size += part.length;
    if (!out.write(part)) await new Promise((done) => out.once("drain", done));
  }
  await new Promise((done) => out.end(done));
  const sha256 = hash.digest("hex");
  const declared = upload.declared;
  const ok = size === Number(declared.size_bytes) && sha256 === String(declared.sha256).toLowerCase();
  appendFileSync(summary, `${JSON.stringify({
    at: new Date().toISOString(), recording: upload.id, session: upload.session, client_ref: sessions.get(upload.session)?.client_ref ?? null, role: upload.role, mime: upload.mime,
    chunks: upload.total, size, sha256, declared_size: Number(declared.size_bytes), declared_sha256: declared.sha256,
    declared_duration_ms: declared.duration_ms ?? null, channels: declared.channels ?? null, file: path, ok,
  })}\n`);
  return ok;
}

/** The answer to a request: its status and body. */
async function answer(method, path, query, headers, body) {
  if (path !== "auth/options" && headers.authorization !== `Bearer ${token}`) return [401, { message: "Unauthenticated." }];
  const captioned = captions?.answer(method, path, body, headers.host);
  if (captioned) return captioned;
  let m;
  if (method === "GET") {
    if (path === "config") return [200, config()];
    if ((m = path.match(/^recordings\/([^/]+)$/))) {
      const upload = uploads.get(m[1]);
      return upload ? [200, { id: upload.id, role: upload.role, upload: uploadState(upload) }] : [404, { message: "Not found." }];
    }
    const named = {
      "auth/options": "auth_options", account: "account", "account/security": "account_security", storage: "storage",
      "settings/retention": "settings_retention", security: "security", "me/entitlements": "entitlements",
      "upgrade-requests/latest": "upgrade_request_latest", "library/views": "library_views", search: "search",
      clients: "clients", activity: "activity", "activity/groups": "activity_groups", badge: "badge", lists: "lists",
      shares: "shares_by_client", sent: "sent", "request-links": "request_links", "shared-with-me": "shared_with_me", bin: "bin",
    }[path];
    if (named) return [200, sample(named)];
    if (path === "library") return [200, sample(query.has("folder") ? "library_folder" : "library")];
    if ((m = path.match(/^sessions\/([^/]+)$/)) && sessions.has(m[1])) return [200, sessionAnswer(sessions.get(m[1])).session];
    return [404, { message: "Not found." }];
  }
  if (method !== "POST") return [404, { message: "Not found." }];
  if (path === "activity/read") return [200, sample("activity_read")];
  if (path === "sessions") {
    const request = JSON.parse(body.toString("utf8") || "{}");
    const known = [...sessions.values()].find((s) => s.client_ref === request.client_ref);
    const session = known ?? { id: newId(), client_ref: request.client_ref, recordings: [] };
    Object.assign(session, {
      source_app: request.source_app, title: request.title ?? null, started_at: request.started_at,
      ended_at: request.ended_at ?? null, duration_ms: request.duration_ms ?? null,
    });
    sessions.set(session.id, session);
    declare(session, request.artifacts);
    return [known ? 200 : 201, sessionAnswer(session)];
  }
  if ((m = path.match(/^sessions\/([^/]+)\/finish$/))) {
    const session = sessions.get(m[1]);
    if (!session) return [404, { message: "Not found." }];
    const request = JSON.parse(body.toString("utf8") || "{}");
    Object.assign(session, { ended_at: request.ended_at, duration_ms: request.duration_ms, title: request.title ?? session.title });
    declare(session, request.artifacts);
    return [200, sessionAnswer(session)];
  }
  if ((m = path.match(/^recordings\/([^/]+)\/chunks$/))) {
    const upload = uploads.get(m[1]);
    if (!upload) return [404, { message: "Not found." }];
    const index = Number(headers["upload-chunk-index"]);
    const sha = createHash("sha256").update(body).digest("hex");
    if (!Number.isInteger(index) || index < 0 || index >= upload.total) return [422, { message: "The chunk index is out of range." }];
    if (sha !== String(headers["upload-chunk-sha256"] ?? "").toLowerCase()) return [422, { message: "The chunk does not match its checksum." }];
    if (index < upload.total - 1 && body.length !== CHUNK) return [422, { message: "A chunk other than the last is not the chunk size." }];
    const part = join(files, `${upload.id}.part${index}`);
    writeFileSync(part, body);
    upload.received.set(index, { path: part, size: body.length });
    upload.status = "uploading";
    return [200, { received_chunks: uploadState(upload).received_chunks, total_chunks: upload.total, status: upload.status }];
  }
  if ((m = path.match(/^recordings\/([^/]+)\/complete$/))) {
    const upload = uploads.get(m[1]);
    if (!upload) return [404, { message: "Not found." }];
    if (upload.received.size !== upload.total) return [409, { message: "Chunks are missing.", missing: upload.total - upload.received.size }];
    if (upload.status !== "ready") {
      const ok = await assemble(upload);
      upload.status = ok ? "ready" : "failed";
      upload.error = ok ? null : "The file does not match its declared size or checksum.";
    }
    return upload.status === "ready" ? [202, { status: "ready" }] : [422, { message: upload.error }];
  }
  return [404, { message: "Not found." }];
}

const server = createServer((request, response) => {
  if (away && existsSync(away)) {
    request.socket.destroy();
    return;
  }
  const url = new URL(request.url ?? "/", "http://127.0.0.1");
  const parts = [];
  request.on("data", (part) => parts.push(part));
  request.on("end", async () => {
    let status;
    let body;
    let error;
    try {
      if (!url.pathname.startsWith("/api/")) [status, body] = [404, { message: "Not found." }];
      else [status, body] = await answer(request.method ?? "GET", url.pathname.slice(5).replace(/\/+$/, ""), url.searchParams, request.headers, Buffer.concat(parts));
    } catch (e) {
      [status, body, error] = [500, { message: "Server error." }, String(e?.message ?? e)];
    }
    const text = JSON.stringify(body);
    response.writeHead(status, { "Content-Type": "application/json", "Content-Length": Buffer.byteLength(text) });
    response.end(text);
    note({ method: request.method, path: url.pathname, query: [...new Set(url.searchParams.keys())], status, app: request.headers["x-app-version"] ?? null, ...(error ? { error } : {}) });
  });
});

// A stream carries its own made-up key and no device token, as the real service's.
if (captions) server.on("upgrade", captions.upgrade);

server.listen(Number(options.port ?? 0), "127.0.0.1", () => {
  const { port } = server.address();
  note({ listening: port });
  if (ready) writeFileSync(ready, JSON.stringify({ port }));
});
