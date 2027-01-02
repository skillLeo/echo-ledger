// A fixture mode for screenshots: the real views in a plain browser, with Tauri's own IPC mock answering every command
// from sample data (data.ts). `?screen=library|library-empty|library-backup|library-update|projects|project|shared|share|move|
// request-files|record|record-bluetooth|record-viewer|activity|settings|settings-account|sign-in|controls|controls-bluetooth
// &theme=light|dark` (v1.5: "-bluetooth" records from AirPods, "library-backup" opens the backup-engine call; projects,
// shared, share, move and request-files open on the Projects page or the Library, where scripts/screenshots.mjs clicks its
// way to the dialog; "sign-in" is a computer not signed in, "-viewer" a viewer's, "library-update" an update ready. Phase 1B:
// "-mac" is a Mac, "-windows10" a Windows without per-app capture, "onboarding-mac" the guided permissions,
// "record-permission-mac" a permission off, "library-lost-mac" a permission macOS forgot, "settings-mac-check" the check's
// results, "controls-permission", "controls-nothing" and "controls-device" what the pill says, "controls-dictation-refused"
// the dictation capsule with the microphone off, "controls-dictation-listening" one just started, "controls-dictation-running"
// one with words heard, each with its ×).
import React from "react";
import { LABEL_COLOURS } from "../../src/v2/components/Label";
import ReactDOM from "react-dom/client";
import { clearMocks, mockIPC, mockWindows } from "@tauri-apps/api/mocks";
import "../../src/styles.css";
import "../../src/views/controls.css";
import { makeAfterCallState, makeChipItem, makeMicUser, makePlan, makeRecording, makeRecordingState, makeCallDone, makeCallGroup, makeSettings, makeStatus, makeUpgradeRequest, sampleEntitlements } from "../../src/test/fixtures";
import { HELP_GUIDE, HELP_GUIDES, WHATS_NEW, SCREENS_R1, screenPictureFor, ACCOUNT, PLAIN_ACCOUNT, PLAIN_SECURITY, ACTIVITY, ACTIVITY_GROUPED, CALL_RULES, ACTIVITY_PEOPLE, MAIL_PROBLEM, PERSON_PHOTO, ACTIVITY_GROUPS, UPLOADS_FAILED, ANSWER, CLIENTS, ITEMS, LIBRARY_VIEWS, NOTES_R5, PENDING, REQUESTS, RULES, SHARED, SHARES, SKIPPED, SUBMISSIONS, CUT_SUBMISSION, LONG_SUBMISSION, tableSubmission, TRANSCRIPTS, VIEWS, WORKSPACE } from "./data";
import { inFolderHere } from "../../src/lib/folders";
import type { AfterCallState, LibraryItem, SmartFolder, UploadItem } from "../../src/lib/ipc";
import conf from "../../src-tauri/tauri.conf.json";
import { applyTitlebar, applyWinTitlebar, titlebarMode, watchTitlebar } from "../../src/lib/titlebar";
import { assistantName } from "../../src/lib/assistantName";
import { applyChange, type SidebarChange, type SidebarLayout } from "../../src/lib/sidebar";
import { preloadArabicScriptFonts } from "../../src/lib/fonts";
import urCatalogue from "../../src/i18n/ur.json";
import { peopleCommands } from "./peopleServer";

const params = new URLSearchParams(location.search);
// The person's own sidebar (contract 2.0.0-cg; with sidebar_custom in uiflags): "&sidebar=default" as it comes;
// "custom" Ask moved up, Activity and Help hidden (in More); "icons" icons only (names off); "new" the Assistant new.
const SIDEBAR_ORDER = ["record", "library", "projects", "live", "coach", "ask", "activity", "help", "settings", "account"];
let sidebar: SidebarLayout | null = params.get("sidebar") ? {
  order: params.get("sidebar") === "custom" ? ["record", "ask", "library", "projects", "coach", "live", "activity", "help", "settings", "account"] : SIDEBAR_ORDER,
  hidden: params.get("sidebar") === "custom" ? ["activity", "help"] : [], names: params.get("sidebar") !== "icons",
  seen: params.get("sidebar") === "new" ? SIDEBAR_ORDER.filter((id) => id !== "coach") : SIDEBAR_ORDER, new: params.get("sidebar") === "new" ? ["coach"] : [],
  phone_tabs: ["library", "projects", "live", "ask"], is_default: params.get("sidebar") === "default" || params.get("sidebar") === "new", version: 3, updated_at: null,
  default: { order: SIDEBAR_ORDER, hidden: [], names: true, phone_tabs: ["library", "projects", "live", "ask"] },
} : null;
const screen = params.get("screen") ?? "library";
const newServer = params.get("server") === "new";
const grouped = params.get("grouped") === "1";
const theme = params.get("theme") === "dark" ? "dark" : "light";
localStorage.setItem("echoledger-theme", theme);
document.documentElement.dataset.theme = theme;
document.documentElement.style.colorScheme = theme;
// "&lang=ur": the window right to left, as for an Urdu reader. The desktop's own words are English (it has no Urdu
// interface yet); recordings, transcripts and names keep their own script and direction.
if (params.get("lang") === "ur") {
  document.documentElement.lang = "ur";
  document.documentElement.dir = "rtl";
}
const controls = screen.startsWith("controls");
/** Whether the address's uiflags have `flag`: for what the core answers by a flag the pages don't read themselves. */
const flagOn = (flag: string) => (params.get("uiflags") ?? "").split(",").includes(flag);
// "recording-window": a recording in a window of its own (the row menu's Open in new window), r5's, as the core builds it:
// the system's title bar above the page, so no strip of ours and no lights.
const recordingWindow = screen === "recording-window";
document.documentElement.dataset.window = controls ? "controls" : recordingWindow ? "recording" : "main";
// "&platform=macos" (or "windows"): the main window as on that computer, as main.tsx sets it from window_appearance.
// "&lights=1" draws macOS's close, minimize and zoom where the app puts them (tauri.conf.json trafficLightPosition), so
// a picture shows whether anything sits under them; "&fullscreen=1" is the window in full screen (no lights).
// "&inactive=1": the window not in front (macOS greys its buttons; the page looks the same).
const platform = params.get("platform");
if (platform === "macos" || platform === "windows") document.documentElement.dataset.platform = platform;
const fullscreen = params.get("fullscreen") === "1";
// "&start=<ms>": the app starting on a Mac. The core's start script (src/lib/titlebarStart.js, which
// scripts/navLevels.mjs adds before the page as the core does) has set the strip, and the window answers whether it is
// full screen only after that many milliseconds, as main.tsx asks it. Otherwise the answer is the one main.tsx keeps.
const start = params.get("start");
if (start !== null && platform === "macos") watchTitlebar("macos", () => new Promise((done) => window.setTimeout(() => done(fullscreen), Number(start))));
else if (!recordingWindow) applyTitlebar(titlebarMode(platform, fullscreen));
if (platform === "macos" && params.get("lights") === "1" && !fullscreen && !recordingWindow) drawTrafficLights(params.get("inactive") === "1");
// "&wintitle=1" (with platform=windows): the main window with its own title row (v21_win_titlebar), as the core builds it
// without Windows' title bar (wintitle.rs) and its start script marks the page.
if (platform === "windows" && params.get("wintitle") === "1") applyWinTitlebar(true);

/**
 * macOS's three window buttons over the page, at the left whatever the page's direction. tao moves the close button's
 * frame (14 x 16) to x and makes the title bar 16 + y tall, the buttons 6 above its bottom edge: each 12 px light is
 * centred 7 px into its frame, the next one 20 px on.
 */
function drawTrafficLights(inactive: boolean) {
  const { x, y } = conf.app.windows[0].trafficLightPosition;
  // "&zoom=<percent>" (UX-07): the page zoomed as the web view does it (scripts/zoom.mjs draws it that much bigger); the
  // system's buttons keep their size and place, so they are drawn that much smaller in the page's pixels.
  const z = Number(params.get("zoom") ?? 100) / 100;
  document.documentElement.style.setProperty("--el-zoom", String(z));
  const strip = document.createElement("div");
  strip.dataset.trafficLights = "";
  strip.setAttribute("aria-hidden", "true");
  strip.style.cssText = `position: fixed; left: ${(x + 1) / z}px; top: ${(y - 4) / z}px; width: ${54 / z}px; height: ${12 / z}px; z-index: 2147483647; pointer-events: none; display: flex; gap: ${8 / z}px; direction: ltr;`;
  for (const colour of inactive ? ["#cfcfcf", "#cfcfcf", "#cfcfcf"] : ["#ff5f57", "#febc2e", "#28c840"]) {
    const light = document.createElement("span");
    light.style.cssText = `width: ${12 / z}px; height: ${12 / z}px; border-radius: 50%; background: ${colour}; box-shadow: inset 0 0 0 0.5px rgba(0, 0, 0, 0.2);`;
    strip.append(light);
  }
  document.body.append(strip);
}

/** One second of silence, so the player has something to load. */
function silentWav(): string {
  const rate = 8000;
  const data = new Uint8Array(rate).fill(128);
  const header = new DataView(new ArrayBuffer(44));
  const text = (at: number, s: string) => [...s].forEach((c, i) => header.setUint8(at + i, c.charCodeAt(0)));
  text(0, "RIFF"); header.setUint32(4, 36 + data.length, true); text(8, "WAVE"); text(12, "fmt ");
  header.setUint32(16, 16, true); header.setUint16(20, 1, true); header.setUint16(22, 1, true); header.setUint32(24, rate, true);
  header.setUint32(28, rate, true); header.setUint16(32, 1, true); header.setUint16(34, 8, true); text(36, "data"); header.setUint32(40, data.length, true);
  return URL.createObjectURL(new Blob([header.buffer, data], { type: "audio/wav" }));
}
const audioUrl = silentWav();

const empty = screen === "library-empty";
const UPLOADS: UploadItem[] = [
  { id: "u-imp", sourceApp: "imported", title: "Supplier interview.m4a", startedAt: new Date(Date.now() - 600_000).toISOString(), durationMs: 1_260_000, state: "uploading", lastError: null, attempts: 0, imported: true, progress: 45, heldFor: null },
  { id: "u-fail", sourceApp: "zoom", title: "Weekly sync", startedAt: new Date(Date.now() - 7_200_000).toISOString(), durationMs: 2_400_000, state: "failed", lastError: "The server could not verify this upload.", attempts: 3, imported: false, progress: null, heldFor: null },
  { id: "u-held1", sourceApp: "whatsapp", title: null, startedAt: new Date(Date.now() - 86_400_000).toISOString(), durationMs: 300_000, state: "queued", lastError: null, attempts: 0, imported: false, progress: null, heldFor: "sara@example.test" },
  { id: "u-held2", sourceApp: "phone_call", title: null, startedAt: new Date(Date.now() - 90_000_000).toISOString(), durationMs: 120_000, state: "queued", lastError: null, attempts: 0, imported: false, progress: null, heldFor: "sara@example.test" },
  { id: "u-check", sourceApp: "google_meet", title: "Budget review", startedAt: new Date(Date.now() - 1_800_000).toISOString(), durationMs: 900_000, state: "verifying", lastError: null, attempts: 1, imported: false, progress: null, heldFor: null },
];
const bluetooth = screen.endsWith("-bluetooth");
// "&computer=macos": a Mac, for a screen whose name doesn't say "-mac" (the window's look is "&platform=macos"): what the
// app is told of the computer says so too, so the keys it takes from it are a Mac's (the search's ⌘K, Record's menu).
const mac = screen.includes("-mac") || params.get("computer") === "macos";
const windows10 = screen.endsWith("-windows10");
const onboarding = screen === "onboarding-mac" || screen === "onboarding-windows";
// "&firstday=1": a computer on its first day (PR-H06): the microphone not asked yet and no Ready check passed.
const freshDay = params.get("firstday") === "1";
const NO_SYSTEM_AUDIO = { kind: "system_audio" as const, sentence: "System audio is off for EchoLedger: a recording will have your voice, not the other side of the call." };
const NOTHING_TO_RECORD = "The microphone and system audio are both off for EchoLedger, so there is nothing to record. Allow them in System Settings.";
// v1.5: projects, the Library's smart folders, sharing and moving open from the Library or the Projects page.
const LIBRARY_SCREENS = ["shared", "share", "move"];
const tab = screen.startsWith("library") || LIBRARY_SCREENS.includes(screen) ? "library"
  : screen.startsWith("client") || screen.startsWith("project") || screen === "request-files" ? "projects"
    : screen.startsWith("record") ? "record" : screen.startsWith("settings") ? "settings" : onboarding ? "library" : screen;
// v1.5: the plan with limits next to the usage; a viewer on "-viewer".
const plan = makePlan({
  name: "Team", workspace: "Acme team", role: screen.endsWith("-viewer") ? "viewer" : "owner",
  monthlyMinutes: 3000, usedMinutes: 812.5, storageBytes: 10 * 1024 ** 3, usedStorageBytes: 2.4 * 1024 ** 3, retentionDays: 90, seats: 5,
});
const opened = screen === "library-backup" ? "r2" : "r5";
/** "&labels=defaults": the suggested labels with their icons (contract 2.0.0-ce), the person's Kick-off and Invoice, and Suppliers in a custom colour. */
// `&projectlooks=1` (contract 2.0.0-cd): projects come with their colour and icon, as a 2.0.0-cd server sends them, so a
// project's Settings offers the colour, the line and the icon.
const PROJECT_LOOKS: Record<string, { color_token: string; icon: string | null }> = {
  "c-acme": { color_token: "teal", icon: "briefcase" }, "c-north": { color_token: "blue", icon: "truck" },
  "c-aria": { color_token: "pink", icon: "palette" }, "c-zed": { color_token: "amber", icon: null },
};
const looked = <T extends { id: string }>(c: T): T => (params.get("projectlooks") === "1" ? { ...c, ...(PROJECT_LOOKS[c.id] ?? { color_token: "green", icon: null }) } : c);
const URDU_DEFAULT_NAMES: Record<string, string> = { urgent: "فوری", pending: "زیر التوا", "in progress": "جاری", "follow up": "فالو اپ", done: "مکمل" };
const SUGGESTED_LABELS = [
  { key: "urgent", name: "Urgent", color: "#e15f56", icon: "flame", position: 0, count: 0 },
  { key: "pending", name: "Pending", color: "#b3820f", icon: "clock-hour-4", position: 1, count: 0 },
  { key: "in progress", name: "In progress", color: "#458cde", icon: "progress", position: 2, count: 0 },
  { key: "follow up", name: "Follow up", color: "#9159d6", icon: "arrow-back-up", position: 3, count: 0 },
  { key: "done", name: "Done", color: "#2d9a63", icon: "circle-check", position: 4, count: 0 },
  { key: "kick-off", name: "Kick-off", color: LABEL_COLOURS.teal, icon: "users", position: 5, count: 1 },
  { key: "invoice", name: "Invoice", color: LABEL_COLOURS.amber, icon: "file-invoice", position: 6, count: 1 },
  { key: "suppliers", name: "Suppliers", color: "#8a5a2b", icon: null, position: 7, count: 0 },
].map((l) => {
  // An Urdu account's defaults are added in Urdu (LB3, the server's LabelLists::DEFAULTS); a key is the name in lower case.
  const ur = params.get("applang") === "ur" ? URDU_DEFAULT_NAMES[l.key] : undefined;
  return ur ? { ...l, key: ur, name: ur } : l;
});
// `&untitled=1`: the opened recording has no title (D-031: it is called Recording everywhere).
const UNTITLED = params.get("untitled") === "1" ? ITEMS.map((i) => (i.id === opened ? { ...i, title: null, title_auto: false } : i)) : ITEMS;
// `&callrules=1`: the first call's caller is known (its window named him), for "Always for <name>" (contract 2.0.0-w).
const CALLED = params.get("callrules") === "1" ? UNTITLED.map((i) => (i.id === "r1" ? { ...i, caller: { name: "Bilal Usmani", number: null, source: "window_title" } } : i)) : UNTITLED;
// `&speakers=odd`: the kick-off's transcript with a speaker who has no name (its second and third lines: the person icon
// in the avatar), a name that starts with punctuation, "[Ops] Farah" (its first letter, O, never a "["), and a third
// speaker with the same initial, "Olivia (Acme)" (the seventh line: another colour, from her whole name);
// `&speakers=odd-ur`: the same with Urdu names, "فرح احمد", "«سارہ» (ایکمی)" and "سلمان (ایکمی)".
const speakersParam = params.get("speakers");
const oddSpeakers = speakersParam === "odd" || speakersParam === "odd-ur";
const SPEAKER_NAMES = !oddSpeakers ? { Me: "You", Client: "Sara (Acme)" }
  : speakersParam === "odd-ur" ? { Me: "فرح احمد", Client: "«سارہ» (ایکمی)", "Client 2": "سلمان (ایکمی)" }
    : { Me: "You", Client: "[Ops] Farah", "Client 2": "Olivia (Acme)" };
