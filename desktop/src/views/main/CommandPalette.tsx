// Ctrl / Cmd + K (plan B9): run an action, go to a page, or jump into a recording found in any transcript. Since v1.6
// (P4.3) it also makes things (Upload, New project, Request link, Invite) and opens every page by name (a project, a
// smart folder, a Settings page such as Devices); since v1.7 it finds every single setting too, in groups: Actions,
// Settings, Pages, Recordings. It is the window's one search: the top bar's field and the sidebar's Search open it.
// One of the classic pieces the new design shows, in the window's language (D-248, D-253): its frame (the field, the
// groups' names, the foot, the empty lines), its own commands and their notices, the action list's commands and the
// pages' "Go to" lines, each found by its words in that language and by its English (`name`).
import { useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type CSSProperties, type ReactNode } from "react";
import { flushSync } from "react-dom";
import { api, type AppStatus, type SearchResult, type SmartFolder } from "../../lib/ipc";
import { timestamp } from "../../lib/format";
import { isMicNote } from "../../lib/controls";
import { recordingName } from "../../lib/library";
import { snippetParts } from "../../lib/player";
import type { MainTab } from "../../lib/mainView";
import type { PageEntry } from "../../lib/shell";
import type { NoticeTarget } from "../../lib/notice";
import { placeEnglish, placeText } from "../../lib/placeNames";
import { featureWords, isLocked, lowestPlan, openUpgradeSheet, planName, useEntitlements } from "../../lib/entitlements";
import { BadgeMark } from "./Upgrade";
import { LucideSearchIcon, LucideXIcon } from "../../components/Icons";
import { ACTIONS, actionLabel, available, canRun, runAction, type ActionContext } from "../../v2/actions/registry";
import { syncLibrary, syncSaid } from "../../v2/library/syncClock";
import { fieldDir, t, withParts } from "../../i18n";
import { useEscFromNothing } from "../../lib/overPage";

export interface PaletteCommand {
  id: string;
  /** Its words in the window's language. */
  label: string;
  /** Its English, when `label` is in the window's language: what it is found by too, and what lists it once. */
  name?: string;
  /** Extra words the command answers to. */
  keywords?: string;
  /** A paid feature (v1.6.2): while the plan leaves it out the row wears its badge and opens the upgrade sheet instead. */
  feature?: string;
  run: () => void;
  /** How the row reads when its words need more than text (a question set apart in a <bdi>); `label` stays its name. */
  view?: ReactNode;
  /** A word after the row's name (a command's tick: On or Off). */
  detail?: string;
}

/** A text's words for matching (pure): lower case, split at whatever is not a letter, a combining mark or a digit. What
 * is typed is split the same way as the names, so "d'souza" finds "D'Souza Traders" and "ali & sons" finds "Ali & Sons";
 * a mark (Urdu's zer or pesh, an accent typed apart) stays inside its word. */
export const wordsOf = (text: string): string[] => text.toLowerCase().split(/[^\p{L}\p{M}\p{N}]+/u).filter(Boolean);

/** The commands and pages that open a place: "Go to Library", "Go to Devices · Account". */
const GO_TO = /^go to /i;

/**
 * How well a row matches what was typed (pure, D-087): 3 its name starts with it, 2 every typed word starts a word of
 * its name, 1 some word only starts a word of its keywords, 0 none (also a word found only inside another one: "ew" is
 * not "new"). Names come first, so "new" and Enter make a new project, never a voice note found by its keyword. Nothing
 * typed matches everything; only punctuation typed matches nothing.
 */
export function paletteScore(query: string, command: Pick<PaletteCommand, "label" | "keywords">): number {
  const typed = wordsOf(query);
  if (typed.length === 0) return query.trim() ? 0 : 1;
  const name = wordsOf(command.label);
  const keys = wordsOf(command.keywords ?? "");
  let byKeyword = false;
  for (const word of typed) {
    if (name.some((n) => n.startsWith(word))) continue;
    if (!keys.some((k) => k.startsWith(word))) return 0;
    byKeyword = true;
  }
  if (byKeyword) return 1;
  // The name starts with what was typed, word by word: the last word typed may be the start of one. "Go to X" is named
  // by X too, so "library" is Go to Library's own name and comes before "Sync the library".
  const last = typed.length - 1;
  const startsWithTyped = (words: string[]) => typed.every((word, i) => (i < last ? words[i] === word : words[i]?.startsWith(word)));
  const place = GO_TO.test(command.label) ? wordsOf(command.label.replace(GO_TO, "")) : null;
  return startsWithTyped(name) || (place !== null && startsWithTyped(place)) ? 3 : 2;
}

/**
 * How well a row matches (pure, D-248, D-253): by its words in the window's language or by its English name, whichever
 * matches better, so in Urdu "لائبریری" and "library" both find Go to Library by its name. In English the two are one.
 */
