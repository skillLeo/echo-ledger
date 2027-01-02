import { Fragment, lazy, Suspense, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState, type ReactNode } from "react";
import { useStickyHeight } from "../../lib/stickyHeight";
import { isAnswerLost } from "../../lib/connection";
import { useHeld } from "../../lib/useHeld";
import { hoursWords, useTrashKeepHours } from "../../lib/trash";
import { listen } from "@tauri-apps/api/event";
import { api, errorMessage, newerTranscript, type ClientFolder, type ExportFormat, type LearnOffer, type MeetingPackFormat, type ScreenMoment, type LibraryItem, type SearchResult, type SharedItem, type SmartFolder, type TranscriptDetail, type TranscriptionLanguage, type TranscriptSuggestion, type TranscriptView, type TranscriptViewsState } from "../../lib/ipc";
import { folderLabel, inFolderHere, LIBRARY_VIEWS, type LibraryView as LibraryViewKey } from "../../lib/folders";
import { PageHeader } from "../../components/Page";
import { Menu } from "../../components/Menu";
import { changePreferences, DENSITIES, listKey, loadPreferences, PREFERENCES_EVENT, stepIndex, type Density, type Preferences } from "../../lib/shell";
import { LibraryTable, loadColumns, saveColumns, TABLE_COLUMNS, type TableColumn } from "./LibraryTable";
import { WhatsAppSheet } from "./WhatsAppSheet";
import { StateBanner } from "../../components/StateBanner";
import { beginRecordingDrag, dragJustEnded, dragLabel } from "../../lib/dragMove";
import { SharedWithMe, sentLine } from "./SharedWithMe";
import { MoveRecordingsDialog, moveRecordings, movedText } from "./ProjectDialogs";
import { playerLength, activeIndex, activeWord, continuesTurn, findMatches, hasUncertainWords, KEY_SECONDS, newTerms, playerKey, skipTarget, snippetParts, speakerName, uncertainWord } from "../../lib/player";
import { fixPlaces, heardLine, piecesOf, viewLine, type Place } from "../../lib/lineMarks";
import { ExportMenu, FindBar, HistoryPanel, LearnOfferBar, LineField, PlayerControls, PlayerDock, ReplaceBar, SpeakersPanel, SuggestionPop, VocabularyHint, WaitingLine, Waveform } from "./TranscriptTools";
import { bringLines, giveUpLine, hasNewerText, inTurn, lineOutdated, lineRefused, lineSaved, momentOf, sendingLine, settleLines, useUnsavedLines, type UnsavedLine } from "../../v2/library/unsavedLines";
import { ShareDialog } from "./ShareDialog";
import { copiedTranscript, DEFAULT_UNSURE, formatDuration, formatWhen, timestamp, whenPart, whenParts, type UnsureMarkers } from "../../lib/format";
import { bookmarksOf, namedVersion, namesIn, namesOf, filterByTag, itemState, LIVE_STATUS_MS, libraryTags, needsLiveStatus, recordingName, searchItems, SORT_LABELS, sortItems, type Bookmark, type SortKey } from "../../lib/library";
import { GROUP_LABELS, groupBy, loadChoice, loadOpened, rememberOpened, saveChoice, toggleGroup, type GroupKey, type LibraryViewChoice } from "../../lib/libraryGroups";
import { GroupHeader, ViewMenu } from "./LibraryGrouping";
import { SourceAppBadge, SourceDeviceBadge } from "../../components/SourceBadge";
import { AlertIcon, AppTileIcon, LucideChevronLeftIcon, LucideFileTextIcon, LucideUserIcon, appKind, ChatIcon, CloseIcon, ColumnsIcon, CopyIcon, DeviceBadgeIcon, DownloadIcon, ImportIcon, LibraryIcon, LinkIcon, ListIcon, MonitorIcon, PinIcon, RefreshIcon, SearchIcon, SparkleIcon, TableIcon, TrashIcon } from "../../components/Icons";
import { personInitial } from "../../lib/personInitials";
import { NO_AUDIO_HINT } from "../../lib/pending";
import { BookmarkIcon } from "../../components/ControlIcons";
import { LibraryQueue, type PendingFocus } from "./LibraryQueue";
import { filterByClient, filterByLabel, folderBadge, foldersOf, inSmartView, libraryLabels, smartViewCounts } from "../../lib/organise";
import { BinPanel, BulkBar, OrganisePanel, RowMenu, TitleEditor } from "./LibraryOrganise";
import { useWindowShown } from "../../lib/visibility";
import { MotionGroup, openFromRow, snapshotRow, type RowSnapshot } from "../../lib/motion";
import { activeFilterCount, LibraryFilters, NO_FILTERS, type FilterState, type Source } from "./LibraryFilters";
import { MAIN_LANGUAGES, MORE_LANGUAGES, transcribedIn, englishOnlyRisk, languageLabel, menuLabel, normalizeLanguage, failureLine, canTryAgain, needsKeyAction, partsText, retryLine, retryReason, scriptWarning, transcriptStatusLine, usedBackupEngine } from "../../lib/languages";
import { CallNotesSection } from "./CallNotes";
import { LineScreens, ScreenGallery, ScreenViewer, useSessionScreens } from "./ScreenMoments";
import { screenMarker, screensByLine } from "../../lib/screens";
import { defaultViewOf, improvingView, rowViewsLine, shownExportView, stepOf, transcribingLine, viewPercent } from "../../lib/progress";
import { usePoll } from "../../lib/usePoll";
import { useRowViews } from "../../lib/rowViews";
import { LockedChip, NEEDS_KEY_TEXT } from "./Upgrade";
import { openSettingsSection } from "../../lib/entitlements";
import { ConvertFailed, ConvertingBar, RecordingSteps } from "./RecordingProgress";
import { NO_TARGET, type Notify } from "../../lib/notice";
import { RECOVERED_CHIP, useRecovered } from "../../lib/recovered";
import { confirmAction } from "../../lib/confirm";
import { useChipKey } from "../../lib/chipSelect";
import { needsPlayableCopy, playbackUrlNow, retryPlayback } from "../../lib/playable";
import { overPage } from "../../lib/overPage";
import { useT } from "../../i18n";

/** The newer Library's Transcribe: its question with the minutes it uses and those left in the plan, and its one start. */
const TranscribeDialog = lazy(() => import("../../v2/library/organise").then((m) => ({ default: m.TranscribeDialog })));

type SourceFilter = "all" | "phone" | "desktop" | "web";

export function filterItems(items: LibraryItem[], source: SourceFilter): LibraryItem[] {
  return items.filter((i) => !i.deleted && (source === "all" || i.source_device === source));
}

/** The filter menu: ticked boxes of one group add up, the groups narrow each other, nothing ticked filters nothing. */
export function applyFilters(items: LibraryItem[], f: FilterState): LibraryItem[] {
  return items.filter((i) => !i.deleted
    && (f.sources.size === 0 || f.sources.has(i.source_device as Source))
    && (f.tags.size === 0 || [...f.tags].some((tag) => filterByTag([i], tag).length > 0))
    && (f.views.size === 0 || [...f.views].some((v) => inSmartView(i, v))));
}

/** Status only when it needs the person (DESIGN_SYSTEM.md): a ready recording shows its second line instead, one kept as audio only says so before it. */
const STATE_LABEL = { ready: "Ready", processing: "Transcribing", failed: "Transcription failed", no_audio: "No audio" } as const;

/** Double-check: what a second transcription heard on a line it disagreed on, in the app's own words. The server's
 * label names the engine ("Groq Whisper large-v3"), so it is never shown (D-132). */
const SECOND_HEARD = "A second transcription heard:";

/** Transcript states in which the provider is still working: never shown as an empty transcript (A6.DU3). */
const IN_FLIGHT = new Set(["pending", "submitted", "processing"]);
const isTranscribing = (status?: string | null): boolean => !!status && IN_FLIGHT.has(status);
/** What stands where the transcript would: "Audio only" is said of what is kept so, never of what is on its way to a text. */
function noTranscriptLine(item: LibraryItem): string {
  const final = item.transcript?.final_status;
  if (isTranscribing(final) || (!final && item.status === "processing")) return transcribingLine(item.transcript?.final_progress, "en");
  return transcriptStatusLine(!final && item.status === "uploading" ? "awaiting_device" : final, "en");
}
/** What a read of a transcript was for: the transcript, the recording as the server last changed it, the re-reads. */
const readKey = (id: string, changed: string | null, recheck: number): string => `${id}|${changed ?? ""}|${recheck}`;

const PLAYBACK_EXPIRED = "Playback link expired. Open the recording again.";

/** How often the Library asks whether the Show as views are written yet. */
export const VIEWS_POLL_MS = 5_000;
/** Show as: the views in the order the switch shows them (the original words last), and their names. */
const VIEW_ORDER: TranscriptView[] = ["roman", "urdu", "english", "arabic"];
const VIEW_LABELS: Record<TranscriptView, string> = { roman: "Roman Urdu", english: "English", urdu: "اردو", arabic: "العربية" };

/**
 * A ready row's line: its length, client and bookmarks; while its default view is written, "Converting to Roman Urdu…
 * 60%" with a small spinner in its place, and when that failed, the line with "Couldn't convert to Roman Urdu" after it.
 */
function RowSub({ sub, line }: { sub: string; line: ReturnType<typeof rowViewsLine> }) {
  if (line?.state === "making") return <span className="pill processing" data-testid="row-converting"><span className="spinner" aria-hidden="true" />{line.text}</span>;
  if (line?.state === "failed") return <span className="convert-note" data-testid="row-convert-failed">{[sub, line.text].filter(Boolean).join(" · ")}</span>;
  return <span>{sub}</span>;
}

/** A view's line with its "[?word]" marks shown like the original's unsure words: underlined, without brackets (plan A4). */
function withUnsureMarks(text: string): ReactNode {
  const parts = text.split(/(\[\?[^\]]+\])/);
  if (parts.length === 1) return text;
  return parts.map((part, i) => {
    const marked = /^\[\?([^\]]+)\]$/.exec(part);
    return marked ? <span key={i} className="word uncertain" title={UNSURE_WORD}>{marked[1]}</span> : part;
  });
}

/** Tooltips of what the engine was not sure of (kept as heard). */
const UNSURE_WORD = "Not sure of this word. Click to hear it.";
/** Where typed words are that were not saved, once their page was left. */
const STAYS = "What you typed stays in its line until you close this window.";
const UNSURE_LINE = "The engine was not sure of this line. Click to hear it.";

/** List or Table, kept on this computer. */
const LAYOUT_KEY = "echoledger-library-layout";

/** The subtitle's words for Waiting, Pinned and Failed uploads (v1.6). */
const VIEW_LINE: Record<LibraryViewKey, string> = {
  waiting: "waiting for Keep or Discard.",
  pinned: "pinned.",
  failed: "that did not upload or transcribe. Try again or delete each.",
};

/** The row's time: the clock for today, the day before that (the day group names the rest). */
export function rowTime(iso?: string): string {
  const parts = whenParts(iso);
  if (!parts) return "";
  return whenPart(parts.today || parts.yesterday ? parts.time : parts.day);
}

/**
 * The avatar of a speaker block: the speaker's initial by the one initials rule (lib/personInitials.ts: one letter,
 * leading punctuation skipped, any script), the person icon for a speaker with no name.
 */
function SpeakerAvatar({ name }: { name: string }) {
  return <span className="seg-avatar" aria-hidden="true">{personInitial(name) || <LucideUserIcon size={14} />}</span>;
}

/**
 * Unified library: every recording from every device, searchable by title and transcript text, as a list and the open
 * recording beside it. Recordings waiting for a decision and uploads that need the user sit at the top of the list;
 * `focus` brings one of them into view.
 */