// `&inperson=1` (REC-02): Record now's recording in the room is in the list (Source other: the Recordings tab), and one
// records once `window.startInPerson()` is called ("Recording · in person · 1:40"): after the window has its design, which
// a recording at the start would hold back (useUiFlags).
const inPersonNow = params.get("inperson") === "1";
let inPersonRecording = false;
const LISTED = inPersonNow ? [{ ...CALLED[0], id: "r12", title: "Standup in the office", source_app: "other", source_app_label: "Other", client: null,
  source_device: "desktop", source_device_label: "Desktop", duration_ms: 1_260_000, pinned: false, screen_count: 0 }, ...CALLED] : CALLED;
// v1.6: "-free" is an account on the Free plan (badges, Plan & usage, the own Groq key); "sign-in…" a computer signed out.
// v1.7: or `&plan=free|pro|business` (`ultra`, the older word for the top plan, still works), with `&request=<stage>`
// (an upgrade request at that stage), `&near=1` (Pro near its minutes), `&round=1` (two receipts added and not sent yet)
// and `&deleting=1` (the account is being deleted).
const planParam = params.get("plan");

// v1.8.1 Screen-share privacy: "settings-share" (Windows 11), "settings-share-mac" (Zoom installed, the per-app lines),
// "settings-share-old" (Windows 10 1909: the black box line), "settings-share-pass-mac" / "-fail-mac" / "-error-mac"
// (the check's three results; "settings-share-pass" the same on Windows), "settings-share-off" / "-floating" / "-demo"
// (the setting Off, Only floating windows, the 10 minutes running), "controls-share-visible" and
// "controls-share-notchecked" (the floating windows' badge), "controls-translate-box" / "-subtitles" (Live Translate
// with its badge), "controls-check-card" (the test card of the test with the phone), "library-share-notice-mac" (the
// main window opened during a whole-screen share), "settings-share-bar-mac" (the windows off while the sharing bar is on
// screen: no Show, and when they come back). D-264: "&translate=editing" is Live Translate unlocked to move it (Done),
// "&translate=hidden" hidden (the pill); "controls-assist" is the Live Assist card's window (560 x 440) playing its
// development session (with "&assistfixture=1"); "controls-assist-listening" the card the moment Live Assist turns on,
// nothing heard yet; "&assist=on|running" puts the Live Assist button on a call's pill and captions.
const share = screen.includes("share");
const shareResult = screen.includes("-fail") ? "fail" : screen.includes("-error") ? "error" : "pass";
/** A desktop as a capture would show it: a page, its text, the green control, and the test window where it leaked. */
function capturedScreen(leaked: boolean): string {
  const canvas = document.createElement("canvas");
  canvas.width = 960;
  canvas.height = 600;
  const g = canvas.getContext("2d")!;
  g.fillStyle = "#2b3a55";
  g.fillRect(0, 0, 960, 600);
  g.fillStyle = "#f9f9fb";
  g.fillRect(90, 60, 780, 470);
  g.fillStyle = "#3e63dd";
  g.fillRect(90, 60, 780, 36);
  g.fillStyle = "#c9ccd3";
  for (let y = 130; y < 500; y += 26) g.fillRect(130, y, 560 - ((y * 7) % 180), 10);
  g.fillStyle = "rgb(0, 200, 0)";
  g.fillRect(492, 230, 165, 112);
  if (leaked) {
    for (let x = 0; x < 165; x += 12) for (let y = 0; y < 112; y += 12) {
      g.fillStyle = ((x + y) / 12) % 2 === 0 ? "#ff00ff" : "#000000";
      g.fillRect(303 + x, 230 + y, 12, 12);
    }
  }
  return canvas.toDataURL("image/png");
}
const MAC_APPS = [
  { app: "zoom", name: "Zoom", version: "7.1.9", state: "hidden", line: "Zoom: hidden", needsTest: false },
  { app: "teams", name: "Teams", version: "25.290.1", state: "not_checked", line: "Teams: not checked", needsTest: true },
  { app: "meet", name: "Meet", version: "142.0.7444.60", state: "share_tab", line: "Meet: share a tab", needsTest: true },
  { app: "slack", name: "Slack", version: null, state: "not_checked", line: "Slack: not checked", needsTest: false },
  { app: "whatsapp", name: "WhatsApp", version: "26.1.0", state: "not_checked", line: "WhatsApp: not checked", needsTest: true },
];
/** The setting "Hide EchoLedger from screen sharing" of the screen. */
const hiding = screen.includes("share-off") ? "off" : screen.includes("share-floating") ? "floating" : "all";
function privacyStatus() {
  const old = screen.includes("share-old");
  const shownOnPurpose = hiding === "off" || screen.includes("share-demo");
  const visible = shownOnPurpose || screen.includes("share-visible") || shareResult === "fail" && screen.includes("-fail");
  const badge = old ? "black_box" : visible ? "visible" : screen.includes("share-error") || screen.includes("share-notchecked") ? "not_checked" : "private";
  const inShare = screen.includes("share-notice");
  // "settings-share-bar-mac": a whole-screen share keeps the windows off and its sharing bar is on screen.
  const bar = screen.includes("share-bar");
  return {
    platform: mac ? "macos" : "windows",
    badge,
    badgeLabel: badge === "visible" ? "Visible in screen share" : badge === "not_checked" ? "Not checked" : badge === "black_box" ? "Black box" : "Private",
    system: mac ? "macOS 27.3" : old ? "Windows 10 (build 18363)" : "Windows 11 24H2",
    hiding,
    oldWindows: old,
    lines: old ? [{ warning: true, text: "On this Windows version, people see a black box instead of EchoLedger. Update Windows for a clear result.", fix: null }] : [],
    demoSecondsLeft: screen.includes("share-demo") ? 540 : null,
    hiddenByShortcut: false,
    hiddenForShare: inShare || bar,
    mainInShare: inShare,
    shareNumber: inShare || bar ? 1 : 0,
    barOnScreen: bar,
    share: inShare || bar ? { app: "teams", mode: "screen", hid: true } : null,
    lastCheck: old ? { at: new Date().toISOString(), result: "pass", reason: "old_windows", methods: [{ method: "wgc", result: "pass", reason: "old_windows" }] }
      : screen.includes("share-notchecked") ? null : { at: new Date().toISOString(), result: "pass", reason: null, methods: [{ method: mac ? "sck" : "wgc", result: "pass", reason: null }] },
    checkRunning: false,
    checkDue: null,
    apps: mac ? MAC_APPS : [],
    zoomInstalled: mac,
    permission: !screen.includes("-error"),
    floatingOpen: true,
    displays: mac ? 2 : 1,
    // `&mainhide=1`: the main window hidden from screen shares until 16:30 today (the core's English words beside it).
    ...(params.get("mainhide") === "1" ? {
      mainHide: { until: { kind: "at", at_ms: new Date(new Date().setHours(16, 30, 0, 0)).getTime() }, sinceMs: Date.now() },
      mainHiddenUntil: "until 16:30",
    } : {}),
  };
}
const free = planParam === "free" || screen.endsWith("-free");
const business = planParam === "business" || planParam === "ultra" || screen.endsWith("-ultra");
const pro = planParam === "pro";
const requestStage = params.get("request") as Parameters<typeof makeUpgradeRequest>[0] | null;
const near = params.get("near") === "1";

/** A receipt as a phone screenshot: drawn here, handed out as base64 like the core does. */
function receiptPicture(): string {
  const canvas = document.createElement("canvas");
  canvas.width = 192;
  canvas.height = 192;
  const g = canvas.getContext("2d")!;
  g.fillStyle = "#f4f6f8"; g.fillRect(0, 0, 192, 192);
  g.fillStyle = "#1e7b53"; g.beginPath(); g.arc(96, 46, 18, 0, Math.PI * 2); g.fill();
  g.fillStyle = "#ffffff"; g.font = "bold 20px sans-serif"; g.fillText("✓", 88, 53);
  g.fillStyle = "#1c2024"; g.font = "bold 18px sans-serif"; g.fillText("Rs 2,999", 56, 96);
  g.fillStyle = "#60646c"; g.font = "11px sans-serif";
  ["EXAMPLE PRIVATE LIMITED", "9 Nov 2026, 3:42 pm", "TID FT26313ABC7781"].forEach((t, i) => g.fillText(t, 28, 122 + i * 18));
  return canvas.toDataURL("image/png").split(",")[1];
}

/** The entitlements of the plan asked for, with its request. */
function entitlementsHere() {
  if (!free && !business && !pro) return null;
  const e = sampleEntitlements(free ? "free" : pro ? "pro" : "business");
  if (near && e.limits.monthly_minutes) e.limits.monthly_minutes = { ...e.limits.monthly_minutes, used: 552 };
  // `&unlimited=1`: minutes without a monthly limit (the Business account in the owner's screenshots).
  if (params.get("unlimited") === "1") e.limits.monthly_minutes = { limit: null, used: 651, resets_at: "2026-12-01" };
  // `&meter=1`: the free meter (Free's 120 minutes and 15 of live Live Assist; Pro's 600 and 5 hours), part used.
  if (params.get("meter") === "1") {
    e.limits.monthly_minutes = free ? { limit: 120, used: 68, resets_at: "2027-01-01" } : { limit: 600, used: 230, resets_at: "2027-01-01" };
    e.limits.assist_seconds = free ? { limit: 900, used: 180, resets_at: "2027-01-01" } : { limit: 18000, used: 4500, resets_at: "2027-01-01" };
  }
  // `&assistnolimit=1`: the super admin, whose Live Assist the server sends with no limit.
  if (params.get("assistnolimit") === "1") e.limits.assist_seconds = { limit: null, used: 11700, resets_at: "2027-01-01" };
  // `&trial=5`: the free Pro trial with that many days left (PR-H06).
  const trialDays = params.get("trial");
  if (trialDays !== null && e.plan) e.plan = { ...e.plan, trial: { days_left: Number(trialDays), after: "free" } };
  if (requestStage) {
    // A decided request shows for a few days after its decision (requestShown): decided this morning, so it always does.
    const decided = requestStage === "approved" || requestStage === "declined" ? { decided_at: new Date(new Date().setHours(9, 0, 0, 0)).toISOString() } : {};
    const r = makeUpgradeRequest(requestStage, { plan: pro ? "business" : "pro", amount_due: pro ? "Rs 12,499" : "Rs 2,999", amount_due_pkr: pro ? 12499 : 2999, ...decided });
    if (params.get("round") === "1" && r.payment) {
      r.payment.proofs = [
        ...r.payment.proofs,
        { id: "01P2", kind: "image", mime: "image/png", name: "Screenshot 3.42 pm.png", bytes: 210_000, width: 720, height: 1560, created_at: new Date().toISOString(), locked: false },
        { id: "01P3", kind: "pdf", mime: "application/pdf", name: "Bank statement.pdf", bytes: 348_000, width: null, height: null, created_at: new Date().toISOString(), locked: false },
      ];
    }
    e.upgrade_request = r;
  }
  if (planDown) {
    // Contract 2.0.0-ap ("&plandown=1"): Business paid until PLAN_END, Pro and Free below it, the recordings over Pro's
    // storage; "&plannext=1": a move to Pro waiting to start when Business ends.
    e.plan = { ...e.plan!, expires_at: PLAN_END, ...(params.get("plannext") === "1" ? { next: { key: "pro", name: "Pro", starts_at: PLAN_END, until: null } } : {}) };
    // The move waiting, as its request says it (approved this morning, starting when Business ends).
    if (params.get("plannext") === "1") {
      e.upgrade_request = makeUpgradeRequest("approved", { plan: "pro", approved_plan: "pro", change: "lower", starts_at: PLAN_END,
        decided_at: new Date(new Date().setHours(9, 0, 0, 0)).toISOString() });
    }
    // The plans' descriptions come in the person's app language (2.0.0-ap), as the server sends them.
    const DESCRIPTION_UR: Record<string, string> = {
      pro: "آپ کے لیے ٹرانسکرپٹس، رومن اردو اور انگریزی انداز، دوہری جانچ، اسکرین کے لمحات اور اے آئی اسسٹنٹ سے پوچھنا۔",
    };
    e.plans = e.plans.map((p) => ({ ...p, change: p.key === "business" ? "current" : "lower",
      description: accountLanguage === "ur" && DESCRIPTION_UR[p.key] ? DESCRIPTION_UR[p.key] : p.description }));
    e.limits.storage_bytes = { limit: 107374182400, used: 32212254720 };
    e.limits.monthly_minutes = { limit: 3000, used: 820, resets_at: "2026-12-01" };
  }
  return e;
}

/** Contract 2.0.0-ap: "&plandown=1" lists the lower plans; "&planmember=1" is someone who may not change the plan. */
const planDown = params.get("plandown") === "1";
const PLAN_END = new Date(new Date().getFullYear(), new Date().getMonth() + 2, 1, 12).toISOString();
/** What moving from Business to `plan` would do, as GET /api/v1/plan-change says it. */
function planChangePreview(plan: string) {
  const GiB = 1024 ** 3;
  const free = plan === "free";
  const e = entitlementsHere();
  const card = e?.plans.find((p) => p.key === plan) ?? null;
  return {
    plan: card, change: "lower", current: { key: "business", name: "Business", expires_at: PLAN_END },
    allowed: params.get("planmember") !== "1", payment: !free, needs_confirm: true, starts_at: PLAN_END, waiting: null,
    storage: { used_bytes: 30 * GiB, total_bytes: (free ? 1 : 20) * GiB, over: true, over_bytes: (free ? 29 : 10) * GiB, addons_lost: free },
    monthly_minutes: { used: 820, limit: free ? 0 : 600, over: !free },
    devices: { used: 3, limit: free ? 2 : 5, over: free },
    seats: { used: 2, limit: 1, over: true },
    retention_days: { now: 365, new: 30, shorter: true, scope: "all", recordings: 5, bytes: 1017118720, warn_days: 3, trash_days: 7,
      message: accountLanguage === "ur"
        ? "30 دن سے پرانی ریکارڈنگز ردی میں چلی جائیں گی (ہم 3 دن پہلے بتا دیں گے)۔ آج یہ 5 ریکارڈنگز ہیں، \u2068970 MB\u2069۔"
        : "Recordings older than 30 days will move to Trash (we tell you 3 days before). Today that is 5 recordings, 970 MB." },
    features_lost: free ? ["platform_transcription", "views", "double_check", "team", "live_translate", "ai_notes"] : ["team", "premium_engines", "live_translate", "ai_notes"],
  };
}
// `&signedout=1`: nobody has signed in on this computer yet, as at a new customer's first start.
const signedOut = screen.startsWith("sign-in") || params.get("signedout") === "1";
// Acme Holdings shows its folders in the trees.
localStorage.setItem("echoledger-projects-open", JSON.stringify(["c-acme"]));
// v1.6 (P4): "library-table" opens the Library as a table; "library-grey" and "library-darkbar" show the sidebar's
// Soft grey and Dark styles (Account → Preferences).
if (screen === "library-table") localStorage.setItem("echoledger-library-layout", "table");
if (screen === "library-grey" || screen === "library-darkbar") {
  const sidebarStyle = screen === "library-grey" ? "grey" : "dark";
  localStorage.setItem("echoledger-preferences", JSON.stringify({ sidebarStyle, density: "comfortable", clock: "12" }));
  document.documentElement.dataset.sidebar = sidebarStyle;
}
const SERVER_FOLDERS: Partial<Record<SmartFolder, string[]>> = { imported: ["r3"] };
type Args = Record<string, unknown>;
let captions: { onmessage: (e: unknown) => void } | null = null;

// Phase 1C: the Ready check, ready or with two things to fix ("record-not-ready"); "&older=1": the microphone was
// allowed before on this Mac and macOS calls it "not asked" now (D-120), so calls are not ready.
const older = params.get("older") === "1";
const twoToFix = screen === "record-not-ready";
const notReady = twoToFix || older || freshDay;
// "&appsoff=1": call apps switched off in Settings › Recording, which the Ready check lists (a line with values, D-295).
const appsOff = params.get("appsoff") === "1";
const check = (id: string, label: string, ok: boolean, detail: string | null = null, fix: { label: string; action: string } | null = null) => ({ id, label, ok, detail, fix });
const READY_REPORT = {
  ready: !notReady,
  checkedAt: new Date().toISOString(),
  checks: [
    check("account", "Signed in", true),
    check("microphone", "Microphone", true),
    older
      ? check("microphone_permission", "Microphone allowed", false, "Allowed before on this Mac. If System Settings already lists EchoLedger, remove it there; macOS asks again when a recording starts.", { label: "Open System Settings", action: "allow_microphone" })
      : check("microphone_permission", "Microphone allowed", true),
    twoToFix
      ? check("other_side", "The other side of calls", false, "EchoLedger may not record this computer's sound: only your voice would be recorded.", { label: "Open System Settings", action: "allow_system_audio" })
      : check("other_side", "The other side of calls", true),
    twoToFix
      ? check("detection", "Meetings recorded by themselves", false, "Record calls automatically is off: calls are recorded only when you start them.", { label: "Turn on", action: "turn_on_auto_mode" })
      : appsOff
        ? { ...check("detection", "Meetings recorded by themselves", true, "Not recorded by themselves: Zoom, WhatsApp.", { label: "Turn them on", action: "turn_on_apps" }),
          sentence: { line: "Not recorded by themselves: :apps.", values: { apps: ["Zoom", "WhatsApp"] } } }
        : check("detection", "Meetings recorded by themselves", true),
  ],
};

