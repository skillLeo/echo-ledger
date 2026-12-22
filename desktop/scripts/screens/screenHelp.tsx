// Screen help on the Call Assistant card's window (CA-C1, CA-C2, CA-C4; wireframe 7.7; V23-18), for screenshots: the
// real card v2 (AssistCardV2) with a client call's answer and the real screen help panel (ScreenHelpPanel) under its
// chips, drawn from sample data. scripts/screenHelpShots.mjs takes the pictures.
// The project folder (V23-29): a change's plan with the folder connected, its diff before Apply, the change applied with
// Undo, the looks going without files when no Go deeper is left or the plan has no folder, and the upgrade line on Pro.
// A long change shows its first rows, then how many more with Show all (Apply waits for it); an applied change keeps
// its Undo under the folder after the next look. "fit": a three-line answer after a look with the folder not connected,
// for the card at its default size and at its smallest ("&look=1": the look played, its answer coming after it).
//   screenHelp.html?scene=explain|kept|looking|change|sql|error|secrets|limits|sheet|after|folder|upgrade|reconnecting|menu|
//     project-plan|project-diff|project-applied|project-files-off|project-locked|project-upgrade|project-long|project-kept|fit
//     &theme=light|dark&lang=en|ur[&names=on]
// "menu": the explanation with this month's minutes known, for ⋯ at its longest (screen help's own items, the model and
// the minutes left, and Show on my phone with ca_phone_view on, V23-33).
// The assistant's name follows "&names=on" (ca_names: Call Assistant, else Live Assist), as the card window says it.
// "reconnecting": the core's notice while the relay reconnects (screen_help::RECONNECTING, through words::named), as
// the panel says it (t()); scripts/coreNameNotices.mjs takes its pictures.
import React from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import "../../src/views/controls.css";
import { setLanguage, t } from "../../src/i18n";
import { setNewNames } from "../../src/i18n/names";
import { assistantName } from "../../src/lib/assistantName";
import { preloadArabicScriptFonts } from "../../src/lib/fonts";
import { AssistCardV2 } from "../../src/v2/assist/AssistCardV2";
import { EMPTY_CARD, cardReducer } from "../../src/v2/assist/card";
import { menuHeight, neededHeight } from "../../src/v2/assist/followCard";
import type { AssistMessage } from "../../src/v2/assist/adapter";
import { ScreenHelpPanel, panelChips, type ScreenHelpActions, type ScreenHelpPanelProps } from "../../src/v2/assist/screenHelp/ScreenHelpPanel";
import { screenChipsFor } from "../../src/v2/assist/screenHelp/useScreenHelp";
import { NO_ANSWERS, OFF_STATE, answersReducer, type Answers, type ScreenAnswer, type ScreenHelpState } from "../../src/v2/assist/screenHelp/screenHelp";
import { NO_CHANGES, type ChangePreview, type ProjectChanges } from "../../src/v2/assist/screenHelp/ProjectChange";

const params = new URLSearchParams(location.search);
const scene = params.get("scene") ?? "say";
const theme = params.get("theme") === "dark" ? "dark" : "light";
const urdu = params.get("lang") === "ur";
const names = params.get("names") === "on";
setNewNames(names);
localStorage.setItem("echoledger-theme", theme);
document.documentElement.dataset.theme = theme;
document.documentElement.style.colorScheme = theme;
document.documentElement.dataset.window = "assist";
// The card window's Urdu and Arabic faces as it opens (src/lib/fonts.ts), so every picture has them.
void preloadArabicScriptFonts();
document.body.style.background = "#3b4250";

const SESSION: AssistMessage[] = [
  // The relay takes all three rewrites (its ready.rewrites), as the live one does: the card's one chip row.
  { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced", "fast"], resumed: false, practice: false, meeting_type: "existing_client",
    rewrites: ["regenerate", "shorter", "detailed", "deeper", "translate"] } as AssistMessage,
  { type: "turn", turn_id: "t1", channel: "other", text: "Can you walk me through what this orders page does?", final: true },
  { type: "suggestion_start", suggestion_id: "s1", turn_id: "t1", kind: "answer", speculative: false, replaces: null, mode: "balanced", model: "claude-haiku-5-5", draft: false },
  { type: "token", suggestion_id: "s1", text: "Sure, I'll walk you through the orders page from the top." },
  { type: "suggestion_end", suggestion_id: "s1", status: "done" },
  { type: "turn", turn_id: "t2", channel: "me", text: "Sure, let me open it.", final: true },
];
if (scene === "menu") SESSION.push({ type: "budget", seconds_left: 14_400, seconds_total: 18_000 } as AssistMessage);
const live = SESSION.reduce(cardReducer, EMPTY_CARD);