export function LibraryView({ notify, focus = null, onFocusHandled, openRequest = null, initialSelected = null, onSelectedChange, onImport, onOpenClient, smartFolder = null, onSmartFolder, sharedFocus = null, projects = null, smartView = null, crumb = null, aside = null }: {
  notify: Notify;
  focus?: PendingFocus | null;
  onFocusHandled?: () => void;
  /** Open a recording at a moment (from the command palette, a client's notes or an Ask source). */
  openRequest?: { id: string; ms: number; seq: number } | null;
  /** The recording that was open when the last main window was closed (C9). */
  initialSelected?: string | null;
  onSelectedChange?: (id: string | null) => void;
  /** The Import button: picks files and opens the import sheet. */
  onImport?: () => void;
  /** Opens a client's workspace. */
  onOpenClient?: (id: string) => void;
  /** A smart folder the Library shows (since v1.5; the sidebar picks it): null shows every recording. */
  smartFolder?: SmartFolder | null;
  onSmartFolder?: (folder: SmartFolder | null) => void;
  /** An item of Shared with me to open (an echoledger link to it). */
  sharedFocus?: string | null;
  /** Every project, as the sidebar has them (since v1.5); without them the Library asks for its own. */
  projects?: ClientFolder[] | null;
  /** Waiting, Pinned or Failed uploads (v1.6, P4.2): a view of the whole Library. */
  smartView?: LibraryViewKey | null;
  /** The place shown, after "Library" in the breadcrumbs. */
  crumb?: string | null;
  /** The nested column (v1.6, P4.2): the Library's places with their counts. */
  aside?: ReactNode;
}) {
  const { t } = useT();
  // How long a deleted recording can be restored: the server's number, its default until the core says (lib/trash.ts).
  const keepHours = useTrashKeepHours();
  // The Move dialog of one recording (its row menu).
  const [moveFor, setMoveFor] = useState<{ ids: string[]; title: string | null; current: string | null } | null>(null);
  const [items, setItems] = useState<LibraryItem[]>([]);
  // The smart folder's recordings as the server lists them; null until it answered (or when it cannot be reached).
  const [folderItems, setFolderItems] = useState<LibraryItem[] | null>(null);
  const [folderLoading, setFolderLoading] = useState(false);
  // A recording a teammate sent, open read-only beside Shared with me.
  const [sharedOpen, setSharedOpen] = useState<SharedItem | null>(null);
  const folderRead = useRef(0);
  const [filters, setFilters] = useState<FilterState>(NO_FILTERS);
  const [label, setLabel] = useState<string | null>(null);
  const [folder, setFolder] = useState<string | null>(null);
  const [clients, setClients] = useState<ClientFolder[]>([]);
  const [clientsLoaded, setClientsLoaded] = useState(false);
  const [selecting, setSelecting] = useState(false);
  const [binOpen, setBinOpen] = useState(false);
  const [picked, setPicked] = useState<Set<string>>(new Set());
  const [bookmarks, setBookmarks] = useState<Bookmark[]>([]);
  const [query, setQuery] = useState("");
  // Group by and Sort by (Phase 1C), remembered per view: the whole Library and each smart folder.
  const viewKey = smartFolder ?? "all";
  const [choice, setChoiceState] = useState<LibraryViewChoice>(() => loadChoice(viewKey));
  useEffect(() => setChoiceState(loadChoice(viewKey)), [viewKey]);
  const setChoice = (next: Partial<LibraryViewChoice>) => setChoiceState((c) => {
    const merged = { ...c, ...next };
    saveChoice(viewKey, merged);
    return merged;
  });
  const sort = choice.sort;
  const [collapsedGroups, setCollapsedGroups] = useState<Set<string>>(new Set());
  const [opened, setOpened] = useState<Record<string, number>>(loadOpened);
  const recovered = useRecovered();
  const [selected, setSelected] = useState<string | null>(initialSelected);
  // The page pattern (v1.6, P4.4): List or Table, the table's columns, the row the keys are on, and the density
  // (Account → Preferences, here too as on the phone's View sheet).
  const searchRef = useRef<HTMLInputElement | null>(null);
  const [layout, setLayout] = useState<"list" | "table">(() => {
    try {
      return window.localStorage.getItem(LAYOUT_KEY) === "table" ? "table" : "list";
    } catch {
      return "list";
    }
  });
  const chooseLayout = (next: "list" | "table") => {
    setLayout(next);
    try {
      window.localStorage.setItem(LAYOUT_KEY, next);
    } catch {
      // Storage can be unavailable; the choice then lasts until the app restarts.
    }
  };
  const [columns, setColumns] = useState<Set<TableColumn>>(loadColumns);
  const toggleColumn = (id: TableColumn) => setColumns((c) => {
    const next = new Set(c);
    if (!next.delete(id)) next.add(id);
    saveColumns(next);
    return next;
  });
  const [cursor, setCursor] = useState<string | null>(null);
  // Send to WhatsApp (v1.6, P5.5): the recording its sheet is for (opened from its row's menu or its page).
  const [whatsFor, setWhatsFor] = useState<string | null>(null);
  // Transcribe on a recording kept as audio only: the one its question is for.
  const [transcribeFor, setTranscribeFor] = useState<readonly string[] | null>(null);
  const [density, setDensity] = useState<Density>(() => loadPreferences().density);
  useEffect(() => {
    const follow = (e: Event) => setDensity((e as CustomEvent<Preferences>).detail?.density ?? loadPreferences().density);
    window.addEventListener(PREFERENCES_EVENT, follow);
    return () => window.removeEventListener(PREFERENCES_EVENT, follow);
  }, []);
  const chooseDensity = (next: Density) => {
    changePreferences({ density: next });
    setDensity(next);
  };
  useEffect(() => onSelectedChange?.(selected), [selected, onSelectedChange]);
  useEffect(() => {
    if (selected) setOpened(rememberOpened(selected));
  }, [selected]);
  const [transcript, setTranscript] = useState<TranscriptDetail | null>(null);
  // How unsure words are marked in copied text (the console's choice, plan A4).
  const [unsure, setUnsure] = useState<UnsureMarkers>(DEFAULT_UNSURE);
  useEffect(() => {
    api.unsureMarkers().then((m) => { if (m) setUnsure({ ...DEFAULT_UNSURE, ...m }); }).catch(() => undefined);
  }, []);
  const [playbackUrl, setPlaybackUrl] = useState<string | null>(null);
  // STO-E: the app's playable copy of the audio is being made (a Mac whose web view cannot play Ogg).
  const [preparingAudio, setPreparingAudio] = useState(false);
  // What the audio file says its length is (E1): the player's length when the server has none yet.
  const [mediaSeconds, setMediaSeconds] = useState<number | null>(null);
  useEffect(() => setMediaSeconds(null), [playbackUrl]);
  const [activeSegment, setActiveSegment] = useState(-1);
  const [activeWordIndex, setActiveWordIndex] = useState(-1);
  const [nowMs, setNowMs] = useState(0);
  const [playing, setPlaying] = useState(false);
  // null until the recording's own answer came: Speakers can't save before that.
  const [speakerNames, setSpeakerNames] = useState<Record<string, string> | null>(null);
  /** The version of the text they are for (namedVersion). */
  const [named, setNamed] = useState<string | null>(null);
  const [namesFailed, setNamesFailed] = useState(false);
  const [rate, setRate] = useState(1);
  const [skipSilence, setSkipSilence] = useState(false);
  const [follow, setFollow] = useState(true);
  const [editing, setEditing] = useState(false);
  // The open panel and the recording it was opened for (D-166): see `panel` below.
  const [panelState, setPanelState] = useState<{ name: "replace" | "speakers" | "history" | "share" | null; recording: string | null }>({ name: null, recording: null });
  const [vocabTerms, setVocabTerms] = useState<string[]>([]);
  // "Always write X as Y for Acme?" offers from the last edit (since v1.4), asked one at a time.
  const [learn, setLearn] = useState<LearnOffer[]>([]);
  // The suggested fix opened from its mark, and whether a decision is on its way.
  const [openSuggestion, setOpenSuggestion] = useState<number | null>(null);
  const [suggestBusy, setSuggestBusy] = useState(false);
  // Find in the transcript on screen.
  const [findOpen, setFindOpen] = useState(false);
  const [findQuery, setFindQuery] = useState("");
  const [findIndex, setFindIndex] = useState(0);
  const [found, setFound] = useState<SearchResult["data"]>([]);
  const segmentsRef = useRef<HTMLDivElement | null>(null);
  /** A moment to play once the recording opened from a search hit has loaded. */
  const pendingSeek = useRef<number | null>(null);
  const [playbackError, setPlaybackError] = useState<string | null>(null);
  const audioRef = useRef<HTMLAudioElement | null>(null);
  /** Bumped on every selection change; an answer that belongs to an older selection is dropped (A6.DU2). */
  const selection = useRef(0);
  const playbackRefreshed = useRef(false);
  const [loading, setLoading] = useState(false);
  // C6: the first local read (skeleton until then), the last sync error (Retry) and a transcript that did not load.
  const [loaded, setLoaded] = useState(false);
  const [syncError, setSyncError] = useState<string | null>(null);
  const [transcriptError, setTranscriptError] = useState(false);
  const [transcriptAttempt, setTranscriptAttempt] = useState(0);

  const refresh = useCallback(async () => {
    setLoading(true);
    try {
      setItems(await api.refreshLibrary());
      setSyncError(null);
    } catch (e) {
      notify(errorMessage(e), true);
      setSyncError(errorMessage(e));
      setItems(await api.library().catch(() => []));
    } finally {
      setLoading(false);
    }
  }, [notify]);

  useEffect(() => {
    api.library().then(setItems).catch(() => undefined).finally(() => setLoaded(true));
    refresh();
    const un = listen("library:updated", () => api.library().then(setItems).catch(() => undefined));
    return () => {
      un.then((f) => f()).catch(() => undefined);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // A smart folder is read from the server when it opens and again shortly after the library changed; the saved
  // recordings stand in until it answers, or while it cannot be reached. Shared with me reads its own list.
  useEffect(() => {
    setFolderItems(null);
    setSharedOpen(null);
    const token = ++folderRead.current;
    if (!smartFolder || smartFolder === "shared") return;
    const read = () => {
      setFolderLoading(true);
      api.libraryFolder(smartFolder)
        .then((list) => { if (token === folderRead.current) setFolderItems(list); }, () => undefined)
        .finally(() => { if (token === folderRead.current) setFolderLoading(false); });
    };
    read();
    let timer = 0;
    const un = listen("library:updated", () => {
      window.clearTimeout(timer);
      timer = window.setTimeout(read, 400);
    });
    return () => {
      window.clearTimeout(timer);
      un.then((f) => f()).catch(() => undefined);
    };
  }, [smartFolder]);

  // Live status: while a recording uploads or is transcribed, the list and the open recording sync every few seconds
  // on their own (quietly: a failed try just waits for the next one) and stop once nothing is moving. Only while the
  // window is on screen (C9).
  const shown = useWindowShown();
  const live = useMemo(() => needsLiveStatus(items), [items]);
  useEffect(() => {
    if (!live || !shown) return;
    let alive = true;
    let timer = 0;
    const next = () => {
      timer = window.setTimeout(() => {
        api.refreshLibrary()
          .then((fresh) => { if (alive) setItems(fresh); })
          .catch(() => undefined)
          .finally(() => { if (alive) next(); });
      }, LIVE_STATUS_MS);
    };
    next();
    return () => {
      alive = false;
      window.clearTimeout(timer);
    };
  }, [live, shown]);

  // The rows' "Converting to Roman Urdu… 60%" (U19): their views are asked about while they are written; once one is
  // ready or failed the Library syncs, for the title the server may have written in Roman Urdu meanwhile.
  const quietSync = useCallback(() => {
    api.refreshLibrary().then(setItems).catch(() => undefined);
  }, []);
  const rowViews = useRowViews(items, quietSync);

  const tags = useMemo(() => libraryTags(items), [items]);
  const anyBookmarks = useMemo(() => items.some((i) => !i.deleted && (i.marker_count ?? 0) > 0), [items]);
  const labels = useMemo(() => libraryLabels(items), [items]);
  const viewCounts = useMemo(() => smartViewCounts(items), [items]);
  const pickedIds = useMemo(() => [...picked].filter((id) => items.some((i) => i.id === id && !i.deleted)), [picked, items]);
  const togglePicked = (id: string) => setPicked((p) => { const next = new Set(p); if (next.has(id)) next.delete(id); else next.add(id); return next; });
  const endSelecting = () => { setSelecting(false); setPicked(new Set()); };
  const folders = useMemo(() => foldersOf(items, projects ? [...projects, ...clients.filter((c) => !projects.some((p) => p.id === c.id))] : clients), [items, clients, projects]);
  const addClient = (client: ClientFolder) => setClients((list) => [...list.filter((c) => c.id !== client.id), client]);
  /** Recordings dropped on a project or the Inbox in the sidebar (since v1.5); the library then syncs on its own. */
  const dropMove = async (ids: string[], projectId: string | null) => {
    try {
      await moveRecordings(ids, projectId);
      notify(movedText(ids.length, items.find((i) => i.id === ids[0])?.title, folders, projectId, "en"), false,
        projectId ? { kind: "project", id: projectId } : { kind: "library", folder: "inbox" });
      if (ids.length > 1) endSelecting();
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };
  /** A row pressed and moved: the recording, or every selected one when it is selected, follows the pointer. */
  const startDrag = (e: React.PointerEvent, item: LibraryItem) => {
    const ids = selecting && picked.has(item.id) ? pickedIds : [item.id];
    beginRecordingDrag(e, () => ({ ids, label: dragLabel(ids.map((id) => items.find((i) => i.id === id)?.title), "en") }), (moved, projectId) => void dropMove(moved, projectId));
  };
  // A smart folder's recordings: the server's list (each shown as saved here when it is), else what this computer can tell.
  const shared = smartFolder === "shared";
  const folderBase = useMemo(() => {
    if (smartView) return items.filter((i) => inSmartView(i, smartView));
    // A call's session still `recording` (being recorded, or waiting for Keep or Discard) is only in Waiting, as on the
    // server and in the new design (contract 2.0.0-z).
    const listed = items.filter((i) => i.status !== "recording");
    if (!smartFolder || smartFolder === "shared") return listed;
    if (folderItems === null) return listed.filter((i) => inFolderHere(i, smartFolder) === true);
    const saved = new Map(items.map((i) => [i.id, i]));
    return folderItems.map((i) => saved.get(i.id) ?? i).filter((i) => !i.deleted);
  }, [items, smartFolder, folderItems, smartView]);
  // Recently opened reads the times kept when the list was shown, so opening a recording does not move it under the pointer.
  const openedAtSort = useMemo(() => opened, [sort]); // eslint-disable-line react-hooks/exhaustive-deps
  const filtered = useMemo(() => sortItems(searchItems(filterByClient(filterByLabel(applyFilters(folderBase, filters), label), folder), query), sort, openedAtSort), [folderBase, filters, label, folder, query, sort, openedAtSort]);
  const groups = useMemo(() => groupBy(filtered, choice.group, sort), [filtered, choice.group, sort]);
  // Shared with me keeps its own list; everything else may be a table.
  const tableView = layout === "table" && smartFolder !== "shared";
  // The rows the keys move through: the shown ones, in order, not those of a folded group.
  const rows = useMemo(() => groups.flatMap((g) => (collapsedGroups.has(g.key) ? [] : g.items)), [groups, collapsedGroups]);
  const toggleCollapsed = (key: string) => setCollapsedGroups((c) => {
    const next = new Set(c);
    if (next.has(key)) next.delete(key);
    else next.add(key);
    return next;
  });
  // A recording opened from a transcript match stays open even when its title does not match the typed words.
  const [hitSelected, setHitSelected] = useState<string | null>(null);
  const sharedSession = sharedOpen?.session && sharedOpen.session.id === selected ? sharedOpen.session : null;
  // In Shared with me only a recording a teammate sent is open beside the list.
  const current = shared ? sharedSession
    : filtered.find((i) => i.id === selected) ?? (hitSelected !== null && hitSelected === selected ? items.find((i) => i.id === selected && !i.deleted) : undefined) ?? null;
  // A recording a teammate sent can be played and read, not changed.
  const readOnly = !!current && current === sharedSession;
  // The way out is named only where the button Re-transcribe stands beside it.
  const wrongScript = scriptWarning(current?.transcript?.script_warning, !readOnly && current?.transcript?.final_error_code !== "no_audio" && current?.transcript?.final_status ? "button" : null, "en");
  // A panel belongs to the recording it was opened for (D-166): another recording opens without it, and re-reading the
  // same recording's transcript closes only the panels that work on that transcript (below), never Share.
  const panel = panelState.recording !== null && panelState.recording === (current?.id ?? null) ? panelState.name : null;
  const setPanel = (name: typeof panelState.name) => setPanelState({ name, recording: name ? current?.id ?? null : null });
  // The recording page opening from its row (since v1.5): the row clicked last, until the page shows it.
  const detailRef = useRef<HTMLDivElement>(null);
  const opening = useRef<RowSnapshot | null>(null);
  const pageMotion = useMemo(() => new MotionGroup(), []);
  useLayoutEffect(() => {
    const from = opening.current;
    if (!from || !current || current.id !== from.id || !detailRef.current) return;
    opening.current = null;
    openFromRow(pageMotion, detailRef.current, from);
  }, [current, pageMotion]);
  useEffect(() => () => pageMotion.stop(), [pageMotion]);
  // Screen moments (since v1.5): read when the recording has any; each sits after the line of its moment.
  const { screens, reload: reloadScreens } = useSessionScreens(current && !readOnly ? current.id : null, current?.screen_count);
  const [screenOpen, setScreenOpen] = useState<number | null>(null);
  const [galleryOpen, setGalleryOpen] = useState(false);
  // The server has meeting packs: its config says so, or the recording carries `screen_count` (a recording synced
  // before the server was updated keeps its old shape, so its item alone cannot say).
  const [packServer, setPackServer] = useState(false);
  useEffect(() => {
    setScreenOpen(null);
    setGalleryOpen(false);
    if (current?.id) api.screensStatus().then((s) => setPackServer(s.onServer)).catch(() => undefined);
  }, [current?.id]);
  // Transcript matches of a smart folder's own recordings only.
  const shownHits = useMemo(() => (smartFolder ? found.filter((r) => folderBase.some((i) => i.id === r.session.id)) : found), [smartFolder, found, folderBase]);
  // The full client list (folders without recordings too) is fetched once, when a recording is opened or selecting starts.
  const needClients = (!!current || selecting || moveFor !== null) && !projects;
  useEffect(() => {
    if (!needClients || clientsLoaded) return;
    setClientsLoaded(true);
    api.clients().then((r) => setClients(r.data ?? [])).catch(() => undefined); // offline: the folders of synced recordings still show
  }, [needClients, clientsLoaded]);

  const finalStatus = current?.transcript?.final_status ?? null;
  // Which version is shown: the transcript (newest) or the other one (the previous transcript after Re-transcribe as).
  const [version, setVersion] = useState<"final" | "alternate">("final");
  const alternateId = current?.transcript?.alternate_status === "completed" ? current?.transcript?.alternate_transcript_id ?? null : null;
  /** What stands at the voices on the page: null until they are read. */
  const namesHere = speakerNames && namesIn(transcript, speakerNames, named);
  /** A line being edited has the keyboard: a better version of the text waits until the person has left it. */
  const [typing, setTyping] = useState<number | null>(null);
  const typingNow = useRef(typing);
  typingNow.current = typing;
  const finalId = useHeld(version === "alternate" && alternateId ? alternateId : current?.transcript?.final_transcript_id ?? null, typing !== null, current?.id ?? null);
  const liveId = current?.transcript?.live_transcript_id ?? null;
  const [retranscribeLanguage, setRetranscribeLanguage] = useState<string>("");
  // "English only" on a recording with Urdu in it is said once (the engine would translate the Urdu).
  const [englishWarned, setEnglishWarned] = useState(false);
  useEffect(() => {
    setVersion("final");
    setRetranscribeLanguage(current?.language ?? "");
    setEnglishWarned(false);
    setTranscribeFor(null);
  }, [current?.id]);
  const englishRisk = retranscribeLanguage === "en" && englishOnlyRisk(current?.transcript?.final_language, current?.transcript?.preview);
  const retranscribe = async () => {
    if (!current) return;
    if (englishRisk && !englishWarned) {
      setEnglishWarned(true);
      return;
    }
    try {
      await api.retranscribe(current.id, (retranscribeLanguage || null) as TranscriptionLanguage | null);
      // Classic keeps its message (RTX-01 lead decision): it has no Improve line, and the transcript shown stays as it is.
      notify(`Re-transcribing in ${languageLabel(retranscribeLanguage || null, "en")}. The current transcript stays until the new one is ready.`, false, { kind: "recording", id: current.id });
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };
  /** "This is a quick transcript. Make a better one?" (v1.5; RTX-01's words): the same language again, so the preferred
   * engine gets another try. */
  const retranscribeSame = async () => {
    if (!current) return;
    const language = (current.language ?? null) as TranscriptionLanguage | null;
    try {
      await api.retranscribe(current.id, language);
      notify(`Re-transcribing in ${languageLabel(language, "en")}. The current transcript stays until the new one is ready.`, false, { kind: "recording", id: current.id });
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };
  // The final transcript while it is still being made (v1.5): an Urdu or Auto one that waits for its preferred engine
  // says when it tries again. When it is the transcript shown (no live captions) its detail says so and a fresh read
  // replaces it; behind the live captions it is read on its own. Either way it is read again whenever the recording
  // changes on the server (every new retry time touches it), shortly after the retry time, and every minute once that
  // time has passed.
  const transcribingFinalId = isTranscribing(finalStatus) ? current?.transcript?.final_transcript_id ?? null : null;
  const finalShown = transcribingFinalId !== null && ((isTranscribing(finalStatus) && liveId) || finalId || liveId) === transcribingFinalId;
  const sessionChanged = current?.updated_at ?? null;
  const [finalRead, setFinalRead] = useState<{ id: string; detail: TranscriptDetail } | null>(null);
  // The reads after a retry time, counted per transcript, and what the transcript on screen was last read for.
  const [rechecks, setRechecks] = useState<{ id: string | null; n: number }>({ id: null, n: 0 });
  const recheck = rechecks.id === transcribingFinalId ? rechecks.n : 0;
  const shownRead = useRef<string | null>(null);
  /** The recording whose transcript stands on the page: for a moment still the last one, when another is opened. */
  const transcriptOf = useRef<LibraryItem | null>(null);
  /** Another version that a refusal brought with it (showNewer): it is on the page, the Library names it a moment later. */
  const brought = useRef<string | null>(null);
  /** The version that the names typed in Speakers go along to, because it came with the refusal to save them (saveSpeakers). */
  const namesGoTo = useRef<string | null>(null);
  // The transcript this page reads (the live captions while the final one is made): while it is on its way the page
  // says so, never what an empty answer would mean (D-052).
  const readingTranscript = !transcript && !transcriptError && !!((isTranscribing(finalStatus) && liveId) || finalId || liveId);
  useEffect(() => {
    // While the final transcript is still being made, the live captions (when there are any) are worth reading.
    const id = (isTranscribing(finalStatus) && liveId) || finalId || liveId;
    const here = id !== null && brought.current === id;
    brought.current = null;
    // Nothing is read again but the names, and what is typed into Find and replace stays.
    if (here) {
      readNamesAgain();
      return;
    }
    const token = ++selection.current;
    const latest = () => token === selection.current;
    setTranscript(null);
    setTranscriptError(false);
    setPlaybackUrl(null);
    setPreparingAudio(false);
    setBookmarks([]);
    setSpeakerNames(null);
    setNamesFailed(false);
    setPlaybackError(null);
    setActiveSegment(-1);
    setActiveWordIndex(-1);
    setNowMs(0);
    setPlaying(false);
    setEditing(false);
    // Replace, Speakers and History work on the transcript being (re)read; Share is the recording's and stays open.
    setPanelState((open) => (open.name === "share" ? open : { name: null, recording: null }));
    setVocabTerms([]);
    setLearn([]);
    setOpenSuggestion(null);
    playbackRefreshed.current = false;
    shownRead.current = id ? readKey(id, sessionChanged, recheck) : null;
    if (id) {
      api.transcript(id).then((t) => {
        if (!latest()) return;
        transcriptOf.current = current ?? null;
        setTranscript(t);
      }).catch(() => {
        if (!latest()) return;
        setTranscript(null);
        setTranscriptError(true);
      });
    }
    // Temporary signed URL to the decrypted recording; the server streams it with Range support.
    if (current) {
      api
        .session(current.id)
        .then((d) => {
          if (!latest()) return;
          // STO-E: a Mac that cannot play Ogg gets the app's playable copy a moment later ("Preparing audio…" till then).
          setPreparingAudio(needsPlayableCopy(d));
          setPlaybackUrl(playbackUrlNow(d, (url) => {
            if (!latest()) return;
            setPlaybackUrl(url);
            setPreparingAudio(false);
          }));
          setBookmarks(bookmarksOf(d));
          setSpeakerNames(namesOf(d));
          setNamed(namedVersion(d));
        })
        .catch(() => {
          if (!latest()) return;
          setPlaybackUrl(null);
          setNamesFailed(true);
        });
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [current?.id, finalId, liveId, finalStatus, transcriptAttempt]);
  useEffect(() => {
    if (!transcribingFinalId) return;
    // The transcript on screen was read for this very state of the recording a moment ago.
    if (finalShown && shownRead.current === readKey(transcribingFinalId, sessionChanged, recheck)) return;
    let alive = true;
    const token = selection.current;
    api.transcript(transcribingFinalId).then((t) => {
      if (!alive) return;
      if (!finalShown) setFinalRead({ id: transcribingFinalId, detail: t });
      else if (token === selection.current) setTranscript((shown) => (shown?.id === t.id ? t : shown));
    }).catch(() => undefined);
    return () => {
      alive = false;
    };
  }, [transcribingFinalId, finalShown, recheck, sessionChanged]);
  const waitingFinal = !transcribingFinalId ? null
    : finalShown ? (transcript?.id === transcribingFinalId ? transcript : null)
      : finalRead?.id === transcribingFinalId ? finalRead.detail : null;
  const retryAt = waitingFinal?.retry_at ? Date.parse(waitingFinal.retry_at) : NaN;
  useEffect(() => {
    if (!transcribingFinalId || Number.isNaN(retryAt)) return;
    // A little after the retry time (at least every 6 hours, the longest wait); once it has passed, every minute until
    // the transcript says what came of it.
    const due = retryAt + 15_000 - Date.now();
    const timer = window.setTimeout(
      () => setRechecks((r) => ({ id: transcribingFinalId, n: (r.id === transcribingFinalId ? r.n : 0) + 1 })),
      due > 0 ? Math.min(due, 6 * 3_600_000) : 60_000,
    );
    return () => window.clearTimeout(timer);
  }, [transcribingFinalId, retryAt, recheck]);
  const retrying = retryLine(waitingFinal, undefined, "en");
  // Find starts over for every recording.
  useEffect(() => {
    setFindOpen(false);
    setFindQuery("");
    setFindIndex(0);
  }, [current?.id]);

  /** The signed playback URL lives 30 minutes (docs/API.md); a failed load asks for a fresh one once (A6.DU8). */
  const onPlaybackError = () => {
    if (!current) return;
    const token = selection.current;
    const failedUrl = playbackUrl;
    const expired = () => {
      if (token !== selection.current) return;
      setPlaybackUrl(null);
      setPlaybackError(PLAYBACK_EXPIRED);
    };
    if (playbackRefreshed.current) return expired();
    playbackRefreshed.current = true;
    api
      .session(current.id)
      .then((d) => {
        if (token !== selection.current) return;
        retryPlayback(d, failedUrl, (next) => token === selection.current && setPlaybackUrl(next), expired);
      })
      .catch(expired);
  };

  // Server search of every transcript once two characters are typed (the list below filters titles locally).
  useEffect(() => {
    const q = query.trim();
    if (q.length < 2) {
      setFound([]);
      return;
    }
    let alive = true;
    const timer = window.setTimeout(() => {
      api.searchLibrary({ q }).then((r) => alive && setFound(r.data)).catch(() => alive && setFound([]));
    }, 350);
    return () => {
      alive = false;
      window.clearTimeout(timer);
    };
  }, [query]);

  useEffect(() => {
    if (openRequest) openHit(openRequest.id, openRequest.ms);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [openRequest?.seq]);

  // Show as (since v1.2): the Roman Urdu, Urdu or English view instead of the original words, once the server made it.
  const [showAs, setShowAs] = useState<"original" | TranscriptView>("original");
  const transcriptId = transcript?.id ?? null;
  // The views as last read, with the words they are of: another version, or the same one after a change, has its own.
  const words = transcript ? `${transcript.id} ${transcript.edited_at ?? ""}` : null;
  const wordsNow = useRef(words);
  wordsNow.current = words;
  const [viewsRead, setViewsRead] = useState<{ words: string | null; state: TranscriptViewsState } | null>(null);
  const views = viewsRead?.words === words ? viewsRead.state : null;
  const setViews = (state: TranscriptViewsState) => { if (wordsNow.current === words) setViewsRead({ words, state }); };
  // The transcript and recording on screen, for answers that come back late: an answer for another one is dropped
  // (D-157), never written over the one now open.
  const shownTranscript = useRef(transcriptId);
  shownTranscript.current = transcriptId;
  const shownSession = useRef(current?.id ?? null);
  shownSession.current = current?.id ?? null;
  // The person picked a view (or Original) on this recording: views that become ready never switch it for them.
  const viewPicked = useRef(false);
  // Another transcript starts on its original words, and what was offered, opened or marked in the lines of the one before
  // goes with them. Set back while rendering it, not in an effect after: a view pressed the moment its buttons show would
  // otherwise be set back to Original once its views had already come.
  const [linesOf, setLinesOf] = useState<string | null>(transcriptId);
  if (linesOf !== transcriptId) {
    setLinesOf(transcriptId);
    setShowAs("original");
    viewPicked.current = false;
    setLearn([]);
    setVocabTerms([]);
    setOpenSuggestion(null);
    setPanelState((open) => (open.name === "history" || (open.name === "speakers" && namesGoTo.current !== transcriptId) ? { name: null, recording: null } : open));
    // The player can go on meanwhile: the line of its moment.
    const at = transcript && activeSegment >= 0 ? activeIndex(transcript.segments, nowMs) : -1;
    setActiveSegment(at);
    setActiveWordIndex(transcript && at >= 0 ? activeWord(transcript.segments[at].words, nowMs) : -1);
  }
  // Words that were changed while a view of them is read (Find and replace, Restore) stand there as heard until it is read again.
  useEffect(() => {
    if (transcript && showAs !== "original" && !views) void chooseView(showAs, false);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [words]);
  useEffect(() => {
    // Open in the default view (console setting) when it is made for this recording.
    const summary = transcript?.views;
    if (summary?.status === "ready" && summary.default && summary.default !== "original" && summary.available.includes(summary.default)) void chooseView(summary.default);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [transcriptId]);
  useEffect(() => {
    if (editing) setShowAs("original");
  }, [editing]);
  // While the server is writing the views, ask again every few seconds: for the chosen view, and (Phase 1C) for the slim
  // "Improving Roman Urdu… 60%" bar over the transcript, which is readable meanwhile.
  const viewsMaking = views ? views.status === "making" : transcript?.views?.status === "making";
  const viewsProgress = views?.progress ?? transcript?.views?.progress;
  const barView = viewsMaking ? improvingView(viewsProgress, showAs, transcript?.views?.default) : null;
  const barPercent = barView ? viewPercent(viewsProgress, barView) : null;
  // The default view (Roman Urdu for an Urdu call) could not be written: it stopped, or went quiet for too long and the
  // server gave up. Said under the bar's place with Try again, so it never seems to be converting forever.
  const viewsFailed = (views ? views.status : transcript?.views?.status) === "failed";
  const failedView = viewsFailed ? (showAs !== "original" ? showAs : defaultViewOf(transcript?.views)) : null;
  const [viewsRetrying, setViewsRetrying] = useState(false);
  const retryViews = async () => {
    const id = transcriptId;
    if (!id || viewsRetrying) return;
    setViewsRetrying(true);
    try {
      const state = await api.makeTranscriptViews(id);
      if (shownTranscript.current === id) setViews(state);
    } catch (e) {
      notify(errorMessage(e), true);
    } finally {
      setViewsRetrying(false);
    }
  };
  // What the page reads about its views goes to its row too, so both say the same.
  const noteRowViews = rowViews.note;
  useEffect(() => {
    if (views && current && current.transcript?.final_transcript_id === transcriptId) noteRowViews(current, views);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [views]);
  // A failed read never stops it (usePoll keeps asking, and waits while the window is hidden), so the converting line
  // can't spin for ever on one lost answer; the server says "failed" itself after 20 quiet minutes.
  const pollingViews = !!transcriptId && viewsMaking && !(showAs === "original" && readOnly);
  const readViews = async () => {
    const id = transcriptId;
    if (!id) return;
    const v = await api.transcriptViews(id);
    // Only for the transcript still on screen: another recording opened meanwhile drops it.
    if (shownTranscript.current === id) setViews(v);
  };
  useEffect(() => {
    if (pollingViews && !views) void readViews().catch(() => undefined);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [transcriptId, pollingViews]);
  usePoll(pollingViews, readViews, VIEWS_POLL_MS);
  // Views that become ready swap in where the reader is (C3): the default view, unless the person chose one.
  const anchor = useRef<{ index: number; top: number } | null>(null);
  const keepPlace = () => {
    const rows = detailRef.current?.querySelectorAll<HTMLElement>(".segments .segment");
    const box = detailRef.current?.getBoundingClientRect();
    if (!rows || !box) return;
    const index = Array.from(rows).findIndex((r) => r.getBoundingClientRect().bottom > box.top);
    if (index >= 0) anchor.current = { index, top: rows[index].getBoundingClientRect().top };
  };
  useLayoutEffect(() => {
    const kept = anchor.current;
    anchor.current = null;
    const row = kept && detailRef.current?.querySelectorAll<HTMLElement>(".segments .segment")[kept.index];
    if (kept && row && detailRef.current) detailRef.current.scrollTop += row.getBoundingClientRect().top - kept.top;
  }, [showAs, views]);
  const wasMaking = useRef(false);
  useEffect(() => {
    const making = views?.status === "making";
    const becameReady = wasMaking.current && views?.status === "ready";
    wasMaking.current = making;
    const preferred = transcript?.views?.default;
    // The server may have named the recording in Roman Urdu meanwhile: the shown title comes from a fresh read.
    if (becameReady && !readOnly) quietSync();
    if (becameReady && !viewPicked.current && showAs === "original" && preferred && preferred !== "original" && views?.available.includes(preferred)) {
      keepPlace();
      setShowAs(preferred);
    } else if (becameReady) {
      keepPlace();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [views]);
  // The latest press: a failure only sets Original back when nothing was pressed since (D-157).
  const viewPress = useRef(0);
  const chooseView = async (view: "original" | TranscriptView, picked = true) => {
    const press = ++viewPress.current;
    setShowAs(view);
    const id = transcriptId;
    if (view === "original" || !id || views?.status === "ready") return;
    const stillHere = () => shownTranscript.current === id;
    const backToOriginal = () => {
      if (stillHere() && viewPress.current === press) setShowAs("original");
    };
    try {
      let state = await api.transcriptViews(id);
      if (!stillHere()) return;
      // A recording a teammate sent is only read: its views show once its owner has them made.
      if (readOnly && (state.status === "none" || state.status === "failed")) {
        backToOriginal();
        return;
      }
      // One that failed is made again only when somebody presses it: the page says so, with Try again.
      if (state.status === "none" || (state.status === "failed" && picked)) state = await api.makeTranscriptViews(id);
      if (!stillHere()) return;
      setViews(state);
    } catch (e) {
      if (!stillHere()) return;
      notify(errorMessage(e), true);
      backToOriginal();
    }
  };
  const viewText = (i: number): string | null => (showAs !== "original" && views?.status === "ready" ? views[showAs]?.[i] ?? null : null);
  const screensAfter = useMemo(() => screensByLine(transcript?.segments ?? [], screens ?? []), [transcript, screens]);
  const openScreen = (screen: ScreenMoment) => setScreenOpen(Math.max(0, (screens ?? []).findIndex((s) => s.id === screen.id)));
  const deleteScreen = async (screen: ScreenMoment) => {
    if (!current || !(await confirmAction({ title: `Delete screen ${screen.index}?`, body: "The recording and its transcript stay.", confirm: "Delete", tone: "danger" }))) return;
    try {
      await api.deleteScreen(current.id, screen.id);
      setScreenOpen(null);
      reloadScreens();
      notify(`Deleted screen ${screen.index}`, false, NO_TARGET);
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };
  // Unsure words go into the copy as "[?word]" (or the console's style); Copy for AI starts with the note line and puts
  // each screen ("[Screen 7 at 14:32: …]") after the line of its moment.
  /** The text Send to WhatsApp sends: what Copy text copies, in the view being read. */
  const whatsAppText = (): string => {
    const segments = (transcript?.segments ?? []).map((seg) => ({ ...seg, speaker: speakerName(namesHere ?? undefined, seg.speaker) }));
    return copiedTranscript(segments, viewText, false, unsure);
  };
  const copy = async (withTimestamps: boolean, forAi = false) => {
    if (!transcript) return;
    try {
      const segments = transcript.segments.map((s) => ({ ...s, speaker: speakerName(namesHere ?? undefined, s.speaker) }));
      const after = (i: number) => (screensAfter.get(i) ?? []).map(screenMarker);
      await navigator.clipboard.writeText(copiedTranscript(segments, viewText, withTimestamps, unsure, forAi, after));
      notify(forAi ? "Copied for AI, with the note on unsure words" : withTimestamps ? "Copied with timestamps" : "Copied", false, NO_TARGET);
    } catch {
      notify("Could not access the clipboard", true);
    }
  };

  // Find: the lines as shown (a view's words when one is on), every match, and the one in focus.
  const shownLines = useMemo(() => (transcript ? transcript.segments.map((s, i) => { const view = viewText(i); return view === null ? s.text : viewLine(view).text; }) : []),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [transcript, showAs, views]);
  const matches = useMemo(() => (findOpen ? findMatches(shownLines, findQuery) : []), [findOpen, shownLines, findQuery]);
  const currentMatch = matches.length > 0 ? Math.min(findIndex, matches.length - 1) : -1;
  useEffect(() => setFindIndex(0), [findQuery]);
  useEffect(() => {
    if (currentMatch < 0) return;
    segmentsRef.current?.querySelector<HTMLElement>("mark.find-hit.current")?.scrollIntoView?.({ block: "center", behavior: "smooth" });
  }, [currentMatch, findQuery]);
  const stepFind = (delta: 1 | -1) => {
    if (matches.length === 0) return;
    setFindIndex((i) => (Math.min(i, matches.length - 1) + delta + matches.length) % matches.length);
  };

  const seek = (ms: number) => {
    const audio = audioRef.current;
    if (!audio) return;
    audio.currentTime = ms / 1000;
    void audio.play().catch(() => undefined);
  };

  const onTimeUpdate = () => {
    const audio = audioRef.current;
    if (!audio) return;
    const t = audio.currentTime * 1000;
    // No text (kept as audio only, or not read yet): the clock is all there is to move.
    if (!transcript) return setNowMs(t);
    if (skipSilence && !audio.paused) {
      const target = skipTarget(transcript.segments, t);
      if (target !== null) {
        audio.currentTime = target / 1000;
        return;
      }
    }
    const index = activeIndex(transcript.segments, t);
    setNowMs(t);
    setActiveWordIndex(index >= 0 ? activeWord(transcript.segments[index].words, t) : -1);
    if (index !== activeSegment && index >= 0 && follow && !editing) {
      const row = segmentsRef.current?.querySelector<HTMLElement>(`[data-seg="${index}"]`);
      row?.scrollIntoView?.({ block: "nearest", behavior: "smooth" });
    }
    setActiveSegment(index);
  };

  const onLoaded = () => {
    const audio = audioRef.current;
    if (audio) audio.playbackRate = rate;
    if (audio) setMediaSeconds(audio.duration);
    if (pendingSeek.current !== null && audio) {
      audio.currentTime = pendingSeek.current / 1000;
      pendingSeek.current = null;
      onTimeUpdate();
    }
  };

  const changeRate = (next: number) => {
    setRate(next);
    if (audioRef.current) audioRef.current.playbackRate = next;
  };

  const togglePlay = () => {
    const audio = audioRef.current;
    if (!audio) return;
    if (audio.paused) void audio.play().catch(() => undefined);
    else audio.pause();
  };
  const skipBy = (seconds: number) => {
    const audio = audioRef.current;
    if (!audio) return;
    audio.currentTime = Math.max(0, audio.currentTime + seconds);
    onTimeUpdate();
  };

  /** Space / K / J / L / arrows anywhere in the window while a recording is open (never while typing). */
  const onPlayerKey = (e: KeyboardEvent) => {
    if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === "f" && transcript) {
      e.preventDefault();
      setFindOpen(true);
      return;
    }
    if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || overPage()) return;
    const audio = audioRef.current;
    const target = e.target instanceof HTMLElement ? e.target : document.body;
    const action = playerKey(e.key, target.tagName, target.isContentEditable, e.shiftKey);
    if (!audio || !action) return;
    e.preventDefault();
    if (action === "toggle") togglePlay();
    else skipBy(KEY_SECONDS[action]);
  };
  const playerKeyRef = useRef(onPlayerKey);
  playerKeyRef.current = onPlayerKey;
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => playerKeyRef.current(e);
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, []);

  // J / K move through the list, Enter opens, X selects, Esc closes, "/" searches (v1.6, P4.4). Never while typing,
  // with a dialog or menu open, or with a modifier held.
  /**
   * Focus a row by what can take focus in it: a list row is a button, a table row (<tr>) has its title button, and a
   * Shared with me card has its Open. Returns the row.
   */
  const focusRow = (id: string) => {
    const row = document.querySelector<HTMLElement>(shared ? `[data-shared="${CSS.escape(id)}"]` : `[data-row="${CSS.escape(id)}"]`);
    (row instanceof HTMLButtonElement ? row : row?.querySelector<HTMLElement>(shared ? "button[aria-pressed]" : ".lib-title"))?.focus();
    return row;
  };
  const listKeyRef = useRef<(e: KeyboardEvent) => void>(() => undefined);
  listKeyRef.current = (e: KeyboardEvent) => {
    if (e.defaultPrevented || e.repeat) return;
    const target = e.target instanceof HTMLElement ? e.target : null;
    if (target && (target.isContentEditable || ["INPUT", "TEXTAREA", "SELECT"].includes(target.tagName))) return;
    if (overPage() || document.querySelector("details[open] > .bulk-pop, .suggest-pop, .filter-panel")) return;
    // Shared with me has no Library list to move through; only Esc (back from the open recording) applies there.
    if (shared && listKey(e) !== "close") return;
    if (e.key === "/" && !e.ctrlKey && !e.metaKey && !e.altKey) {
      e.preventDefault();
      searchRef.current?.focus();
      return;
    }
    const key = listKey(e);
    if (!key) return;
    // A narrow window shows the recording in the list's place: J, K, Enter and X have no list to act on there.
    if (key !== "close" && listHidden()) return;
    if (key === "next" || key === "previous") {
      const at = rows.findIndex((i) => i.id === (cursor ?? selected));
      const next = rows[stepIndex(at, rows.length, key === "next" ? 1 : -1)];
      if (!next) return;
      e.preventDefault();
      setCursor(next.id);
      // The row takes the focus too (MANUAL_QA 16-P9): a screen reader reads it, and Enter or Space opens it.
      focusRow(next.id)?.scrollIntoView?.({ block: "nearest" });
    } else if (key === "open") {
      // Enter on a button is the button's own.
      if (!cursor || target?.tagName === "BUTTON" || target?.tagName === "A") return;
      e.preventDefault();
      setSelected(cursor);
    } else if (key === "pick") {
      const id = cursor ?? selected;
      if (!id) return;
      e.preventDefault();
      setSelecting(true);
      togglePicked(id);
    } else if (key === "close") {
      if (selected) {
        e.preventDefault();
        backToList();
      } else if (selecting) {
        e.preventDefault();
        endSelecting();
      }
    }
  };
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => listKeyRef.current(e);
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, []);

  /** Whether the list is out of sight: a narrow window with a recording open (styles.css .app.narrow .library.has-open). */
  const listHidden = () => {
    const list = document.querySelector<HTMLElement>('[data-testid="library-list"]');
    return !!list && getComputedStyle(list).display === "none";
  };
  // There the recording takes the list's place: focus moves to its Back, so the keyboard and a screen reader start in
  // the recording, and Back (or Esc) returns to the row.
  useEffect(() => {
    if (!selected || !listHidden()) return;
    document.querySelector<HTMLElement>(".detail .detail-back")?.focus();
  }, [selected]);

  /** Back (a narrow window, where the recording takes the list's place): the list again, focus on the row it came from. */
  const returnTo = useRef<string | null>(null);
  const backToList = () => {
    returnTo.current = shared ? sharedOpen?.id ?? null : selected;
    if (shared) setSharedOpen(null);
    setSelected(null);
  };
  // Once the list is drawn again (focus can't go to a row out of sight).
  useEffect(() => {
    const id = returnTo.current;
    if (selected || !id) return;
    returnTo.current = null;
    focusRow(id);
  }, [selected]);

  const openHit = (id: string, ms: number) => {
    pendingSeek.current = ms;
    setHitSelected(id);
    if (id === selected && audioRef.current) onLoaded();
    setSelected(id);
  };

  // Words typed in a line that were not saved (no connection, or the line has a newer text by now: another device, a better
  // version) wait under it, also when the recording was left meanwhile. Nothing of them goes out by itself.
  const waitingLines = useUnsavedLines(transcriptId);
  useLayoutEffect(() => {
    if (!transcript || !transcriptOf.current || transcript.kind !== "final") return;
    bringLines(transcriptOf.current.id, transcript);
    settleLines(transcript.id, transcript.segments.map((s) => s.text));
  }, [transcript]); // eslint-disable-line react-hooks/exhaustive-deps

  const mounted = useRef(true);
  useEffect(() => {
    // Said again here: in a development build every effect ends once and starts anew.
    mounted.current = true;
    return () => { mounted.current = false; };
  }, []);
  /** As the page is drawn: a field that closes sends its words when another recording may have come already. */
  const ofPage = transcriptOf.current;
  /** Words typed over `base` go to the server. `waited`: they waited under the line, and go over what stands there now ("Try again"). */
  const saveLine = async (index: number, text: string, base: string, waited?: UnsavedLine) => {
    const session = ofPage;
    if (!transcript || !session) return;
    const before = waited ? transcript.segments[index].text : base;
    const id = transcript.id;
    const line = sendingLine(id, index, { text, base, recording: session.id, moment: waited?.moment ?? momentOf(transcript.segments[index]) }, waited);
    try {
      const { learn: offers, ...edited } = await inTurn(id, index, line, () => api.editTranscript(id, index, text, before));
      lineSaved(id, index, line, edited);
      if (shownTranscript.current !== id) return;
      setTranscript(edited);
      // For a client's recording the server names the words worth a rule ("always write X as Y"); that offer takes
      // the place of the keyterm hint.
      const rules = Array.isArray(offers) ? offers : [];
      setLearn(rules);
      setVocabTerms(rules.length > 0 ? [] : newTerms(before, text));
    } catch (e) {
      const onPage = mounted.current && shownTranscript.current === id;
      const now = newerTranscript(e);
      if (now?.segments.length) {
        // Another sign-in meanwhile: its window has none of these words, and hears nothing of them.
        if (!lineOutdated(id, index, line, now)) return;
        // Another version waits while a line has the keyboard (`finalId`); the same one leaves what is typed there alone.
        if (onPage && !(now.id !== id && typingNow.current !== null)) {
          setTranscript(now);
        }
        else notify(`Your changes to ${recordingName(session.title)} weren't saved: ${STAYS}`, true, { kind: "recording", id: session.id });
        if (now.id !== id) api.refreshLibrary().then(setItems).catch(() => undefined);
        return;
      }
      const why = errorMessage(e);
      if (!lineRefused(id, index, line, why)) return;
      if (onPage) notify(why, true);
      else notify(`Your changes to ${recordingName(session.title)} ${isAnswerLost(why) ? "may not be" : "weren't"} saved: ${why} ${STAYS}`, true, { kind: "recording", id: session.id });
    }
  };

  const answerLearn = async (yes: boolean) => {
    const offer = learn[0];
    if (!offer) return;
    setLearn((list) => list.slice(1));
    if (!yes) return;
    try {
      await api.addReplacement(offer.from, offer.to, offer.client_id);
      notify(`${offer.client_name}'s transcripts will write “${offer.to}” from now on`, false, { kind: "project", id: offer.client_id });
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };

  // None in a version that is only looked at: nothing can be changed there.
  const openSuggestions = useMemo(() => (transcript?.kind === "final" ? transcript.suggestions ?? [] : []).filter((s) => s.status === "open"), [transcript]);
  /**
   * A change's notice: today's words while its recording is still open; once another is open, the recording named and
   * the notice a way back to it.
   */
  const doneNotice = (session: { id: string; title?: string | null } | null, open: boolean, here: string, away: (name: string) => string) => {
    if (open || !session) notify(here, false, NO_TARGET);
    else notify(away(recordingName(session.title)), false, { kind: "recording", id: session.id });
  };

  /**
   * `e` says that nothing was changed in version `id`, because the recording has another one by now: that one came along and takes
   * its place, with its own suggested fixes. Not while a line has the keyboard; it comes from the Library then, as always.
   */
  const showNewer = (id: string, e: unknown) => {
    const now = newerTranscript(e);
    if (!now) return;
    if (mounted.current && shownTranscript.current === id && typingNow.current === null) {
      brought.current = now.id;
      setTranscript(now);
      readNamesAgain();
    }
    api.refreshLibrary().then(setItems).catch(() => undefined);
  };

  const decideSuggestion = async (suggestion: TranscriptSuggestion, accept: boolean) => {
    if (!transcript) return;
    const id = transcript.id;
    setSuggestBusy(true);
    try {
      const session = current;
      const next = await api.decideSuggestion(id, suggestion.id, accept);
      const open = shownTranscript.current === id;
      if (open) {
        setTranscript(next);
        // The next open fix (if any) stays one click away; the decided one closes.
        setOpenSuggestion(null);
      }
      doneNotice(session, open, accept ? `Changed to “${suggestion.to}”` : "Suggestion dismissed",
        (name) => (accept ? `Changed to “${suggestion.to}” in “${name}”` : `Suggestion dismissed in “${name}”`));
    } catch (e) {
      showNewer(id, e);
      notify(errorMessage(e), true);
    } finally {
      setSuggestBusy(false);
    }
  };

  const replaceAll = async (find: string, replace: string, matchCase: boolean, wholeWord: boolean): Promise<number | null> => {
    if (!transcript) return null;
    const id = transcript.id;
    try {
      const result = await api.replaceInTranscript(id, find, replace, matchCase, wholeWord);
      // The count is for the transcript the find bar is on; once another recording is open there is none to give.
      if (shownTranscript.current !== id) return null;
      setTranscript(result.transcript);
      return result.replaced;
    } catch (e) {
      showNewer(id, e);
      notify(errorMessage(e), true);
      return null;
    }
  };

  const restore = async () => {
    if (!transcript) return;
    const id = transcript.id;
    try {
      const session = current;
      const restored = await api.restoreTranscript(id);
      // Done either way; shown only while that transcript is still open.
      const open = shownTranscript.current === id;
      if (open) {
        setTranscript(restored);
        setPanel(null);
      }
      doneNotice(session, open, "The original transcript is back", (name) => `The original transcript of “${name}” is back`);
    } catch (e) {
      showNewer(id, e);
      notify(errorMessage(e), true);
    }
  };

  const readNamesAgain = () => {
    if (!current) return;
    const token = selection.current;
    setNamesFailed(false);
    api.session(current.id).then((d) => {
      if (token !== selection.current) return;
      setSpeakerNames(namesOf(d));
      setNamed(namedVersion(d));
    }).catch(() => token === selection.current && setNamesFailed(true));
  };

  const saveSpeakers = async (names: Record<string, string>, remember: boolean): Promise<"saved" | "newer" | "failed"> => {
    if (!current || !transcript) return "failed";
    const [session, of] = [current, transcript.id];
    try {
      const saved = await api.renameSpeakers(session.id, of, names, remember);
      const open = shownSession.current === session.id;
      if (open) {
        setSpeakerNames(saved.speaker_names ?? {});
        setNamed(of);
      }
      doneNotice(session, open, "Speaker names saved", (name) => `Speaker names saved for “${name}”`);
      return "saved";
    } catch (e) {
      const now = newerTranscript(e);
      // What was typed goes along to the version of now, beside what its voices say.
      if (now) namesGoTo.current = now.id;
      showNewer(of, e);
      notify(errorMessage(e), true);
      return now ? "newer" : "failed";
    }
  };

  // Exports follow the view on screen (Roman Urdu, اردو, English) once it is made, else the original words.
  const exportView = showAs !== "original" && views?.status === "ready" ? showAs : null;
  const exportAs = async (format: ExportFormat) => {
    if (!transcript) return;
    try {
      const path = await api.exportTranscript(transcript.id, format, true, true, exportView);
      // null: the save dialog was cancelled, nothing to say.
      if (format === "html") notify("Opened the print page in your browser: choose Save as PDF there", false, NO_TARGET);
      else if (path) notify(`Saved to ${path}`, false, NO_TARGET);
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };
  // Export → Meeting pack (since v1.5): the transcript with its screens at their moments, in the view on screen.
  const packAs = async (format: MeetingPackFormat, withAudio: boolean) => {
    if (!current) return;
    try {
      const path = await api.meetingPack(current.id, format, exportView, withAudio);
      if (format === "pdf") notify("Opened the meeting pack in your browser: choose Save as PDF there", false, NO_TARGET);
      else if (path) notify(`Saved to ${path}`, false, NO_TARGET);
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };

  const addToVocabulary = async (term: string) => {
    try {
      await api.addToVocabulary(term, current?.client?.id ?? null);
      setVocabTerms((terms) => terms.filter((t) => t !== term));
      notify(`Added “${term}” to the vocabulary`, false, NO_TARGET);
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };

  const remove = async (id: string) => {
    if (!(await confirmAction({ title: "Delete this recording?", body: `It's deleted with its transcript on every device. You can restore it from Trash for ${hoursWords(keepHours)}.`, confirm: "Delete", tone: "danger" }))) return;
    try {
      await api.deleteSession(id);
      // Deleting another row from its menu leaves the open recording open.
      setSelected((open) => (open === id ? null : open));
      setItems(await api.library());
      notify(`Moved to Trash · kept there for ${hoursWords(keepHours)}`, false, { kind: "action", run: () => setBinOpen(true) });
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };

  // Rename from the row menu (in the list) or by clicking the title of the open recording.
  const [renaming, setRenaming] = useState<{ id: string; where: "list" | "detail" } | null>(null);
  const replaceItem = (id: string, change: (item: LibraryItem) => LibraryItem) => setItems((list) => list.map((i) => (i.id === id ? change(i) : i)));
  /**
   * U19 (2.0.0-k), as in the new design: only a title the person chose is theirs to edit. "Call with …", an automatic
   * title or the app's name start the box empty, with that title as its placeholder. From a server that doesn't say
   * (no title_source), a title it wrote from what was said (title_auto) is not the person's either; any other is.
   */
  const ownTitle = (item: LibraryItem) => item.title_source === "own" || (item.title_source === undefined && !item.title_auto);
  const titleBox = (item: LibraryItem) => ownTitle(item)
    ? { initial: item.title ?? "", placeholder: "Leave it empty for the title EchoLedger gives it.", hint: "Leave it empty for the title EchoLedger gives it." }
    : { initial: "", placeholder: item.title ?? undefined, hint: "Type a title of your own, or leave it empty to keep this one." };
  /** The new name shows at once; the server's answer (and the next sync on other devices) confirms it. */
  const rename = async (item: LibraryItem, text: string) => {
    setRenaming(null);
    const title = text.trim();
    // Unchanged, or left empty over a title the person didn't choose: nothing to save.
    if (title === (ownTitle(item) ? item.title ?? "" : "").trim()) return;
    // An empty title asks the server for its automatic one again (Phase 1C, `title: null`); a title the person types is
    // theirs, and the server never replaces it.
    if (title) replaceItem(item.id, (i) => ({ ...i, title, title_auto: false, title_source: "own" }));
    try {
      const answer = await api.organiseSession(item.id, { title: title || null });
      if (answer?.data?.id === item.id) replaceItem(item.id, () => answer.data);
      notify(title ? "Renamed" : "Back to the title EchoLedger gives it", false, { kind: "recording", id: item.id });
    } catch (e) {
      replaceItem(item.id, (i) => ({ ...i, title: item.title, title_auto: item.title_auto, title_source: item.title_source }));
      notify(errorMessage(e), true);
    }
  };
  const togglePin = async (item: LibraryItem) => {
    try {
      await api.organiseSession(item.id, { pinned: !item.pinned });
      replaceItem(item.id, (i) => ({ ...i, pinned: !item.pinned }));
      notify(item.pinned ? "Unpinned" : "Pinned", false, item.pinned ? NO_TARGET : { kind: "library", view: "pinned" });
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };

  const saveAudio = async () => {
    if (!current) return;
    try {
      const path = await api.saveAudio(current.id);
      if (path) notify(`Saved to ${path}`, false, NO_TARGET);
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };

  /** The words of a line as shown: find marks, a view's words, suggested-fix marks, the played word, or plain text. */
  const lineContent = (i: number): ReactNode => {
    const s = transcript!.segments[i];
    const inView = viewText(i);
    const found: Place<number>[] = matches.flatMap((m, index) => (m.seg === i ? [{ from: m.start, to: m.start + m.length, mark: index }] : []));
    // Suggested fixes are decided by whoever may change the transcript, never on a recording a teammate sent, nor in a view.
    const fixes = readOnly || inView !== null ? [] : fixPlaces(s.text, openSuggestions.filter((f) => f.index === i));
    // Every mark that stands in the line shows, also over another one: fixes, found words, words the engine was not sure of.
    if (found.length > 0 || fixes.length > 0) {
      const line = inView !== null ? viewLine(inView) : heardLine(s.text, s.words);
      const words = (from: number, to: number) => piecesOf(line.text, from, to, line.unsure).map((p) => (p.mark === undefined ? p.text : (
        <span key={p.from} className="word uncertain" data-ptr={p.mark && playbackUrl ? "click" : "help"} title={UNSURE_WORD}
          onClick={p.mark && playbackUrl ? (e) => { e.stopPropagation(); seek(p.mark!.start_ms); } : undefined}>{p.text}</span>
      )));
      const search = (from: number, to: number) => piecesOf(line.text, from, to, found).map((p) => (p.mark === undefined ? <Fragment key={p.from}>{words(p.from, p.to)}</Fragment> : (
        <mark key={p.from} className={`find-hit ${p.mark === currentMatch ? "current" : ""}`}>{words(p.from, p.to)}</mark>
      )));
      return piecesOf(line.text, 0, line.text.length, fixes).map((p) => (p.mark === undefined ? <Fragment key={p.from}>{search(p.from, p.to)}</Fragment> : (
        <span key={p.from} className="suggest-mark" data-ptr="click" title={`Suggested: ${p.mark.to}${p.mark.reason ? ` (${p.mark.reason})` : ""}`} aria-expanded={openSuggestion === p.mark.id}
          onClick={(e) => { e.stopPropagation(); setOpenSuggestion(openSuggestion === p.mark!.id ? null : p.mark!.id); }}>{search(p.from, p.to)}</span>
      )));
    }
    if (inView !== null) return withUnsureMarks(inView);
    // Words the engine was not sure of are underlined (a click plays from that word); the text stays as heard.
    if (s.words && s.words.length > 0 && (i === activeSegment || hasUncertainWords(s))) {
      return s.words.map((w, wi) => {
        const doubt = uncertainWord(w);
        const className = ["word", i === activeSegment && wi === activeWordIndex ? "on" : "", doubt ? "uncertain" : ""].filter(Boolean).join(" ");
        return (
          <span key={wi}>
            <span className={className} data-ptr={doubt ? (playbackUrl ? "click" : "help") : undefined} title={doubt ? UNSURE_WORD : undefined}
              onClick={doubt && playbackUrl ? (e) => { e.stopPropagation(); seek(w.start_ms); } : undefined}>{w.text}</span>
            {wi < s.words!.length - 1 ? " " : ""}
          </span>
        );
      });
    }
    return s.text;
  };

  const total = items.filter((i) => !i.deleted).length;
  // The place shown after "Library" (the shell names it; on its own the Library names it itself).
  const place = crumb ?? (smartView ? LIBRARY_VIEWS.find(([v]) => v === smartView)?.[1] ?? null : smartFolder ? folderLabel(smartFolder) : null);
  const durationMs = current ? playerLength(current.duration_ms, transcript?.segments, mediaSeconds, nowMs) : 0;
  // Kept as audio only (the × on the card after a call): nobody asked for its text, so its owner can, here.
  const audioOnly = !!current && itemState(current) === "audio_only";
  const transcribeButton = (look: string) => audioOnly && !readOnly && (
    <button type="button" className={`btn ${look}`} onClick={() => setTranscribeFor([current.id])}>{t("Transcribe")}</button>
  );
  const pendingFix = readOnly ? null : openSuggestions.find((f) => f.id === openSuggestion) ?? null;
  return (
    <>
      <PageHeader crumbs={place ? [{ label: "Library", onOpen: onSmartFolder ? () => onSmartFolder(null) : undefined }, { label: place }] : [{ label: "Library" }]}
        title={place ?? "Library"}
        subtitle={smartView ? `${filtered.length} recording${filtered.length === 1 ? "" : "s"} ${VIEW_LINE[smartView]}`
          : smartFolder ? (shared ? "Recordings and projects teammates sent you." : `${filtered.length} recording${filtered.length === 1 ? "" : "s"} in this smart folder of your Library.`)
            : total === 0 ? "Recordings from your phone, this computer and the web will appear here." : `${total} recording${total === 1 ? "" : "s"} from your phone, this computer and the web.`}
        actions={<>
          {!shared && <button type="button" className="btn ghost" aria-pressed={binOpen} onClick={() => setBinOpen(!binOpen)}><TrashIcon size={16} />Trash</button>}
          <button className="btn ghost" onClick={refresh} disabled={loading}><RefreshIcon size={16} />{loading ? "Syncing…" : "Sync"}</button>
          {onImport && (
            <button type="button" className="btn primary" onClick={onImport} title="Voice notes, audio or video files. You can also drop them anywhere in this window.">
              <ImportIcon size={16} />Upload
            </button>
          )}
        </>} />
      <div className="page-split">
      {aside}
      <div className={`page-main library-main ${current && !tableView ? "has-open" : ""}`}>
      {!shared && (
      <div className="toolbar library-toolbar" role="toolbar" aria-label="Library tools">
        <label className="searchbox compact library-search">
          <SearchIcon size={16} />
          <input ref={searchRef} value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Search" aria-label="Search recordings"
            onKeyDown={(e) => { if (e.key === "Escape" && query) { e.stopPropagation(); setQuery(""); } }} />
          {query ? <button className="clear" onClick={() => setQuery("")} aria-label="Clear search"><CloseIcon size={16} /></button> : <span className="kbd" aria-hidden="true">/</span>}
        </label>
        <LibraryFilters state={filters} onChange={setFilters} counts={viewCounts} tags={tags} showBookmarks={anyBookmarks || filters.tags.size > 0} />
        {(folders.length > 0 || folder !== null) && (
          <select className={`chip ${folder !== null ? "active" : ""}`} value={folder ?? "*"} onChange={(e) => setFolder(e.target.value === "*" ? null : e.target.value)} aria-label="Filter by project">
            <option dir="auto" value="*">All projects</option>
            <option dir="auto" value="">No project</option>
            {folders.map((cl) => <option dir="auto" key={cl.id} value={cl.id}>{`${folderBadge(cl)} · ${cl.name}`}</option>)}
          </select>
        )}
        {(labels.length > 0 || label !== null) && (
          <select className={`chip ${label !== null ? "active" : ""}`} value={label ?? ""} onChange={(e) => setLabel(e.target.value || null)} aria-label="Label">
            <option dir="auto" value="">Any label</option>
            {labels.map((l) => <option dir="auto" key={l} value={l}>{l}</option>)}
          </select>
        )}
        <ViewMenu sections={[
          { label: "Group by", value: choice.group, options: (Object.keys(GROUP_LABELS) as GroupKey[]).map((k) => [k, GROUP_LABELS[k]] as const), onChange: (group) => setChoice({ group: group as GroupKey }) },
          { label: "Sort by", value: sort, options: (Object.keys(SORT_LABELS) as SortKey[]).map((k) => [k, SORT_LABELS[k]] as const), onChange: (next) => setChoice({ sort: next as SortKey }) },
          { label: "Density", value: density, options: DENSITIES, onChange: (next) => chooseDensity(next as Density) },
        ]} />
        <span className="segmented layout-switch" role="group" aria-label="Show as">
          <button type="button" aria-pressed={layout === "list"} title="List" onClick={() => chooseLayout("list")}><ListIcon size={16} /><span className="sr-only">List</span></button>
          <button type="button" aria-pressed={layout === "table"} title="Table" onClick={() => chooseLayout("table")}><TableIcon size={16} /><span className="sr-only">Table</span></button>
        </span>
        {layout === "table" && (
          <Menu label="Columns" title="Columns" buttonClass="chip columns-btn" button={<ColumnsIcon size={16} />}
            items={TABLE_COLUMNS.map(([id, name]) => ({ id: `col-${id}`, label: name, checked: columns.has(id), onPick: () => toggleColumn(id) }))} />
        )}
        <button type="button" className="chip" aria-pressed={selecting} onClick={() => (selecting ? endSelecting() : setSelecting(true))}>{selecting ? "Cancel selection" : "Select"}</button>
      </div>
      )}
      <div className={`library ${tableView ? "as-table" : ""} ${current && !tableView ? "has-open" : ""}`}>
        <div className="list" data-testid="library-list">
          {binOpen && <BinPanel notify={notify} onClose={() => setBinOpen(false)} />}
          {shared && (
            <SharedWithMe notify={notify} openId={sharedOpen?.id ?? null} focusId={sharedFocus}
              onOpen={(item) => { if (!item.session) return; setSharedOpen(item); setSelected(item.session.id); }}
              onSaved={(saved, item) => {
                if (saved.client_id) onOpenClient?.(saved.client_id);
                else if (saved.session_id) { onSmartFolder?.(null); openHit(saved.session_id, 0); }
                else if (item.session) setSelected(item.session.id);
              }} />
          )}
          {selecting && !shared && <BulkBar ids={pickedIds} view={shownExportView(filtered.filter((i) => picked.has(i.id)))} clients={folders} knownLabels={labels} notify={notify} onDone={endSelecting} onClientCreated={addClient} onSelectAll={() => setPicked(new Set(filtered.map((i) => i.id)))} />}
          {/* Offline (a state, v1.6.1 Notices): no timer; a click tries again; closed until the next problem. */}
          {syncError && (
            <StateBanner id="library-sync" state={syncError} tone="danger" role="alert" className="sync-error" onOpen={() => void refresh()} openLabel="Couldn't sync with the server. Try again"
              actions={<button type="button" className="btn compact" onClick={refresh} disabled={loading}>Try again</button>}>
              <span>Couldn't sync with the server. Showing what is saved on this computer.</span>
            </StateBanner>
          )}
          {!smartFolder && smartView !== "pinned" && <LibraryQueue notify={notify} focus={focus} onFocusHandled={onFocusHandled} />}
          {shownHits.length > 0 && (
            <div className="group search-hits" role="region" aria-label="Matches in transcripts">
              <div className="group-label">In transcripts</div>
              {shownHits.map((r) => (
                <div key={r.session.id} className="hit-card">
                  <div className="item-title" dir="auto">{recordingName(r.session.title)}</div>
                  <div className="small muted">{formatWhen(r.session.started_at)}{r.hit_count > r.hits.length ? ` · ${r.hit_count} matches` : ""}</div>
                  {r.hits.map((h) => (
                    <button key={`${h.transcript_id}-${h.segment_index}`} type="button" className="hit" onClick={() => openHit(r.session.id, h.start_ms)}
                      aria-label={`Play ${recordingName(r.session.title)} from ${timestamp(h.start_ms)}`}>
                      <span className="seg-time">{timestamp(h.start_ms)}</span>
                      <span className="hit-snippet" dir="auto"><b>{h.speaker}:</b> {snippetParts(h.snippet, h.highlights).map((p, i) => (p.hit ? <mark key={i}>{p.text}</mark> : <span key={i}>{p.text}</span>))}</span>
                    </button>
                  ))}
                </div>
              ))}
            </div>
          )}
          {!shared && ((!loaded && items.length === 0) || (smartFolder && folderItems === null && folderLoading && filtered.length === 0)) && (
            <div className="group" aria-busy="true">
              <span className="sr-only">Loading recordings…</span>
              {[0, 1, 2].map((i) => (
                <div key={i} className="skeleton-row" aria-hidden="true">
                  <span className="skeleton tile" />
                  <span className="skeleton-lines"><span className="skeleton" style={{ width: "62%", height: 14 }} /><span className="skeleton" style={{ width: "38%", height: 10 }} /></span>
                </div>
              ))}
            </div>
          )}
          {loaded && !shared && filtered.length === 0 && !(smartFolder && folderItems === null && folderLoading) && (
            smartFolder && !query && activeFilterCount(filters) === 0 && label === null && folder === null ? (
              <div className="empty-state">
                <span className="empty-icon"><LibraryIcon size={26} /></span>
                <span className="empty-title">{smartFolder === "inbox" ? "The Inbox is empty" : "Nothing here yet"}</span>
                <p>{smartFolder === "inbox" ? "Recordings in no project land here. Every recording is in a project now." : "Recordings show up here as soon as there are some of this kind."}</p>
              </div>
            ) : total === 0 && !query && activeFilterCount(filters) === 0 && label === null && folder === null ? (
              <div className="empty-state">
                <span className="empty-icon"><LibraryIcon size={26} /></span>
                <span className="empty-title">No recordings yet.</span>
                <p>Calls, voice notes and imported files show up here, from every device.</p>
                {onImport && <button type="button" className="btn" onClick={onImport}><ImportIcon size={16} />Import files</button>}
              </div>
            ) : (
              <div className="empty">{filters.views.size === 1 && filters.views.has("waiting") ? "Nothing is waiting here. Recordings waiting for Keep or Discard on this computer are listed at the top." : "Nothing matches. Try a different search or filter."}</div>
            )
          )}
          {!shared && tableView && filtered.length > 0 && (
            <LibraryTable viewsOf={rowViews.summaryFor} groups={groups} columns={columns} collapsed={collapsedGroups} onToggleGroup={toggleCollapsed} picked={picked} selecting={selecting}
              selected={selected} cursor={cursor} onOpen={(item) => { setCursor(item.id); setSelected(item.id); }} onPick={togglePicked}
              onPickGroup={(items) => { setSelecting(true); setPicked((p) => toggleGroup(items, p)); }} onPointerDown={startDrag}
              menu={(item) => (
                <RowMenu title={recordingName(item.title)} pinned={!!item.pinned}
                  onRename={() => { setSelected(item.id); setRenaming({ id: item.id, where: "detail" }); }}
                  onMove={() => setMoveFor({ ids: [item.id], title: item.title ?? null, current: item.client?.id ?? null })}
                  onPin={() => void togglePin(item)}
                  onWhatsApp={() => { setSelected(item.id); setWhatsFor(item.id); }}
                  onDelete={() => void remove(item.id)} />
              )} />
          )}
          {!shared && !tableView && groups.map((group) => (
            <div key={group.key} className="group" role="group" aria-label={group.label || undefined}>
              {group.label && (
                <GroupHeader label={group.label} items={group.items} picked={picked} collapsed={collapsedGroups.has(group.key)}
                  onToggle={() => toggleCollapsed(group.key)}
                  onPick={() => { setSelecting(true); setPicked((p) => toggleGroup(group.items, p)); }} />
              )}
              {!collapsedGroups.has(group.key) && group.items.map((item) => {
                const state = itemState(item);
                // Like the phone (v1.4): length, client and bookmarks; the language is a filter and lives on the recording page.
                const sub = [formatDuration(item.duration_ms) || null, item.client?.name,
                  item.marker_count ? `${item.marker_count} bookmark${item.marker_count === 1 ? "" : "s"}` : null].filter(Boolean).join(" · ");
                const avatar = (
                  <span className={`avatar ${item.source_device ?? "web"} app-${appKind(item.source_app)}`}>
                    <AppTileIcon app={item.source_app} data-motion="tile" />
                    <span className="avatar-device" title={item.source_device_label}><DeviceBadgeIcon source={item.source_device} /></span>
                  </span>
                );
                // Renaming from the row menu: the row holds the title field instead of being one button.
                if (renaming?.id === item.id && renaming.where === "list") {
                  return (
                    <div key={item.id} className={`item renaming ${item.id === selected ? "selected" : ""}`}>
                      <div className="row">
                        {avatar}
                        <div className="item-main">
                          <TitleEditor className="item-rename" {...titleBox(item)} onSave={(t) => void rename(item, t)} onCancel={() => setRenaming(null)} />
                          <div className="item-sub">{sub}</div>
                        </div>
                      </div>
                    </div>
                  );
                }
                return (
                  <div key={item.id} className={`item-wrap ${selecting ? "" : "with-menu"}`}>
                    <button type="button" className={`item ${item.id === selected ? "selected" : ""} ${selecting && picked.has(item.id) ? "picked" : ""} ${item.id === cursor ? "cursor" : ""}`}
                      data-row={item.id}
                      aria-current={!selecting && item.id === selected ? "true" : undefined} aria-pressed={selecting ? picked.has(item.id) : undefined}
                      onPointerDown={(e) => startDrag(e, item)}
                      onClick={(e) => {
                        if (dragJustEnded()) return;
                        if (selecting) togglePicked(item.id);
                        else {
                          // The recording page opens from this row: its title and tile move from here (lib/motion.ts).
                          opening.current = item.id === selected ? null : snapshotRow(item.id, e.currentTarget);
                          setSelected(item.id);
                        }
                      }}>
                      <div className="row">
                        {avatar}
                        <div className="item-main">
                          <div className="item-line">
                            <span className="item-title" dir="auto" data-motion="title">{recordingName(item.title)}</span>
                            {recovered.has(item.id) && <span className="label-chip small recovered-chip">{RECOVERED_CHIP}</span>}
                            {item.pinned && <span className="pin-star" aria-label="Pinned"><PinIcon size={14} /></span>}
                            <span className="item-time">{rowTime(item.started_at)}</span>
                          </div>
                          <div className="item-sub">
                            {state === "ready" ? <RowSub sub={sub} line={rowViewsLine(rowViews.summaryFor(item), "en")} />
                              : state === "audio_only" ? <span>{[t("Audio only"), sub].filter(Boolean).join(" · ")}</span> : (
                              <span className={`pill ${state}`}>
                                {state === "processing" ? <span className="spinner" aria-hidden="true" /> : state === "failed" ? <AlertIcon size={14} /> : null}
                                {state === "processing" ? stepOf(item, null, "en").line ?? STATE_LABEL[state] : STATE_LABEL[state]}
                              </span>
                            )}
                          </div>
                        </div>
                      </div>
                      {(item.labels ?? []).length > 0 && <div className="item-labels">{item.labels!.map((l) => <span key={l} className="label-chip small">{l}</span>)}</div>}
                    </button>
                    {!selecting && (
                      <RowMenu title={recordingName(item.title)} pinned={!!item.pinned}
                        onRename={() => setRenaming({ id: item.id, where: "list" })}
                        onMove={() => setMoveFor({ ids: [item.id], title: item.title ?? null, current: item.client?.id ?? null })}
                        onPin={() => void togglePin(item)}
                  onWhatsApp={() => { setSelected(item.id); setWhatsFor(item.id); }}
                        onDelete={() => void remove(item.id)} />
                    )}
                  </div>
                );
              })}
            </div>
          ))}
        </div>
        {tableView && current && <div className="drawer-scrim" aria-hidden="true" onMouseDown={() => setSelected(null)} />}
        <div className={`detail card ${tableView ? "drawer" : ""}`} ref={detailRef} hidden={tableView && !current} role={tableView ? "dialog" : undefined}
          aria-label={tableView && current ? recordingName(current.title) : undefined}>
          {tableView && current && (
            <button type="button" className="btn ghost icon-only drawer-close" aria-label="Close" title="Close (Esc)" onClick={() => setSelected(null)}><CloseIcon size={18} /></button>
          )}
          {!current && (
            <div className="empty-state">
              <span className="empty-icon"><LibraryIcon size={26} /></span>
              <p>Select a recording to read its transcript.</p>
            </div>
          )}
          {current && (
            <>
              <div className="detail-body">
                {/* A narrow window shows the recording in place of the list (styles.css .app.narrow .library.has-open); Back returns to it. */}
                {/* Keyed by the recording: another recording opens with its own bar, untitled until its header scrolls under. Each
                    part's key says which part it is too (D-236): the bar and the call notes share this body, and two
                    children with one key ("r5" twice) are a React error. */}
                {!tableView && <ItemBar key={`bar-${current.id}`} title={recordingName(current.title)} onBack={backToList} />}
                {findOpen && transcript && (
                  <FindBar query={findQuery} onQuery={setFindQuery} count={matches.length} current={Math.max(0, currentMatch)} onStep={stepFind}
                    onClose={() => { setFindOpen(false); setFindQuery(""); }} />
                )}
                <div className="detail-head">
                  <div className="detail-actions">
                    <div className="detail-sources">
                      <SourceAppBadge app={current.source_app} label={current.source_app_label} motion="tile" />
                      <SourceDeviceBadge source={current.source_device} label={current.source_device_label} />
                    </div>
                    <span className="spacer" />
                    {/* As on the phone's recording page: quiet icon buttons, each named for screen readers and the tooltip. */}
                    {transcript && (
                      <button type="button" className="btn ghost icon-only" aria-label="Find in this transcript" aria-pressed={findOpen} title="Find in this transcript (Ctrl+F)" onClick={() => setFindOpen(!findOpen)}><SearchIcon size={18} /></button>
                    )}
                    {playbackUrl && !readOnly && <button type="button" className="btn ghost icon-only" aria-label="Save audio" onClick={() => void saveAudio()} title="Save the recording's audio file on this computer"><DownloadIcon size={18} /></button>}
                    {!readOnly && <button type="button" className="btn ghost icon-only" aria-label="Send to WhatsApp" title="Send to WhatsApp: the text, the text and voice, or a link" onClick={() => setWhatsFor(current.id)}><ChatIcon size={18} /></button>}
                    {!readOnly && <button className="btn ghost icon-only" aria-label="Share" title="Share a view-only link" aria-pressed={panel === "share"} onClick={() => setPanel(panel === "share" ? null : "share")}><LinkIcon size={18} /></button>}
                    {!readOnly && <button className="btn danger ghost icon-only" aria-label="Delete" title="Delete this recording" onClick={() => remove(current.id)}><TrashIcon size={18} /></button>}
                  </div>
                  {readOnly ? (
                    <h2 className="detail-title" dir="auto" data-motion="title">{recordingName(current.title)}</h2>
                  ) : renaming?.id === current.id && renaming.where === "detail" ? (
                    <TitleEditor className="detail-title-input" {...titleBox(current)} onSave={(t) => void rename(current, t)} onCancel={() => setRenaming(null)} />
                  ) : (
                    <h2 className="detail-title" dir="auto" data-motion="title">
                      <button type="button" className="title-button" title="Click to rename" onClick={() => setRenaming({ id: current.id, where: "detail" })}>{recordingName(current.title)}</button>
                      {current.title_auto && (
                        <span className="auto-title small muted" data-testid="auto-title" title="EchoLedger named it from what was said. Click the title to give it your own; yours is never replaced.">
                          <SparkleIcon size={12} />Automatic title
                        </span>
                      )}
                    </h2>
                  )}
                  <div className="detail-meta">
                    {formatWhen(current.started_at)} · {formatDuration(current.duration_ms)}
                    {current.client ? <> · {onOpenClient && !readOnly ? <button type="button" className="btn text compact" style={{ height: 22, padding: "0 4px" }} onClick={() => onOpenClient(current.client!.id)}>{current.client.name}</button> : current.client.name}</> : null}
                  </div>
                  {!readOnly && <RecordingSteps key={`steps-${current.id}`} item={current} improving={barView !== null && transcript?.kind === "final"} notify={notify} />}
                  {transcribedIn(current.transcript, "en") && <div className="small muted" data-testid="engine-line">Transcribed in {transcribedIn(current.transcript, "en")}</div>}
                  {retrying && (
                    <div className="small muted retry-line" role="status" data-testid="retry-line" title={retryReason(waitingFinal?.retry_reason, "en") ?? undefined}>{retrying}</div>
                  )}
                  {transcript?.kind === "final" && transcript.status === "completed" && usedBackupEngine(transcript) && !isTranscribing(finalStatus) && !readOnly && (
                    <div className="backup-line" role="status" data-testid="backup-engine">
                      <span className="small">This is a quick transcript. Make a better one?</span>
                      <button type="button" className="btn ghost compact" title="Transcribes it again with the best engine, in the same language" onClick={() => void retranscribeSame()}>Improve</button>
                    </div>
                  )}
                  {readOnly && sharedOpen && (
                    <div className="notice shared-banner" role="note" data-testid="shared-banner">
                      <div>{sentLine(sharedOpen)}{sharedOpen.note ? ` · “${sharedOpen.note}”` : ""}</div>
                      <div className="muted">You can play and read it. Save to my library makes a copy you can change.</div>
                    </div>
                  )}
                  {!readOnly && <OrganisePanel item={current} clients={folders} knownLabels={labels} notify={notify} onClientCreated={addClient}>
                    {current.transcript?.final_error_code !== "no_audio" && current.transcript?.final_status && (
                      <span className="head-chip retranscribe-row">
                        <LanguageChipSelect value={retranscribeLanguage} onChange={setRetranscribeLanguage}>
                          {MAIN_LANGUAGES.map((o) => <option dir="auto" key={o.chip} value={o.value ?? ""}>{menuLabel(o, "en")}</option>)}
                          <optgroup label="More languages">{MORE_LANGUAGES.map((o) => <option dir="auto" key={o.chip} value={o.value ?? ""}>{menuLabel(o, "en")}</option>)}</optgroup>
                        </LanguageChipSelect>
                        <button type="button" className="btn ghost compact" onClick={() => void retranscribe()}>
                          {englishRisk && englishWarned ? "Re-transcribe anyway" : "Re-transcribe"}
                        </button>
                      </span>
                    )}
                    {current.transcript?.final_status && <LockedChip feature="premium_engines" label="Premium engines" lang="en" />}
                    {alternateId && (
                      <span className="segmented" role="group" aria-label="Version">
                        <button type="button" aria-pressed={version === "final"} onClick={() => setVersion("final")}>Current</button>
                        <button type="button" aria-pressed={version === "alternate"} onClick={() => setVersion("alternate")}>
                          Previous{current.transcript?.alternate_language ? ` (${languageLabel(current.transcript.alternate_language, "en")})` : ""}
                        </button>
                      </span>
                    )}
                  </OrganisePanel>}
                  {englishRisk && englishWarned && (
                    <div className="notice" role="alert" data-testid="english-only-warning">
                      This recording has Urdu in it. English only makes the engine translate the Urdu into English. Choose Urdu (with English words) to keep every word, or click Re-transcribe anyway.
                    </div>
                  )}
                  {wrongScript && <div className="notice" role="status">{wrongScript}</div>}
                </div>
                {panel === "share" && !readOnly && (
                  <ShareDialog target={{ kind: "session", id: current.id, title: current.title ?? null, hasAudio: !!playbackUrl }} view={exportView} notify={notify} onClose={() => setPanel(null)} />
                )}
                {playbackError && <div className="notice" style={{ marginTop: 12 }}>{playbackError}</div>}
                {bookmarks.length > 0 && (
                  <div className="chips bookmarks" role="list" aria-label="Bookmarks" style={{ marginTop: 12 }}>
                    {bookmarks.map((b) => {
                      const text = `${timestamp(b.at_ms)}${b.tag ? ` ${b.tag}` : ""}`;
                      return (
                        <span role="listitem" key={b.id}>
                          <button type="button" className="chip small" title={b.note ?? undefined} disabled={!playbackUrl} onClick={() => seek(b.at_ms)}><BookmarkIcon size={12} />{text}</button>
                        </span>
                      );
                    })}
                  </div>
                )}
                {transcript ? (
                  transcript.status === "failed" ? (
                    <div className="notice error" style={{ marginTop: 12 }}>
                      <strong>Transcription failed.</strong> {failureLine(transcript.error_code, "en")}
                      {/* What happened in the app's own words per `error_code` (D-130; the server's message can name a provider);
                          the desktop knows what to check (docs/API.md `error_code`). */}
                      {transcript.error_code === "no_audio" && <div className="notice-hint">{NO_AUDIO_HINT}</div>}
                      {/* One click to try again (v1.6, P6), in the same language; not when trying again cannot fix it. */}
                      {!readOnly && canTryAgain(transcript.error_code) && (
                        <div className="notice-hint"><button type="button" className="btn compact" onClick={() => void retranscribeSame()}>Try again</button></div>
                      )}
                      {/* The Free plan (v1.6): transcribed with the person's own Groq key, none is added yet or it was
                          refused (1.8.1-b): the key's page, one click away. */}
                      {needsKeyAction(transcript.error_code) && (
                        <div className="notice-hint needs-key" data-testid="needs-key">
                          {transcript.error_code === "needs_transcription_key" && <span>{NEEDS_KEY_TEXT}</span>}
                          <button type="button" className="btn compact" onClick={() => openSettingsSection("transcription-key")}>
                            {transcript.error_code === "own_key_rejected" ? "Check my Groq key" : "Add my Groq key"}
                          </button>
                        </div>
                      )}
                    </div>
                  ) : isTranscribing(transcript.status) ? (
                    // The library's progress is the fresher one: live status re-reads it every few seconds.
                    <div className="empty-state"><span className="spinner" aria-hidden="true" /><p>{transcribingLine(current.transcript?.final_progress ?? transcript.progress, "en")}</p></div>
                  ) : (
                    <>
                      <div className="transcript-bar">
                        <span className="small muted engine">{transcript.kind === "final" ? `Final transcript${transcript.edited_at ? " · edited" : ""}` : audioOnly ? t("Live captions") : `Live captions (final transcript pending${partsText(current.transcript?.final_progress, "en") ? ` · ${partsText(current.transcript?.final_progress, "en")}` : ""})`}</span>
                        {transcript.kind === "live" && transcribeButton("compact")}
                        {(transcript.views?.available.length ?? 0) > 0 && transcript.kind === "final" && transcript.status === "completed" && transcript.segments.length > 0
                          && (!readOnly || transcript.views?.status === "ready") && (
                          <span className="segmented view-switch" role="group" aria-label="Show as">
                            {VIEW_ORDER.filter((v) => transcript.views!.available.includes(v)).map((v) => (
                              <button key={v} type="button" lang={v === "urdu" ? "ur" : v === "arabic" ? "ar" : undefined} aria-pressed={showAs === v} onClick={() => { viewPicked.current = true; void chooseView(v); }}>{VIEW_LABELS[v]}</button>
                            ))}
                            <button type="button" aria-pressed={showAs === "original"} onClick={() => { viewPicked.current = true; void chooseView("original"); }}>Original</button>
                          </span>
                        )}
                        {/* The views are a paid feature since v1.6: their badge where the switch would be. */}
                        {transcript.kind === "final" && transcript.status === "completed" && transcript.segments.length > 0 && !readOnly && (
                          <>
                            <LockedChip feature="views" label="Roman Urdu · English · اردو" lang="en" />
                            <LockedChip feature="double_check" label="Double-check" lang="en" />
                          </>
                        )}
                      </div>
                      {barView !== null && transcript.kind === "final" && <ConvertingBar view={barView} percent={barPercent} />}
                      {barView === null && failedView !== null && transcript.kind === "final" && <ConvertFailed view={failedView} retrying={viewsRetrying} onRetry={readOnly ? undefined : () => void retryViews()} />}
                      <div className="copy-row">
                        <button className="btn compact" onClick={() => copy(false)} disabled={transcript.segments.length === 0}><CopyIcon size={14} />Copy text</button>
                        <button className="btn compact" onClick={() => copy(true)} disabled={transcript.segments.length === 0}><CopyIcon size={14} />Copy with timestamps</button>
                        <button className="btn text compact" onClick={() => copy(false, true)} disabled={transcript.segments.length === 0}
                          title={screens?.length ? "Copies the text with unsure words marked [?word], a first line that tells an AI what the marks mean, and each screen at its moment"
                            : "Copies the text with unsure words marked [?word] and a first line that tells an AI what the marks mean"}><SparkleIcon size={14} />Copy for AI</button>
                        {!!screens?.length && (
                          <button type="button" className="btn ghost compact" aria-pressed={galleryOpen} onClick={() => setGalleryOpen(!galleryOpen)}>
                            <MonitorIcon size={14} />{screens.length === 1 ? "1 screen" : `${screens.length} screens`}
                          </button>
                        )}
                        {/* Paid parts of a recording the plan leaves out (v1.6.2): in view with their badge. */}
                        {!readOnly && !screens?.length && <LockedChip feature="screen_moments" label="Screens" lang="en" />}
                        {!readOnly && <LockedChip feature="connector" label="Ask an AI assistant" lang="en" />}
                      </div>
                      {galleryOpen && !!screens?.length && <ScreenGallery screens={screens} onOpen={openScreen} onClose={() => setGalleryOpen(false)} />}
                      {/* The converting line says it while the view is written or could not be (U19): no second caption then. */}
                      {showAs !== "original" && !(transcript.kind === "final" && (barView !== null || failedView !== null)) && (
                        <div className="small muted" role="status" data-testid="view-status" style={{ marginTop: 6 }}>
                          {views?.status === "ready"
                            ? `${VIEW_LABELS[showAs]} view. The transcript itself is unchanged.`
                            : views?.status === "failed"
                              ? `The view could not be made: ${views.error ?? "try again later."}`
                              : `Writing the ${VIEW_LABELS[showAs]} view… this takes a minute or two.`}
                        </div>
                      )}
                      {transcript.kind === "final" && transcript.status === "completed" && transcript.segments.length > 0 && !readOnly && (
                        <div className="row small transcript-tools" role="toolbar" aria-label="Transcript tools">
                          <button className="btn ghost" aria-pressed={editing} onClick={() => setEditing(!editing)}>{editing ? "Done editing" : "Edit text"}</button>
                          <button className="btn ghost" aria-pressed={panel === "replace"} onClick={() => setPanel(panel === "replace" ? null : "replace")}>Find and replace</button>
                          <button className="btn ghost" aria-pressed={panel === "speakers"} onClick={() => setPanel(panel === "speakers" ? null : "speakers")}>Speakers</button>
                          <button className="btn ghost" aria-pressed={panel === "history"} onClick={() => setPanel(panel === "history" ? null : "history")}>History</button>
                          <ExportMenu onExport={(format) => void exportAs(format)} viewLabel={exportView ? VIEW_LABELS[exportView] : null}
                            onPack={current.screen_count !== undefined || packServer ? (format, withAudio) => void packAs(format, withAudio) : undefined} />
                        </div>
                      )}
                      {panel === "replace" && <ReplaceBar onReplace={replaceAll} onClose={() => setPanel(null)} />}
                      {panel === "speakers" && <SpeakersPanel segments={transcript.segments} heard={normalizeLanguage(transcript.language) ?? undefined} names={namesHere} failed={namesFailed} onReload={readNamesAgain}
                        hasClient={!!current.client} onSave={saveSpeakers} onClose={() => setPanel(null)} />}
                      {panel === "history" && <HistoryPanel transcriptId={transcript.id} edited={!!transcript.edited_at} onRestore={restore} onClose={() => setPanel(null)} />}
                      {!readOnly && <LearnOfferBar offer={learn[0] ?? null} onAnswer={(yes) => void answerLearn(yes)} />}
                      {learn.length === 0 && !readOnly && <VocabularyHint terms={vocabTerms} clientName={current.client?.name ?? null} onAdd={(t) => void addToVocabulary(t)} onDismiss={() => setVocabTerms([])} />}
                      {openSuggestions.length > 0 && showAs === "original" && !editing && !readOnly && (
                        <div className="suggestions-note" role="status">
                          <SparkleIcon size={15} />
                          <span dir="auto">{openSuggestions.length === 1 ? "1 suggested fix" : `${openSuggestions.length} suggested fixes`}: words that may have been misheard are underlined.</span>
                          <button type="button" className="btn text compact" onClick={() => setOpenSuggestion(openSuggestions[0].id)}>Review</button>
                        </div>
                      )}
                      {transcript.segments.length === 0 && <div className="empty">The transcript is empty: no speech was detected.</div>}
                      <div className="segments" ref={segmentsRef} lang={showAs === "original" ? normalizeLanguage(transcript.language) ?? undefined : showAs === "urdu" ? "ur" : showAs === "arabic" ? "ar" : undefined}>
                        {transcript.segments.map((s, i) => {
                          const inView = viewText(i);
                          const name = speakerName(namesHere ?? undefined, s.speaker);
                          // A turn shows its speaker once: following lines of the same speaker keep the label for screen
                          // readers but hide it on screen (.cont), which groups the lines into a speaker block.
                          const cells = (
                            <>
                              <SpeakerAvatar name={name} />
                              <span className="seg-time">{timestamp(s.start_ms)}</span>
                              <span className={`seg-spk spk-${s.channel === 2 ? 2 : 1}`} dir="auto">{name}</span>
                              <span className={s.uncertain && inView === null ? "seg-text uncertain" : "seg-text"} dir="auto" title={s.uncertain && inView === null ? UNSURE_LINE : undefined}>
                                {lineContent(i)}
                                {inView !== null && showAs !== "original" && views?.kept?.[showAs]?.includes(i) && <span className="seg-kept muted" title="This line could not be written in the view, so it shows the words as transcribed."> · original words</span>}
                                {s.check && inView === null && <span className="seg-check" dir="auto"><b>{SECOND_HEARD}</b> {s.check.text}</span>}
                              </span>
                            </>
                          );
                          const className = `segment ch-${s.channel === 2 ? 2 : 1} ${i === activeSegment ? "active" : ""} ${continuesTurn(transcript.segments, i) ? "cont" : ""} ${name ? "" : "nameless"}`.replace(/\s+/g, " ").trim();
                          const playing = i === activeSegment ? "true" : undefined;
                          const fix = pendingFix?.index === i ? (
                            <SuggestionPop key={`fix-${i}`} suggestion={pendingFix} busy={suggestBusy} onDecide={(accept) => void decideSuggestion(pendingFix, accept)} onClose={() => setOpenSuggestion(null)} />
                          ) : null;
                          const waits = (waitingLines[i] ?? []).filter((l) => !l.saving || l.why !== null).map((l, k) => (
                            <WaitingLine key={`waits-${i}-${k}`} line={l} newer={hasNewerText(l, s.text)} onSend={() => void saveLine(i, l.text, l.base, l)} onDrop={() => giveUpLine(transcript.id, i, l)} />
                          ));
                          if (editing) {
                            const line = (
                              <div key={`${transcript.id}-${i}`} className={`${className} editing`} data-seg={i}>
                                <SpeakerAvatar name={name} />
                                <span className="seg-time">{timestamp(s.start_ms)}</span>
                                <span className={`seg-spk spk-${s.channel === 2 ? 2 : 1}`} dir="auto">{name}</span>
                                <LineField text={s.text} sending={waitingLines[i]?.filter((l) => l.saving && l.why === null).pop()?.text} label={`Line at ${timestamp(s.start_ms)}`}
                                  onTyping={(on) => setTyping(on ? i : null)} onSave={(words, base) => void saveLine(i, words, base)} />
                              </div>
                            );
                            return waits.length ? [line, waits] : line;
                          }
                          // A row that seeks is a real button: it takes focus and Enter / Space activate it (A6.DU7).
                          const line = playbackUrl ? (
                            <button key={i} type="button" className={`${className} seekable`} aria-current={playing} data-seg={i} onClick={() => seek(s.start_ms)}>{cells}</button>
                          ) : (
                            <div key={i} className={className} data-ptr="text" data-seg={i}>{cells}</div>
                          );
                          const shots = screensAfter.get(i);
                          const below = shots ? <LineScreens key={`screens-${i}`} screens={shots} onOpen={openScreen} /> : null;
                          return fix || below || waits.length ? [line, waits, fix, below] : line;
                        })}
                      </div>
                    </>
                  )
                ) : (
                  transcriptError ? (
                    <div className="notice error" role="alert" style={{ marginTop: 12 }}>
                      Couldn't load the transcript. Check the connection and try again.{" "}
                      <button type="button" className="btn compact" onClick={() => setTranscriptAttempt((n) => n + 1)}>Try again</button>
                    </div>
                  ) : readingTranscript ? (
                    <div className="empty" role="status" aria-busy="true" data-testid="transcript-loading"><span className="spinner" aria-hidden="true" /> Loading the transcript…</div>
                  ) : audioOnly && !readOnly ? (
                    <div className="empty-state" data-testid="audio-only">
                      <span className="empty-icon"><LucideFileTextIcon size={26} /></span>
                      <span className="empty-title">{t("Audio only")}</span>
                      <p>{current.duration_ms ? t("Transcribe this recording to read, search and share what was said. It is :length long.", { length: formatDuration(current.duration_ms) })
                        : t("Transcribe this recording to read, search and share what was said.")}</p>
                      {transcribeButton("primary")}
                    </div>
                  ) : (
                    <div className="empty">{noTranscriptLine(current)}</div>
                  )
                )}
                {current.client && !readOnly && <CallNotesSection key={`notes-${current.id}`} sessionId={current.id} clientName={current.client.name} onSeek={seek} notify={notify} />}
              </div>
              {!playbackUrl && preparingAudio && <p className="muted small" role="status">Preparing audio…</p>}
              {playbackUrl && (
                <PlayerDock playing={playing} nowMs={nowMs} durationMs={durationMs} onToggle={togglePlay} onSkip={skipBy}
                  below={<PlayerControls rate={rate} onRate={changeRate} skipSilence={skipSilence} onSkipSilence={setSkipSilence} follow={follow} onFollow={setFollow} />}>
                  <audio ref={audioRef} className="player" preload="metadata" src={playbackUrl} onTimeUpdate={onTimeUpdate} onSeeked={onTimeUpdate} onError={onPlaybackError}
                    onLoadedMetadata={onLoaded} onDurationChange={() => setMediaSeconds(audioRef.current?.duration ?? null)} onPlay={() => setPlaying(true)} onPause={() => setPlaying(false)} onEnded={() => setPlaying(false)} data-testid="player" />
                  <Waveform segments={transcript?.segments ?? []} bookmarks={bookmarks} durationMs={durationMs} nowMs={nowMs} onSeek={seek} />
                </PlayerDock>
              )}
            </>
          )}
        </div>
      </div>
      </div>
      </div>
      {screenOpen !== null && screens?.[screenOpen] && (
        <ScreenViewer screens={screens} index={screenOpen} onIndex={setScreenOpen} onClose={() => setScreenOpen(null)} onExpired={reloadScreens}
          onPlay={playbackUrl ? (s) => { setScreenOpen(null); seek(s.at_ms); } : undefined}
          onDelete={(s) => void deleteScreen(s)} lang="en" />
      )}
      {whatsFor && current?.id === whatsFor && !readOnly && (
        <WhatsAppSheet sessionId={current.id} title={current.title ?? null} hasAudio={!!playbackUrl} notify={notify} onClose={() => setWhatsFor(null)}
          text={transcript && transcript.status === "completed" && transcript.segments.length > 0 ? whatsAppText() : null} />
      )}
      {transcribeFor && current?.id === transcribeFor[0] && (
        <Suspense fallback={null}>
          <div className="el-root el-embedded">
            <TranscribeDialog ids={transcribeFor} onClose={() => setTranscribeFor(null)} say={(text, _action, error) => notify(text, !!error, { kind: "recording", id: transcribeFor[0] })} />
          </div>
        </Suspense>
      )}
      {moveFor && (
        <MoveRecordingsDialog ids={moveFor.ids} title={moveFor.title} current={moveFor.current} projects={folders} notify={notify}
          onClose={() => setMoveFor(null)} onProjectCreated={addClient} />
      )}
    </>
  );
}

/** The Language chip's select (D-121): the whole "Language ▾" part opens it, the word included. */
function LanguageChipSelect({ value, onChange, children }: { value: string; onChange: (value: string) => void; children: React.ReactNode }) {
  const chip = useChipKey<HTMLLabelElement>();
  return (
    <label ref={chip} className="chip-select">
      <span className="chip-key" aria-hidden="true">Language</span>
      <select aria-label="Language to re-transcribe in" value={value} onChange={(e) => onChange(e.target.value)}>{children}</select>
    </label>
  );
}

/**
 * The recording's bar on a narrow page (D5 §3.3, D-165): Back, and once the header's title has scrolled under the bar the
 * title too, cut at its own end. It sticks under the top bar and gives its height to the page's scroll padding
 * (--item-bar-h), so the find bar and what the keyboard brings into view stop under it. Hidden on a wide page.
 */
function ItemBar({ title, onBack }: { title: string; onBack: () => void }) {
  const bar = useRef<HTMLDivElement>(null);
  const [titled, setTitled] = useState(false);
  useStickyHeight(bar, "--item-bar-h");
  useEffect(() => {
    const check = () => {
      const el = bar.current;
      // Hidden on a wide page: nothing to measure on every scroll.
      if (!el || el.offsetParent === null) return;
      const head = el.closest(".detail-body")?.querySelector(".detail-title");
      if (!head) return;
      setTitled(head.getBoundingClientRect().bottom <= el.getBoundingClientRect().bottom);
    };
    // The page scrolls (.content), not the window: scroll events don't bubble, so listen while they come down.
    document.addEventListener("scroll", check, true);
    return () => document.removeEventListener("scroll", check, true);
  }, []);
  return (
    <div ref={bar} className={`item-bar ${titled ? "titled" : ""}`.trim()}>
      <button type="button" className="btn ghost compact detail-back" onClick={onBack}>
        <span className="detail-back-icon" aria-hidden="true"><LucideChevronLeftIcon size={16} /></span>Back
      </button>
      <span className="item-bar-title" dir="auto" aria-hidden={!titled}>{title}</span>
    </div>
  );
}