// v1.6 (P2.7): "library-maintenance" while the server is in maintenance, "library-refused" when it refuses this version,
// "library-announcement" with the owner's announcement.
const inAnHour = new Date(Date.now() + 3_600_000);
inAnHour.setMinutes(0, 0, 0);
const SERVER_NOTICES: Record<string, unknown> = {
  "library-maintenance": { appUpdate: null, announcement: null, maintenance: { message: "Upgrading the server.", until: inAnHour.toISOString() }, waiting: "maintenance" },
  "library-refused": {
    appUpdate: { minimum: "1.6.0", required: true, refused: true, message: "Please update EchoLedger to 1.6.0 or later.", url: "https://ledger.example.com/downloads" },
    announcement: null, maintenance: null, waiting: "update_required",
  },
  "library-announcement": { appUpdate: null, announcement: { text: "New in 1.6: send a recording to WhatsApp from its page, as text, with the voice, or as a link.", level: "info", until: null }, maintenance: null, waiting: null },
};

/** UX-12's pictures: "0" the window as before, "1" the small card (scripts/ux12Card.mjs). */
const ux12 = params.get("ux12");
/** The after-call window's state on each "controls-*" screen (`after_call_state`). */
function afterCallState(): AfterCallState {
  // "&mic=…" (CA-A6): the "Record?" prompt's own window in the second slot (scripts/micChip.mjs), no after-call card.
  if (params.get("mic")) return makeAfterCallState();
  const call = { ...PENDING[1], title: null, clientId: null, clientName: null, callerName: ux12 ? (params.get("long") === "1" ? "Muhammad Abdullah Qureshi" : "Ali") : "Muneeb Quraishi", sourceApp: "whatsapp", durationMs: ux12 ? 158_000 : 44_000 };
  const until = new Date(Date.now() + 3_600_000).toISOString();
  // "&refused=1" (STO-C): a call not recorded, the storage full with the safety net off.
  if (params.get("refused") === "1") return makeAfterCallState({ refused: { reason: "storage_full", sourceApp: "whatsapp", until } });
  if (screen === "controls-done") return makeAfterCallState({ done: makeCallDone({ ...call, id: call.id, kind: "audio", until }) });
  if (screen === "controls-discarded") return makeAfterCallState({ done: makeCallDone({ ...call, id: call.id, kind: "delete", until }) });
  if (screen === "controls-always") return makeAfterCallState({ done: makeCallDone({ ...call, id: call.id, kind: "transcribe", until, offerAlways: "always_transcribe" }) });
  // The offer of a rule (contract 2.0.0-x): for the caller after a second Transcribe ("controls-offer"), or for the app
  // when the call has no name ("controls-offer-app", Zoom, Save audio only).
  if (screen === "controls-offer") return makeAfterCallState({ done: makeCallDone({ ...call, id: call.id, kind: "transcribe", until, offerRule: { kind: "contact", name: "Muneeb Quraishi", action: "always_transcribe" } }) });
  if (screen === "controls-offer-app") return makeAfterCallState({ done: makeCallDone({ ...call, id: call.id, callerName: null, sourceApp: "zoom", kind: "audio", until, offerRule: { kind: "source", sourceApp: "zoom", action: "always_audio" } }) });
  // Back to back: Omar's call was saved as audio, then Muneeb's was stopped and deleted from the pill: one card, both Undos.
  // Undo on Omar's row: his card is back, Muneeb's Delete held under it with its own Undo.
  if (screen === "controls-held") return makeAfterCallState({ ask: makeChipItem("g1", { ...call, id: "g1", callerName: "Omar Khan", deadlineAt: new Date(Date.now() + 5_000).toISOString() }), held: [makeCallDone({ ...call, id: call.id, kind: "delete", until })] });
  if (screen === "controls-group") return makeAfterCallState({ group: makeCallGroup([makeCallDone({ ...call, id: "g1", callerName: "Omar Khan", kind: "audio", until }), makeCallDone({ ...call, id: call.id, kind: "delete", until })], Date.now() + 3_592_000) });
  const left = params.get("held") === "1" ? 60_000 : 5_000;
  return makeAfterCallState({ hint: screen === "controls-card", ask: makeChipItem(call.id, { ...call, deadlineAt: new Date(Date.now() + left).toISOString() }) });
}

let accountLanguage = params.get("applang") === "ur" ? "ur" : "en";
// The core's line when their voice moves to the call app's device ("controls-follow"): words.rs's catalogue line, the
// device's name between FSI and PDI in Urdu. "&device=long": a name too long for the row.
const FOLLOWED_DEVICE = params.get("device") === "long" ? "Echo Cancelling Speakerphone (Jabra Speak 750)" : "Headset (Jabra Evolve2)";
const FOLLOWED_LINE = accountLanguage === "ur"
  ? (urCatalogue as Record<string, string>)["Now using :device for their voice"].replace(":device", `\u2068${FOLLOWED_DEVICE}\u2069`)
  : `Now using ${FOLLOWED_DEVICE} for their voice`;
// `&keep=1` (STO-A): the server's own answer, docs/api-samples/settings_retention_locked.json (kept true by the server's
// ApiSamplesTest; retentionShots.mjs lets the screens server read it): 14 days chosen, 7, 14 and 30 open, 60 and 90 in
// Pro, Never delete in Business. Read only then, so the other screens never ask for a file outside this folder.
type RetentionAnswer = { days: number | null; scope: "audio" | "all"; effective_days: number | null; default_days: number | null; [more: string]: unknown };
let retention: RetentionAnswer | null = params.get("keep") === "1"
  ? (await import("../../../docs/api-samples/settings_retention_locked.json")).default as RetentionAnswer
  : null;