export function commandScore(query: string, command: Pick<PaletteCommand, "label" | "name" | "keywords">): number {
  const own = paletteScore(query, command);
  return command.name === undefined || command.name === command.label ? own
    : Math.max(own, paletteScore(query, { label: command.name, keywords: command.keywords }));
}

/** An action list's command's match (D-248): its words in the window's language, or its English. */
export function actionScore(query: string, shown: string, english: string, keywords: string): number {
  return commandScore(query, { label: shown, name: english, keywords });
}

/**
 * A page's line ("Go to Storage · Settings › App"): in the window's language when the page's name is (a Settings page,
 * ranked by its English `name`), so no line is half English; a page named in English (the shell's) as it was.
 */
export function goToLine(page: Pick<PageEntry, "label" | "group" | "name">): string {
  const go = page.name !== undefined ? t("Go to :page", { page: page.label }) : `Go to ${page.label}`;
  return `${go}${page.group ? ` · ${page.group}` : ""}`;
}

/** Whether a row matches what was typed at all ([`paletteScore`] above 0). */
export function paletteMatches(query: string, command: Pick<PaletteCommand, "label" | "keywords">): boolean {
  return paletteScore(query, command) > 0;
}

/** The rows that match, best first, keeping their own order between equals (pure). */
function ranked<T>(rows: readonly T[], score: (row: T) => number): { row: T; score: number }[] {
  return rows.map((row, at) => ({ row, score: score(row), at })).filter((r) => r.score > 0).sort((a, b) => b.score - a.score || a.at - b.at)
    .map(({ row, score: s }) => ({ row, score: s }));
}

/** A group of the list: its name and its rows, the best match first. */
type PaletteGroup = [name: string, rows: { row: PaletteCommand; score: number }[]];

/** The group with the best match first (the first of equals), the others in their own order (pure): the row Enter runs
 * stands at the top, never under a weaker match. */
function bestFirst(groups: PaletteGroup[]): PaletteGroup[] {
  const best = groups.reduce((a, b) => ((b[1][0]?.score ?? -1) > (a[1][0]?.score ?? -1) ? b : a));
  return [best, ...groups.filter((g) => g !== best)];
}

/**
 * The new design has no smart folders: each is a filter of All recordings (an app's is its Source, the Inbox is No
 * project), and since v2.1 the palette is a way to it that a row's mark used to be (PLAN_V2_1_POLISH UX-06). Shared with
 * me stays a place ("Go to Shared with me").
 */
const V2_FOLDER_WORDS: Partial<Record<SmartFolder, string>> = {
  inbox: "Show recordings in no project", whatsapp: "Show WhatsApp recordings", whatsapp_business: "Show WhatsApp Business recordings",
  google_meet: "Show Meet recordings", zoom: "Show Zoom recordings", teams: "Show Teams recordings", phone: "Show SIM calls",
  voice_notes: "Show voice notes", imported: "Show imported recordings",
};

/** A smart folder of the Library the palette can open (the ones the sidebar lists). */
export interface PaletteFolder {
  folder: SmartFolder;
  label: string;
}

/** What the palette makes and opens beyond the pages (v1.6, P4.3); each is left out when missing. */
export interface PaletteExtra {
  upload?: () => void;
  newProject?: () => void;
  requestLink?: () => void;
  /** Invite people to the workspace (in the console). */
  invite?: () => void;
  /** Settings → a page (devices, plan, appearance…). */
  account?: (tab: string) => void;
  help?: () => void;
  /** Upgrade plan (Free and Pro), or "Your upgrade request" while one is open. */
  upgrade?: { open: boolean; run: () => void };
}

/** A setting the palette found (v1.7): its title, where it lives, and what opens it. */
export interface PaletteSetting {
  id: string;
  title: string;
  breadcrumb: string;
  open: () => void;
  /** The name it is ranked by when `title` is in the window's language (its English title). */
  name?: string;
}

