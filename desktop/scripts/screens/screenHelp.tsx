// Screen help on the Call Assistant card's window (CA-C1, CA-C2, CA-C4; wireframe 7.7), for screenshots: the real card
// (AssistCard) with a client call's answer and the real screen help panel (ScreenHelpPanel) under it, drawn from sample
// data. scripts/screenHelpShots.mjs takes the pictures.
//   screenHelp.html?scene=say|code|change|intro|upgrade|folder|reconnecting&theme=light|dark&lang=en|ur[&names=on]
// "reconnecting": the core's notice while the relay reconnects (screen_help::RECONNECTING, through words::named: the
// Call Assistant's name with "&names=on", ca_names, else "Live Assist"), as the panel says it (t()).
import React from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import "../../src/views/controls.css";
import { setLanguage } from "../../src/i18n";
import { setNewNames } from "../../src/i18n/names";
import { assistantName } from "../../src/lib/assistantName";
import { AssistCard } from "../../src/v2/assist/AssistCard";
import { EMPTY_CARD, cardReducer } from "../../src/v2/assist/card";
import type { AssistMessage } from "../../src/v2/assist/adapter";
import { ScreenHelpPanel, type ScreenHelpActions } from "../../src/v2/assist/screenHelp/ScreenHelpPanel";
import { NO_ANSWERS, OFF_STATE, answersReducer, type ScreenAnswer, type ScreenHelpState } from "../../src/v2/assist/screenHelp/screenHelp";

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
document.body.style.background = "#3b4250";

const SESSION: AssistMessage[] = [
  { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced", "fast"], resumed: false, practice: false, meeting_type: "existing_client" },
  { type: "turn", turn_id: "t1", channel: "other", text: "Can you walk me through what this orders page does?", final: true },
  { type: "suggestion_start", suggestion_id: "s1", turn_id: "t1", kind: "answer", speculative: false, replaces: null, mode: "balanced", model: "m", draft: false },
  { type: "token", suggestion_id: "s1", text: "Sure, I'll walk you through the orders page from the top." },
  { type: "suggestion_end", suggestion_id: "s1", status: "done" },
  { type: "turn", turn_id: "t2", channel: "me", text: "Sure, let me open it.", final: true },
];
const card = SESSION.reduce(cardReducer, EMPTY_CARD);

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

const noop = () => undefined;
const actions = new Proxy({}, { get: () => noop }) as ScreenHelpActions;
const ON: ScreenHelpState = { ...OFF_STATE, session_id: "as-1", on: true, supported: true, window: { kind: "window", title: "OrderController.php — shop", app: "Visual Studio Code" }, hotkey: "⌃⌥⌘L" };
const folder = { name: "shop", files: 214, capped: false };

function Panel() {
  switch (scene) {
    case "intro":
      return <ScreenHelpPanel state={{ ...OFF_STATE, session_id: "as-1" }} answers={NO_ANSWERS} locked={null} folderShown={false} folderLocked={null} intro windows={null} checks={{}} hits={null} actions={actions} />;
    case "reconnecting":
      return <ScreenHelpPanel state={{ ...ON, notice: assistantName("Call Assistant is reconnecting. Try again in a moment.", names) }} answers={NO_ANSWERS} locked={null} folderShown={false} folderLocked={null} intro={false} windows={null} checks={{}} hits={null} actions={actions} />;
    case "upgrade":
      return <ScreenHelpPanel state={{ ...OFF_STATE, session_id: "as-1" }} answers={NO_ANSWERS} locked={{ plan: "Pro" }} folderShown={false} folderLocked={null} intro={false} windows={null} checks={{}} hits={null} actions={actions} />;
    case "change":
      return <ScreenHelpPanel state={{ ...ON, folder, appliable: ["sh-2"], apply_files: [{ id: "sh-2", hash: "h", files: [{ path: CHANGE.code[1].file_hint!, text: CHANGE.code[1].code }] }] }} answers={answersReducer(NO_ANSWERS, { type: "screen_answer", ...CHANGE } as never)} locked={null} folderShown folderLocked={null} intro={false} windows={null} checks={{ "sh-2": null }} hits={null} actions={actions} />;
    case "folder":
      return <ScreenHelpPanel state={{ ...ON, folder, pinned: ["routes/web.php"] }} answers={NO_ANSWERS} locked={null} folderShown folderLocked={null} intro={false} windows={null} checks={{}}
        hits={[{ path: "routes/web.php", line: 12, text: "Route::get('/orders', [OrderController::class, 'index']);" }, { path: "app/Http/Controllers/OrderController.php", line: null, text: null }]} actions={actions} />;
    default:
      return <ScreenHelpPanel state={{ ...ON, looks_left: 4 }} answers={answersReducer(NO_ANSWERS, { type: "screen_answer", ...EXPLAIN } as never)} locked={null} folderShown folderLocked={null} intro={false} windows={null} checks={{}} hits={null} actions={actions} />;
  }
}

void (urdu ? setLanguage("ur") : Promise.resolve()).then(() => {
  ReactDOM.createRoot(document.getElementById("root")!).render(
    <React.StrictMode>
      <div className="el-root el-embedded el-assist-root" data-ready="true">
        <AssistCard state={card} hint="natural" muted={false} screenHelp={<Panel />}
          actions={{ onSend: noop, onMode: noop, onHint: noop, onThinking: noop, onMute: noop, onHide: noop, onCopyConsent: noop, onStartOffer: noop, onDismissOffer: noop, onEndAndStart: noop, onKeepRunning: noop, onResetPlace: noop }} />
      </div>
    </React.StrictMode>,
  );
});