let recordingStarted = false;
const commands: Record<string, (args: Args) => unknown> = {
  ready_last: () => READY_REPORT,
  ready_check: () => READY_REPORT,
  auth_options: () => ({ password: true, google: true, signUp: true, signUpUrl: "https://ledger.example.com/admin/register", resetUrl: "https://ledger.example.com/admin/password-reset/request", browserSignIn: true, code: true }),
  auth_start: ({ email }) => (String(email).startsWith("new") ? { account: "new", methods: ["code", "google"], signUp: true } : { account: "existing", methods: ["password", "code", "google"], signUp: true }),
  auth_code_send: () => ({ resendAfter: 60, expiresIn: 600, sent: true }),
  auth_code_verify: () => ({ result: "profile", status: null }),
  // The password "wrong" is refused, as the core says it; any other asks for the authenticator's code.
  sign_in_password: ({ password }) => {
    if (password === "wrong") throw "The email or password is not right. Check both and try again.";
    return { result: "otp_required", status: null };
  },
  entitlements_get: () => entitlementsHere(),
  upgrade_request_latest: () => entitlementsHere()?.upgrade_request ?? null,
  upgrade_request_proof_file: () => ({ mime: "image/png", data: receiptPicture() }),
  upgrade_receipt_pick: () => [],
  upgrade_request_create: ({ plan }) => makeUpgradeRequest("awaiting_payment", { plan: String(plan) }),
  plan_change_cancel: () => ({ result: "cancelled", request: makeUpgradeRequest("cancelled", { plan: "pro", change: "lower", starts_at: PLAN_END }) }),
  plan_change_preview: ({ plan }) => (planDown ? planChangePreview(String(plan)) : null),
  plan_change_request: ({ plan }) => (params.get("planmember") === "1" ? { result: "not_allowed", message: "" }
    : { result: "made", request: plan === "free"
      ? makeUpgradeRequest("approved", { plan: "free", amount_due: "Free", amount_due_pkr: null, payment_instructions: null, change: "lower", starts_at: PLAN_END })
      : makeUpgradeRequest("awaiting_payment", { plan: String(plan), change: "lower", starts_at: null }) }),
  upgrade_request_paid: () => makeUpgradeRequest("in_review"),
  // v1.6.2: a promo code for Pro, at half price.
  promo_code_check: () => ({ result: "valid", check: { code: "SAVE50", plan: "pro", plan_name: "Pro", percent: 50, price: "Rs 2,999 / month", final_price: "Rs 1,500 / month", free: false, months: 1 } }),
  app_status: () => makeStatus({
    // "record-recording": Home while a Zoom call records (no capture method, no list of apps; D-013, D-014). `&rec=1` (or
    // `&rec=paused`): any screen while a Zoom call records, 1:40 in (REC-01, Record in the rail); it starts once the
    // window is drawn, as the design is never switched while a recording runs.
    recording: screen === "record-recording" || recordingStarted ? makeRecording({ sourceApp: "zoom", backend: "core_audio_tap" })
      : inPersonRecording ? makeRecording({ mode: "mic_note", sourceApp: "other", backend: "core_audio_tap" }) : null,
    ...(recordingStarted ? { elapsedMs: 100_000, paused: params.get("rec") === "paused", screensOn: true } : inPersonRecording ? { elapsedMs: 100_000 } : {}),
    levels: screen === "record-recording" ? [0.42, 0.31] : [0, 0],
    callsReady: !notReady,
    readyProblems: notReady ? 2 : 0,
    // "&offered=1": a call goes on unrecorded after its "Record?" question (LA-07): "Record this call?".
    callOffered: params.get("offered") === "1",
    deviceName: "Work laptop",
    pendingDecisions: empty ? 0 : PENDING.length,
    captionsLive: controls,
    plan,
    paired: !signedOut,
    serverUrl: signedOut ? null : "https://ledger.example.test",
    platform: mac ? "macos" : "windows",
    systemAudioNote: windows10 ? "This Windows version records all sound playing on this computer, not just the call" : null,
    // v1.6 (P2.7): what the server says to every app.
    pendingUploads: screen === "library-maintenance" ? 2 : screen === "library-refused" ? 1 : 0,
    // "&failed=<n>": uploads that failed and wait for the person (the panel's status line, UX-05).
    failedUploads: Number(params.get("failed") ?? 0),
    server: SERVER_NOTICES[screen] ?? { appUpdate: null, announcement: null, maintenance: null, waiting: null },
    // "library-banners-mac": a forgotten permission and 80 % of the minutes at once; one banner shows.
    budget: screen === "library-banners-mac" ? "warn" : "ok",
  }),
  // "&applang=ur" (with v21_urdu in uiflags): the account's language is Urdu, so the app speaks it (src/i18n); the
  // Language setting's PATCH is answered as the server would.
  // `&email=…`: the account's email (D-229: a long one on the profile card).
  // `&photo=1`: the account has a photo (account_avatar_image answers it); `&photo=broken`: it has one that cannot be
  // read (the initials stand in, UX-18).
  // `&keep=1`: the account says how long recordings are kept (STO-A), as the server's sample above; a shorter choice would
  // move 17 of the 42 recordings' audio (318 MB of the 774 MB storage_info says) to Trash.
  // `&server=new`: the account as a server of 2.0.0-l and later says it to an ordinary customer (PLAIN_ACCOUNT, data.ts).
  account_get: () => ({
    ...(params.get("deleting") === "1" ? { ...ACCOUNT, deletes_at: "2026-12-09T10:00:00Z" } : newServer ? PLAIN_ACCOUNT : ACCOUNT),
    ...(retention ? { retention } : {}),
    ...(params.get("email") ? { email: params.get("email") } : {}),
    ...(params.get("photo") === "1" ? { avatar_url: "https://ledger.example.com/api/avatars/1/1763700000?signature=fixture", avatar_version: 1763700000 }
      : params.get("photo") === "broken" ? { avatar_url: "https://ledger.example.com/api/avatars/1/1?signature=fixture", avatar_version: 1 } : {}),
    language: accountLanguage,
  }),
  // Only the language is answered; every other account action (the Security page's "security"…) gets nothing, as before.
  // With sidebar_custom in uiflags (contract 2.0.0-cg), the person's sidebar too ("&sidebar=", above).
  account_call: ({ action, body }) => {
    if ((action === "sidebar" || action === "sidebar_save") && sidebar) {
      if (action === "sidebar_save") sidebar = { ...applyChange(sidebar, (body ?? {}) as SidebarChange), version: sidebar.version + 1 };
      return { ok: true, status: 200, data: sidebar, code: null, message: null, accepts: [], errorCodes: null, errors: null };
    }
    if (action === "retention" && retention) {
      const change = (body ?? {}) as { days?: number | null; scope?: "audio" | "all" };
      const days = change.days === undefined ? retention.days : change.days;
      retention = { ...retention, days, scope: change.scope ?? retention.scope, effective_days: days === 0 ? null : days ?? retention.default_days };
      return { ok: true, status: 200, data: retention, code: null, message: null, accepts: [], errorCodes: null, errors: null };
    }
    if (action === "security" && newServer) return { ok: true, status: 200, data: PLAIN_SECURITY, code: null, message: null, accepts: [], errorCodes: null, errors: null };
    if (action !== "language") return null;
    accountLanguage = String((body as { language?: string } | null)?.language ?? "en");
    return { ok: true, status: 200, data: { ...ACCOUNT, language: accountLanguage }, code: null, message: null, accepts: [], errorCodes: null, errors: null };
  },
  // Send to WhatsApp (v1.6): the browser opens nothing here; the voice is "saved" in Downloads.
  whatsapp_open: () => false,
  save_audio_downloads: () => "C:\\Users\\Ayesha\\Downloads\\Kick-off Contoso website 2026-11-06.ogg",
  // Text and voice (F6): no share here, so the fallback: the voice in Downloads and on the clipboard, pasted with the
  // system's keys ("-mac": ⌘V). "whatsapp-opened": a share whose end is not known (Windows 10, or no answer in time).
  whatsapp_share_voice: (args: Args) => screen.includes("whatsapp-opened") && args.share !== false ? { kind: "opened" } : ({
    kind: "fallback",
    path: mac ? "/Users/ayesha/Downloads/Kick-off Contoso website 2026-11-06.ogg" : "C:\\Users\\Ayesha\\Downloads\\Kick-off Contoso website 2026-11-06.ogg",
    fileOnClipboard: true,
    textCut: false,
    pasteKeys: mac ? "⌘V" : "Ctrl+V",
  }),
  update_status: () =>
    screen === "library-update"
      ? { phase: "ready", current: "1.5.0", version: "1.5.1", notes: "Faster sign-in and the account page.", checkedAt: new Date().toISOString(), message: null, progress: null }
      : { phase: "up_to_date", current: "1.5.0", version: null, notes: null, checkedAt: new Date(Date.now() - 3 * 3_600_000).toISOString(), message: "You have the latest version.", progress: null },
  get_settings: () => makeSettings({ deviceName: "Work laptop", consentAcknowledged: true, dictationReplacements: [{ from: "echo ledger", to: "EchoLedger" }, { from: "kuraishi", to: "Qureshi" }], dictationSnippets: [{ trigger: "insert signature", text: "Regards, Ayesha" }], onboardingDone: !onboarding, notificationCategories: { sharing: false }, notificationSounds: { usage: false }, hideFromSharing: hiding,
    // Capture screen now's default keys (MOM-01).
    shortcuts: { ...makeSettings().shortcuts, capture_screen: mac ? "Control+Alt+Super+M" : "CommandOrControl+Alt+Shift+M" } }),
  main_view_get: () => JSON.stringify({ tab, recordingId: empty || tab !== "library" || screen === "library-table" ? null : opened, scroll: {} }),
  lock_status: () => ({ enabled: false, locked: false, hasPin: false, osMethod: null, retryAfterSeconds: 0 }),
  library_list: () => (empty ? [] : LISTED),
  library_refresh: () => (empty ? [] : LISTED),
  // `&noprojects=1`: an account with no project yet (UX-09: no Projects panel, one empty state on the page).
  // `&manyprojects=1`: 13 projects (the panel's search shows from 11); `&archived=1`: one of them archived (UX-09).
  // `&projectscreens=1` (D-264): Northwind keeps its meetings' screens (its switch on, which classic's page shows), and
  // its page lists the Weekly sync's three, with more to show.
  list_clients: () => ({ data: params.get("noprojects") === "1" ? [] : [
    ...CLIENTS.map(looked).map((c) => (params.get("archived") === "1" && c.id === "c-zed" ? { ...c, archived: true }
      : params.get("projectscreens") === "1" && c.id === "c-north" ? { ...c, screens: true } : c)),
    ...(params.get("manyprojects") === "1" ? ["Bilal Traders", "Crescent Mills", "Dawood Exports", "Faisal Apparel", "Gulf Logistics", "Hamid & Sons", "Indus Cotton"]
      .map((name, i) => ({ id: `c-more-${i}`, name, session_count: 0, ai_notes: true, parent_id: null, path: [], children_count: 0, nested_session_count: 0 })) : []),
  ] }),
  library_views: () => (empty ? { views: {}, labels: [], folders: { inbox: 0 } } : LIBRARY_VIEWS),
  // The person's labels (lists, contract 2.0.0-m): the Library filters redesign shows them in the sidebar.
  // "&labels=defaults" (labels_v2): the suggested labels first, then two of the person's own and one in a custom colour.
  lists_get: () => (empty ? [] : params.get("labels") === "defaults" ? SUGGESTED_LABELS : [
    { key: "kick-off", name: "Kick-off", color: LABEL_COLOURS.teal, position: 0, count: 1 },
    { key: "invoice", name: "Invoice", color: LABEL_COLOURS.amber, position: 1, count: 1 },
    // ?longtitle=1: a long label (the title row keeps its name whole, scripts/titleRowSearch.mjs).
    { key: "follow up", name: params.get("longtitle") === "1" ? "Follow up with Qureshi Textiles & Garments International" : "Follow up", color: LABEL_COLOURS.pink, position: 2, count: 0 },
  ]),
  // labels_v2: Restore default labels finds them all there; Delete can be undone for a minute (contract 2.0.0-ce).
  lists_defaults: () => ({ data: SUGGESTED_LABELS, added: [] }),
  list_delete: () => ({ changed: 1, restore_until: new Date(Date.now() + 60_000).toISOString() }),
  list_restore: ({ key }) => ({ data: SUGGESTED_LABELS.find((l) => l.key === key) ?? SUGGESTED_LABELS[0], changed: 1 }),
  library_folder: ({ folder }) => ITEMS.filter((i) => SERVER_FOLDERS[folder as SmartFolder]?.includes(i.id) ?? inFolderHere(i, folder as SmartFolder) === true),
  client_rules: ({ id }) => ({ data: RULES[id as string] ?? [] }),
  shares_of: () => ({ data: SHARES }),
  shared_with_me: () => ({ data: SHARED }),
  request_links: () => ({ data: REQUESTS }),
  // request_messages: a project's submissions, or "none" for those with no project (the Library's Submissions).
  // `&longmessage=1`: the first of them is too long for the list and comes cut; Show more has it whole. `&widetable=1`: it
  // has a table of six columns and one of twelve months.
  request_submissions: ({ clientId }) => {
    const first = params.get("longmessage") === "1" ? CUT_SUBMISSION : params.get("widetable") === "1" ? tableSubmission(params.get("applang") === "ur" ? "ur" : "en") : null;
    return { data: SUBMISSIONS.filter((s) => (s.client_id ?? "none") === clientId).map((s) => (first && s.id === first.id ? first : s)), next_cursor: null };
  },
  request_submission: ({ id }) => ({ data: params.get("longmessage") === "1" && id === LONG_SUBMISSION.id ? LONG_SUBMISSION : SUBMISSIONS.find((s) => s.id === id) }),
  session_detail: ({ id }) => ({ id, playback_url: audioUrl, markers: id === "r5" ? [{ id: "mk1", at_ms: 95_000, tag: "Budget", note: "Phase one estimate" }] : [], speaker_names: SPEAKER_NAMES }),
  // `&failure=<error_code>`: the failed call fails for that reason instead (D-130: Try again only where it can help).
  // History: the words as heard, then one line changed by hand.
  transcript_revisions: () => ({ data: [
    { id: "v2", source: "edit", author: "Sana Malik", created_at: new Date(Date.now() - 2 * 3_600_000).toISOString() },
    { id: "v1", source: "original", author: null, created_at: new Date(Date.now() - 3 * 3_600_000).toISOString() }] }),
  // `&check=1`: a second transcription disagreed on the "la ravel" line (D-132: said without the engine's name).
  transcript_detail: ({ id }) => (id === "t-r4" && params.get("failure") ? { ...TRANSCRIPTS["t-r4"], error_code: params.get("failure") }
    : id === "t-r5" && oddSpeakers ? { ...TRANSCRIPTS["t-r5"], segments: TRANSCRIPTS["t-r5"].segments.map((s, i) => (i === 1 || i === 2 ? { ...s, speaker: "" } : i === 6 ? { ...s, speaker: "Client 2" } : s)) }
    : id === "t-r5" && params.get("check") === "1" ? { ...TRANSCRIPTS["t-r5"], segments: TRANSCRIPTS["t-r5"].segments.map((s, i) => (i === 3
      ? { ...s, check: { provider: "groq", label: "Groq Whisper large-v3", text: "We will build it on Laravel with a Vue front end." } } : s)) }
    : TRANSCRIPTS[id as string] ?? { ...TRANSCRIPTS["t-r5"], id, suggestions: [], views: null }),
  transcript_views: () => VIEWS,
  session_screens: ({ id }) => ({ data: id === "r1" ? SCREENS_R1 : [] }),
  client_screens: ({ id }) => {
    if (params.get("projectscreens") !== "1") return null;
    const r1 = ITEMS.find((i) => i.id === "r1")!;
    return { data: id === "c-north" ? SCREENS_R1.map((s) => ({ ...s, session_id: r1.id, session_title: r1.title, session_started_at: r1.started_at })) : [], next_cursor: id === "c-north" ? "more" : null };
  },
  screen_image: ({ url }) => screenPictureFor(String(url)),
  help_guides: ({ q }) => ({ data: q ? HELP_GUIDES.filter((g) => `${g.title} ${g.excerpt}`.toLowerCase().includes(String(q).toLowerCase())) : HELP_GUIDES }),
  help_guide: () => HELP_GUIDE,
  help_whats_new: () => ({ data: WHATS_NEW }),
  support_send: () => null,
  // Help's WhatsApp support and Send feedback (`&nowhatsapp=1`: a server without a WhatsApp link).
  support_contact: () => (params.get("nowhatsapp") === "1" ? null : { whatsapp: "+92 310 1111571", whatsappUrl: "https://wa.me/923101111571" }),
  support_whatsapp_open: () => null,
  app_feedback: () => ({ id: "fb_2" }),
  last_device_report: () => ({ sentAt: new Date(Date.now() - 86_400_000).toISOString() }),
  unsure_markers: () => null,
  pending_list: () => (empty ? [] : PENDING),
  skipped_list: () => (empty ? [] : SKIPPED),
  // "library-recovered": the first recording was recovered after a restart, and its transcript renamed it.
  recovered_sessions: () => (screen === "library-recovered" ? [ITEMS[0].id] : []),
  // `&uploads=1`: a file being imported, one upload that failed, two waiting for another account and one being checked.
  upload_list: () => (params.get("uploads") === "1" ? UPLOADS : []),
  // `&grouped=1` (UX-08): uploads that didn't finish as the server groups them, and its one Activity number (3 of them
  // and the failed transcript: 4, red).
  activity_list: () => {
    // `&deviceunread=1` (D-233): the new device's notification not read yet (it has nowhere to go: a plain row, Mark read).
    // `&mail=down|up`: a super admin's item that the site cannot send mail, and the same item once it is over.
    const data = [...(MAIL_PROBLEM[params.get("mail") ?? ""] ?? []), ...(params.get("actors") === "1" ? ACTIVITY_PEOPLE : []), ...(grouped ? ACTIVITY_GROUPED : ACTIVITY)]
      .map((a) => (params.get("deviceunread") === "1" && a.kind === "device_paired" ? { ...a, read: false } : a));
    return { data, unread_count: data.filter((a) => !a.read).length, retry_requested_at: null };
  },
  activity_groups: () => ({ data: grouped ? ACTIVITY_GROUPS : [] }),
  // `&callrules=1` (contract 2.0.0-w): the account's call rules are on, with a rule for a contact, one the phone set for
  // a group, and two for apps (Zoom's Don't record noted before the caller is known).
  call_rules_get: () => (params.get("callrules") === "1" ? CALL_RULES : null),
  call_rules_settings_set: (args: Args) => ({ ...CALL_RULES, ...(args.settings as object) }),
  // `&actors=1` (2.0.0-aa): the teammate's picture, as the core's kept copy.
  account_avatar_image: (args: Args) => (args.version === 1763700000 ? PERSON_PHOTO : null),
  activity_group_list: () => ({ data: grouped ? UPLOADS_FAILED : [] }),
  activity_retry_all: () => ({ retry_requested_at: new Date().toISOString(), count: 3, here: 1 }),
  badge_get: () => (params.get("mail") === "down" ? { count: 2, label: "2", tone: "danger" } : grouped ? { count: 4, label: "4", tone: "danger" } : null),
  // `&found=1`: recordings whose title holds what was typed come back, as from the server (D-087: they arrive later).
  // `&hits=1` too: each with a line of its transcript where the word was said (the Library's "In transcripts").
  search_library: ({ query }) => {
    const q = String((query as { q?: string } | undefined)?.q ?? "").toLowerCase();
    const hit = (session: (typeof ITEMS)[number]) => {
      const snippet = `Can we go over the ${q} before Friday?`;
      const at = snippet.toLowerCase().indexOf(q);
      return [{ transcript_id: `t-${session.id}`, kind: "final", segment_index: 3, start_ms: 84_000, end_ms: 88_000, speaker: "Ahmed", snippet, highlights: [[at, q.length]] as [number, number][] }];
    };
    const data = params.get("found") === "1" && q
      ? ITEMS.filter((i) => i.title?.toLowerCase().includes(q)).map((session) => ({ session, hit_count: params.get("hits") === "1" ? 3 : 1, hits: params.get("hits") === "1" ? hit(session) : [] }))
      : [];
    return { data, next_page: null };
  },
  // `&bin=1`: three recordings in Trash, one with no title, erased 7 days (the server's default) after they were deleted.
  bin_list: () => {
    if (params.get("bin") !== "1") return null;
    const hoursAgo = (h: number) => new Date(Date.now() - h * 3_600_000).toISOString();
    const erase = (h: number) => new Date(Date.now() + (168 - h) * 3_600_000).toISOString();
    return { data: [
      { id: "b1", title: "Supplier call with Bilal", client: null, started_at: hoursAgo(30), duration_ms: 754_000, deleted_at: hoursAgo(2), erase_at: erase(2) },
      { id: "b2", title: "", client: null, started_at: hoursAgo(50), duration_ms: 65_000, deleted_at: hoursAgo(20), erase_at: erase(20) },
      { id: "b3", title: "Weekly sync (old)", client: null, started_at: hoursAgo(200), duration_ms: 2_520_000, deleted_at: hoursAgo(40), erase_at: erase(40) },
    ] };
  },
  // The server's Trash keeps 7 days (its default since RET-01, `trash.keep_hours` 168), as retention says.
  trash_keep_hours: () => 168,
  session_notes: ({ id }) => (id === "r5" ? { data: NOTES_R5 } : null),
  client_workspace: ({ id }) => ({ data: id === "c-acme" ? { ...WORKSPACE, client: looked(WORKSPACE.client) } : { ...WORKSPACE, client: looked({ ...WORKSPACE.client, id, name: CLIENTS.find((c) => c.id === id)?.name ?? "" }), brief: null, memory: [], notes: [], files: [] } }),
  client_ask: () => ({ data: ANSWER }),
  // Helpful, Not helpful and Report this answer (PR-H08): the server keeps it.
  ai_feedback: () => ({ id: "fb_1" }),
  // `&assiststart=practice` (V23-34): Get help on this call is refused because a practice runs on this computer, with
  // the core's words as it says them: written with the new name, "Live Assist" without ca_names (words::named), then in
  // the window's language (words::tr). The main window's notice shows them.
  ...(params.get("assiststart") === "practice" ? {
    assist_start: () => {
      const names = (params.get("uiflags") ?? "").split(",").includes("ca_names");
      const said = assistantName("A Call Assistant practice is already running for you on this computer.", names);
      const message = params.get("lang") === "ur" ? (urCatalogue as Record<string, string>)[said] ?? said : said;
      return Promise.reject({ code: "session_active", message, session_id: "as-practice", practice: true, here: true, text: message });
    },
  } : {}),
  // `&mic=never_failed`: Never for … couldn't be saved (the settings file not written): the prompt's line says so.
  ...(params.get("mic") === "never_failed" ? { ask_answer: ({ answer }: Args) => (answer === "never" ? Promise.reject(new Error("Couldn't save your settings.")) : null) } : {}),
  // `&pagemenus=1`: no system menus here, so a menu is drawn by the page (Record's, to see its items).
  ...(params.get("pagemenus") === "1" ? { native_menu_popup: () => Promise.reject(new Error("No system menus in the fixture")) } : {}),
  // A noise filter holds the microphone all the time, beside the Meet tab and an editor (D-014).
  mic_users: () => [makeMicUser({ name: "Krisp", app: null, playsAudio: false, site: null, decision: "ignored", reason: "unknown_app" }), makeMicUser(),
    makeMicUser({ name: "Code.exe", app: null, playsAudio: false, site: null, decision: "ignored", reason: "dictation" })],
  // What the core chose: the Zoom call earlier today, not recorded because its switch is off, not the filter (D-014).
  mic_last_not_recorded: () => ({ user: makeMicUser({ name: "zoom.us", app: "zoom", site: null, decision: "ignored", reason: "app_off" }), at: new Date(new Date().setHours(9, 40, 0, 0)).toISOString() }),
  translate_apps: () => [{ pid: 4242, name: "Valorant" }, { pid: 77, name: "Chrome" }],
  // As the core answers: a Mac new enough for Live Translate (14.2 and later), so Tools' overview says what it does as
  // its own page does; "&translate=unsupported" an older one (its requirement as the state); the Free plan without it
  // (the plan that has it on its tag).
  live_translate_status: () => (params.get("translate") === "unsupported" ? { available: false, reason: "platform" }
    : free ? { available: false, reason: "plan" } : { available: true, reason: null }),
  // "&translate=ended": a Live Translate session that ended on its own (core batch 5), its reason in the notice.
  translate_status: () => params.get("translate") === "ended"
    ? { mode: "game", app: "Valorant", locked: true, hidden: false, status: "ended", notice: null, partial: "", original: "", text: "" }
    : screen.startsWith("controls-translate") ? {
    mode: screen.endsWith("subtitles") ? "watch" : "game", app: "Valorant", locked: params.get("translate") !== "editing", hidden: params.get("translate") === "hidden",
    status: "live", notice: null, partial: "", hide_keys: mac ? "⌘⇧H" : "Ctrl+Shift+H", lock_keys: mac ? "⌘⇧T" : "Ctrl+Shift+T",
    original: screen.endsWith("subtitles") ? "" : "Necesitamos rotar al sitio B ahora mismo",
    text: screen.endsWith("subtitles") ? "We were never supposed to meet like this." : "We need to rotate to site B right now",
  } : null,
  screens_status: () => ({ supported: true, platform: mac ? "macos" : "windows", borderless: !mac, permission: true, inPlan: true, onServer: true }),
  screens_permission: () => true,
  input_devices: () => [
    { id: "default", name: "Microphone (Realtek Audio)", isDefault: !bluetooth, bluetooth: false },
    ...(bluetooth ? [{ id: "airpods", name: "AirPods Pro", isDefault: true, bluetooth: true }] : []),
  ],
  permissions_status: () => (mac
    ? {
        // "&older=1": the microphone was allowed before on this Mac and reads "not asked" now (D-120); "&reopen=1": Screen
        // Recording was switched on in System Settings while EchoLedger ran; "&reopen=2": and a reopen did not apply it.
        microphone: screen === "library-lost-mac" ? "denied" : onboarding || older || freshDay ? "unknown" : "allowed",
        // "&untold=1": this macOS lacks the privacy call, so system audio and Screen Recording read unknown (D-136).
        systemAudio: screen === "record-permission-mac" || onboarding ? "denied" : params.get("untold") === "1" ? "unknown" : "allowed",
        screen: onboarding ? "denied" : params.get("reopen") ? "reopen" : params.get("untold") === "1" ? "unknown" : "allowed",
        canTellNotAsked: params.get("untold") !== "1",
        reopenDidNotApply: params.get("reopen") === "2",
        browserAutomation: false,
        platform: "macos",
        missing: screen === "record-permission-mac" ? [NO_SYSTEM_AUDIO] : [],
        lost: screen === "library-lost-mac" || screen === "library-banners-mac" ? "macOS no longer lets EchoLedger use the microphone." : null,
        allowedBefore: older ? ["microphone"] : [],
      }
    : { microphone: "allowed", browserAutomation: false, platform: "windows", missing: [] }),
  // The last Mac check: on its own page, and on any Mac screen with "&maccheck=1" (Setup & health). Lines with values
  // come as the core sends them, with their English line and values (D-295).
  mac_check_last: () => screen === "settings-mac-check" || (mac && params.get("maccheck") === "1")
    ? {
        finishedAt: new Date().toISOString(),
        stopped: null,
        appVersion: "1.5.0",
        osVersion: "15.1",
        model: "Mac14,2",
        sentAt: new Date(Date.now() - 120_000).toISOString(),
        items: [
          { key: "macos_version", title: "macOS version", state: "ok", detail: "macOS 15.1: call audio works on this version.",
            sentence: { line: ":version: call audio works on this version.", values: { version: "macOS 15.1" } }, fix: null },
          { key: "microphone_permission", title: "Microphone permission", state: "ok", detail: "Allowed.", fix: null },
          { key: "system_audio_permission", title: "System audio permission", state: "off", detail: "Off. Without it a recording has your voice, not the other side of the call.", fix: { label: "Open System Settings", settings: "system_audio" } },
          // "&reopen=1": Screen Recording allowed while EchoLedger ran, with the step's own Quit & reopen.
          params.get("reopen") === "1"
            ? { key: "screen_permission", title: "Screen Recording permission", state: "limited", detail: "Allowed in System Settings. Quit and reopen EchoLedger to finish.", fix: { label: "Quit & reopen", settings: "screen", reopen: true } }
            : { key: "screen_permission", title: "Screen Recording permission", state: "ok", detail: "Allowed. macOS asks again about once a month: choose Allow to keep screen moments.", fix: null },
          { key: "microphone_test", title: "Microphone test", state: "ok", detail: "Heard your microphone (loudest about -28 dB).",
            sentence: { line: "Heard your microphone (loudest about :level).", values: { level: "-28 dB" } }, fix: null },
          { key: "system_audio_test", title: "System audio test", state: "off", detail: "Not tested: system audio is off for EchoLedger.", fix: { label: "Open System Settings", settings: "system_audio" } },
          { key: "meeting_apps", title: "Meeting apps", state: "ok", detail: "Installed: Zoom, Chrome, Safari. Not installed: Teams, WhatsApp, Edge, Arc. EchoLedger recognises all of them.",
            sentence: { line: "Installed: :installed. Not installed: :missing. EchoLedger recognises all of them.", values: { installed: ["Zoom", "Chrome", "Safari"], missing: ["Teams", "WhatsApp", "Edge", "Arc"] } }, fix: null },
          { key: "overlay_windows", title: "Captions and recording controls on screen", state: "ok", detail: "The captions and the recording controls are on screen, above other windows, in every Space and over full-screen meetings.", fix: null },
          { key: "screen_capture_test", title: "Screen moment test", state: "ok", detail: "One frame captured and thrown away. Nothing was stored.", fix: null },
        ],
      }
    : null,
  security_overview: () => ({ devices: [{ id: "d1", name: "Work laptop", platform: "windows", app_version: "1.3.0", last_seen_at: new Date().toISOString(), paired_at: null, current: true }, { id: "d2", name: "Pixel 9", platform: "android", app_version: "1.3.0", last_seen_at: new Date().toISOString(), paired_at: null, current: false }], events: [
    { id: 1, event: "sign_in", label: "Signed in", summary: "Signed in", actor: "device", device: "Work laptop", at: new Date(Date.now() - 3_600_000).toISOString() },
    { id: 2, event: "two_factor_on", label: "Two-step on", summary: "Two-step sign-in turned on", actor: "web", device: null, at: new Date(Date.now() - 86_400_000).toISOString() },
  ] }),
  retention_preview: ({ days, scope }: Args) => ({ days, scope, recordings: 17, bytes: 333_447_168, trash_days: 7 }),
  storage_info: () => ({ recordings_bytes: 812_000_000, recordings_count: 42, disk_free_bytes: 80_123_456_789, disk_total_bytes: 107_374_182_400, retention_days: 30 }),
  dictation_history: () => [{ at: new Date(Date.now() - 600_000).toISOString(), text: "Please send the signed proforma by Thursday, and copy Bilal on it." },
    { at: new Date(Date.now() - 3_600_000).toISOString(), text: "Meeting moved to 4 pm." }],
  marker_tags: () => ["Budget", "Decision", "Follow up"],
  recording_state: () => makeRecordingState({
    elapsedMs: 134_000,
    // "&note=1": a voice note (Pause, Stop and More only).
    ...(params.get("note") === "1" ? { mode: "mic_note" as const, sourceApp: "voice_note" } : { sourceApp: "whatsapp" }),
    language: "ur",
    bluetoothMic: bluetooth,
    // "controls-warning": the other side not being recorded (2.0.6), with the call choice's menu open over it.
    missing: screen === "controls-warning" ? [{ kind: "system_audio", sentence: "The other side isn't being recorded. Allow System Audio Recording for EchoLedger.", otherSide: "permission" }]
      // "controls-nosound": only silence from the computer's sound in the call's first 10 s while the call plays sound.
      : screen === "controls-nosound" ? [{ kind: "system_audio", sentence: "Can't hear your computer's sound. Allow System Audio Recording for EchoLedger, and check that the call's sound plays on this Mac.", otherSide: "no_sound" }]
      : screen === "controls-permission" ? [NO_SYSTEM_AUDIO] : screen === "controls-nothing" ? [{ kind: "microphone", sentence: NOTHING_TO_RECORD }, { kind: "system_audio", sentence: NOTHING_TO_RECORD }] : [],
    deviceNote: screen === "controls-device" ? { text: "Microphone changed to AirPods Pro. Still recording.", warning: false }
      // "controls-follow" (Windows 10): their voice now comes from the headset the call app plays on, the core's 3 s line in
      // the app's language ("&applang=ur": Urdu, the device's name isolated as the core's words.rs does).
      : screen === "controls-follow" ? { text: FOLLOWED_LINE, warning: false, followed: true, name: FOLLOWED_DEVICE } : null,
    // "At the start of the call": the banner beside the pill. No choice is made yet: nothing on the menu is ticked.
    startBanner: screen === "controls-banner",
    // "controls-reminder" (PR-H07): "Let them know you're recording" by the pill as a call starts recording.
    consentReminder: screen === "controls-reminder",
    callChoice: null,
    // `&screens=on|permission` (MOM-01a): screen moments on with three kept, or held for the macOS permission;
    // `off` (SCR-01): turned off for this recording (a meeting started by hand), `excluded`: on but held for an
    // excluded app on screen.
    screens: params.get("screens") === "on" ? { on: true, reason: null, count: 3 }
      : params.get("screens") === "permission" ? { on: false, reason: "permission", count: 0 }
      : params.get("screens") === "off" ? { on: false, reason: "you", count: 0 }
      : params.get("screens") === "excluded" ? { on: false, reason: "excluded_app", count: 3 } : null,
    // `&screensauto=off` (MOM-01b): "Capture slides automatically" turned off for this meeting's app.
    screensAuto: params.get("screensauto") === "off" ? false : undefined,
    defaultChoice: "transcribe",
    // `&assist=on|running`: Live Assist is on for the person during this call, so the pill and the captions show their
    // Live Assist button (`running`: a session runs and the button shows its card).
    ...(params.get("assist") ? { assistButton: true, assistRunning: params.get("assist") === "running" } : {}),
  }),
  // The after-call window (the call choice), one thing at a time: the card (with its first-time line on
  // "controls-card"), a confirmation, the grouped card, or "Always do this?". Each stays for the picture.
  // "&ux12=0|1" (UX-12): Ali's 2:38 call ("&long=1": a long name), as the core sends it with the small card off or on
  // (`compact`); "&held=1": the core holding the card while the mouse is over it.
  after_call_state: () => {
    const state = afterCallState();
    return ux12 === "1" ? { ...state, hint: false, compact: true } : state;
  },
  // The small card asks for the height it drew (Urdu, a larger text size): the window grows to it as the core grows
  // it (overlay::fit_review_to: never smaller, at most 480), its CSS px the window's points here.
  call_card_fit: ({ needed }) => {
    const review = document.querySelector<HTMLElement>("[data-screens-review]");
    if (review) review.style.height = `${Math.min(Math.max(Number(needed), review.offsetHeight), 480)}px`;
    return null;
  },
  // Card v2 says how tall its card needs to be (overlay/follow.rs), ⋯ open a need of its own: kept for
  // scripts/followCard.mjs, which sizes the window to the taller as the core does.
  assist_card_fit: ({ needed, menu }) => {
    (window as unknown as { __assistNeeded?: number }).__assistNeeded = Math.max(Number(needed), Number(menu ?? 0));
    return null;
  },
  // "&anchor=left|right" (UX-12): the pill near that side of its screen, drawn against that side of its window, as the
  // core tells it (overlay::pill_anchor_now); otherwise none, and the pill is drawn in the middle of its window.
  pill_anchor: () => (params.get("anchor") === "left" || params.get("anchor") === "right" ? { up: false, side: params.get("anchor") } : null),
  privacy_status: () => privacyStatus(),
  // CA-A4: every window's own toggle, as the core answers it with ca_privacy_v2 in uiflags (the launch's flags have it):
  // private while a call or a recording is on, else the main window is visible. "&share=private" or "&share=visible": that,
  // during a call.
  privacy_window_share: ({ which }) => {
    const asked = params.get("share");
    if (!asked && !flagOn("ca_privacy_v2")) return null;
    const name = (which as string | null) ?? (screen.startsWith("controls-assist") ? "card" : screen.startsWith("controls") ? "captions" : "main");
    const inCall = !!asked || controls || !!(commands.app_status({}) as { recording: unknown }).recording;
    const shown = asked ? asked === "visible" : name === "main" && !inCall;
    // V23-11: "share=account": private by the account's switch (the reason line); the captions shown by the person.
    const account = params.get("share") === "account";
    if (account && name === "captions" && screen.startsWith("settings")) {
      return {
        which: name, shown: true, inCall: true, chosen: true, toggle: true, v2: true, state: "shown", line: "visible",
        lineWords: "Visible · others can see this in screen shares and recordings", badge: "Shown in screen shares", switchLabel: "Hide this window from screen shares",
      };
    }
    return {
      ...(account ? { reason: "account", reasonWords: "Set for your account" } : {}),
      which: name, shown, inCall, chosen: !!asked && shown, toggle: true, v2: true, state: shown ? "shown" : "hidden",
      line: shown ? "visible" : "private",
      lineWords: shown ? "Visible · others can see this in screen shares and recordings" : "Private · only you can see this",
      badge: shown ? "Shown in screen shares" : "Hidden from screen shares",
      switchLabel: shown ? "Hide this window from screen shares" : "Show this window in screen shares",
    };
  },
  // V23-11: the pill's Show in screen shares › (the four windows), with ca_privacy_v2 only.
  privacy_share_windows: () => (flagOn("ca_privacy_v2") ? {
    windows: ["main", "pill", "captions", "card"].map((which) => ({ which, shown: params.get("share") === "visible", open: which !== "card" || screen.startsWith("controls-assist"), held: true })),
    line: "Unticked windows are private", names: flagOn("ca_names"),
  } : null),
  privacy_concealed: () => false,
  privacy_diagnostics: () => "",
  share_check_card: () => null,
  share_check_run: () => ({
    result: shareResult,
    reason: shareResult === "error" ? "permission_missing" : null,
    methods: mac ? [{ method: "sck", result: shareResult, reason: shareResult === "error" ? "permission_missing" : null }]
      : [{ method: "wgc", result: shareResult, reason: null }, { method: "dxgi", result: shareResult, reason: null }],
    system: mac ? "macOS 27.3" : "Windows 11 24H2",
    at: new Date().toISOString(),
    picture: shareResult === "error" ? null : capturedScreen(shareResult === "fail"),
    width: 960,
    height: 600,
    testArea: shareResult === "error" ? null : [303 / 960, 230 / 600, 165 / 960, 112 / 600],
    controlArea: shareResult === "error" ? null : [492 / 960, 230 / 600, 165 / 960, 112 / 600],
  }),
  subscribe_captions: ({ onEvent }) => {
    captions = onEvent as typeof captions;
  },
  "plugin:app|version": () => "1.3.0",
};