/** The commands that make sense right now (recording or not, captions on or off). */
export function paletteCommands(status: AppStatus, actions: {
  go: (tab: MainTab) => void;
  run: (fn: () => Promise<unknown>, ok?: string | (() => string | undefined), target?: NoticeTarget) => void;
  /** The smart folders (since v1.5), here too so they open with the sidebar collapsed. */
  folders?: readonly PaletteFolder[];
  openFolder?: (folder: SmartFolder) => void;
  extra?: PaletteExtra;
  /** The new design's commands (its keywords, Live Assist among them). */
  v2?: boolean;
}): PaletteCommand[] {
  const extra = actions.extra ?? {};
  const recording = !!status.recording;
  const openFolder = actions.openFolder;
  // Each command's words in the window's language, its English kept as its name (D-253). The keywords stay English:
  // they are what may be typed, beside the name in either language.
  const said = (english: string) => ({ label: t(english), name: english });
  /** "Go to Library": the place's own name in the window's language (a folder's, a page's: never a person's words). */
  const goTo = (place: string, shown = t(place)) => ({ label: t("Go to :page", { page: shown }), name: `Go to ${place}` });
  const list: PaletteCommand[] = [
    recording
      ? { id: "stop", ...said("Stop recording"), keywords: "end finish save", run: () => actions.run(api.stopRecording) }
      // The new design's Record is the verb here (ریکارڈ کریں), not the rail's place (ریکارڈ): a key of its own.
      : { id: "start", ...(actions.v2 ? { label: t("palette_context.record"), name: "Record" } : said("Record now")), keywords: "record now start recording call meeting voice note begin", run: () => actions.run(api.recordNow) },
  ];
  if (recording) {
    list.push(status.paused
      ? { id: "resume", ...said("Resume recording"), keywords: "continue", run: () => actions.run(api.resumeRecording) }
      : { id: "pause", ...said("Pause recording"), keywords: "off the record hold", run: () => actions.run(api.pauseRecording) });
    list.push({ id: "mark", ...said("Bookmark this moment"), keywords: "mark tag", run: () => actions.run(() => api.markMoment(), t("Bookmarked"), { kind: "page", page: "record" }) });
  }
  list.push(
    { id: "captions", ...said(status.captionsLive ? "Turn captions off" : "Turn captions on"), keywords: "live subtitles", run: () => actions.run(api.toggleCaptions) },
    { id: "voice", ...said("Capture voice note playing now"), keywords: "whatsapp audio", run: () => actions.run(api.toggleVoiceNote) },
    // Over a call or Record now's recording in the room (REC-02) there is no voice note to start or stop. Two commands,
    // as Stop and Record above: a Stop that was chosen never turns into the one that starts the microphone.
    ...(recording && !isMicNote(status.recording) ? [] : [{
      ...(isMicNote(status.recording) ? { id: "mic_note_stop", ...said("Stop and save voice note") } : { id: "mic_note", ...said("Record a voice note") }),
      keywords: "microphone new dictate n",
      run: () => actions.run(api.toggleMicNote),
    }]),
    { id: "live-translate", ...said("Live Translate"), keywords: "translate subtitles captions game video language", feature: "live_translate", run: () => actions.go("record") },
    { id: "copy", ...said("Copy the last 2 minutes of captions"), keywords: "clipboard", run: () => actions.run(() => api.copyLastMinutes(2)) },
    ...(extra.upload ? [{ id: "upload", ...said("Upload files"), keywords: "import audio video voice notes add", run: extra.upload }] : []),
    ...(extra.newProject ? [{ id: "new-project", ...said("New project"), keywords: "create client folder add", run: extra.newProject }] : []),
    ...(extra.requestLink ? [{ id: "request-link", ...said("Request link"), keywords: "request files send me voice notes upload link", run: extra.requestLink }] : []),
    ...(extra.invite ? [{ id: "invite", ...said("Invite people to the workspace"), keywords: "invite team teammate member add person", feature: "team", run: extra.invite }] : []),
    // Sync now, as the panel's (UX-05): one sync for the window, asked for. When it ends, a status line that shows it
    // says how it went (an error too); without one (or one showing a recording, a setup problem or upload trouble),
    // a notice does.
    { id: "sync", ...said("Sync the library"), keywords: "refresh download", run: () => actions.run(() => syncLibrary({ asked: true }).then(() => undefined, (e) => {
      if (!syncSaid()) throw e;
    }), () => (syncSaid() ? undefined : t("Library synced")), { kind: "library", view: null }) },
    { id: "library", ...goTo("Library"), keywords: "recordings transcripts", run: () => actions.go("library") },
    ...(openFolder ? (actions.folders ?? []).map(({ folder, label }) => (
      actions.v2 && V2_FOLDER_WORDS[folder]
        ? { id: `folder-${folder}`, ...said(V2_FOLDER_WORDS[folder]!), keywords: `${label} source filter show only library recordings`, run: () => openFolder(folder) }
        : { id: `folder-${folder}`, ...goTo(label), keywords: "smart folder library recordings", run: () => openFolder(folder) }
    )) : []),
    { id: "projects", ...goTo(placeEnglish("name"), placeText("name")), keywords: "clients folders workspace brief notes files ask", run: () => actions.go("projects") },
    // Home, one name in both designs (REC-04): the page's heading and Record's menu say it too.
    { id: "record", ...goTo("Home"), keywords: actions.v2 ? "home record microphone detection start live assist call assistant" : "record microphone detection start", run: () => actions.go("record") },
    { id: "ready", ...said("Check calls will be recorded"), keywords: "ready check permissions microphone fix readiness", run: () => actions.go("record") },
    { id: "activity", ...goTo("Activity"), keywords: "notifications bell", run: () => actions.go("activity") },
    { id: "shared", ...goTo("Shared"), keywords: "shared with me links request links", run: () => actions.go("shared") },
    { id: "settings", ...goTo("Settings"), keywords: "settings preferences account profile", run: () => actions.go("settings") },
    ...(extra.upgrade ? [extra.upgrade.open
      ? { id: "upgrade", ...said("Your upgrade request"), keywords: "plan payment receipt pending status", run: extra.upgrade.run }
      : { id: "upgrade", ...said("Upgrade plan"), keywords: "pro business ultra buy price plan", run: extra.upgrade.run }] : []),
    ...(extra.help ? [{ id: "help", ...said("Help & shortcuts"), keywords: "keys keyboard help", run: extra.help }] : []),
  );
  return list;
}

