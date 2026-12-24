// A stand-in for the EchoLedger server, for the Windows title row pictures (wintitle-shots.ps1, the workflow
// desktop-wintitle-shots.yml). The installed app is signed in against it on 127.0.0.1 (http is allowed only there,
// net/pinning.rs is_local_dev) and asks it what it asks the real server at start. It answers from docs/api-samples,
// the real server's own answers (the server's ApiSamplesTest keeps them true and the desktop's api_samples.rs reads
// them with its models), so nothing here is invented. `GET /api/config` is the sample with the launch's look (the v2
// screens' FLAGS and LAUNCH_FLAGS from src/v2/gallery/cases.mjs) and the new title row (`v21_win_titlebar`) on.
//
// Every request needs the device token the job made (SHOTS_TOKEN, never logged or written anywhere) as its bearer, as
// the real server does. Each request is logged as one JSON line (method, path, the query's names, status, the sample
// used; never a header or a query value), and a path with no sample is answered 404, as an older server answers what
// it doesn't have, and listed in the job's summary.
//
// A slow server, for the title bar's switch while the window is already open: `POST /__shots/config-delay?ms=15000`
// (with the same bearer) holds back every `GET /api/config` answer until that long from now (the app asks more than
// once at start), so the window is open with the cached look before the flags arrive.
//   SHOTS_TOKEN=… node desktop/scripts/wintitle-stand-in.mjs --log requests.jsonl --ready ready.json [--port 0]
// Plain Node, no packages.
import { createServer } from "node:http";
import { appendFileSync, readFileSync, writeFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const here = dirname(fileURLToPath(import.meta.url));

/** `--name value` pairs. */
const options = {};
for (let i = 2; i < process.argv.length; i += 2) options[process.argv[i].replace(/^--/, "")] = process.argv[i + 1];

const samples = options.samples ?? resolve(here, "..", "..", "docs", "api-samples");
const log = options.log ?? join(process.cwd(), "requests.jsonl");
const ready = options.ready ?? null;
const token = process.env.SHOTS_TOKEN ?? "";

/** Nothing is ever written to the console (the job starts it without one): what goes wrong goes to the log. */
const note = (entry) => appendFileSync(log, `${JSON.stringify({ at: new Date().toISOString(), ...entry })}\n`);
process.on("uncaughtException", (error) => {
  note({ error: String(error?.stack ?? error) });
  process.exit(1);
});
if (token.length < 32) {
  note({ error: "SHOTS_TOKEN is missing or too short" });
  process.exit(2);
}

/** The flags on in the pictures: the launch's look and the new title row. */
const ON = [...FLAGS.split(","), ...LAUNCH_FLAGS.split(","), "v21_win_titlebar"];
/** The server's own switches that are on unless it turns them off (ui_flags.rs on_unless_off): kept as the sample has them. */
const KEPT = ["aud_win10_follow"];

const cache = new Map();
/** A sample, read once. */
const sample = (name) => {
  if (!cache.has(name)) cache.set(name, JSON.parse(readFileSync(join(samples, `${name}.json`), "utf8")));
  return structuredClone(cache.get(name));
};

/** `GET /api/config`: the sample, this device, now, and the flags of the pictures. */
function config(base = sample("config")) {
  const on = new Set(ON);
  const flags = {};
  for (const [name, value] of Object.entries(base.ui_flags ?? {})) flags[name] = KEPT.includes(name) ? value : on.has(name);
  for (const name of ON) flags[name] = true;
  return {
    ...base,
    device: { id: DEVICE_ID, name: "Windows runner", platform: "windows", source_device: "desktop" },
    server_time: new Date().toISOString(),
    pins: [],
    app_update: null,
    announcement: null,
    maintenance: null,
    ui_flags: flags,
    ui_classic: false,
    // A 2.0.0-g server's answer for someone on the new design (flags.ts takes the flags as they are then).
    ui_design: { choice: "v2", current: "v2", can_try: false, can_switch_back: true },
  };
}

/** The device the job signs in as (settings.json deviceId). */
const DEVICE_ID = "01shotswindowsrunner0000";

const ID = "[^/]+";
/** Which sample answers which request (web/tests/Feature/Api/ApiSamplesTest.php records each from that route). */
const ROUTES = {
  GET: [
    ["config", () => config()],
    ["auth/options", "auth_options"],
    ["account", "account"],
    ["account/security", "account_security"],
    ["storage", "storage"],
    ["settings/retention", "settings_retention"],
    ["security", "security"],
    ["me/entitlements", "entitlements"],
    ["upgrade-requests/latest", "upgrade_request_latest"],
    ["library", (query) => sample(query.has("folder") ? "library_folder" : "library")],
    ["library/views", "library_views"],
    ["search", "search"],
    ["clients", "clients"],
    [`clients/${ID}/rules`, "client_rules"],
    [`clients/${ID}/workspace`, "client_workspace"],
    [`clients/${ID}/bundle`, "client_bundle"],
    ["activity", "activity"],
    ["activity/groups", "activity_groups"],
    ["badge", "badge"],
    ["lists", "lists"],
    [`sessions/${ID}`, "session"],
    [`sessions/${ID}/screens`, "session_screens"],
    [`sessions/${ID}/notes`, "session_notes"],
    [`sessions/${ID}/shares`, "shares_list"],
    [`transcripts/${ID}`, "transcript"],
    [`transcripts/${ID}/views`, "transcript_views"],
    [`recordings/${ID}`, "recording_status"],
    ["shares", "shares_by_client"],
    ["sent", "sent"],
    ["request-links", "request_links"],
    ["shared-with-me", "shared_with_me"],
    ["bin", "bin"],
  ],
  POST: [["activity/read", "activity_read"]],
};
const compiled = Object.fromEntries(
  Object.entries(ROUTES).map(([method, routes]) => [method, routes.map(([path, answer]) => [new RegExp(`^${path}$`), answer])]),
);

/** Until when (epoch ms) `GET /api/config` answers are held back, set by `POST /__shots/config-delay`; 0: not at all. */
let configHeldUntil = 0;

/** The answer to a request (pure but for the samples and the delay): its status, body, the sample used and its wait. */
function answer(method, url, authorization) {
  if (url.pathname === "/__shots/config-delay" && method === "POST") {
    if (authorization !== `Bearer ${token}`) return { status: 401, body: { message: "Unauthenticated." }, sample: null };
    const ms = Math.max(0, Math.min(60_000, Number(url.searchParams.get("ms")) || 0));
    configHeldUntil = ms > 0 ? Date.now() + ms : 0;
    return { status: 200, body: { config_delay_ms: ms }, sample: null };
  }
  if (!url.pathname.startsWith("/api/")) return { status: 404, body: { message: "Not found." }, sample: null };
  const path = url.pathname.slice("/api/".length).replace(/\/+$/, "");
  if (path !== "auth/options" && authorization !== `Bearer ${token}`) return { status: 401, body: { message: "Unauthenticated." }, sample: null };
  const route = (compiled[method] ?? []).find(([pattern]) => pattern.test(path));
  if (!route) return { status: 404, body: { message: "Not found." }, sample: null };
  const [, how] = route;
  const body = typeof how === "string" ? sample(how) : how(url.searchParams);
  const wait = path === "config" ? Math.max(0, configHeldUntil - Date.now()) : 0;
  return { status: 200, body, sample: typeof how === "string" ? how : path, wait };
}

const server = createServer((request, response) => {
  const url = new URL(request.url ?? "/", "http://127.0.0.1");
  // The body (if any) is read and dropped: nothing is kept of what the app sends.
  request.resume();
  request.on("end", () => {
    let result;
    try {
      result = answer(request.method ?? "GET", url, request.headers.authorization);
    } catch (error) {
      result = { status: 500, body: { message: "Server error." }, sample: null, error: String(error?.message ?? error) };
    }
    const text = JSON.stringify(result.body);
    setTimeout(() => {
      response.writeHead(result.status, { "Content-Type": "application/json", "Content-Length": Buffer.byteLength(text) });
      response.end(text);
      note({
        method: request.method,
        path: url.pathname,
        query: [...new Set(url.searchParams.keys())],
        status: result.status,
        sample: result.sample,
        ...(result.wait ? { waited_ms: result.wait } : {}),
        ...(result.error ? { error: result.error } : {}),
      });
    }, result.wait ?? 0);
  });
});

server.listen(Number(options.port ?? 0), "127.0.0.1", () => {
  const { port } = server.address();
  note({ listening: port });
  if (ready) writeFileSync(ready, JSON.stringify({ port }));
});