// `window.startCall()` (UX-05's pictures of the panel's status line): a Zoom call records from then on, 1:40 in, after
// the window has its design (a recording at the start would hold the design back: useUiFlags).
let callFromNow = false;
const plainStatus = commands.app_status;
commands.app_status = (args) => (callFromNow
  ? { ...(plainStatus(args) as object), recording: makeRecording({ sourceApp: "zoom", backend: "core_audio_tap" }), elapsedMs: 100_000 } : plainStatus(args));
(window as unknown as { startCall: () => Promise<void> }).startCall = async () => {
  callFromNow = true;
  const { emit } = await import("@tauri-apps/api/event");
  await emit("app:status", commands.app_status({}));
};

// STO-C: the person's storage (contract 2.0.0-al), `&storage=normal|near|urgent|full|unlimited`: the status and Settings ›
// Storage say it (the banner shows from near up), Free up space previews 12 old recordings, 2 large imports and the Trash,
// and at full two recordings wait on this computer ("&uploads=held" lists them in the Library). `&audiotrash=1`: the
// opened recording's audio is in the Trash (Restore audio puts it back). `&storagedays=0`: the plan keeps nothing here
// while full (the safety net off). `&addons=1`: the plan takes add-ons, +1 GB runs now and +5 GB starts next month
// (Settings › Storage's Extra storage). Older servers (no `&storage`) say nothing.
const storageScene = params.get("storage");
if (storageScene) {
  const GiB = 1024 ** 3;
  const MiB = 1024 ** 2;
  const unlimitedHere = storageScene === "unlimited";
  // With the plans below Business (`&plandown=1`), the storage is the Business plan's as its entitlements say it: 30 GB
  // of its 100 GB, more than Pro's 20 (the move's "what changes" over Pro's storage first).
  const onBusiness = planDown && !unlimitedHere;
  const onPro = newServer && !onBusiness && planParam !== "free";
  const used = onBusiness ? 30 : { normal: 0.8, near: 1.8, urgent: 1.9, full: 2, unlimited: 41.3 }[storageScene] ?? 0.8;
  const level = { normal: "ok", near: "warning", urgent: "urgent", full: "full", unlimited: "ok" }[storageScene] ?? "ok";
  const addonsHere = params.get("addons") === "1";
  const day = (months: number) => { const d = new Date(); d.setMonth(d.getMonth() + months, 1); return d.toISOString(); };
  const running = { id: 1, name: "+1 GB", bytes: GiB, period: "month", starts_at: day(0), ends_at: day(1) };
  const upcoming = { id: 2, name: "+5 GB", bytes: 5 * GiB, period: "month", starts_at: day(1), ends_at: day(2) };
  // The plan's 2 GB (Business's 100, Pro's 20 with `&server=new`), and the running add-on's 1 GB on top.
  const total = (onBusiness ? 100 : onPro ? 20 : 2) + (addonsHere ? 1 : 0);
  const space = {
    used_bytes: Math.round(used * GiB), total_bytes: unlimitedHere ? null : total * GiB, free_bytes: unlimitedHere ? null : Math.max(0, Math.round((total - used) * GiB)),
    percent: unlimitedHere ? null : Math.round((used / total) * 100), level, hours_left: unlimitedHere ? null : Math.max(0, ((total - used) * 1024) / 14),
    bytes_per_hour: 14 * MiB,
    breakdown: { audio: Math.round(used * 0.78 * GiB), screens: Math.round(used * 0.12 * GiB), files: Math.round(used * 0.06 * GiB), trash: Math.round(used * 0.04 * GiB) },
    plan: unlimitedHere ? { key: "business", name: "Business", storage_bytes: null }
      : onBusiness ? { key: "business", name: "Business", storage_bytes: 100 * GiB }
        : onPro ? { key: "pro", name: "Pro", storage_bytes: 20 * GiB } : { key: "free", name: "Free", storage_bytes: 2 * GiB },
    bonus_bytes: 0, addon_bytes: addonsHere ? GiB : 0, addons_allowed: addonsHere, addons: addonsHere ? [running] : [], full_device_days: Number(params.get("storagedays") ?? 7), levels: { notice: 80, warning: 90, urgent: 95, full: 100 }, text: "",
  };
  const held = storageScene === "full" ? { count: 2, bytes: 140 * MiB } : { count: 0, bytes: 0 };
  const items = {
    old_audio: { count: 12, bytes: Math.round(1.1 * GiB), frees_now: false, permanent: false },
    large_imports: { count: 2, bytes: 300 * MiB, frees_now: false, permanent: false },
    empty_trash: { count: 4, bytes: 30 * MiB, frees_now: true, permanent: true },
  };
  const statusBefore = commands.app_status;
  // With `&keep=1` the storage says the person's own days (2.0.0-ao), following Keep recordings for; else none (older).
  const spaceNow = () => (retention ? { ...space, retention_days: retention.effective_days } : space);
  commands.app_status = (args) => ({ ...(statusBefore(args) as object), storage: spaceNow(), storageHeld: held });
  commands.storage_space = () => spaceNow();
  commands.storage_addons = () => (addonsHere ? { allowed: true, active: [running], upcoming: [upcoming] } : { allowed: false, active: [], upcoming: [] });
  // The pill while recording says the storage from urgent up; `&pillblocked=1`: nothing records, and the core's
  // "pill:blocked" (window.fixtureEmit) shows a call not recorded for full storage.
  const stateBefore = commands.recording_state;
  commands.recording_state = (args) => (params.get("pillblocked") === "1" ? { ...(stateBefore(args) as object), active: false }
    : { ...(stateBefore(args) as object), storage: level === "urgent" || level === "full" ? level : null });
  commands.storage_open_free_up = () => null;
  commands.storage_free_up = (args) => ({ preview: (args.request as { preview: boolean }).preview, items, total: { count: 18, bytes: items.old_audio.bytes + items.large_imports.bytes + items.empty_trash.bytes }, storage: space });
}
if (params.get("uploads") === "held") {
  const since = new Date(Date.now() - 2 * 86_400_000).toISOString();
  commands.upload_list = () => [
    { id: "u-full1", sourceApp: "zoom", title: "Client onboarding call", startedAt: since, durationMs: 2_820_000, state: "storage_full", lastError: null, attempts: 0, imported: false, progress: null, heldFor: null, storageFullAt: since },
    { id: "u-full2", sourceApp: "whatsapp", title: null, startedAt: new Date(Date.now() - 3_600_000).toISOString(), durationMs: 540_000, state: "storage_full", lastError: null, attempts: 0, imported: false, progress: null, heldFor: null, storageFullAt: new Date(Date.now() - 3_600_000).toISOString() },
  ] satisfies UploadItem[];
}
// The claim step: `&uploads=claim`, three recordings made on this computer before this sign-in (no account on this server
// was known then), on the Library's row in Waiting for another account with Add to the account signed in, Keep waiting
// and Delete; Add, Keep waiting and Delete are answered as the core does.
if (params.get("uploads") === "claim") {
  const at = (days: number, hour: number) => { const d = new Date(); d.setDate(d.getDate() - days); d.setHours(hour, 15, 0, 0); return d.toISOString(); };
  const made = (id: string, sourceApp: string, startedAt: string, durationMs: number): UploadItem => (
    { id, sourceApp, title: null, startedAt, durationMs, state: "queued", lastError: null, attempts: 0, imported: false, progress: null, heldFor: "server.example.test", claimable: true });
  let claimed = false;
  commands.upload_list = () => (claimed ? [] : [made("u-before1", "whatsapp", at(3, 10), 420_000), made("u-before2", "zoom", at(1, 16), 1_860_000), made("u-before3", "phone_call", at(0, 9), 240_000)]);
  commands.upload_claim_state = () => (claimed ? null : { addTo: ACCOUNT.email, hidden: false, account: `fixture-sign-in ${ACCOUNT.email}`, ids: ["u-before1", "u-before2", "u-before3"] });
  commands.upload_claim = () => { claimed = true; return 3; };
  commands.upload_claim_keep_waiting = () => null;
  commands.upload_discard = () => null;
}
// From the file to the finished recording (DS-11): `&uploads=way`, and `window.wayTo(uploads, recordings)` plays the
// core's queue and the server's recordings of those files into the window, beside the sample ones, as the core says them
// (scripts/onTheWay.mjs).
if (params.get("uploads") === "way") {
  let queue: UploadItem[] = [];
  let own: LibraryItem[] = [];
  const listBefore = commands.library_list;
  const both = (args: Args) => [...own, ...(listBefore(args) as LibraryItem[]).filter((i) => !own.some((o) => o.id === i.id))];
  commands.upload_list = () => queue;
  commands.library_list = both;
  commands.library_refresh = both;
  const statusBefore = commands.app_status;
  commands.app_status = (args) => ({ ...(statusBefore(args) as object), pendingUploads: queue.filter((u) => ["queued", "uploading", "verifying"].includes(u.state)).length,
    failedUploads: queue.filter((u) => u.state === "failed").length });
  (window as unknown as { wayTo: (uploads: UploadItem[], recordings: LibraryItem[]) => Promise<void> }).wayTo = async (uploads, recordings) => {
    queue = uploads;
    own = recordings;
    const { emit } = await import("@tauri-apps/api/event");
    await emit("app:status", commands.app_status({}));
    await emit("library:updated", null);
    await emit("uploads:changed", queue);
  };
}
if (params.get("audiotrash") === "1") {
  const binned = (list: unknown) => (list as { id: string }[]).map((i) => (i.id === opened ? { ...i, audio_deleted_at: new Date(Date.now() - 86_400_000).toISOString() } : i));
  const listBefore = commands.library_list;
  const refreshBefore = commands.library_refresh;
  commands.library_list = (args) => binned(listBefore(args));
  commands.library_refresh = (args) => binned(refreshBefore(args));
  commands.session_audio_restore = () => ({ ...(listBefore({}) as { id: string }[]).find((i) => i.id === opened), audio_deleted_at: null });
}