/**
 * The words a locked command's row says to a screen reader after its name (", Live Translate is in Pro"): the feature's
 * name in the window's language where the catalogue has it (the server's names are English: "Team workspace" is ٹیم
 * ورک اسپیس), else as the server wrote it; the plan's name as it is, or "a paid plan" when the answer names none.
 */
export function lockedWords(name: string, plan: string | null | undefined): string {
  const feature = t(name);
  const placed = plan === null || plan === undefined ? t(":feature is in a paid plan", { feature }) : t(":feature is in :plan", { feature, plan });
  return `${t("shell_context.separator")}${placed}`;
}

/**
 * Where the results drop from the title row's search (UX-20): `wide` px wide (less in a narrow window), centred on the
 * field `box`, kept 8 px inside the window, and on a Mac with its title bar `keepClear` px clear of the window's left,
 * where the system's buttons are in either direction (D-254: in Urdu the field is at the left, and the box with its
 * clear × slid under them). `keepClearRight` is the same at the window's right, for the buttons EchoLedger draws on
 * Windows. Its `left` is the box's centre (the stylesheet moves it back by half its width).
 */
export function rowPlacement(box: Pick<DOMRect, "left" | "width" | "top" | "height">, windowWidth: number, wide: number, keepClear = 0, keepClearRight = 0): CSSProperties {
  const start = Math.max(8, keepClear + 8);
  const end = Math.max(8, keepClearRight + 8);
  const half = Math.max(0, Math.min(wide, windowWidth - start - end)) / 2;
  const centre = Math.min(Math.max(box.left + box.width / 2, start + half), windowWidth - half - end);
  return { position: "fixed", top: Math.max(4, box.top + box.height / 2 - 18), left: centre, ...(half * 2 < wide ? { inlineSize: half * 2 } : {}) };
}