const BASE = { where: null, plan: [], code: [], open_next: null, scroll_down: false, estimate: null, looks_left: null };
const EXPLAIN: ScreenAnswer = {
  ...BASE,
  suggestion_id: "sh-1",
  intent: "explain",
  say: "This is the ⟦orders page⟧. First it checks that the user is logged in. Then it loads their ⟦orders⟧ from the database, newest first, ten to a page.",
  code: [{
    language: "php",
    file_hint: "app/Http/Controllers/OrderController.php",
    note: "The user's orders, newest first, ten to a page.",
    code: "public function index(Request $request)\n{\n    $orders = $request->user()\n        ->orders()\n        ->latest()\n        ->paginate(10);\n\n    return view('orders.index', compact('orders'));\n}",
  }],
};
const CHANGE: ScreenAnswer = {
  ...BASE,
  suggestion_id: "sh-2",
  intent: "change",
  say: "I'd add a ⟦status filter⟧ to the orders list and a small ⟦filter⟧ view. I've written this without going through the whole project. The logic is right. To make it exact and tested, I'd need about 15 to 30 minutes after the call.",
  where: "In app/Http/Controllers/OrderController.php, in the index method.",
  plan: [{ file: "app/Http/Controllers/OrderController.php", change: "+1 line" }, { file: "resources/views/orders/_filter.blade.php", change: "new" }],
  code: [
    { language: "php", file_hint: "app/Http/Controllers/OrderController.php", note: "Before ->latest().", code: "->when($request->status, fn ($q, $s) => $q->where('status', $s))" },
    { language: "blade", file_hint: "resources/views/orders/_filter.blade.php", note: null, code: "<select name=\"status\">\n    <option value=\"\">All</option>\n</select>" },
  ],
  estimate: { min_minutes: 15, max_minutes: 30 },
};

// The same change asked with the folder connected: the relay's edits, and the diff Apply would write (as the core reads it).
const PROJECT: ScreenAnswer = {
  ...CHANGE,
  say: "I'd add a ⟦status filter⟧ to the orders list and a small ⟦filter⟧ view. I've read OrderController.php and the orders views. The logic is right. To make it exact and tested, I'd need about 15 to 30 minutes after the call.",
  edits: [
    { path: "app/Http/Controllers/OrderController.php", find: "        ->orders()\n", replace: "        ->orders()\n        ->when($request->status, fn ($q, $s) => $q->where('status', $s))\n" },
    { path: "resources/views/orders/_filter.blade.php", find: "", replace: "<select name=\"status\">\n    <option value=\"\">All</option>\n</select>\n" },
  ],
};
const DIFF: ChangePreview = {
  hash: "5f0c2a9d41e7b3c8",
  reason: null,
  files: [
    {
      path: "app/Http/Controllers/OrderController.php", new: false, added: 1, removed: 0,
      lines: [
        { kind: "gap", lines: 13 },
        { kind: "same", line: 14, text: "    public function index(Request $request)" },
        { kind: "same", line: 15, text: "    {" },
        { kind: "same", line: 16, text: "        $orders = $request->user()" },
        { kind: "same", line: 17, text: "            ->orders()" },
        { kind: "added", line: 18, text: "            ->when($request->status, fn ($q, $s) => $q->where('status', $s))" },
        { kind: "same", line: 19, text: "            ->latest()" },
        { kind: "same", line: 20, text: "            ->paginate(10);" },
        { kind: "same", line: 21, text: "" },
        { kind: "gap", lines: 4 },
      ],
    },
    {
      path: "resources/views/orders/_filter.blade.php", new: true, added: 3, removed: 0,
      lines: [
        { kind: "added", line: 1, text: "<select name=\"status\">" },
        { kind: "added", line: 2, text: "    <option value=\"\">All</option>" },
        { kind: "added", line: 3, text: "</select>" },
      ],
    },
  ],
};

// A seeder of 430 rows: its first rows show, then how many more, with Show all.
const SEEDS = Array.from({ length: 430 }, (_, i) => ({ kind: "added" as const, line: i + 1, text: i === 0 ? "INSERT INTO statuses (name) VALUES" : `    ('status-${i}')${i === 429 ? ";" : ","}` }));
const LONG: ChangePreview = {
  ...DIFF,
  hash: "9b1e04c7aa52d3f6",
  files: [DIFF.files[0], { path: "database/seeders/statuses.sql", new: true, added: SEEDS.length, removed: 0, lines: SEEDS }],
};

// Three lines of what to say after a look, nothing else: the card at its default size (560 × 360) and at its smallest.
const THREE: ScreenAnswer = {
  ...BASE,
  suggestion_id: "sh-5",
  intent: "explain",
  say: "This is the ⟦orders page⟧. It checks that the user is logged in, then loads their ⟦orders⟧ from the database, newest first, ten to a page, each with its status and a link to its details.",
};