// "&assistant=1" (V23-22): the Assistant page with Get ready. Coming up holds an interview prep with its boxes filled
// (a typed job post, a CV of 2 pages, a voice note) and a client meeting already prepared ("Here's what I understood");
// the plan has its Get ready limits and tiers; the mic sends a voice note's level every half second. With "&rec=1" the
// Zoom call is 2:15 in. "&prepstate=building" shows Get ready still running.
if (params.get("assistant") === "1") {
  const urdu = accountLanguage === "ur";
  const now = Date.now();
  const iso = (ms: number) => new Date(now + ms).toISOString();
  const base = {
    title: "", counterpart: "", company: "", project_id: null, goals: "", done: "", not_done: "", to_discuss: "", instructions: "", hint_level: "natural",
    mode: "balanced", language_help: "off", scheduled_at: null, status: "scheduled", documents: [], my_name: "Ayesha", use_project: true, keep: null,
    // As the server sends a prep that hasn't been through Get ready.
    prep: { status: "none", tier: null, model: null, built_at: null, error: null, notice: null, corrections_used: 0, corrections_left: 3 },
    limits: null, created_at: iso(-5 * 86_400_000), updated_at: iso(-5 * 86_400_000),
  };
  const item = (over: Record<string, unknown>) => ({
    id: "i", section: "job", kind: "text", name: null, mime: null, size_bytes: null, pages: null, duration_ms: null, library_file_id: null, language: null,
    status: "ready", error: null, edited: null, position: 0, text: null, ...over,
  });
  const english = "Weekly call with Bilal at Kestrel Foods. Guest checkout is due Friday; payments wait for the API keys.";
  const result = { summary: urdu ? "کیسٹرل فوڈز کے بلال کے ساتھ ہفتہ وار کال۔ گیسٹ چیک آؤٹ جمعہ تک دینا ہے؛ پیمنٹس API کیز کے انتظار میں ہیں۔" : english, summary_en: english };
  const PREPS: Record<string, Record<string, unknown>> = {
    "p-int": {
      ...base, id: "p-int", meeting_type: "interview", title: "Frontend developer", company: "Kestrel Labs", scheduled_at: iso(26 * 3600_000), status: "armed",
      items: [
        item({ id: "a1", section: "job", text: "Frontend developer (React). 2+ years. Lahore, on site. Testing with Jest. Good English." }),
        item({ id: "a2", section: "cv", kind: "file", name: "Ayesha Khan CV.pdf", mime: "application/pdf", pages: 2, library_file_id: "cv1" }),
        item({ id: "a3", section: "cv", kind: "voice", duration_ms: 42_000, position: 1, text: "Main ne do online shops banayi hain, ek Next.js mein. Payments JazzCash se." }),
      ],
    },
    "p-client": {
      ...base, id: "p-client", meeting_type: "existing_client", title: "Kestrel Foods weekly", counterpart: "Bilal Usmani", scheduled_at: iso(3 * 3600_000),
      // "&voicewords=1": a server that reads a spoken answer's words without keeping a voice note (the quick questions' mic).
      limits: params.get("voicewords") === "1" || params.get("voicewords") === "off" ? { voice_words: true } : null,
      items: [
        item({ id: "b1", section: "client_asked", text: "Guest checkout by Friday, and the estimate for phase two." }),
        item({ id: "b2", section: "my_work", text: "Login done. Payments 70%. Waiting for the API keys." }),
      ],
      prep: {
        status: params.get("prepstate") === "building" ? "building" : "ready", tier: "standard", model: null, built_at: iso(-600_000), error: null, notice: null,
        corrections_used: 1, corrections_left: 2,
        result: {
          ...result,
          // In the summary's language: an Urdu window's prep has its bullets in Urdu too.
          asked: urdu ? ["جمعہ تک گیسٹ چیک آؤٹ", "فیز ٹو کا تخمینہ"] : ["Guest checkout by Friday", "Estimate for phase two"],
          done: urdu ? ["لاگ اِن", "پروڈکٹ کے صفحات"] : ["Login", "Product pages"],
          not_done: [urdu ? { item: "پیمنٹس", status: "70%", reason: "API کیز کا انتظار ہے", date: "جمعہ" } : { item: "Payments", status: "70%", reason: "Waiting for the API keys", date: "Friday" }],
          opening: "Hi Bilal. Quick update: login is done and payments are at 70%. Guest checkout is on track for Friday once the API keys come.",
          questions: [
            { q: "When will payments be live?", answer: "Two days after the API keys arrive. I will test on staging the same day." },
            { q: "Can we add guest checkout?", answer: "Yes, by Friday. It needs one more screen and a test order." },
          ],
          ask_them: ["Can you send the API keys today?"],
          missing_info: [{ key: "price", question: "What price did you give for phase two?" }],
        },
      },
    },
    "p-done": { ...base, id: "p-done", meeting_type: "interview", title: "Mock interview", status: "done", scheduled_at: iso(-2 * 86_400_000), items: [] },
    "p-draft": { ...base, id: "p-draft", meeting_type: "general", title: "Landlord about the deposit", status: "draft", items: [], updated_at: iso(-3_600_000) },
    // Untitled, with only a file in it: its row is named by its kind and the file.
    "p-cv": {
      ...base, id: "p-cv", meeting_type: "interview", status: "draft", updated_at: iso(-86_400_000),
      items: [item({ id: "c1", section: "cv", kind: "file", name: "Ayesha Khan CV.pdf", mime: "application/pdf", pages: 2, library_file_id: "cv1" })],
    },
    "p-new": { ...base, id: "p-new", meeting_type: "interview", status: "draft", items: [] },
  };
  const read = (id: string) => PREPS[id] ?? PREPS["p-new"];
  // The list carries the bubbles without their words (AssistPrepController@index).
  const strip = (p: Record<string, unknown>) => ({ ...p, items: ((p.items ?? []) as Record<string, unknown>[]).map((i) => ({ ...i, text: null })) });
  // As the server lists them (AssistPrepController@index, 1.10.2): with no status what is coming up (armed, scheduled,
  // and drafts with something in them; never a done prep or an empty draft), else only that status's.
  const coming = (p: Record<string, unknown>) => p.status === "armed" || p.status === "scheduled"
    || (p.status === "draft" && (String(p.title ?? "").trim() !== "" || ((p.items as unknown[] | undefined)?.length ?? 0) > 0));
  commands.assist_preps_list = ({ status }) => Object.values(PREPS).filter((p) => (status == null ? coming(p) : p.status === status)).map(strip);
  commands.assist_prep_get = ({ prepId }) => read(String(prepId));
  commands.assist_prep_save = () => strip(PREPS["p-new"]);
  commands.assist_prep_set_fields = ({ prepId }) => read(String(prepId));
  commands.assist_prep_prepare = ({ prepId }) => ({ ...read(String(prepId)), prep: { ...(PREPS["p-client"].prep as object), status: "building", result: null } });
  commands.assist_schedule = ({ prepId }) => ({ ...strip(read(String(prepId))), status: "armed" });
  commands.assist_prep_delete = ({ id }) => {
    delete PREPS[String(id)];
    return null;
  };
  commands.assist_answer_language = () => null;
  commands.assist_library_list = () => [{ id: "cv1", kind: "cv", name: "Ayesha Khan CV.pdf", mime: "application/pdf", size_bytes: 182_000, pages: 2, language: "en", status: "ready", error: null, created_at: iso(-30 * 86_400_000) }];
  let ticking: number | null = null;
  commands.voice_note_start = () => {
    let seconds = 0;
    ticking = window.setInterval(async () => {
      seconds += 0.5;
      const { emit } = await import("@tauri-apps/api/event");
      void emit("voice_note:level", { level: 0.08 + 0.07 * Math.abs(Math.sin(seconds)), seconds: Math.floor(seconds) });
    }, 500);
    return null;
  };
  commands.voice_note_cancel = () => {
    if (ticking !== null) window.clearInterval(ticking);
    return null;
  };
  // Check my setup (V23-27): both meters move with the core's local levels; "&setup=pass", "&setup=fail" (the microphone
  // too quiet, a Mac that may not hear its sound) or "&setup=echo" (both heard, the speakers heard in the microphone)
  // answers after 1.5 s; otherwise it runs on.
  commands.assist_setup_check = () => new Promise((done) => {
    let at = 0;
    const meters = window.setInterval(async () => {
      at += 1;
      const { emit } = await import("@tauri-apps/api/event");
      void emit("assist:setup_level", [0.12 + 0.08 * Math.abs(Math.sin(at / 2)), 0.16 + 0.06 * Math.abs(Math.cos(at / 3))]);
    }, 100);
    const results: Record<string, object> = {
      pass: { me: "heard", them: "heard", echo: false, headphones: true, platform: "macos", stopped: false },
      fail: { me: "quiet", them: "not_allowed", echo: false, headphones: false, platform: "macos", stopped: false },
      echo: { me: "heard", them: "heard", echo: true, headphones: false, platform: "macos", stopped: false },
    };
    const answer = results[params.get("setup") ?? ""];
    if (!answer) return;
    window.setTimeout(() => {
      window.clearInterval(meters);
      done(answer);
    }, 1500);
  });
  commands.assist_setup_check_stop = () => null;
  // The core's own run numbers (assist_setup_check_start): 1, 2, …
  let setupRuns = 0;
  commands.assist_setup_check_start = () => ++setupRuns;
  // A quick question's spoken answer: only its words come back (POST …/voice-words). "&voicewords=off": the server
  // can't hear spoken words now (503 voice_not_set_up), so the question says to type.
  commands.voice_note_words = () => {
    if (ticking !== null) window.clearInterval(ticking);
    if (params.get("voicewords") === "off") return Promise.reject({ code: "voice_not_set_up", status: 503, text: "Voice notes are not set up." });
    return urdu ? "قیمت 1,20,000 روپے بتائی تھی۔" : "I said 120,000 rupees for phase two.";
  };
  const tiers = free ? ["light"] : pro ? ["light", "standard"] : ["light", "standard", "best"];
  // The Call Assistant's counts a month as Admin › Plans has them by default (CA-A10, docs/API_ASSIST.md "Tiers and
  // counts per person"): Get ready 3 / 30 / 100, Go deeper 0 (Free's upgrade line) / 30 / 100 and screen help's looks
  // 5 / 60 / 200 on Free / Pro / Business; never more used than the limit.
  const counts = (key: string) => key === "free" ? { get_ready: 3, go_deeper: 0, screen_looks: 5 } : key === "pro" ? { get_ready: 30, go_deeper: 30, screen_looks: 60 }
    : { get_ready: 100, go_deeper: 100, screen_looks: 200 };
  commands.entitlements_get = () => {
    const e = entitlementsHere();
    if (!e) return e;
    const own = counts(free ? "free" : pro ? "pro" : "business");
    e.limits.get_ready = { limit: own.get_ready, used: free ? 1 : 4 };
    e.limits.go_deeper = { limit: own.go_deeper, used: free ? 0 : 12 };
    e.limits.screen_looks = { limit: own.screen_looks, used: free ? 1 : 4 };
    e.call_assistant = { tiers, features: free ? [] : pro ? ["screen_help"] : ["screen_help", "project_folder"], trial: null };
    e.prep_limits = { files: free ? 3 : 10, files_per_box: 5, voice_notes: free ? 3 : 10, voice_seconds: 180, file_mb: 20, photo_mb: 10, tiers, default_tier: "light" };
    // Each plan's card carries its own Call Assistant counts, tiers and features, for the plan being looked at.
    e.plans = e.plans.map((p) => ({
      ...p, limits: { ...p.limits, ...counts(p.key) },
      call_assistant: p.key === "free" ? { tiers: ["light"], features: [] } : p.key === "pro" ? { tiers: ["light", "standard"], features: ["screen_help"] } : { tiers: ["light", "standard", "best"], features: ["screen_help", "project_folder"] },
    }));
    return e;
  };
  const statusBefore = commands.app_status;
  commands.app_status = (args) => {
    const st = statusBefore(args) as { recording: { startedAt: string } | null };
    return st.recording ? { ...st, elapsedMs: 135_000, paused: false, recording: { ...st.recording, startedAt: iso(-135_000) } } : st;
  };
}