export function CommandPalette({ status, onClose, onGo, run, onOpenRecording, folders, onFolder, pages = [], extra, settings, look = "classic", initialQuery = "", inRow = false, onShowAll, onAsk, actionState }: {
  status: AppStatus;
  onClose: () => void;
  onGo: (tab: MainTab) => void;
  run: (fn: () => Promise<unknown>, ok?: string | (() => string | undefined), target?: NoticeTarget) => void;
  onOpenRecording: (id: string, ms: number) => void;
  /** The Library's smart folders the sidebar lists, and what opens one. */
  folders?: readonly PaletteFolder[];
  onFolder?: (folder: SmartFolder) => void;
  /** Every page by name (projects, places, Settings pages), found once something is typed. */
  pages?: readonly (PageEntry & { open: () => void })[];
  extra?: PaletteExtra;
  /** Every single setting by name (v1.7), from the settings registry. */
  settings?: (query: string) => PaletteSetting[];
  /** "v2": drawn with the new design's values (v2.css .el-palette), the same rows, keys and ranking. */
  look?: "classic" | "v2";
  /** What was typed already (the title row's field, UX-20): the search starts from it. */
  initialQuery?: string;
  /**
   * The title row's search of everything (UX-20): under the row's field, in its groups (Recordings, Projects, Ask,
   * Settings, Commands), with "Show all in the list" and Ask. Elsewhere (classic, the sidebar shell) as before.
   */
  inRow?: boolean;
  /** "Show all in the list": the Library becomes the results of what was typed. */
  onShowAll?: (query: string) => void;
  /** Ask the projects what was typed. */
  onAsk?: (question: string) => void;
  /** The window's state for the action list's commands (UX-21): can record, recording, the ticks' states. */
  actionState?: ActionContext["state"];
}) {
  const [query, setQuery] = useState(initialQuery);
  const entitlements = useEntitlements();
  // The row the arrows or the pointer chose, by its id (rows arriving later never move the choice to another row);
  // none, or gone: the first row (Enter runs it).
  const [chosenId, setChosen] = useState<string | null>(null);
  // Enter pressed before the search is back, with no row to run yet: the words it waits for, and only for them.
  const [entered, setEntered] = useState<string | null>(null);
  /** Other words (typed, or cleared with the ×): no row is chosen for them yet, and an Enter that waited is off. */
  const setWords = (words: string) => {
    setQuery(words);
    setChosen(null);
    setEntered(null);
  };
  // Where focus goes back on Esc or a press outside: what had it when the search opened, else the title row's search
  // (WebKit leaves focus on the page when a button is clicked). A choice that goes somewhere keeps focus there.
  const opener = useRef<HTMLElement | null>(null);
  if (opener.current === null && typeof document !== "undefined") {
    const active = document.activeElement;
    opener.current = active instanceof HTMLElement && active !== document.body ? active
      : document.querySelector<HTMLElement>(".el-titlerow__field, button.el-titlerow__search, .el-titlerow__middle .el-button");
  }
  const dismiss = () => {
    onClose();
    if (opener.current?.isConnected) opener.current.focus();
  };
  // The recordings found, and the words they were found for.
  const [found, setFound] = useState<{ q: string; rows: SearchResult["data"] }>({ q: "", rows: [] });
  // The recordings' search is still out: "Nothing matches" waits for it.
  const [lookingUp, setLookingUp] = useState(false);
  // It did not come back (no connection, the server): nothing is known about the recordings then, and that is said.
  const [failed, setFailed] = useState(false);
  const unsearched = look === "v2" && failed && !lookingUp;
  const listId = useId();
  const inputRef = useRef<HTMLInputElement | null>(null);
  // Under the three levels' title row (UX-20) the results drop down from its search field, 560 px wide and centred on
  // it (kept inside the window), over a lighter scrim: the field itself grows into the search.
  const [fromRow, setFromRow] = useState<CSSProperties | null>(null);
  useLayoutEffect(() => {
    if (look !== "v2" || !inRow) return;
    const cell = document.querySelector<HTMLElement>(".el-titlerow__middle");
    const drawn = cell?.getBoundingClientRect();
    // Opened before the title row is drawn (the first second of a window): in the window's middle, at its top. Without a
    // place of its own the style's step back by half its width would push it out at the left.
    const box = drawn?.width ? drawn : { left: window.innerWidth / 2, width: 0, top: 0, height: 0 };
    const root = document.documentElement;
    const css = getComputedStyle(root);
    const wide = parseFloat(css.getPropertyValue("--el-desktop-search-results-width")) || 560;
    // A Mac window with its title bar (not full screen) has the system's buttons at its left, in either direction.
    const lights = root.dataset.platform === "macos" && root.hasAttribute("data-titlebar");
    const keepClear = lights ? (parseFloat(css.getPropertyValue("--el-desktop-titlerow-keep-clear")) || 80) / (parseFloat(css.getPropertyValue("--el-zoom")) || 1) : 0;
    // Windows' own title row has Minimize, Maximize and Close at its end: at the right, in Urdu at the left. The box beside
    // them, never over them, so the window can be minimized while something is searched.
    const buttons = document.querySelector<HTMLElement>(".el-titlerow .el-winbuttons")?.getBoundingClientRect();
    const atLeft = buttons !== undefined && buttons.left + buttons.width / 2 < window.innerWidth / 2;
    const left = buttons?.width && atLeft ? buttons.right : keepClear;
    const right = buttons?.width && !atLeft ? window.innerWidth - buttons.left : 0;
    setFromRow(rowPlacement(box, window.innerWidth, wide, left, right));
  }, [look, inRow]);
  // Where the pointer last was over the list: only its own movement chooses a row (see `pointed`).
  const pointer = useRef<{ x: number; y: number } | null>(null);
  const commands = useMemo(() => paletteCommands(status, { go: onGo, run, folders, openFolder: onFolder, extra, v2: look === "v2" }), [status, onGo, run, folders, onFolder, extra, look]);

  useEffect(() => {
    const q = query.trim();
    if (q.length < 2) {
      setFound({ q, rows: [] });
      setFailed(false);
      setLookingUp(false);
      return;
    }
    let alive = true;
    let frame = 0;
    setLookingUp(true);
    // Listed in the window's next frame, right before it is drawn: the row marked in the list is the one on the screen,
    // also at the moment the first recording takes the mark (see `before`).
    const back = (rows: SearchResult["data"], missed: boolean) => {
      if (!alive) return;
      frame = window.requestAnimationFrame(() => flushSync(() => {
        setFound({ q, rows });
        setFailed(missed);
        setLookingUp(false);
      }));
    };
    const timer = window.setTimeout(() => {
      api.searchLibrary({ q }).then((r) => back(r.data.slice(0, 6), false)).catch(() => back([], true));
    }, 250);
    return () => {
      alive = false;
      window.clearTimeout(timer);
      window.cancelAnimationFrame(frame);
    };
  }, [query]);

  // Every group ranked by name first (in the window's language or in English); a word only inside another word never
  // matches (D-087).
  const actions = ranked(commands, (c) => commandScore(query, c));
  const matching = actions.map((a) => a.row);
  // Pages by name (a project, a folder, Devices…) that no command above already opens.
  const pageRows = ranked(pages.filter((p) => !matching.some((c) => (c.name ?? c.label) === `Go to ${p.name ?? p.label}`)),
    (p) => (query.trim() ? commandScore(query, { label: p.label, name: p.name, keywords: `${p.group ?? ""} ${p.keywords ?? ""}` }) : 0)).slice(0, 6);
  const pageLine = ({ row: p, score }: (typeof pageRows)[number]) => ({ row: { id: `page-${p.id}`, label: goToLine(p), run: p.open }, score });
  // How well each shown row matches: a setting or recording found by what it says, not its name, counts as a keyword.
  const nameScore = (label: string) => Math.max(1, paletteScore(query, { label }));
  const q = query.trim();
  // Shown in the window's language, ranked by the name they answer to (the English title what was typed matches).
  const settingHits = ranked(q.length >= 2 && settings
    ? settings(query).map((x) => ({ id: `setting-${x.id}`, label: x.title, crumb: x.breadcrumb, rank: x.name ?? x.title, run: x.open })) : [], (s) => nameScore(s.rank));
  // While other words are looked up, a recording found for the words before stays only if its title or its line has the
  // new ones too: it stands first, so Enter would open it.
  const listed = found.q === q ? found.rows
    : found.rows.filter((r) => paletteMatches(query, { label: recordingName(r.session.title), keywords: r.hits[0]?.snippet }));
  const recordings = ranked(listed.map((r): PaletteCommand => {
    const hit = r.hits[0];
    const ms = hit?.start_ms ?? 0;
    return { id: `rec-${r.session.id}`, label: recordingName(r.session.title), keywords: hit ? `${timestamp(ms)} ${hit.snippet}` : "", run: () => onOpenRecording(r.session.id, ms) };
  }), (r) => nameScore(r.label));
  // The title row's groups (UX-20): the recordings first, then projects, Ask, settings and every command (the palette's,
  // the pages it goes to, and the action list's that this window can run now, UX-21), the group with the best match
  // before the others. Ask is offered for every word, so it is no match.
  const rowGroups = (): PaletteGroup[] => {
    const isProject = (id: string) => id.startsWith("project-");
    const projectRows = pageRows.filter((p) => isProject(p.row.id));
    const otherPages = pageRows.filter((p) => !isProject(p.row.id));
    // The window's own state (can it record, the ticks), so a command shows only where it can run, in its state's words.
    // The search list speaks in sentence case (3b: only the Mac's menus use Title Case), in the window's language.
    const ctx: ActionContext = { platform: status.platform === "macos" ? "macos" : "windows",
      state: { recording: !!status.recording, paused: !!status.paused, captionsShown: !!status.captionsLive, ...actionState } };
    const words = (id: string) => actionLabel(id, { ...ctx, platform: "windows" });
    // Its English: what the palette's own commands are named (one command is listed once), and what may be typed.
    const english = (id: string) => actionLabel(id, { ...ctx, platform: "windows" }, "en");
    const taken = new Set(matching.map((c) => (c.name ?? c.label).toLowerCase()));
    const registry = ranked(ACTIONS.filter((a) => canRun(a.id) && available(a.id, ctx) && !taken.has(english(a.id).toLowerCase())),
      // A switch that is on answers only to what it does then: "pause" over a paused recording offers no Resume.
      (a) => (q ? actionScore(query, words(a.id), english(a.id), `${a.state?.key && ctx.state?.[a.state.key] ? "" : a.label} ${a.menu ?? ""}`) : 0))
      .map(({ row: a, score }) => ({
        row: { id: `action-${a.id}`, label: words(a.id), detail: a.state?.check ? (ctx.state?.[a.state.check] ? t("On") : t("Off")) : undefined,
          run: () => void runAction(a.id, ctx) } as PaletteCommand,
        score,
      }));
    // Only with something to show: "all" of nothing would lead to an empty Library.
    const showAll: PaletteGroup[1] = onShowAll && recordings.length > 0 ? [{ row: { id: "show-all", label: t("Show all in the list"), run: () => onShowAll(q) }, score: 0 }] : [];
    // A plan without Ask: the row wears its tag, and still opens Ask, where the words wait under the lock.
    const ask: PaletteGroup[1] = onAsk && q.length >= 2
      ? [{ row: { id: "ask", label: t("Ask about “:q”", { q }), view: <>{withParts(t("Ask about “:q”"), { q: <bdi>{q}</bdi> })}<BadgeMark feature="ai_notes" /></>, run: () => onAsk(q) }, score: 0 }] : [];
    return [
      ["Recordings", [...recordings, ...showAll]],
      ...bestFirst([
        [placeText("name"), projectRows.map(({ row: p, score }) => ({ row: { id: `page-${p.id}`, label: p.label, run: p.open }, score }))],
        ["Ask", ask],
        ["Settings", settingHits],
        ["Commands", [...actions, ...otherPages.map(pageLine), ...registry].sort((a, b) => b.score - a.score)],
      ]),
    ];
  };
  // Elsewhere the recordings stand last: they come in under what is there already.
  const shownGroups = (inRow ? rowGroups() : [
    ...bestFirst([["Actions", actions], ["Settings", settingHits], ["Pages", pageRows.map(pageLine)]]),
    ["Recordings", recordings] as PaletteGroup,
  ]).filter(([, rows]) => rows.length > 0);
  // A group's id: aria-labelledby reads a space as the next id, and a group's name may have some ("People & projects").
  const groupId = (name: string) => `${listId}-g-${name.replace(/\s+/g, "-")}`;
  const groups: [string, PaletteCommand[]][] = shownGroups.map(([name, rows]) => [name, rows.map((r) => r.row)]);
  const options: PaletteCommand[] = groups.flatMap(([, list]) => list);
  // The row that stands first is the marked one, and Enter runs it: also a recording that comes in above the settings
  // and commands already there (from 250 ms). Only a row chosen with the arrows or the pointer keeps the mark then. Ask
  // stands first only when nothing matches; it is marked once the search is back and found nothing either.
  const isAsk = (o: PaletteCommand) => o.id === "ask";
  const late = (o: PaletteCommand) => o.id.startsWith("rec-") || o.id === "show-all";
  const nothing = options.every(isAsk);
  const chosenAt = chosenId === null ? -1 : options.findIndex((o) => o.id === chosenId);
  // Opened from the title row's Search with nothing typed, no row is highlighted until the person types or uses the
  // arrows, so a stray Enter runs nothing (Record would otherwise be one key away). Cmd+K keeps its first-row default.
  const idle = inRow && q === "" && chosenAt < 0;
  const selected = chosenAt >= 0 ? chosenAt : idle || (nothing && lookingUp) ? -1 : 0;
  // The mark goes to another row by itself when a recording comes in above it, or when its own row goes away or says
  // something else ("Turn captions off" once they are off). An Enter pressed before that, but handled after it, was for
  // the row marked on the screen then: the rows that were, each until when. Other words or a choice begin anew.
  const asShown = (o: PaletteCommand) => `${o.id} ${o.label}`;
  const markedRow = options[selected] && asShown(options[selected]);
  const mark = useRef<{ row?: string; query: string; chosen: string | null }>({ query, chosen: chosenId });
  const before = useRef<{ row: string; until: number }[]>([]);
  useLayoutEffect(() => {
    const last = mark.current;
    mark.current = { row: markedRow, query, chosen: chosenId };
    if (last.row === markedRow) return;
    const byItself = last.row !== undefined && last.query === query && last.chosen === chosenId;
    before.current = byItself ? [...before.current, { row: last.row!, until: performance.now() }] : [];
  });
  // A row chosen while an Enter waits calls that Enter off: the row runs by an Enter of its own.
  const choice = (at: number) => {
    setChosen(options[at]?.id ?? null);
    setEntered(null);
  };

  // The pointer chooses a row only by moving: rows re-ranked or arriving under a still pointer (recordings coming in, a
  // group appearing) are no choice, so a mouse entering a row or a move event in place chooses nothing. Moved over the
  // marked row it chooses that one too: the mark stays there when recordings come in.
  const pointed = (e: React.MouseEvent, i: number) => {
    const last = pointer.current;
    pointer.current = { x: e.clientX, y: e.clientY };
    if (last && (last.x !== e.clientX || last.y !== e.clientY) && options[i]?.id !== chosenId) choice(i);
  };

  const choose = (option: PaletteCommand | undefined) => {
    if (!option) return;
    onClose();
    // The server still refuses a locked feature (`feature_not_in_plan`); the palette shows what it would bring instead.
    if (option.feature && isLocked(entitlements, option.feature)) openUpgradeSheet(option.feature);
    else option.run();
  };
  // The search is back: the Enter that waited runs what it brought for its words (a recording, else Ask), never a
  // command, which the words may name by then ("stop" once a recording runs).
  useEffect(() => {
    if (entered === null || (lookingUp && entered === query)) return;
    setEntered(null);
    const row = options[selected];
    if (entered === query && !unsearched && row && (late(row) || isAsk(row))) choose(row);
  });

  /** The row an Enter is for: the marked one, or, once the mark went on by itself, the one marked when it was pressed
   * (gone meanwhile: none). A window that hung for a second or longer in between runs neither. */
  const rowFor = (pressed: number) => {
    const was = before.current.find((m) => m.until > pressed);
    if (!was) return options[selected];
    return was.until - pressed < 1000 ? options.find((o) => asShown(o) === was.row) : undefined;
  };

  useEscFromNothing(inputRef, dismiss);
  const onKey = (e: React.KeyboardEvent) => {
    if (e.key === "Escape") {
      e.preventDefault();
      dismiss();
    } else if (e.key === "ArrowDown") {
      e.preventDefault();
      choice((selected + 1) % Math.max(1, options.length));
    } else if (e.key === "ArrowUp") {
      e.preventDefault();
      choice(selected < 0 ? options.length - 1 : (selected - 1 + options.length) % Math.max(1, options.length));
    } else if (e.key === "Enter") {
      e.preventDefault();
      if (look === "v2" && selected < 0 && q !== "" && lookingUp) setEntered(query);
      else choose(rowFor(e.timeStamp));
    }
  };

  return (
    <div className={`palette-backdrop${look === "v2" ? " el-root el-palette" : ""}${inRow && look === "v2" ? " el-palette--row" : ""}`} onMouseDown={(e) => {
      // Its own default (focus moving to the page) is stopped, or the browser would take back the focus given to the opener.
      if (e.target !== e.currentTarget) return;
      e.preventDefault();
      dismiss();
    }}>
      <div className="palette" role="dialog" aria-modal="true" aria-label={t("Command palette")} onKeyDown={onKey} style={fromRow ?? undefined}>
        <div className="palette-field">
          <LucideSearchIcon size={16} />
          {/* A word typed to find something stays as it was typed: the Mac corrects none, and shows no bubble over the results. */}
          <input ref={inputRef} className="input palette-input" autoFocus value={query} placeholder={t("Search recordings, settings, pages… or type a command")}
            autoCorrect="off" autoCapitalize="off" spellCheck={false}
            role="combobox" aria-expanded="true" aria-controls={listId} aria-activedescendant={options[selected] ? `${listId}-${options[selected].id}` : undefined}
            dir={fieldDir(query, t("Search recordings, settings, pages… or type a command"))} onChange={(e) => setWords(e.target.value)} />
          {query && <button type="button" className="btn ghost icon-only palette-clear" aria-label={t("Clear")} onMouseDown={(e) => e.preventDefault()} onClick={() => { setWords(""); inputRef.current?.focus(); }}><LucideXIcon size={14} /></button>}
        </div>
        <div id={listId} className="palette-list" role="listbox" aria-label={t("Results")}>
          {nothing && <div className="palette-empty small muted" role="status">{emptyLine(query, lookingUp, unsearched)}</div>}
          {groups.map(([name, list]) => (
            <div key={name} role="group" aria-labelledby={groupId(name)} className="palette-group">
              <div id={groupId(name)} className="palette-group-head" role="presentation">{t(name)}</div>
              {list.map((o) => {
                const i = options.indexOf(o);
                const record = listed.find((r) => `rec-${r.session.id}` === o.id);
                const hit = record?.hits[0];
                const crumb = (o as { crumb?: string }).crumb;
                return (
                  <div key={o.id} id={`${listId}-${o.id}`} role="option" aria-selected={i === selected} className={`palette-item ${i === selected ? "active" : ""}`}
                    onMouseMove={(e) => pointed(e, i)} onMouseDown={(e) => { e.preventDefault(); choose(o); }}>
                    <span className="palette-label">{record && inRow ? marked(o.label, query) : o.view ?? o.label}{o.feature && <BadgeMark feature={o.feature} />}</span>
                    {o.detail && <span className="palette-detail small muted">{o.detail}</span>}
                    {o.feature && isLocked(entitlements, o.feature) && <span className="sr-only">{lockedWords(featureWords(entitlements, o.feature).name, planName(lowestPlan(entitlements, o.feature)) || null)}</span>}
                    {crumb && <span className="palette-detail small muted">{crumb}</span>}
                    {hit && (
                      <span className="palette-detail small muted" dir="auto">{timestamp(hit.start_ms)} · {snippetParts(hit.snippet, hit.highlights).map((p, k) => (p.hit ? <mark key={k}>{p.text}</mark> : <span key={k}>{p.text}</span>))}</span>
                    )}
                  </div>
                );
              })}
            </div>
          ))}
          {!nothing && unsearched && <div className="palette-empty small muted" role="status">{emptyLine(query, lookingUp, true)}</div>}
        </div>
        <div className="palette-foot small muted">{t("↑ ↓ to choose · Enter to run · Esc to close")}</div>
      </div>
    </div>
  );
}