const SQL: ScreenAnswer = {
  ...BASE,
  suggestion_id: "sh-3",
  intent: "write",
  say: "This ⟦deletes⟧ carts nobody touched for 30 days. Run it on a copy first.",
  code: [{
    language: "sql",
    file_hint: null,
    note: "Carts older than 30 days.",
    code: "DELETE FROM carts\nWHERE updated_at < NOW() - INTERVAL 30 DAY\n  AND order_id IS NULL;",
  }],
};

// The last look's small picture: a code editor drawn as an SVG (never a real screen).
const THUMB = `data:image/svg+xml;utf8,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="240" height="150" viewBox="0 0 240 150">
<rect width="240" height="150" fill="#1e1f24"/><rect width="240" height="14" fill="#2b2d33"/><rect width="48" height="136" y="14" fill="#25262b"/>
${[0, 1, 2, 3, 4, 5, 6, 7].map((i) => `<rect x="${58 + (i % 3) * 8}" y="${24 + i * 14}" width="${[120, 90, 140, 70, 110, 60, 130, 80][i]}" height="6" rx="3" fill="${["#7aa2f7", "#9ece6a", "#c0caf5", "#e0af68", "#c0caf5", "#bb9af7", "#c0caf5", "#9ece6a"][i]}"/>`).join("")}
</svg>`)}`;
const AT = new Date(2026, 11, 22, 10, 42).getTime();
const VSCODE = { kind: "window" as const, title: "OrderController.php — shop", app: "Visual Studio Code" };
const ZOOM = { kind: "meeting" as const, title: "Zoom Meeting", app: "Zoom" };

const noop = () => undefined;
const actions = new Proxy({}, { get: () => noop }) as ScreenHelpActions;
const ON: ScreenHelpState = { ...OFF_STATE, session_id: "as-1", on: true, supported: true, window: VSCODE, hotkey: "⌃⌥⌘L", asks_again: ["sh-1", "sh-2", "sh-3"] };
const LOOKED = { window: VSCODE, at_ms: AT, thumb: THUMB, kept: false, keep: true };
const folder = { name: "shop", files: 214, capped: false };
const answered = (...list: ScreenAnswer[]): Answers => list.reduce((s, a) => answersReducer(s, { type: "screen_answer", ...a } as never), NO_ANSWERS);
// The assistant's name as the card window says it (AssistApp's featureName: in the window's language, so read once
// the language is set).
const NAME = assistantName("Call Assistant", names);
const featureName = () => t(NAME);
const base: ScreenHelpPanelProps = { state: ON, answers: NO_ANSWERS, locked: null, folderShown: false, folderLocked: null, sheet: false, windows: null, hits: null, actions, name: NAME };
const connected: ScreenHelpState = { ...ON, looked: LOOKED, folder, appliable: [PROJECT.suggestion_id] };
const changes: ProjectChanges = { ...NO_CHANGES, previews: { [PROJECT.suggestion_id]: DIFF } };

function props(): ScreenHelpPanelProps {
  return { ...sceneProps(), name: t(NAME) };
}