// "&coldstart=<ms>": the main window at a cold start (the core's ui_heard). The core answers everything off and
// `ui_heard: false` until its first config read ends, that many ms after the window first asks, then announces the
// address's uiflags with `ui:flags` (heard). Those flags are then the server's, not the development override: the address
// loses them before the app reads it. `window.flagsAsked` says the window has asked.
const coldStart = params.get("coldstart");
if (coldStart !== null) {
  const on = (params.get("uiflags") ?? "").split(",").filter(Boolean);
  let heard = false;
  let asked = false;
  const answer = () => ({ ui_flags: heard ? Object.fromEntries(on.map((n) => [n, true])) : {}, ui_classic: false, ui_design: null, ui_heard: heard });
  commands.ui_flags = () => {
    if (!asked) {
      asked = true;
      (window as unknown as { flagsAsked: boolean }).flagsAsked = true;
      window.setTimeout(async () => {
        heard = true;
        const { emit } = await import("@tauri-apps/api/event");
        await emit("ui:flags", answer());
      }, Number(coldStart));
    }
    return answer();
  };
  const address = new URL(location.href);
  address.searchParams.delete("uiflags");
  history.replaceState(null, "", address);
}

// People & projects where Projects was (md_people), answered as the server does. "&people=failed|none".
if (flagOn("md_people")) Object.assign(commands, peopleCommands(params.get("people")));

mockWindows(recordingWindow ? `recording-${opened}` : "main");
mockIPC((cmd, args) => (commands[cmd] ?? (() => null))((args ?? {}) as Args), { shouldMockEvents: true });
window.addEventListener("beforeunload", () => clearMocks());
if (inPersonNow) {
  (window as unknown as { startInPerson: () => Promise<void> }).startInPerson = async () => {
    inPersonRecording = true;
    const { emit } = await import("@tauri-apps/api/event");
    await emit("app:status", commands.app_status({}));
  };
}