/** A recording's title with the words typed marked (pure): each typed word where a word of the title starts with it. */
export function marked(title: string, query: string): ReactNode {
  const words = wordsOf(query);
  if (!words.length) return title;
  // Plain text between the marks (text nodes, not elements), so the row's name reads as the title does.
  const out: ReactNode[] = [];
  let text = "";
  title.split(/([^\p{L}\p{M}\p{N}]+)/u).forEach((part, i) => {
    const word = words.find((w) => part.toLowerCase().startsWith(w));
    if (!word) {
      text += part;
      return;
    }
    if (text) out.push(text);
    out.push(<mark key={i}>{part.slice(0, word.length)}</mark>);
    text = part.slice(word.length);
  });
  if (text) out.push(text);
  return out;
}

/** What the palette says when nothing is listed (pure): recordings are searched from two letters, so one letter asks
 * for another rather than saying nothing matches; and a search that did not come back is no "nothing matches" either. */
export function emptyLine(query: string, lookingUp: boolean, unsearched = false): string {
  const q = query.trim();
  if (q.length === 1) return t("Type one more letter to search recordings.");
  if (lookingUp) return t("Searching recordings and transcripts…");
  if (unsearched) return t("Couldn't search your recordings. Try again in a moment.");
  return t("Nothing matches “:q” in recordings, transcripts, settings or pages.", { q });
}