function sceneProps(): ScreenHelpPanelProps {
  switch (scene) {
    case "looking":
      return { ...base, state: { ...ON, busy: true, looked: { ...LOOKED, window: ZOOM }, window: ZOOM } };
    case "kept":
      return { ...base, state: { ...ON, looked: { ...LOOKED, kept: true, keep: false } }, answers: answered(EXPLAIN) };
    case "reconnecting":
      return { ...base, state: { ...ON, notice: assistantName("Call Assistant is reconnecting. Try again in a moment.", names) } };
    case "change":
      return { ...base, state: { ...ON, looked: LOOKED }, answers: answered(CHANGE) };
    case "sql":
      return { ...base, state: { ...ON, window: null }, answers: answered(SQL) };
    case "error":
      return { ...base, state: { ...ON, looked: LOOKED }, answers: { list: answered(EXPLAIN).list, error: { code: "screen_help_limit", message: "" } } };
    case "secrets":
      return { ...base, state: { ...ON, secret_pending: true } };
    case "limits":
      return { ...base, state: { ...ON, window: ZOOM, looks_left: 3, nudge: true } };
    case "sheet":
      return { ...base, state: { ...OFF_STATE, session_id: "as-1" }, sheet: true };
    case "after":
      return { ...base, state: { ...OFF_STATE, session_id: "as-1" }, ended: true,
        answers: answered({ ...EXPLAIN, at: AT, source: "Zoom meeting window" }, { ...CHANGE, at: AT + 6 * 60_000, source: "Visual Studio Code" }, { ...SQL, at: AT + 11 * 60_000 }) };
    case "upgrade":
      return { ...base, state: { ...OFF_STATE, session_id: "as-1" }, locked: { plan: "Pro" } };
    case "folder":
      return { ...base, state: { ...ON, folder, pinned: ["routes/web.php"] }, folderShown: true,
        hits: [{ path: "routes/web.php", line: 12, text: "Route::get('/orders', [OrderController::class, 'index']);" }, { path: "app/Http/Controllers/OrderController.php", line: null, text: null }] };
    case "project-plan":
    case "project-diff":
      return { ...base, state: connected, answers: answered(PROJECT), changes, folderShown: true };
    case "project-applied":
      return { ...base, state: { ...connected, applied: [PROJECT.suggestion_id] }, answers: answered(PROJECT), changes, folderShown: true };
    case "project-files-off":
      return { ...base, state: { ...connected, appliable: [], files_off: true }, answers: answered(EXPLAIN), folderShown: true };
    case "project-locked":
      return { ...base, state: { ...connected, appliable: [], files_off: true, folder_locked: true }, answers: answered(EXPLAIN), folderShown: true };
    case "project-long":
      return { ...base, state: connected, answers: answered(PROJECT), changes: { ...NO_CHANGES, previews: { [PROJECT.suggestion_id]: LONG } }, folderShown: true };
    case "project-kept":
      return {
        ...base, folderShown: true, answers: answered(PROJECT, { ...EXPLAIN, suggestion_id: "sh-4" }),
        state: { ...connected, appliable: [PROJECT.suggestion_id], applied: [PROJECT.suggestion_id],
          applied_changes: [{ id: PROJECT.suggestion_id, files: ["app/Http/Controllers/OrderController.php", "resources/views/orders/_filter.blade.php"] }] },
      };
    case "fit":
      return { ...base, state: { ...ON, looked: LOOKED }, answers: answered(THREE), folderShown: true };
    case "project-upgrade":
      return { ...base, state: { ...ON, looked: LOOKED }, answers: answered(CHANGE), folderShown: true, folderLocked: { plan: "Business" } };
    default:
      return { ...base, state: { ...ON, looked: LOOKED }, answers: answered(EXPLAIN) };
  }
}

// The app's own rules (AssistApp, useScreenHelp): the card hears the screen answers after the call's answer, in order,
// so it knows screen help's is the latest (screenLast); its three chips go under it, ready from the look's hold, the
// panel being busy and the answer still being written.
const shown = props();
function cardOf(p: ScreenHelpPanelProps) {
  const latest = p.answers.list[p.answers.list.length - 1];
  const heard = p.answers.list.reduce((state, answer) => cardReducer(state, { type: "screen_answer", ...answer } as AssistMessage), live);
  const card = scene === "after" ? cardReducer(heard, { type: "ended" } as AssistMessage) : heard;
  return { card, screenChips: card.screenLast ? screenChipsFor(!p.ended, p.state, latest, noop) : null };
}

// "&look=1": the look plays as in a call (its line to say while it looks, then its answer when the script calls
// window.__answer()), and the panel brings the answer into sight by itself: the picture is never scrolled by the script.
const playsLook = params.get("look") === "1";
const looking: ScreenHelpPanelProps = { ...shown, state: { ...shown.state, busy: true }, answers: NO_ANSWERS };

function Scene() {
  const [p, setP] = React.useState(playsLook ? looking : shown);
  React.useEffect(() => {
    (window as unknown as { __answer: () => void }).__answer = () => setP(shown);
  }, []);
  const { card, screenChips } = cardOf(p);
  return (
    <AssistCardV2 state={card} hint="natural" muted={false} name={featureName()} names={names} screenHelp={<ScreenHelpPanel {...p} name={featureName()} chips={panelChips(true, card.screenLast)} />} screenChips={screenChips}
      screenHelpMenu={{ on: scene !== "sheet" && scene !== "upgrade" && scene !== "after", onToggle: noop }} phoneMenu={scene === "menu" ? { on: true, onToggle: noop } : null}
      actions={new Proxy({}, { get: () => noop }) as never} />
  );
}

// Whether screen help shows an answer (the window may grow taller then, overlay/follow.rs): scripts/screenHelpShots.mjs.
(window as unknown as { __screenAnswer: boolean }).__screenAnswer = shown.answers.list.length > 0;

// How tall the card needs its window to be (card v2's window follows it, ⋯ open too): scripts/followCard.mjs sizes the
// window so.
(window as unknown as { __neededHeight: () => number | null }).__neededHeight = () => {
  const root = document.querySelector<HTMLElement>(".el-assist-root");
  const needed = root ? neededHeight(root) : null;
  return needed === null ? null : Math.max(needed, (root && menuHeight(root)) ?? 0);
};

void (urdu ? setLanguage("ur") : Promise.resolve()).then(() => {
  ReactDOM.createRoot(document.getElementById("root")!).render(
    <React.StrictMode>
      <div className="el-root el-embedded el-assist-root" data-ready="true">
        <Scene />
      </div>
    </React.StrictMode>,
  );
});