async function render() {
  // The Urdu and Arabic faces before the first picture, as the card's window does (src/lib/fonts.ts).
  void preloadArabicScriptFonts();
  const root = ReactDOM.createRoot(document.getElementById("root")!);
  if (recordingWindow) {
    // "&applang=ur": the main window speaks Urdu, as kept on this computer, so the recording's window speaks it too.
    if (params.get("applang") === "ur") localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" }));
    const { default: RecordingWindowApp } = await import("../../src/views/recording/RecordingWindowApp");
    root.render(<React.StrictMode><RecordingWindowApp /></React.StrictMode>);
    return;
  }
  if (!controls) {
    const { default: MainApp } = await import("../../src/views/main/MainApp");
    root.render(<React.StrictMode><MainApp /></React.StrictMode>);
    if (params.get("rec")) {
      const { emit } = await import("@tauri-apps/api/event");
      window.setTimeout(() => {
        recordingStarted = true;
        void emit("app:status", commands.app_status({}));
      }, 1500);
    }
    return;
  }
  if (screen.startsWith("controls-translate")) {
    const { default: TranslateOverlayApp } = await import("../../src/views/translate/TranslateOverlayApp");
    // The window itself (the screenshot's viewport is its size): the box over a game, the subtitles over a video.
    document.documentElement.dataset.window = "translate";
    document.body.style.background = screen.endsWith("subtitles") ? "#20242b" : "#3b4250";
    root.render(<TranslateOverlayApp />);
    return;
  }
  if (screen === "controls-assist") {
    // "&lang=ur": the main window keeps Urdu, so the card speaks it.
    if (params.get("lang") === "ur") localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" }));
    const { default: AssistApp } = await import("../../src/v2/assist/AssistApp");
    // The card's window itself (the screenshot's viewport is its size, 560 x 440), over a call's picture.
    document.documentElement.dataset.window = "assist";
    document.body.style.background = "#3b4250";
    root.render(<AssistApp />);
    return;
  }
  if (screen === "controls-assist-listening") {
    // The card's window the moment Live Assist turns on for a call, before the relay is ready and with nothing heard:
    // it says it listens and connects, Help me now ready. "&ready=1": the relay is ready. "&lang=ur": the card in Urdu.
    if (params.get("lang") === "ur") localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" }));
    const { default: AssistApp } = await import("../../src/v2/assist/AssistApp");
    const { emit } = await import("@tauri-apps/api/event");
    document.documentElement.dataset.window = "assist";
    document.body.style.background = "#3b4250";
    root.render(<AssistApp />);
    window.setTimeout(() => {
      void emit("assist:visibility", true);
      void emit("assist:message", { type: "started", session_id: "as-1", practice: false, mode: "balanced", meeting_type: null });
      void emit("assist:message", { type: "budget", seconds_left: 3600, seconds_total: 7200 });
      if (params.get("ready") === "1") {
        void emit("assist:message", { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced", "fast"], resumed: false, practice: false });
      }
    }, 600);
    return;
  }
  if (screen === "controls-assist-v2") {
    // CA-A2: the Call Assistant's card v2 (with ca_card_v2 in uiflags) mid-call: the session in its header, the question,
    // the answer with its key words tinted, the row. "&older=1" has two earlier answers folded; "&menu=1" opens ⋯;
    // "&waiting=1": a new question asked while I speak waits under its bar with Show (1.10.0 `new_question`);
    // "&lang=ur": the main window keeps Urdu. V23-33 (with ca_phone_view in uiflags): "&phone=takes" a relay that takes
    // Show on my phone, "&phone=offered" offered and the phone still to open, "&phone=on" the phone following the call.
    if (params.get("lang") === "ur") localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" }));
    // With ca_screen_help in uiflags (every Call Assistant flag on: CA_FLAGS_ON=1 node scripts/cardV2.mjs), screen help is
    // on for the call with the meeting's window picked, as such a call shows the card; "&window=editor" (cardV2.mjs's
    // answer-help and older-help): looking at the editor instead, with its key, no folder connected yet.
    if ((params.get("uiflags") ?? "").split(",").includes("ca_screen_help")) {
      const { OFF_STATE } = await import("../../src/v2/assist/screenHelp/screenHelp");
      commands.screen_help_state = () => (params.get("window") === "editor"
        ? { ...OFF_STATE, session_id: "as-1", on: true, supported: true, hotkey: "⌃⌥⌘L", window: { kind: "window", title: "OrderController.php — shop", app: "Visual Studio Code" } }
        : { ...OFF_STATE, session_id: "as-1", on: true, supported: true, window: { kind: "meeting", title: "Kestrel Foods call", app: "Google Meet" } });
    }
    const { default: AssistApp } = await import("../../src/v2/assist/AssistApp");
    const { emit } = await import("@tauri-apps/api/event");
    // V23-21 "&free=1": Free on a 1.10.1 relay (Go deeper shows, its press answers with the plan's line), the plans on
    // offer with their tiers; window.__planHint() sends the relay's upgrade_hint. "&panel=1": screen help's panel open.
    const freePlan = params.get("free") === "1";
    if (freePlan) {
      commands.entitlements_get = () => {
        const e = sampleEntitlements("free");
        e.plans = e.plans.map((p) => ({ ...p, call_assistant: p.key === "free" ? { tiers: ["light"], features: [] } : p.key === "pro" ? { tiers: ["light", "standard"], features: ["screen_help"] } : { tiers: ["light", "standard", "best"], features: ["screen_help", "project_folder"] } }));
        return e;
      };
      (window as unknown as { __planHint: () => Promise<void> }).__planHint = () => emit("assist:message", { type: "upgrade_hint", code: "tier_locked", tier: "standard" });
    }
    if (params.get("panel") === "1") {
      const { OFF_STATE } = await import("../../src/v2/assist/screenHelp/screenHelp");
      commands.screen_help_state = () => ({ ...OFF_STATE, session_id: "as-1", on: true, permission: true, supported: true });
    }
    document.documentElement.dataset.window = "assist";
    document.body.style.background = "#3b4250";
    root.render(<AssistApp />);
    const answer = (id: string, turn: string, text: string) => [
      { type: "suggestion_start", suggestion_id: id, turn_id: turn, kind: "answer", speculative: false, replaces: null, mode: "balanced", model: "claude-haiku-5-5", draft: false },
      { type: "token", suggestion_id: id, text },
      { type: "suggestion_end", suggestion_id: id, status: "done" },
    ];
    window.setTimeout(() => {
      void (async () => {
        await emit("assist:visibility", true);
        const messages: unknown[] = [
          { type: "started", session_id: "as-1", practice: false, mode: "balanced", allowed_modes: ["balanced", "fast"], meeting_type: "existing_client",
            title: "Kestrel Foods call", source_app: "google_meet", started_at: new Date(Date.now() - 355_000).toISOString() },
          { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced", "fast"], resumed: false, practice: false,
            meeting_type: "existing_client", thinking: { level: "less", model: "claude-haiku-5-5", first_words_ms: { less: 800, medium: 1500, more: 3000, measured: false } },
            rewrites: freePlan ? ["regenerate", "shorter", "detailed", "translate"] : ["regenerate", "shorter", "detailed", "deeper", "translate"],
            ...(freePlan || params.get("phone") ? { features: [...(freePlan ? ["go_deeper", "plan_limits", "prep"] : []), ...(params.get("phone") ? ["me_speaking", "companion"] : [])] } : {}) },
          { type: "budget", seconds_left: 14_400, seconds_total: 18_000 },
        ];
        const phone = params.get("phone");
        if (phone === "offered" || phone === "on") messages.push({ type: "companion", offered: true, connected: phone === "on" });
        if (params.get("older") === "1") {
          messages.push({ type: "turn", turn_id: "t0", channel: "other", text: "Can you also add export to Excel?", final: true },
            ...answer("s0", "t0", "Sure, that's doable. It's not in this sprint, so I'd add it after ⟦payments⟧. It's about ⟦two days⟧ of work."),
            { type: "turn", turn_id: "t9", channel: "other", text: "How many users can the server handle?", final: true },
            ...answer("s9", "t9", "I don't want to guess that number. Let me run a quick ⟦load test⟧ and send you the exact figure ⟦today⟧."));
        }
        messages.push({ type: "turn", turn_id: "t1", channel: "other", text: "Why is the payment page still not done? You said last week.", final: true },
          ...answer("s1", "t1", "You're right, I said last week. The payment company changed their API, so I rebuilt the ⟦checkout⟧ part. It's about 70% done. It'll be ready by ⟦Thursday⟧ once I get the ⟦API keys⟧ from you."));
        if (params.get("waiting") === "1") {
          messages.push({ type: "turn", turn_id: "t2", channel: "other", text: "And what will the second phase cost?", final: true },
            { type: "new_question", suggestion_id: "s2", turn_id: "t2" },
            ...answer("s2", "t2", "The second phase is ⟦40,000 rupees⟧, the same rate as the first."));
        }
        for (const m of messages) await emit("assist:message", m);
      })();
    }, 600);
    return;
  }
  if (screen === "controls-assist-practice") {
    // V23-08: a practice on the card (card v2 with ca_card_v2 in uiflags, the card before it without): "Your turn ·
    // Question 2 of 8" with Next question at its end, the question, and its hint held back while the person is still
    // answering; "&answered=1": they have said their answer, so the hint shows; "&done=1": Practice done with Practice
    // again and Close; "&stopped=budget": stopped, this month's Practice time used up (Close only); "&stopped=parked":
    // the server ended it, parked (Practice again and Close). An ended practice has a short log: two answers with their
    // feedback, so its end shows what went well and the pace, against last time's filler words.
    // "&lang=ur": the main window keeps Urdu (the question is the relay's, in the prep's language).
    const urdu = params.get("lang") === "ur";
    if (urdu) localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" }));
    const ending = params.get("done") === "1" || !!params.get("stopped");
    localStorage.setItem("echoledger-practice-fillers", JSON.stringify({ pr1: 9 }));
    const { default: AssistApp } = await import("../../src/v2/assist/AssistApp");
    const { emit } = await import("@tauri-apps/api/event");
    document.documentElement.dataset.window = "assist";
    document.body.style.background = "#3b4250";
    root.render(<AssistApp />);
    window.setTimeout(() => {
      void (async () => {
        await emit("assist:visibility", true);
        const messages: unknown[] = [
          { type: "started", session_id: "as-p", practice: true, mode: "fast", allowed_modes: ["fast"], meeting_type: "interview", prep_id: "pr1",
            title: "Backend developer interview", source_app: null, started_at: new Date(Date.now() - 245_000).toISOString() },
          { type: "ready", session_id: "as-p", mode: "fast", requested_mode: "fast", allowed_modes: ["fast"], resumed: false, practice: true, meeting_type: "interview",
            thinking: { level: "less", model: "claude-haiku-5-5", first_words_ms: { less: 800, medium: 1500, more: 3000, measured: false } }, rewrites: ["regenerate", "shorter", "detailed", "translate"] },
          { type: "budget", seconds_left: 1_500, seconds_total: 1_800 },
          { type: "practice_question", question_id: "pq-2", turn_id: "q-2", index: 2, total: 8,
            text: urdu ? "آپ نے پچھلی نوکری میں سب سے مشکل مسئلہ کون سا حل کیا؟" : "Tell me about the hardest bug you fixed in your last job. What did you do?" },
          { type: "suggestion_start", suggestion_id: "h2", turn_id: "q-2", kind: "answer", speculative: false, replaces: null, mode: "fast", model: "claude-haiku-5-5", draft: false },
          { type: "token", suggestion_id: "h2", text: urdu
            ? "ایک ⟦ادائیگی⟧ کا مسئلہ بتائیں: کیا ہوا، آپ نے وجہ کیسے ڈھونڈی، اور ⟦نتیجہ⟧ کیا نکلا۔"
            : "Pick one real bug: what broke, how you found the ⟦cause⟧, and the ⟦result⟧. Keep it to a minute." },
          { type: "suggestion_end", suggestion_id: "h2", status: "done" },
          { type: "turn", turn_id: "m-4", channel: "me", text: urdu ? "میری پچھلی کمپنی میں ادائیگیاں دو بار کٹ رہی تھیں…" : "At my last company, payments were charged twice…", final: params.get("answered") === "1" || ending },
        ];
        if (ending) {
          const feedback = (n: number, good: string, fillers: number, words: number) => ({
            type: "practice_feedback", question_id: `pq-${n}`, attempt: 1, words, wpm: 128, fillers, english_fix: null, prepared_answer: null, good,
            tip: urdu ? "آخر میں ایک جملے میں نتیجہ بتائیں۔" : "End with the result in one sentence.", better_answer: "",
          });
          // Question 1 answered before question 2, and question 2's feedback after its answer.
          messages.splice(3, 0,
            { type: "practice_question", question_id: "pq-1", turn_id: "q-1", index: 1, total: 8, text: urdu ? "اپنے بارے میں بتائیں۔" : "Tell me about yourself." },
            { type: "turn", turn_id: "m-1", channel: "me", text: urdu ? "میں عائشہ ہوں…" : "I'm Ayesha…", final: true },
            feedback(1, urdu ? "پُرسکون اور گرمجوش شروعات۔" : "A calm, warm start.", 3, 90));
          messages.push(feedback(2, urdu ? "آپ نے نتیجہ صاف بتایا۔" : "You said the result clearly.", 6, 70));
        }
        if (params.get("done") === "1") messages.push({ type: "practice_done", asked: 8 }, { type: "ended", reason: "practice_done", message: null });
        const stopped = params.get("stopped");
        if (stopped) messages.push({ type: "ended", reason: stopped === "budget" ? "practice_budget" : "practice_parked", message: null });
        for (const m of messages) await emit("assist:message", m);
      })();
    }, 600);
    return;
  }
  if (screen === "controls-practice-card") {
    // V23-23: the practice card, for a relay that takes the beginner practice. "&state=levels": how they should ask;
    // "question": the question with Explain in Urdu and the hint's key words open (the script presses them);
    // "listening": listening with its time and the line that a pause is fine; "feedback": Good, Try, the pace and one
    // English fix, the better answer open; "end": Practice done; "stopped": stopped part-way, this month's Practice time
    // used up (API 2.0.0-ax). The voice here ends at once (no sound in pictures).
    const urdu = params.get("lang") === "ur";
    if (urdu) localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" }));
    localStorage.removeItem("echoledger-practice-level");
    localStorage.setItem("echoledger-practice-fillers", JSON.stringify({ pr1: 9 }));
    Object.defineProperty(window, "speechSynthesis", {
      configurable: true,
      value: { speak: (u: SpeechSynthesisUtterance) => window.setTimeout(() => u.onend?.(new Event("end") as SpeechSynthesisEvent), 30), cancel: () => undefined, getVoices: () => [] },
    });
    const { default: AssistApp } = await import("../../src/v2/assist/AssistApp");
    const { emit } = await import("@tauri-apps/api/event");
    document.documentElement.dataset.window = "assist";
    document.body.style.background = "#3b4250";
    root.render(<AssistApp />);
    const state = params.get("state") ?? "question";
    const q = (n: number, text: string, prepared = false) => ({ type: "practice_question", question_id: `pq-${n}`, turn_id: `q-${n}`, index: n, total: 8, text, prepared, follow_up: false, attempt: 1 });
    const me = (id: string, text: string) => ({ type: "turn", turn_id: id, channel: "me", text, final: true });
    const feedback = (n: number, over: Record<string, unknown>) => ({
      type: "practice_feedback", question_id: `pq-${n}`, attempt: 1, words: 96, wpm: 128, fillers: 2, english_fix: null, prepared_answer: null,
      good: urdu ? "آپ نے ایک اصل مثال دی اور بات واضح رکھی۔" : "You gave a real example and kept it clear.",
      tip: urdu ? "آخر میں ایک جملے میں نتیجہ بتائیں۔" : "End with the result in one sentence.",
      better_answer: "At my last job, payments were charged twice. I traced it to a retry with no idempotency key, added the key, and double charges stopped within a day.", ...over,
    });
    window.setTimeout(() => {
      void (async () => {
        await emit("assist:visibility", true);
        const messages: unknown[] = [
          { type: "started", session_id: "as-p", practice: true, mode: "fast", allowed_modes: ["fast"], meeting_type: "interview", prep_id: "pr1",
            title: "Backend developer interview", source_app: null, started_at: new Date(Date.now() - (state === "end" ? 14 * 60_000 : 245_000)).toISOString() },
          { type: "ready", session_id: "as-p", mode: "fast", requested_mode: "fast", allowed_modes: ["fast"], resumed: false, practice: true, meeting_type: "interview",
            features: ["prep", "prepared", "practice_feedback"], rewrites: ["regenerate", "shorter", "detailed", "translate"] },
        ];
        const bug = "Tell me about the hardest bug you fixed in your last job. What did you do?";
        if (state === "question" || state === "listening") {
          messages.push(q(2, bug),
            { type: "suggestion_start", suggestion_id: "h2", turn_id: "q-2", kind: "answer", speculative: false, replaces: null, mode: "fast", model: "claude-haiku-5-5", draft: false },
            { type: "token", suggestion_id: "h2", text: "Payments were charged twice. I found a ⟦retry⟧ with no ⟦idempotency key⟧, added it, and the ⟦double charges⟧ stopped.\nUrdu: وہ پوچھ رہے ہیں کہ پچھلی نوکری میں آپ نے سب سے مشکل خرابی کون سی ٹھیک کی، اور کیسے۔" },
            { type: "suggestion_end", suggestion_id: "h2", status: "done" });
        }
        if (state === "feedback") {
          messages.push(q(2, bug), me("m-1", "At my last company payments were charged twice…"),
            feedback(2, { english_fix: urdu ? "\"I am working there since 2024\" → \"I've worked there since 2024\"" : "\"I am working there since 2024\" → \"I've worked there since 2024\"" }));
        }
        if (state === "end") {
          messages.push(
            q(1, "Tell me about yourself.", true), me("m-1", "I'm Ayesha…"), feedback(1, { good: urdu ? "پُرسکون اور گرمجوش شروعات۔" : "A calm, warm start.", fillers: 3, words: 90 }),
            q(2, bug), me("m-2", "Payments were charged twice…"), feedback(2, { good: urdu ? "آپ نے نتیجہ صاف بتایا۔" : "You said the result clearly.", fillers: 6, words: 70, english_fix: "x" }),
            q(3, "Why do you want to leave your current job?", true),
            { type: "practice_done", asked: 8 }, { type: "ended", reason: "practice_done", message: null });
        }
        if (state === "stopped") {
          messages.push(
            q(1, "Tell me about yourself.", true), me("m-1", "I'm Ayesha…"), feedback(1, { good: urdu ? "پُرسکون اور گرمجوش شروعات۔" : "A calm, warm start.", fillers: 3, words: 90 }),
            q(2, bug), { type: "ended", reason: "practice_budget", message: null });
        }
        for (const m of messages) await emit("assist:message", m);
      })();
    }, 600);
    return;
  }
  if (screen === "controls-assist-active") {
    // The card's window when a start made elsewhere (the pill's Assist now) is refused because a practice still runs:
    // the core's words and "End it and start this one", which starts that call's session again. "&lang=ur": the main
    // window keeps Urdu, so the card speaks it.
    if (params.get("lang") === "ur") localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" }));
    const { default: AssistApp } = await import("../../src/v2/assist/AssistApp");
    const { emit } = await import("@tauri-apps/api/event");
    document.documentElement.dataset.window = "assist";
    document.body.style.background = "#3b4250";
    root.render(<AssistApp />);
    window.setTimeout(() => {
      void emit("assist:visibility", true);
      void emit("assist:message", { type: "session_active", session_id: "as-practice", practice: true, text: "A Live Assist practice is already running for you on this computer.",
        action: "End it and start this one", again: { prep_id: null, client_ref: "rec-1", mode: "balanced", practice: false } });
    }, 600);
    return;
  }
  if (screen === "controls-assist-starting") {
    // The card's window while the server holds a start the person asked for back (CA-A9), before any session exists:
    // it says it is starting, with nothing to help with yet. "&then=active": another session was running after all, so
    // the same card asks to end it. "&lang=ur": the main window keeps Urdu, so the card speaks it.
    if (params.get("lang") === "ur") localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" }));
    const { default: AssistApp } = await import("../../src/v2/assist/AssistApp");
    const { emit } = await import("@tauri-apps/api/event");
    document.documentElement.dataset.window = "assist";
    document.body.style.background = "#3b4250";
    root.render(<AssistApp />);
    window.setTimeout(() => {
      void (async () => {
        await emit("assist:visibility", true);
        await emit("assist:message", { type: "stream_starting" });
        if (params.get("then") === "active") {
          // The core's own words (assist::live::active_message: its name as ca_names says, in the window's language).
          const names = (params.get("uiflags") ?? "").split(",").includes("ca_names");
          const line = `${names ? "Call Assistant" : "Live Assist"} is already running for you on another device.`;
          const text = params.get("lang") === "ur" ? (urCatalogue as Record<string, string>)[line] ?? line : line;
          await emit("assist:message", { type: "session_active", session_id: "as-other", practice: false, text,
            action: "End it and start this one", again: { prep_id: null, client_ref: "rec-1", mode: null, practice: false } });
        }
      })();
    }, 600);
    return;
  }
  if (screen === "controls-assist-lines") {
    // The card during a call (V23-27): "&view=silent", nothing from the other side yet; "&view=fix-mac" and
    // "&view=fix-windows", the same on a Mac (Fix it, then Try again) or on Windows (Fix it, choose the speakers);
    // "&view=notes", the connection down with Your notes; "&view=headphones", the speakers heard in the microphone.
    // "&lang=ur": the card speaks Urdu.
    if (params.get("lang") === "ur") localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" }));
    const { default: AssistApp } = await import("../../src/v2/assist/AssistApp");
    const { emit } = await import("@tauri-apps/api/event");
    document.documentElement.dataset.window = "assist";
    document.body.style.background = "#3b4250";
    root.render(<AssistApp />);
    const view = params.get("view");
    window.setTimeout(() => {
      void (async () => {
        await emit("assist:visibility", true);
        await emit("assist:message", { type: "started", session_id: "as-1", practice: false, mode: "balanced", allowed_modes: ["balanced"], meeting_type: "existing_client",
          title: "Mehran Foods weekly", source_app: "zoom", started_at: new Date(Date.now() - 95_000).toISOString(), prep_id: "p-client" });
        await emit("assist:message", { type: "notes", opening: "Hi Bilal. Quick update: login is done and payments are at 70%. Guest checkout is on track for Friday once the API keys come.",
          intro: null, stories: [{ title: "Checkout rebuild", line: "Pages load in half the time" }, { title: "The payment change", line: "Rebuilt in a week after their API changed" }],
          ask: ["Can you send the API keys today?", "Who signs off phase two?"] });
        await emit("assist:message", { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced"], resumed: false, practice: false,
          meeting_type: "existing_client", rewrites: ["regenerate", "shorter", "detailed", "deeper"], thinking: { level: "less", model: "claude-haiku-5-5", first_words_ms: { less: 800, medium: 1500, more: 3000, measured: true } } });
        if (view === "silent" || view === "fix-mac") await emit("assist:message", { type: "other_silent", on: true, can_retry: true });
        if (view === "fix-windows") await emit("assist:message", { type: "other_silent", on: true, can_retry: false });
        if (view === "notes") await emit("assist:message", { type: "offline", on: true });
        if (view === "headphones") await emit("assist:message", { type: "headphones" });
      })();
    }, 600);
    return;
  }
  if (screen === "controls-check-card") {
    const { default: ShareCheckWindow } = await import("../../src/views/sharecheck/ShareCheckWindow");
    // The card window itself, 640 x 360 (the screenshot's viewport).
    document.documentElement.dataset.window = "share-check-card";
    root.render(<ShareCheckWindow kind="card" />);
    return;
  }
  if (screen === "controls-dictation-refused") {
    const { default: DictationApp } = await import("../../src/views/dictation/DictationApp");
    const { emit } = await import("@tauri-apps/api/event");
    // The window's platform, as main.tsx sets it from window_appearance: the settings button says it in its words.
    document.documentElement.dataset.platform = mac ? "macos" : "windows";
    root.render(<div className="screens-canvas"><div className="screens-window" style={{ width: 320, height: 52 }}><DictationApp /></div></div>);
    // What the core sends when it refuses.
    window.setTimeout(() => {
      void emit("overlay:visibility", true);
      captions?.onmessage({ kind: "status", live: false, recording: false, provider: null, message: "The microphone is off for EchoLedger. Allow it in your computer's privacy settings." });
      void emit("dictation:state", { active: false, sounds: false, mode: "toggle", permission: "microphone" });
    }, 300);
    return;
  }
  if (screen === "controls-dictation-running" || screen === "controls-dictation-listening") {
    // The dictation capsule while it listens (PILL-06): its meter, its line (the shortcut that types, then the last words
    // heard) and the × that cancels it, at its window's size. "&lang=ur": the main window keeps Urdu, so the capsule
    // speaks it, right to left.
    if (params.get("lang") === "ur") localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" }));
    const { default: DictationApp } = await import("../../src/views/dictation/DictationApp");
    const { emit } = await import("@tauri-apps/api/event");
    document.documentElement.dataset.platform = mac ? "macos" : "windows";
    root.render(<div className="screens-canvas"><div className="screens-window" style={{ width: 320, height: 52 }}><DictationApp /></div></div>);
    window.setTimeout(() => {
      void emit("overlay:visibility", true);
      void emit("dictation:state", { active: true, sounds: false, mode: "toggle", permission: null, shortcut: "CommandOrControl+Shift+D" });
      void emit("dictation:level", 0.12);
      if (screen === "controls-dictation-running") {
        captions?.onmessage({ kind: "final", text: "Please send the signed proforma by Thursday," });
        captions?.onmessage({ kind: "partial", text: "and copy Bilal on it" });
      }
    }, 300);
    return;
  }
  // "&applang=ur": the main window speaks Urdu, as kept on this computer, so the pill speaks it too (its window keeps
  // its own left-to-right layout, as in the app).
  if (params.get("applang") === "ur") localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: "ur" }));
  // The floating windows side by side on one canvas: the recording pill, the after-call toast and chip, and the captions.
  const [{ default: PillApp }, { default: ReviewApp }, { default: OverlayApp }, { default: MicPromptApp }] = await Promise.all([
    import("../../src/views/pill/PillApp"), import("../../src/views/review/ReviewApp"), import("../../src/views/overlay/OverlayApp"),
    import("../../src/views/micprompt/MicPromptApp"),
  ]);
  const { emit } = await import("@tauri-apps/api/event");
  // What the core would send later (a kept screen…), for a screenshot script: `window.fixtureEmit(event, payload)`.
  (window as unknown as { fixtureEmit: typeof emit }).fixtureEmit = emit;
  // "&mic=…": the prompt's window alone, its own page as in the app (it sets its own direction, right to left in Urdu).
  if (params.get("mic")) {
    root.render(
      <div className="screens-canvas">
        <div className="screens-window" style={{ width: 352, height: 372, visibility: "hidden" }} />
        <div className="screens-window" data-screens-review="" style={{ width: 360, height: 320 }}><MicPromptApp /></div>
      </div>,
    );
  } else root.render(
    <div className="screens-canvas">
      <div className="screens-window" style={{ width: 352, height: 372 }}><PillApp /></div>
      <div className="screens-window" data-screens-review="" style={ux12 === "1" ? { width: 344, height: screen === "controls-group" ? 168 : screen === "controls-always" ? 140 : 96 } : { width: 360, height: 340 }}><ReviewApp /></div>
      {/* With ca_privacy_v2 (or "&share=…") the captions are 18 px taller for their screen-share line. */}
      <div className="screens-window" style={{ width: 560, height: params.get("share") || flagOn("ca_privacy_v2") ? 168 : 150 }}><OverlayApp /></div>
    </div>,
  );
  // "&mic=app|meet|site|tab|prep|exam|never|never_failed" (CA-A6, V23-13): the "Record?" prompt's second look as the core
  // sends it for Slack, Google Meet in Chrome, claude.ai in Chrome (an AI site; "never": after Never for it;
  // "never_failed": Never for it not saved), a Chrome tab whose site can't be told, Meet with a prep ready, and a test
  // page (hackerrank.com).
  const mic = params.get("mic");
  if (mic) {
    const base = { id: `mic-${mic}`, name: "com.google.Chrome", app: "Google Chrome", browser: true, site: null as string | null, product: null as string | null, mark: null as string | null,
      canRule: true, ai: false, assessment: false, v2: true, assist: true, prep: null as { id: string; title: string } | null, seconds: 600 };
    const payload = mic === "app" ? { ...base, name: "com.tinyspeck.slackmacgap", app: "Slack", browser: false, mark: "slack" }
      : mic === "meet" ? { ...base, site: "meet.google.com", product: "Google Meet", mark: "google_meet" }
        : mic === "prep" ? { ...base, site: "meet.google.com", product: "Google Meet", mark: "google_meet", prep: { id: "p1", title: "Kestrel Foods call" } }
          : mic === "site" || mic === "never" || mic === "never_failed" ? { ...base, site: "claude.ai", ai: true }
            : mic === "exam" ? { ...base, site: "hackerrank.com", assessment: true }
            : { ...base, canRule: false };
    window.setTimeout(() => void emit("ask:show", payload), 600);
  }
  window.setTimeout(() => {
    void emit("pill:visibility", true);
    captions?.onmessage({ kind: "status", live: true, recording: true, provider: "assemblyai", message: null });
    captions?.onmessage({ kind: "final", speaker: "Client", channel: 2, text: "Can you send the estimate for phase one by Monday?", startMs: 82_000, endMs: 95_000 });
    captions?.onmessage({ kind: "final", speaker: "Me", channel: 1, text: "Yes, I will send it on Monday with the timeline.", startMs: 97_000, endMs: 108_000 });
    captions?.onmessage({ kind: "partial", speaker: "Client", channel: 2, text: "One change: we want guest checkout as well" });
    // PILL-05: where the one live stream stands (`&stream=connecting|reconnecting|unavailable`), as the core says it.
    const stream = params.get("stream");
    const line = stream === "connecting" ? "Connecting…" : stream === "reconnecting" ? "Captions paused · reconnecting"
      : stream === "unavailable" ? "Captions aren't available right now. Your recording is safe." : null;
    if (line) captions?.onmessage({ kind: "status", live: false, recording: true, provider: null, message: line, retry: stream !== "connecting" });
  }, 300);
}
void render();
