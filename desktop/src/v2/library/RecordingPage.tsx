// The v2 recording page (ui_v2.library): title, the one player, the transcript with speakers, and the actions. The
// data are today's: session_detail for the audio and speaker names, transcript_detail for the text. Its ⋮ is the
// Library's one menu (organise.tsx) with this page's parts: Re-transcribe… (Improve's sheet, RTX-01) and Versions, the
// Export ▸ in the view on screen with PDF and the meeting packs, and Save audio. Under the player: Send to WhatsApp ·
// Copy (the text at once, its chevron for the other ways) · Export ▾; over the transcript: the Improve line, and
// Show as (Roman Urdu · اردو · English · Original), as classic. In the account's language (src/i18n).
import { Fragment, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState, type MutableRefObject, type ReactNode } from "react";
import { flushSync } from "react-dom";
import {
  api, errorMessage, newerTranscript, type AiExportFormat, type ExportFormat, type LearnOffer, type LibraryItem, type TranscriptionLanguage, type TranscriptSuggestion, type MeetingPackFormat, type ScreenMoment, type TranscriptDetail, type TranscriptView,
  type TranscriptViewsState, type ViewCheck,
} from "../../lib/ipc";
import { AUDIO_IN_TRASH_TEXT } from "../../lib/ipc";
import { AudioTrashLine, audioInTrash, type AudioTrashState } from "../storage/AudioTrash";
import { confirmAction } from "../../lib/confirm";
import { screenSaid, screensByLine } from "../../lib/screens";
import { useSessionScreens } from "../../views/main/ScreenMoments";
import { LineScreens, ScreensStrip, ScreenViewerV2 } from "./screens";
import { checksOf, checkText } from "../../lib/checkMarks";
import { itemState } from "../../lib/library";
import { copiedTranscript, DEFAULT_UNSURE, fileSize, formatDuration, formatWhen, providerName, recordingSourceLabel, SOURCE_APP_LABELS, sourceAppLabel, timestamp, type UnsureMarkers } from "../../lib/format";
import { playerHint, activeIndex, activeWord, waveformBars, findMatches, KEY_SECONDS, newTerms, playerKey, playerLength, skipTarget, speakerLabels, speakerName, hasUncertainWords, uncertainWord, type PlayerKey } from "../../lib/player";
import { fixPlaces, heardLine, viewLine, wordsMatch, wordsOf } from "../../lib/lineMarks";
import { markedLine, unsureButton, unsureWord } from "./markedLine";
import { peopleNames } from "../../lib/placeNames";
import { CallNotesV2, ConvertingLine, FindBar, HistoryDialog, LineEditor, notSavedText, ReplaceDialog, SpeakersDialog, WaitingWords } from "./TranscriptToolsV2";
import { bringLines, giveUpLine, hasNewerText, keepLine, lineOutdated, lineRefused, lineSaved, momentOf, onLineSaved, sayWordsWait, sendingLine, settleLines, useUnsavedLines, type UnsavedLine } from "./unsavedLines";
import { isAnswerLost } from "../../lib/connection";
import { convertingText, defaultViewOf, improvingView, viewLang, viewName, viewPercent } from "../../lib/progress";
import { useHeld } from "../../lib/useHeld";
import { usePoll } from "../../lib/usePoll";
import { canTryAgain, failureLine, languageLabel, needsKeyAction, normalizeLanguage, partsText, retryLine, scriptWarning, transcribedIn, usedBackupEngine } from "../../lib/languages";
import { openSettings, openSettingsSection } from "../../lib/entitlements";
import { playbackExpired } from "../shared/SharedReader";
import { isFilmOf } from "../../lib/films";
import { useOpenPage } from "../../lib/uploadsNow";
import { needsPlayableCopy, playbackUrlNow, retryPlayback } from "../../lib/playable";
import { bookmarksOf, namedVersion, namesIn, namesOf, type Bookmark } from "../../lib/library";
import { ShareDialog } from "../../views/main/ShareDialog";
import { pdfHint, WAVE_BARS } from "../../views/main/TranscriptTools";
import { LockedChip, needsKeyText } from "../../views/main/PlanBadge";
import { FiledByLineV2, LearnOfferV2, RecordingStepsV2, UploadPlace, VocabularyOfferV2 } from "./recordingExtras";
import { ImproveAnnouncer, ImproveBanner, ImproveDialog, VersionsDialog, type ImproveSpeakers } from "./improve";
import { IMPROVE_POLL_MS, improveActive, improveLine, improveRefusal, improveStateOf, jobOf, sameOffer, takeJob, type ImproveOffer, type TrackedJob } from "../../lib/improve";
import { screenMarker } from "../../lib/screens";
import { Waveform, Badge, Banner, Button, Card, CheckMark, copyMenuItems, doubted, LabelChip, EmptyState, Icons, Loading, Player, Segmented, Select, Skeleton, SplitButton, Tabs, Toggle, Transcript, type Segment } from "../components";
import { ContextMenu, Menu, type MenuItem } from "../components/Menu";
import type { TranscriptMenuEvent } from "../components/media";
import { contextItems } from "../actions/contextMenus";
import { currentPlatform, popupNative } from "../actions/popup";
import { choiceItems, type ActionContext } from "../actions/registry";
import { useActions } from "../actions/useActions";
import { SourceAvatar } from "./SourceAvatar";
import { rowState, STATE_WORDS, wayOf } from "./model";
import { aiHeader, aiTranscriptOf, exportForAi, recordingExportItems, RenameDialog, sayProblem, TranscribeDialog, WhatsAppDialog, type Say } from "./organise";
import type { RecordingMenuParts } from "./recordingMenuParts";
import { lineDir, useT, withParts, wordsIn, type Lang } from "../../i18n";
import { overPage } from "../../lib/overPage";
import "./unsure.css";

type Tab = "transcript" | "notes" | "details";

/** A transcript still being made (queued, waiting for the engine, in parts). */
const IN_FLIGHT = new Set(["pending", "submitted", "processing"]);
const isTranscribing = (status?: string | null) => !!status && IN_FLIGHT.has(status);

/** The primary recording's size from the session's detail, when the server says it. */
export function primarySize(detail: Record<string, unknown>): number | null {
  const recordings = Array.isArray(detail.recordings) ? (detail.recordings as Record<string, unknown>[]) : [];
  const primary = recordings.find((r) => r.role === "primary") ?? recordings[0];
  const size = primary?.size_bytes;
  return typeof size === "number" && size > 0 ? size : null;
}

/** Tooltips of what the engine was not sure of (kept as heard), as classic's: in the window's language, or English with
 * `lang` "en" (UNSURE_WORD and UNSURE_LINE, as the tests read them). */
export const unsureLine = (lang?: Lang) => wordsIn(lang).t("The engine was not sure of this line. Click to hear it.");
const withUnclear = (unclear: ReactNode, note: ReactNode): ReactNode => (unclear ? <>{note}{unclear}</> : note);
/** A Show as view's mark of an unsure word. */
const UNSURE_MARK = /\[\?[^\]]+\]/;
/** How fast "Listen again" plays a line. */
const SLOWER = 0.8;
export const UNSURE_WORD = unsureWord("en");
export const UNSURE_LINE = unsureLine("en");
/** No speaker names yet: one empty object, so what is worked out from them keeps while the page reads. */
const NO_NAMES: Record<string, string> = {};
/** Double-check: what a second transcription heard on a line it disagreed on (never the engine's name, D-132). */
export const secondHeard = (lang?: Lang) => wordsIn(lang).t("A second transcription heard:");
export const SECOND_HEARD = secondHeard("en");
type Load<T> = { state: "loading" } | { state: "error"; message: string } | { state: "ready"; value: T };

export type RecordingPageProps = {
  item: LibraryItem;
  /** Open at a moment (a transcript match, a link): the player goes there and its line is shown. */
  startAt?: { ms: number; seq: number } | null;
  onBack: () => void;
  /** Shown in a window of its own (views/recording): no Library to go back to, so no Back; the window's own close. */
  alone?: boolean;
  /** One message at a time, with at most one action (the Library's Toast). */
  /** Says something in the Library's toast (a problem through sayProblem). */
  onMessage: Say;
  /** Opens the recording's project (its name in the meta line). */
  onOpenProject?: (id: string) => void;
  /** The Library's one menu for this recording, with this page's parts in their places (Delete stays last). */
  menu: (own: RecordingMenuParts) => MenuItem[];
  /** What the page read about the transcript's views, for the recording's row in the Library. */
  onViews?: (views: TranscriptViewsState) => void;
  /**
   * A label's look as the Library's rows draw it: the person's label's colour (else the one the recording carries) and,
   * with labels_v2, its icon. Without it the chips use the colours the recording carries.
   */
  labelLook?: (label: string) => { colour: string | null; icon?: string | null };
  /** The recording changed here (renamed by its title, a label taken off): the Library shows it at once. */
  onItemChanged?: (item: Partial<LibraryItem> & { id: string }) => void;
  /**
   * UX-17: shown in the Library's preview pane beside the list: no Back (the list is right there), an "Open full page"
   * button instead, and its keys (Space, the arrows, ⌘F, ⌘P) only while focus is in the pane, so the list keeps its own.
   * `onOpenFull` gets the player's moment, so the full page goes on from there. `handle`: the player for the list's
   * current row (Space and ←/→ there), and its moment for Enter or a double-click on the row. `onUse`: a key its
   * player took (Space, ←/→), so the Library counts the recording as opened.
   */
  inPane?: { onOpenFull: (atMs: number) => void; handle?: MutableRefObject<PaneHandle | null>; onUse?: () => void };
  /**
   * The full page, opened by the person in the Library's place (its row went with the list): as it opens, the keyboard
   * lands on its title, in the page's heading, never at the window's top. The page doesn't scroll for it. Not for the
   * recording the window reopens on: nothing was pressed, so nothing takes focus (or shows a ring) by itself.
   */
  takeFocus?: boolean;
};

/** The preview pane's player, for the list beside it (UX-17). */
export type PaneHandle = {
  /** Plays, pauses or jumps as the key would in the pane; false while there is nothing to play. */
  key: (key: PlayerKey) => boolean;
  /** Where the player is, in ms. */
  at: () => number;
};

const SPEEDS = ["0.5", "0.75", "1", "1.25", "1.5", "1.75", "2"];
/** Show as: the views in classic's order, the original words last, and their names (Urdu's and Arabic's in their own letters). */
const VIEW_ORDER: TranscriptView[] = ["roman", "urdu", "english", "arabic"];
const viewLabel = (view: TranscriptView) => (view === "urdu" ? "اردو" : view === "arabic" ? "العربية" : viewName(view));
const VIEWS_POLL_MS = 5_000;
type ShowAs = "original" | TranscriptView;

/** Keys the page leaves alone: typing, and anything inside a dialog or a menu. */
const inField = (target: EventTarget | null) =>
  target instanceof HTMLElement && (target.isContentEditable || !!target.closest('[role="dialog"]:not(.el-drawer), [role="alertdialog"], [role="menu"], [role="listbox"]'));

export function RecordingPage({ item, startAt = null, onBack, onMessage, menu, onOpenProject, onViews, onItemChanged, inPane, takeFocus = false, alone = false, labelLook }: RecordingPageProps) {
  const { t, tc, rtl, lang } = useT();
  const [sharing, setSharing] = useState(false);
  // Rename by pressing the title (a click, a tap, or Enter on it): the Rename dialog, as the Library's Rename… and the
  // other apps have it, pre-filled only with the person's own title. Closed, the keyboard is back on the title.
  const [renaming, setRenaming] = useState(false);
  const titleButton = useRef<HTMLButtonElement>(null);
  const [tab, setTab] = useState<Tab>("transcript");
  const [detail, setDetail] = useState<Load<{ url: string | null; preparing: boolean; names: Record<string, string>; named: string | null; bookmarks: Bookmark[]; sizeBytes: number | null }>>({ state: "loading" });
  // An expired playback link is asked for again once (classic's); a second failure says so.
  const [playbackError, setPlaybackError] = useState<string | null>(null);
  const refreshedLink = useRef(false);
  const [transcript, setTranscript] = useState<Load<TranscriptDetail | null>>({ state: "loading" });
  const [attempt, setAttempt] = useState(0);
  // Read the audio's link and the speakers' names again, with the transcript left as it is.
  const [detailAttempt, setDetailAttempt] = useState(0);
  // Its audio in the Trash (Free up space, contract 2.0.0-al): the line in place of the player, with Restore audio; or
  // gone for good once the Trash let go of it.
  const [audioTrash, setAudioTrash] = useState<AudioTrashState | null>(audioInTrash(item) ? "trash" : null);
  useEffect(() => setAudioTrash(audioInTrash(item) ? "trash" : null), [item.id, item.audio_deleted_at]); // eslint-disable-line react-hooks/exhaustive-deps
  const [playing, setPlaying] = useState(false);
  const [position, setPosition] = useState(0);
  const [speed, setSpeed] = useState("1");
  const [busy, setBusy] = useState(false);
  const [skipSilence, setSkipSilence] = useState(false);
  const [mediaSeconds, setMediaSeconds] = useState<number | null>(null);
  const [transcribeOpen, setTranscribeOpen] = useState(false);
  const [follow, setFollow] = useState(true);
  // What the person reads the recording in, or its own way; `showAs` below is where the version on the page has it.
  const [reading, setReading] = useState<ShowAs>("original");
  // The views as last read, with the words they are of (`words` below).
  const [viewsRead, setViewsRead] = useState<{ words: string | null; state: TranscriptViewsState } | null>(null);
  const [languageOpen, setLanguageOpen] = useState(false);
  // Improve (RTX-01): the recording's newest job as the server last said, and whether the page saw it wait or run (so
  // its end is said here), what the sheet offers (2.0.0-ac: the plan minutes, Speakers), the sheet and ⋯ › Versions.
  // As the phone's ImproveTracker: the page's own changes (Start, Try again, Cancel) are counted, so an answer asked for
  // before one never undoes it (takeJob); [improveOwn] false when the recording is not the person's own (no Improve).
  const [improve, setImprove] = useState<TrackedJob | null>(null);
  const [improveOffer, setImproveOffer] = useState<ImproveOffer | null>(null);
  const [improveWatched, setImproveWatched] = useState(false);
  const [improveOwn, setImproveOwn] = useState(true);
  const [improveActed, setImproveActed] = useState(false);
  // The job this page's own Cancel stopped: "Stopped" is said while it is the one held (not another started elsewhere).
  const [stoppedId, setStoppedId] = useState<string | null>(null);
  const [cancelProblem, setCancelProblem] = useState<string | null>(null);
  const improveChanges = useRef(0);
  const [versionsOpen, setVersionsOpen] = useState(false);
  useEffect(() => {
    setImprove(null);
    setImproveOffer(null);
    setImproveWatched(false);
    setImproveOwn(true);
    setImproveActed(false);
    setStoppedId(null);
    setCancelProblem(null);
  }, [item.id]);
  /** What the server said of the Improve ([answer], asked for when the page's changes were [asked]). */
  const takeImprove = (answer: unknown, asked: number) => {
    const state = improveStateOf(answer);
    if (!state) return;
    setImproveOffer((was) => (sameOffer(was, state.offer) ? was : state.offer));
    const job = state.job;
    if (!job) return;
    setImprove((was) => takeJob(was, job, asked === improveChanges.current));
  };
  const [unsure, setUnsure] = useState<UnsureMarkers>(DEFAULT_UNSURE);
  // The transcript tools (classic's): Find, editing a line, Find and replace, Speakers, History.
  const [findOpen, setFindOpen] = useState(false);
  const closeFind = () => { setFindOpen(false); setFindQuery(""); };
  const [findQuery, setFindQuery] = useState("");
  const [findAt, setFindAt] = useState(0);
  const [editing, setEditing] = useState(false);
  const [editLine, setEditLine] = useState<number | null>(null);
  const [tool, setTool] = useState<"replace" | "speakers" | "history" | null>(null);
  const viewPress = useRef(0);
  const viewPicked = useRef(false);
  const page = useRef<HTMLDivElement>(null);
  // Once, as the full page the person opened comes in the Library's place: the row that opened it went with the list,
  // so the keyboard comes to the title in the heading (unless it is in the page already), without a scroll.
  useEffect(() => {
    if (!takeFocus || inPane) return;
    const active = document.activeElement;
    if (active && active !== document.body && page.current?.contains(active)) return;
    titleButton.current?.focus({ preventScroll: true });
  }, []); // eslint-disable-line react-hooks/exhaustive-deps
  // In the preview pane (UX-17) the page's keys answer only while focus is in it: the list beside it keeps its own.
  const inPaneRef = useRef(inPane);
  inPaneRef.current = inPane;
  const outsidePane = (e: KeyboardEvent) => !!inPaneRef.current && !(e.target instanceof Node && !!page.current?.contains(e.target));
  const audio = useRef<HTMLAudioElement>(null);
  const [screenOpen, setScreenOpen] = useState<number | null>(null);
  const { screens, reload: reloadScreens } = useSessionScreens(item.id, item.screen_count);
  const state = itemState(item);
  // Which version is shown after Re-transcribe as: the transcript (newest), or the previous one while it is kept.
  const [version, setVersion] = useState<"final" | "alternate">("final");
  useEffect(() => setVersion("final"), [item.id]);
  const alternateId = item.transcript?.alternate_status === "completed" ? item.transcript?.alternate_transcript_id ?? null : null;
  /** The line that has the keyboard: no other version of the text comes under the person's hands, it waits until they leave it
   * (or Find and replace, or Speakers, whose fields would be empty again). */
  const [typing, setTyping] = useState<number | null>(null);
  const typingNow = useRef(typing);
  typingNow.current = typing;
  const transcriptId = useHeld((version === "alternate" && alternateId) || (item.transcript?.final_transcript_id ?? item.transcript?.live_transcript_id ?? null), typing !== null || tool === "replace" || tool === "speakers", item.id);
  // After an edit: "Always write X as Y for Acme?" (one at a time), else the new words to add to the vocabulary.
  const [learn, setLearn] = useState<LearnOffer[]>([]);
  const [vocabTerms, setVocabTerms] = useState<string[]>([]);
  // Until the server has its sound nothing of it can be played; once it has, the page asks for it.
  const soundThere = rowState(item)?.key !== "waiting_to_upload";
  useOpenPage(item.id);

  useEffect(() => {
    let live = true;
    setDetail({ state: "loading" });
    setPlaybackError(null);
    refreshedLink.current = false;
    const asked = improveChanges.current;
    api.session(item.id).then((d) => {
      if (!live) return;
      setDetail({
        state: "ready",
        value: {
          // STO-E: a Mac that cannot play Ogg gets the app's playable copy a moment later ("Preparing audio…" till then).
          url: playbackUrlNow(d, (url) => live && setDetail((s) => (s.state === "ready" ? { state: "ready", value: { ...s.value, url, preparing: false } } : s))),
          preparing: needsPlayableCopy(d),
          names: namesOf(d),
          named: namedVersion(d),
          bookmarks: bookmarksOf(d),
          sizeBytes: primarySize(d),
        },
      });
      // Since 2.0.0-ac the recording carries its newest Improve with what the sheet offers (null: not the person's
      // own, so no Improve); an answer older than the page's own change, or an older job, never wins.
      if (d.improve === null) setImproveOwn(false);
      takeImprove(d.improve, asked);
    }).catch((e) => live && setDetail({ state: "error", message: errorMessage(e) }));
    return () => {
      live = false;
    };
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [item.id, transcriptId, attempt, detailAttempt, soundThere]);
  // The transcript; read again when the recording's transcript changes state under the same id (Try again: failed →
  // processing → completed), so the lines show without a floating message.
  const finalStatus = item.transcript?.final_status ?? null;
  /** Another version that a refusal brought with it (`saveLine`, `showNewer`): it is on screen, the Library names it a moment later. */
  const brought = useRef<string | null>(null);
  useEffect(() => {
    const here = transcriptId !== null && brought.current === transcriptId;
    brought.current = null;
    if (here) return;
    let live = true;
    setTranscript(transcriptId ? { state: "loading" } : { state: "ready", value: null });
    if (transcriptId) {
      api.transcript(transcriptId).then((t) => {
        if (live) setTranscript({ state: "ready", value: t });
      })
        .catch((e) => live && setTranscript({ state: "error", message: errorMessage(e) }));
    }
    return () => {
      live = false;
    };
  }, [item.id, transcriptId, attempt, finalStatus]);

  /** "Listen again" is playing a line slower, until this second. */
  const slowEnd = useRef<number | null>(null);
  const endSlow = () => {
    if (slowEnd.current === null) return;
    slowEnd.current = null;
    if (audio.current) audio.current.playbackRate = Number(speed);
  };
  const listenAgainRef = useRef<(i: number) => void>(() => undefined);
  useEffect(() => {
    slowEnd.current = null;
    if (audio.current) audio.current.playbackRate = Number(speed);
  }, [speed]);
  useEffect(() => {
    api.unsureMarkers().then((m) => { if (m) setUnsure({ ...DEFAULT_UNSURE, ...m }); }).catch(() => undefined);
  }, []);

  // Show as: a view is made on the server the first time it is asked for; while it is being written the page asks again
  // every few seconds. A recording that opens with a default view the console chose shows it once it is ready.
  const tDetail = transcript.state === "ready" ? transcript.value : null;
  const viewsInfo = tDetail?.views ?? null;
  // A version that has no such view, or is only looked at, shows its words as heard; the next one is read as before.
  const showAs: ShowAs = reading !== "original" && tDetail && (tDetail.kind !== "final" || !viewsInfo?.available.includes(reading)) ? "original" : reading;
  // Once the words are others (another version, a line, a fix taken, Find and replace, an older version put back), views read
  // before that have the old ones: they are asked for again, and the new words show in their own script until then.
  const words = tDetail ? `${tDetail.id} ${tDetail.edited_at ?? ""}` : null;
  const wordsNow = useRef(words);
  wordsNow.current = words;
  const views = viewsRead?.words === words ? viewsRead.state : null;
  /** What was asked for other words than those of now comes too late. */
  const setViews = (state: TranscriptViewsState) => { if (wordsNow.current === words) setViewsRead({ words, state }); };
  useEffect(() => {
    if (tDetail && showAs !== "original" && !views) void chooseView(showAs, false);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [words]);
  /** Whose lines stand on the page: what was opened, chosen or offered in those of another version goes with them. */
  const linesOf = useRef<string | null>(null);
  useLayoutEffect(() => {
    if (!tDetail || linesOf.current === tDetail.id) return;
    const isAnother = linesOf.current !== null;
    linesOf.current = tDetail.id;
    if (!isAnother) return;
    setLearn([]);
    setVocabTerms([]);
    setEditLine(null);
    setOpenFix(null); // each version counts its own from 0
    setPicked(null);
    setPageMenu(null);
  }, [tDetail?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    const preferred = viewsInfo?.default;
    if (!tDetail || viewPicked.current || !preferred || preferred === "original" || preferred === showAs || viewsInfo?.status !== "ready") return;
    void chooseView(preferred, false);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tDetail?.id, viewsInfo?.status]);
  // The default view (Roman Urdu for an Urdu call) is written after the transcript: "making" from the moment it is
  // done, so the page asks at once and then every few seconds, and stops once the views are ready or failed.
  const viewsStatus = views?.status ?? viewsInfo?.status ?? null;
  const viewsMaking = viewsStatus === "making" && tDetail?.kind === "final";
  // A failed read never stops it (usePoll keeps asking, and waits while the window is hidden), so the converting line
  // can't spin for ever on one lost answer; the server says "failed" itself after 20 quiet minutes.
  const readViews = async () => {
    const id = tDetail?.id;
    if (!id) return;
    const v = await api.transcriptViews(id);
    if (shownTranscript.current === id) setViews(v);
  };
  useEffect(() => {
    if (tDetail?.id && viewsMaking && !views) void readViews().catch(() => undefined);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tDetail?.id, viewsMaking]);
  usePoll(!!tDetail?.id && viewsMaking, readViews, VIEWS_POLL_MS);
  // Made while the page is open: the default view comes in (unless the person chose one), and the Library syncs, for
  // the title the server may have written in Roman Urdu meanwhile. The row hears of every read.
  const lastStatus = useRef<string | null>(null);
  useEffect(() => {
    if (views && tDetail && shownTranscript.current === tDetail.id) onViews?.(views);
    const became = lastStatus.current === "making" && viewsStatus === "ready";
    lastStatus.current = viewsStatus;
    if (!became) return;
    void api.refreshLibrary().catch(() => undefined);
    const preferred = defaultViewOf(viewsInfo);
    if (!viewPicked.current && !editing && preferred && views?.available.includes(preferred)) setReading(preferred);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [views, viewsStatus]);
  const barView = viewsMaking ? improvingView(views?.progress ?? viewsInfo?.progress, showAs, viewsInfo?.default) : null;
  const barPercent = barView ? viewPercent(views?.progress ?? viewsInfo?.progress, barView) : null;
  const failedView = viewsStatus === "failed" && tDetail?.kind === "final" ? (showAs !== "original" ? showAs : defaultViewOf(viewsInfo)) : null;
  const [retrying, setRetrying] = useState(false);
  const retryViews = async () => {
    const id = tDetail?.id;
    if (!id || retrying) return;
    setRetrying(true);
    try {
      const state = await api.makeTranscriptViews(id);
      if (shownTranscript.current === id) setViews(state);
    } catch (e) {
      sayProblem(onMessage, errorMessage(e));
    } finally {
      if (mounted.current) setRetrying(false);
    }
  };
  const chooseView = async (view: ShowAs, picked = true) => {
    const press = ++viewPress.current;
    if (picked) viewPicked.current = true;
    setReading(view);
    const id = tDetail?.id;
    if (view === "original" || !id || views?.status === "ready") return;
    try {
      let state = await api.transcriptViews(id);
      // One that failed is made again only when somebody presses it: the page says so, with Try again.
      if (state.status === "none" || (state.status === "failed" && picked)) state = await api.makeTranscriptViews(id);
      setViews(state);
    } catch (e) {
      sayProblem(onMessage, errorMessage(e));
      if (viewPress.current === press) setReading("original");
    }
  };
  const viewText = (i: number): string | null => (showAs !== "original" && views?.status === "ready" ? views[showAs]?.[i] ?? null : null);
  const exportView = showAs !== "original" && views?.status === "ready" ? showAs : null;
  /** What to check in the view's line (GT-02): a number, date or time that differs from what was said. */
  const checks = (i: number) => (viewText(i) !== null ? checksOf(views, showAs, i) : []);

  const names = useMemo(() => (detail.state === "ready" ? namesIn(tDetail, detail.value.names, detail.value.named) : NO_NAMES), [tDetail?.id, tDetail?.kind, detail]); // eslint-disable-line react-hooks/exhaustive-deps
  const segments: Segment[] = useMemo(() => (transcript.state === "ready" && transcript.value
    ? transcript.value.segments.map((s, i) => ({ speaker: speakerName(names, s.speaker), start: s.start_ms / 1000, text: viewText(i) ?? s.text }))
    : []),
  // eslint-disable-next-line react-hooks/exhaustive-deps
  [transcript, names, showAs, views]);
  // In a view's line the words as they are read, without the brackets of an unsure one.
  const matches = useMemo(() => (findOpen ? findMatches(segments.map((s, i) => (viewText(i) !== null ? viewLine(s.text).text : s.text)), findQuery) : []),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [findOpen, findQuery, transcript, showAs, views]);
  const findCurrent = matches.length ? Math.min(findAt, matches.length - 1) : -1;
  useEffect(() => setFindAt(0), [findQuery]);
  useEffect(() => {
    if (findCurrent >= 0) page.current?.querySelector("mark.el-find--current")?.scrollIntoView?.({ block: "center" });
  }, [findCurrent, findQuery]);
  const canEdit = transcript.state === "ready" && !!transcript.value && transcript.value.kind === "final" && transcript.value.status === "completed" && transcript.value.segments.length > 0;
  // An answer that comes back once another recording or transcript is on screen is dropped (classic's rule): it never
  // replaces what is shown now. The edit itself is saved on the server either way.
  const shownTranscript = useRef<string | null>(null);
  shownTranscript.current = transcript.state === "ready" ? transcript.value?.id ?? null : null;
  /** The transcript as last read: what a line that is left compares itself with. */
  const newest = useRef<TranscriptDetail | null>(null);
  newest.current = tDetail;
  const mounted = useRef(true);
  useEffect(() => {
    // Said again here: in a development build every effect ends once and starts anew.
    mounted.current = true;
    return () => { mounted.current = false; };
  }, []);
  const stillShown = (transcriptId: string) => mounted.current && shownTranscript.current === transcriptId;
  const showTranscript = (t: TranscriptDetail) => {
    if (stillShown(t.id)) setTranscript({ state: "ready", value: t });
  };
  const takeNames = (names: Record<string, string>, named: string | null) => { if (mounted.current) setDetail((d) => (d.state === "ready" ? { state: "ready", value: { ...d.value, names, named } } : d)); };
  /** Another version takes the page before the Library names it. Its voices have names of their own, which are asked for. */
  const bring = (now: TranscriptDetail) => {
    brought.current = now.id;
    setTranscript({ state: "ready", value: now });
    api.session(item.id).then((d) => takeNames(namesOf(d), namedVersion(d))).catch(() => undefined);
  };
  /**
   * Nothing was changed in version `id`, because the recording has another one by now, which came with the refusal: it takes that
   * one's place, with its own suggested fixes. Not while a line has the keyboard; it comes from the Library then, as always.
   */
  const showNewer = (id: string, now: TranscriptDetail) => {
    if (stillShown(id) && typingNow.current === null) bring(now);
    // The Library still opens the version before.
    void api.refreshLibrary().catch(() => undefined);
  };
  // Lines whose typed words the server doesn't have: on their way, or not saved. Those stay open until they are.
  const unsaved = useUnsavedLines(tDetail?.id ?? null);
  // Whenever the transcript is another one (read again, Find and replace, Undo, History, a line saved): what stands in it
  // by now isn't unsaved any more. Another version that is the recording's text by now (Improve, "Use this version") gets
  // the words that wait in the one before; one that is only looked at doesn't.
  useLayoutEffect(() => {
    if (!tDetail) return;
    if (canEdit) bringLines(item.id, tDetail);
    settleLines(tDetail.id, tDetail.segments.map((s) => s.text));
  }, [tDetail]); // eslint-disable-line react-hooks/exhaustive-deps
  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(() => onLineSaved(showTranscript), []);
  /** A reason as a whole sentence, so that another one can follow it. */
  const ended = (why: string) => (/[.!?؟۔…]$/.test(why.trim()) ? why.trim() : `${why.trim()}${lang === "ur" ? "۔" : "."}`);
  /** The line closes; another one opened meanwhile stays open. */
  const closeLine = (index: number) => setEditLine((l) => (l === index ? null : l));
  /** Why line `index` wasn't saved can be read in the line itself, or under it: it isn't scrolled away and nothing lies over it. */
  const reasonInSight = (index: number) => {
    const line = page.current?.querySelectorAll("li.el-segment")[index];
    // With the keyboard in it the line comes into sight as a whole, its reason and Try again too.
    const typing = document.activeElement?.closest(".el-line-editing, .el-line-waiting");
    if (typing && line?.contains(typing)) typing.scrollIntoView?.({ block: "nearest" });
    const why = line?.querySelector(".el-line-editor__why")?.getBoundingClientRect();
    const there = why && document.elementFromPoint?.(why.left + why.width / 2, why.top + why.height / 2);
    return !!there && !!line?.contains(there);
  };
  /**
   * Words weren't saved, and the page was left, perhaps for a place without the Library: the window's own message names
   * the recording they wait in, and opens it. Closing the window ends its page, and the words with it (lifecycle.rs
   * main_closing). `why` is null when they weren't sent: the line has a newer text, as it says itself.
   */
  const sayTheyWait = (why: string | null) => {
    const stays = t("What you typed stays in its line until you close this window.");
    const name = { name: title, why: why === null ? stays : ended(t(why)) };
    const said = why === null ? t("Your changes to :name weren't saved: :why", name)
      : `${isAnswerLost(why) ? t("Your changes to :name may not be saved: :why", name) : t("Your changes to :name weren't saved: :why", name)} ${stays}`;
    if (!sayWordsWait(said, item.id)) onMessage(said, undefined, true);
  };
  /**
   * Words typed in line `index` go to the server, in the place of `was` (the same line's words not saved before). `over`:
   * the person pressed Try again beside a newer text. Without that nothing ever goes over one: the words wait under it.
   */
  const saveLine = async (index: number, { text, base }: Pick<UnsavedLine, "text" | "base">, was?: UnsavedLine, over = false) => {
    // The transcript the line was drawn from, also when another one is read by now.
    const id = tDetail?.id;
    if (!id) return;
    const before = (newest.current?.id === id ? newest.current : tDetail).segments[index]?.text ?? "";
    const typed = { text, base, recording: item.id, moment: was?.moment ?? momentOf(tDetail.segments[index]) };
    if (!over && hasNewerText(typed, before)) {
      keepLine(id, index, typed, was);
      closeLine(index);
      if (!stillShown(id)) sayTheyWait(null);
      return;
    }
    const line = sendingLine(id, index, typed, was);
    try {
      const { learn: offers, ...edited } = await api.editTranscript(id, index, text, over ? before : base);
      lineSaved(id, index, line, edited);
      if (!stillShown(id)) return;
      if (!over) closeLine(index);
      // For a project's recording the server names the words worth a rule; that offer takes the vocabulary's place.
      const rules = Array.isArray(offers) ? offers : [];
      setLearn(rules);
      setVocabTerms(rules.length ? [] : newTerms(before, text, peopleNames() || undefined));
      onMessage(t("Line saved"));
    } catch (e) {
      // Another device has changed the line, or the recording has another version: the page shows it, the words wait there.
      const now = newerTranscript(e);
      if (now && lineOutdated(id, index, line, now)) {
        const another = now.id !== id;
        if (stillShown(id) && !(another && typingNow.current !== null)) {
          if (another) bring(now);
          else setTranscript({ state: "ready", value: now });
          closeLine(index);
        } else sayTheyWait(null);
        // The Library still opens the version before, where nobody can edit and no words wait.
        if (another) void api.refreshLibrary().catch(() => undefined);
        return;
      }
      const why = errorMessage(e);
      // Drawn at once: with the reason in sight a message would only say it again, and lie over the next line.
      const waits = flushSync(() => lineRefused(id, index, line, why));
      // Another sign-in meanwhile: its window has none of these words.
      if (!waits) return;
      if (stillShown(id)) {
        if (!reasonInSight(index)) onMessage(notSavedText(why), undefined, true);
      } else sayTheyWait(why);
    }
  };
  // Suggested fixes (since v1.4): open ones are marked in their line; one at a time opens with Accept and Dismiss. They
  // are decided only in the words as heard, never in a Show as view, while editing or in a version that is only looked at.
  const [openFix, setOpenFix] = useState<number | null>(null);
  const reviewButton = useRef<HTMLButtonElement>(null);
  const focusFix = useRef(false);
  const focusReview = useRef(false);
  const openFixAndFocus = (id: number) => {
    focusFix.current = true;
    setOpenFix(id);
  };
  const closeFix = () => {
    setOpenFix(null);
    focusReview.current = true;
  };
  // After the box opens from Review (or the next one after a decision): scrolled into view, the keyboard on Accept. After
  // Close, or the last decision: back on Review, or on the title when Review has gone with the last fix.
  useEffect(() => {
    if (focusFix.current && openFix !== null) {
      focusFix.current = false;
      const box = page.current?.querySelector<HTMLElement>(`[data-fix="${openFix}"]`);
      box?.scrollIntoView?.({ block: "center" });
      box?.querySelector<HTMLButtonElement>("button")?.focus();
    } else if (focusReview.current) {
      focusReview.current = false;
      (reviewButton.current ?? titleButton.current)?.focus();
    }
  });
  const [fixBusy, setFixBusy] = useState(false);
  const openFixes = useMemo(() => (tDetail?.suggestions ?? []).filter((f) => f.status === "open"), [tDetail]);
  const fixesShown = useMemo(() => (showAs === "original" && !editing && canEdit ? openFixes : []), [showAs, editing, canEdit, openFixes]);
  const pendingFix = fixesShown.find((f) => f.id === openFix) ?? null;
  const decideFix = async (fix: TranscriptSuggestion, accept: boolean) => {
    const id = shownTranscript.current;
    if (!id) return;
    setFixBusy(true);
    try {
      const next = await api.decideSuggestion(id, fix.id, accept);
      if (stillShown(id)) {
        setTranscript({ state: "ready", value: next });
        // The next open fix opens with the keyboard on its Accept; with none left, the keyboard goes back to Review.
        const left = (next.suggestions ?? []).filter((f) => f.status === "open").sort((a, b) => a.index - b.index);
        const after = left.find((f) => f.index >= fix.index) ?? left[0] ?? null;
        if (after) openFixAndFocus(after.id);
        else {
          setOpenFix(null);
          focusReview.current = true;
        }
      }
      onMessage(accept ? t("Changed to “:to”", { to: fix.to }) : t("Suggestion dismissed"));
    } catch (e) {
      const now = newerTranscript(e);
      if (now) {
        // Accept goes with that version: the keyboard is on Review, or on the title, as after the last fix.
        focusReview.current = stillShown(id) && typingNow.current === null;
        showNewer(id, now);
      }
      sayProblem(onMessage, errorMessage(e));
    } finally {
      if (mounted.current) setFixBusy(false);
    }
  };
  /** A word the engine was not sure of plays from that word (its line's click would play from the line's start). */
  const playWord = (ms: number) => {
    seek(ms / 1000);
    void audio.current?.play().catch(() => undefined);
  };
  const canPlay = detail.state === "ready" && !!detail.value.url;
  const play = canPlay ? playWord : undefined;
  /**
   * A line as heard, with no fix and no found word in it: its unsure words underlined (a press plays from the word), and on
   * the line being played the word heard now (`on`, -1 for none). Words are drawn only when they join back into the
   * line's text (an edited line keeps its words as written).
   */
  const heardText = (i: number, on = -1): ReactNode | undefined => {
    const raw = tDetail?.segments[i];
    if (!raw) return undefined;
    if (!raw.words?.length || !wordsMatch(raw.words, raw.text)) return undefined;
    // The line being played shows its words one by one: the word being heard now is marked (classic's).
    if (on < 0 && !raw.words.some(uncertainWord)) return undefined;
    const words = raw.words;
    return words.map((w, wi) => {
      return (
        <span key={wi}>
          {uncertainWord(w) ? unsureButton(w, wi, play, wi === on)
            : <span className={wi === on ? "el-word el-word--on" : "el-word"} data-on={wi === on || undefined}>{w.text}</span>}
          {wi < words.length - 1 ? " " : ""}
        </span>
      );
    });
  };
  /** A Show as view's "[?word]" marks drawn like the words as heard: underlined, without the brackets. */
  const viewMarks = (text: string, check: readonly ViewCheck[]): ReactNode | undefined => {
    const parts = text.split(/(\[\?[^\]]+\])/);
    if (parts.length === 1) return check.length ? doubted(text, 0, check) : undefined;
    let from = 0;
    return parts.map((part, k) => {
      const at = from;
      from += part.length;
      const marked = /^\[\?([^\]]+)\]$/.exec(part);
      return marked ? <span key={k} className="el-word el-word--unsure" title={unsureWord()}>{doubted(marked[1], at + 2, check)}</span>
        : <Fragment key={k}>{doubted(part, at, check)}</Fragment>;
    });
  };
  /** The words a line has in the transcript itself (never a Show as view's): what an edit starts from. */
  const rawText = (i: number) => (transcript.state === "ready" ? transcript.value?.segments[i]?.text ?? segments[i].text : segments[i].text);
  /** The words typed in a line that the server doesn't have: `now` its own, `older` those with a newer text over them (or more of them). */
  const typedIn = (i: number): { now?: UnsavedLine; older: readonly UnsavedLine[] } => {
    const all = (canEdit && unsaved[i]) || [];
    const now = all.find((l) => !hasNewerText(l, rawText(i)));
    return { now, older: all.filter((l) => l !== now) };
  };
  const lineText = (i: number, on = -1): ReactNode | undefined => {
    const typed = typedIn(i).now;
    // A line that couldn't be saved is open whatever the page shows (Done editing pressed, or come back to it later).
    if ((typed && (typed.why !== null || !typed.saving)) || (editing && editLine === i)) return (
      <LineEditor text={rawText(i)} unsaved={typed} onTyping={(on) => setTyping((l) => (on ? i : l === i ? null : l))} onSave={(text, base, was) => void saveLine(i, { text, base }, was)}
        onCancel={(was) => { closeLine(i); if (tDetail) giveUpLine(tDetail.id, i, was); }} />
    );
    // On its way to the server: what was typed, never the old words again.
    const words = typed?.text ?? rawText(i);
    if (editing) return <button type="button" className="el-line-edit" aria-label={t("Edit line :n: :text", { n: i + 1, text: words })} onClick={(e) => { e.stopPropagation(); setEditLine(i); }}>{words}</button>;
    if (typed) return words;
    const found = matches.flatMap((m, index) => (m.seg === i ? [{ from: m.start, to: m.start + m.length, mark: index }] : []));
    const fixes = fixPlaces(rawText(i), fixesShown.filter((f) => f.index === i));
    if (found.length || fixes.length) {
      const view = viewText(i);
      return markedLine({
        line: view !== null ? viewLine(view, checks(i)) : heardLine(rawText(i), tDetail && wordsOf(tDetail.segments[i])),
        found, current: findCurrent, play, fixes, openFix, onFix: (fix) => setOpenFix(openFix === fix.id ? null : fix.id),
      });
    }
    return viewText(i) !== null ? viewMarks(segments[i].text, checks(i)) : heardText(i, on);
  };
  // The line being played is marked once playing has started, not on a page just opened.
  const active = transcript.state === "ready" && transcript.value && (playing || position > 0) ? activeIndex(transcript.value.segments, position * 1000) : -1;
  const activeWordAt = active >= 0 && tDetail ? activeWord(tDetail.segments[active]?.words, position * 1000) : -1;
  // The screens at their moments: after the line that started at or before each one (the phone's rule).
  const rawSegments = transcript.state === "ready" && transcript.value ? transcript.value.segments : null;
  // The player's length: the server's, else the audio file's own (on loadedmetadata), else the last line's end.
  const durationS = Math.max(1, Math.round(playerLength(item.duration_ms, rawSegments, mediaSeconds, position * 1000) / 1000));
  const screensAfter = useMemo(() => screensByLine(rawSegments ?? [], screens ?? []), [rawSegments, screens]);
  // The waveform is drawn from the transcript (who speaks when), as classic's: decoding a long recording here would be slow.
  // Drawn from what was said, so there is none before its words are there: a flat line would only look like one.
  const waveBars = useMemo(() => (rawSegments?.length ? waveformBars(rawSegments, durationS * 1000, WAVE_BARS) : []), [rawSegments, durationS]);
  const lines = useMemo(() => (rawSegments ?? []).map((s) => ({ ...s, speaker: speakerName(names, s.speaker) })), [rawSegments, names]);
  const openScreen = (screen: ScreenMoment) => setScreenOpen(Math.max(0, (screens ?? []).findIndex((s) => s.id === screen.id)));
  const deleteScreen = async (screen: ScreenMoment) => {
    if (!(await confirmAction({ title: t("Delete screen :index?", { index: screen.index }), body: t("The recording and its transcript stay."), confirm: t("Delete"), tone: "danger" }))) return;
    try {
      await api.deleteScreen(item.id, screen.id);
      setScreenOpen(null);
      reloadScreens();
      onMessage(t("Screen :index deleted", { index: screen.index }));
    } catch (e) {
      sayProblem(onMessage, errorMessage(e));
    }
  };
  // The server's label is English: in another language a known app's label is the app's own (sourceAppLabel: a name as
  // it is, "Voice note" in the window's words); in English the server's, as always.
  // Source other is a Recording (REC-02), whatever the server calls it.
  // A film brought in from a file is a Video: the server has every import as a voice note.
  const source = item.source_app === "voice_note" && isFilmOf(item) ? t("Video")
    : item.source_app === "other" ? recordingSourceLabel(item.source_app)
    : item.source_app && lang !== "en" && item.source_app in SOURCE_APP_LABELS ? sourceAppLabel(item.source_app)
      : item.source_app_label ?? (item.source_app ? sourceAppLabel(item.source_app) : null);
  // A voice note the server titled "Voice note" (its automatic title) reads in the window's words, as its Library row.
  const title = item.source_app === "voice_note" && item.title?.trim() === "Voice note" ? t("Voice note") : item.title?.trim() || t("Recording");
  // When, how long, then the project (its own button after this line).
  const metaParts = [source, formatWhen(item.started_at), formatDuration(item.duration_ms)].filter((p): p is string => !!p);
  const meta = metaParts.join(" · ");
  // A transcription waiting for its engine says when it tries again; a failed one says why.
  const engineRetry = tDetail && isTranscribing(tDetail.status) ? retryLine(tDetail) : null;
  const failureCode = tDetail?.status === "failed" ? tDetail.error_code ?? null : item.transcript?.final_error_code ?? null;
  const liveParts = partsText(item.transcript?.final_progress);
  const liveLine = tDetail?.kind === "live"
    // Kept as audio only: no final transcript is pending, nobody asked for one.
    ? state === "audio_only" ? t("Live captions") : (liveParts ? t("Live captions (final transcript pending · :parts)", { parts: liveParts }) : t("Live captions (final transcript pending)")) : null;
  const closeRename = () => {
    setRenaming(false);
    titleButton.current?.focus();
  };
  /** Try again after a failed transcription: the same language as before (classic's); the page shows how it goes. */
  const tryAgain = async () => {
    const language = (item.language ?? null) as TranscriptionLanguage | null;
    setBusy(true);
    try {
      await api.retranscribe(item.id, language);
      void api.refreshLibrary().catch(() => undefined);
    } catch (e) {
      // Its audio is in the Trash (2.0.0-al): the page offers Restore audio instead of the player.
      if (errorMessage(e) === AUDIO_IN_TRASH_TEXT) setAudioTrash("trash");
      sayProblem(onMessage, errorMessage(e) === AUDIO_IN_TRASH_TEXT ? t("Audio is in the Trash. The transcript stays.") : errorMessage(e));
    } finally {
      setBusy(false);
    }
  };
  /**
   * Improve (RTX-01): starts one, or gets the one already running; a start that fails reads as failed in the line (never
   * silent, never a floating message). [language] "auto" or a code; Try again repeats the failed one's choices.
   */
  const startImprove = async (language: string, speakers: ImproveSpeakers) => {
    improveChanges.current += 1;
    setImproveWatched(true);
    setImproveActed(true);
    setStoppedId(null);
    setCancelProblem(null);
    const failed: TrackedJob = { id: "", session_id: item.id, status: "failed", progress: 0, language: language === "auto" ? null : language, speakers, finished_at: null };
    // Waiting at 0 % until the server answers, but never over a job that already runs.
    setImprove((was) => (improveActive(was) ? was : { ...failed, status: "waiting" }));
    try {
      const r = await api.improve(item.id, language, speakers);
      const job = jobOf(r?.job);
      setImprove((was) => (job ? takeJob(was, job, true) : failed));
    } catch (e) {
      // A refusal reads as failed with why, in the app's words, never silent; a missing or refused key keeps its code,
      // so the line offers Add my Groq key.
      const code = improveRefusal(e);
      setImprove(code === "needs_transcription_key" ? { ...failed, error_code: code } : { ...failed, refusal: code });
    }
  };
  const improveAgain = () => startImprove(improve?.language ?? "auto", improve?.speakers ?? null);
  const cancelImprove = async () => {
    try {
      const r = await api.cancelImprove(item.id);
      improveChanges.current += 1;
      setImproveActed(true);
      setCancelProblem(null);
      const job = jobOf(r?.job);
      if (job) setImprove(job);
      // A run that finished before the stop is not stopped: it says it is ready instead.
      const now = job ?? improve;
      setStoppedId(now?.status === "cancelled" ? now.id : null);
    } catch (e) {
      // Under the line, not in a floating message; and how it is now at once (it may have ended meanwhile).
      setCancelProblem(improveRefusal(e));
      const asked = improveChanges.current;
      takeImprove(await api.improveJob(item.id).catch(() => null), asked);
    }
  };
  const improving = improveActive(improve);
  useEffect(() => {
    if (improving) setImproveWatched(true);
    // Why a Cancel did not stop it matters only while it still runs.
    else setCancelProblem(null);
  }, [improving]);
  const improveStopped = stoppedId !== null && improve?.id === stoppedId && improve.status === "cancelled";
  // How far it is, every 3 s while it waits or runs (usePoll waits while the window is hidden). Late answers never win,
  // and nothing is drawn again when nothing changed.
  // Not while the page's own start waits for its answer (no id yet): the server would still name the job before it.
  usePoll(improving && !!improve?.id, async () => {
    const asked = improveChanges.current;
    takeImprove(await api.improveJob(item.id), asked);
  }, IMPROVE_POLL_MS);
  // Done while the page watched: the Library syncs, so the better transcript is the one read.
  useEffect(() => {
    if (improve?.status === "done" && improveWatched) void api.refreshLibrary().catch(() => undefined);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [improve?.status]);
  const answerLearn = async (yes: boolean) => {
    const offer = learn[0];
    if (!offer) return;
    setLearn((list) => list.slice(1));
    if (!yes) return;
    try {
      const { remembered } = await api.addReplacement(offer.from, offer.to, offer.client_id);
      const said = { project: offer.client_name, to: offer.to };
      if (!peopleNames()) onMessage(t(":project's transcripts will write “:to” from now on", said));
      else if (remembered === "full") onMessage(t("“:to” is written from now on. The word list of :project is full, so a live call may still get it wrong.", said));
      else onMessage(t("“:term” is remembered for :project", { term: offer.to, project: offer.client_name }));
    } catch (e) {
      sayProblem(onMessage, errorMessage(e));
    }
  };
  const addToVocabulary = async (term: string) => {
    try {
      await api.addToVocabulary(term, item.client?.id ?? null);
      setVocabTerms((terms) => terms.filter((t) => t !== term));
      if (!peopleNames()) onMessage(t("Added “:term” to the vocabulary", { term }));
      else onMessage(item.client ? t("“:term” is remembered for :project", { term, project: item.client.name }) : t("“:term” is remembered", { term }));
    } catch (e) {
      sayProblem(onMessage, errorMessage(e));
    }
  };
  /** A label's × on the page: the recording keeps its other labels ("Label removed"). */
  const removeLabel = async (label: string) => {
    try {
      const left = (item.labels ?? []).filter((l) => l !== label);
      const saved = await api.organiseSession(item.id, { labels: left });
      onItemChanged?.({ id: item.id, labels: saved?.data?.labels ?? left });
      onMessage(t("Label removed: :label", { label }));
    } catch (e) {
      sayProblem(onMessage, errorMessage(e));
    }
  };
  /** The language the transcript is in, when it is known: that of the words a fix quotes, whatever the window's is. */
  const heardLang = normalizeLanguage(tDetail?.language) ?? undefined;
  /** The fix box's buttons: Review and each decision put the keyboard there, or back on Review. */
  const fixBox = (fix: TranscriptSuggestion) => (
    <div className="el-suggest-pop" role="group" lang={lang} aria-label={t("Suggested fix")} data-fix={fix.id}>
      <span dir={rtl ? "rtl" : "auto"}>{withParts(t("Change :from to :to?"), { from: <b lang={heardLang}>{fix.from}</b>, to: <b lang={heardLang}>{fix.to}</b> })}{fix.reason ? <span className="el-secondary"> ({fix.reason})</span> : null}</span>
      {/* The three stay together when the box has no room for one line: the × never stands alone in the next. */}
      <span className="el-suggest-pop__buttons">
        <Button size="sm" variant="primary" loading={fixBusy} loadingLabel={t("Changing…")} onClick={() => void decideFix(fix, true)}>{t("Accept")}</Button>
        <Button size="sm" disabled={fixBusy} onClick={() => void decideFix(fix, false)}>{t("Dismiss")}</Button>
        <Button size="sm" variant="quiet" icon={Icons.CloseIcon} aria-label={t("Close")} onClick={() => closeFix()} />
      </span>
    </div>
  );

  /** Behind a line with something unclear: a whole line says so in small words, and it can be heard once more, slower. */
  const unclearNote = (i: number) => {
    const raw = tDetail?.segments[i];
    const view = viewText(i);
    const line = view === null && !!raw?.uncertain;
    if (!raw || !(line || (view === null ? hasUncertainWords(raw) && wordsMatch(raw.words ?? [], raw.text) : UNSURE_MARK.test(view)))) return null;
    return (
      <>
        {/* The line's tooltip says it to a screen reader. In the window's own language, whatever the line is in. */}
        {line && <span className="el-segment__note el-segment__unclear" lang={lang} aria-hidden="true">{t("Not heard clearly")}</span>}
        {canPlay && <button type="button" className="el-segment__again" lang={lang} onClick={(e) => { e.stopPropagation(); listenAgainRef.current(i); }}>{t("Listen again")}</button>}
      </>
    );
  };

  // Each line's words, note, screens, fix box and tooltip, worked out once and not on every tick of the player: only the
  // line being played is drawn again as it plays (its word heard now).
  const parts = useMemo(() => segments.map((_, i) => ({
    text: lineText(i),
    note: withUnclear(unclearNote(i), viewText(i) !== null && (views?.kept?.[showAs as TranscriptView]?.includes(i) || checks(i).length) ? (
      <>
        {views?.kept?.[showAs as TranscriptView]?.includes(i) && <span className="el-segment__note">· {t("original words")}</span>}
        <CheckMark checks={checks(i)} lang={normalizeLanguage(tDetail?.language) ?? undefined} />
      </>
    ) : viewText(i) === null && tDetail?.segments[i]?.check ? <span className="el-segment__check" dir="auto"><b>{secondHeard()}</b> {tDetail.segments[i].check!.text}</span> : null),
    title: viewText(i) === null && tDetail?.segments[i]?.uncertain ? unsureLine() : undefined,
    after: (() => {
      const at = screensAfter.get(i);
      const fix = pendingFix?.index === i ? fixBox(pendingFix) : null;
      const older = typedIn(i).older;
      return at || fix || older.length ? (
        <>
          {older.map((line, k) => (
            <WaitingWords key={k} line={line} heard={normalizeLanguage(tDetail?.language) ?? undefined} onSend={() => void saveLine(i, line, line, true)}
              onDrop={() => { if (tDetail) giveUpLine(tDetail.id, i, line); }} />
          ))}
          {fix}{at && <LineScreens screens={at} onOpen={openScreen} />}
        </>
      ) : null;
    })(),
  })),
  // eslint-disable-next-line react-hooks/exhaustive-deps
  [segments, editing, editLine, unsaved, matches, findCurrent, tDetail, fixesShown, openFix, fixBusy, screensAfter, canPlay, showAs, views, lang]);
  const renderText = (i: number) => (i === active && activeWordAt >= 0 ? lineText(i, activeWordAt) : parts[i]?.text);
  const audioError = () => {
    if (refreshedLink.current) return setPlaybackError(playbackExpired());
    refreshedLink.current = true;
    const failed = detail.state === "ready" ? detail.value.url : null;
    api.session(item.id).then((d) => retryPlayback(d, failed,
      (next) => setDetail((s) => (s.state === "ready" ? { state: "ready", value: { ...s.value, url: next, preparing: false } } : s)),
      () => setPlaybackError(playbackExpired()))).catch(() => setPlaybackError(playbackExpired()));
  };
  const engine = transcribedIn(item.transcript);
  // A quick transcript (a backup engine wrote it) offers Improve; the line also says how far one is, and how it ended.
  const quick = tDetail?.kind === "final" && tDetail.status === "completed" && version === "final" && usedBackupEngine(tDetail) && !isTranscribing(item.transcript?.final_status);
  // "Better transcript ready" only over the transcript it made (the one on screen).
  const line = improveOwn ? improveLine(improve, quick, improveWatched, version === "final" ? tDetail?.id ?? item.transcript?.final_transcript_id : null) : null;
  const improveBanner = line && <ImproveBanner line={line} onImprove={() => setLanguageOpen(true)} onCancel={cancelImprove} onTryAgain={improveAgain} cancelProblem={cancelProblem} />;
  // Classic offers Re-transcribe only on a recording that has a final transcript and some audio (LibraryView 1452).
  const canChangeLanguage = item.transcript?.final_error_code !== "no_audio" && !!item.transcript?.final_status;
  // The way out is a button beside it, not a place to look for.
  const warning = scriptWarning(item.transcript?.script_warning, null);
  const bookmarks = detail.state === "ready" ? detail.value.bookmarks : [];

  // Copy: the lines in the view on screen, with unsure words marked as the console says; Copy for AI starts with a short
  // header (title, date, people, language) and the note on the marks, and puts each screen after the line of its moment.
  const copy = async (withTimestamps: boolean, forAi = false) => {
    if (!lines.length) return;
    try {
      const after = (i: number) => (screensAfter.get(i) ?? []).map(screenMarker);
      const body = copiedTranscript(lines, viewText, withTimestamps, unsure, forAi, after, (i) => checkText(checks(i), forAi));
      const people = [...new Set(lines.map((l) => l.speaker))];
      // The header's language is the view's when the lines are in one ("Roman Urdu"), as the server writes it.
      await navigator.clipboard.writeText(forAi ? `${aiHeader(item, people, exportView)}\n\n${body}` : body);
      onMessage(forAi ? t("Copied for AI, with the note on unsure words") : withTimestamps ? t("Copied with timestamps") : t("Copied"));
    } catch {
      sayProblem(onMessage, t("Could not access the clipboard"));
    }
  };
  // ⌘P on a Mac, Ctrl+P elsewhere: print the transcript (its print page, where Save as PDF is too), not the window
  // (FIX-10). Heard on the document, before the window's guard; never while typing (a field keeps its keys; Ctrl+P
  // moves up a line on a Mac) or behind a dialog.
  const printNow = useRef<() => void>(() => undefined);
  printNow.current = () => void exportAs("html");
  useEffect(() => {
    const mac = /mac/i.test(navigator.platform || navigator.userAgent);
    const onKey = (e: KeyboardEvent) => {
      const mod = mac ? e.metaKey && !e.ctrlKey : e.ctrlKey && !e.metaKey;
      // The P key whatever the layout types with it (Urdu, Arabic: e.code), as LibraryNav does.
      const p = e.key.toLowerCase() === "p" || (e.key.length === 1 && !/^[a-z0-9]$/i.test(e.key) && e.code === "KeyP");
      if (e.defaultPrevented || !mod || e.altKey || e.shiftKey || !p || outsidePane(e)) return;
      const target = e.target instanceof HTMLElement ? e.target : null;
      if (target && (target.isContentEditable || target.closest("input, textarea, select"))) return;
      if (document.querySelector('[role="alertdialog"], [aria-modal="true"]')) return;
      e.preventDefault();
      // Held down, it repeats: printed once.
      if (e.repeat) return;
      printNow.current();
    };
    document.addEventListener("keydown", onKey);
    return () => document.removeEventListener("keydown", onKey);
  }, []);
  const exportAs = async (format: ExportFormat) => {
    if (!tDetail) return;
    try {
      const path = await api.exportTranscript(tDetail.id, format, true, true, exportView);
      if (format === "html") onMessage(t("Opened the print page in your browser: choose Save as PDF there"));
      else if (path) onMessage(t("Saved to :path", { path }));
    } catch (e) {
      sayProblem(onMessage, errorMessage(e));
    }
  };
  const packAs = async (format: MeetingPackFormat, withAudio: boolean) => {
    try {
      const path = await api.meetingPack(item.id, format, exportView, withAudio);
      if (format === "pdf") onMessage(t("Opened the meeting pack in your browser: choose Save as PDF there"));
      else if (path) onMessage(t("Saved to :path", { path }));
    } catch (e) {
      sayProblem(onMessage, errorMessage(e));
    }
  };
  // Export ▸ For AI, with screens (AIX-01): the server's package of this transcript and the recording's screens.
  // Of the finished final transcript only (as the console and the phone), whichever version is on screen.
  const aiTranscript = aiTranscriptOf(item);
  const aiAs = async (format: AiExportFormat) => {
    // A version that came with a refusal is the recording's, also while the Library doesn't name it yet.
    const id = brought.current !== null && brought.current === tDetail?.id ? brought.current : aiTranscript;
    if (id) await exportForAi(id, format, onMessage);
  };
  const canExport = !!tDetail && tDetail.segments.length > 0;
  const [whatsApp, setWhatsApp] = useState(false);
  // The menus are made once per recording, view and transcript: never on the player's position.
  const exportsRef = useRef({ exportAs, packAs, aiAs });
  const copyRef = useRef(copy);
  copyRef.current = copy;
  exportsRef.current = { exportAs, packAs, aiAs };
  const exportItems: MenuItem[] = useMemo(() => recordingExportItems({
    exportAs: (f) => void exportsRef.current.exportAs(f),
    packAs: (item.screen_count ?? 0) > 0 ? (f, a) => void exportsRef.current.packAs(f, a) : undefined,
    aiAs: aiTranscript ? (f) => void exportsRef.current.aiAs(f) : undefined,
    view: exportView ? viewLabel(exportView) : null,
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }), [exportView, item.screen_count, lang, aiTranscript]);
  const exportWord = t("Export");
  const recordingMenu = useMemo(() => menu({
    // RTX-01: Re-transcribe… opens Improve's sheet; Versions once an earlier version is kept.
    // Not while an Improve runs (one at a time), nor on a recording that is not the person's own.
    organise: canChangeLanguage && improveOwn ? [...(improving ? [] : [{ label: t("Re-transcribe…"), icon: Icons.LanguagesIcon, onPick: () => setLanguageOpen(true) }]),
      ...(alternateId ? [{ label: t("Versions"), icon: Icons.VersionsIcon, onPick: () => setVersionsOpen(true) }] : [])] : [],
    export: canExport ? { label: exportWord, icon: Icons.DownloadIcon, group: exportWord, items: exportItems } : undefined,
    export_more: [{ label: t("Save audio"), icon: Icons.StorageIcon, onPick: () => void act(async () => { if (await api.saveAudio(item.id)) onMessage(t("Audio saved")); }) }],
    whatsapp: () => setWhatsApp(true),
    ai: () => void copyRef.current(false, true),
  }).filter((i) => canExport || i.label !== exportWord),
  // eslint-disable-next-line react-hooks/exhaustive-deps
  [menu, canChangeLanguage, alternateId, canExport, exportItems, item.id, lang, improving, improveOwn]);
  const sendToWhatsApp = () => setWhatsApp(true);

  const toggle = () => {
    const a = audio.current;
    if (!a) return;
    endSlow();
    if (a.paused) void a.play().catch(() => sayProblem(onMessage, t("The audio didn't play. Try again in a moment.")));
    else a.pause();
  };
  const seek = (s: number) => {
    endSlow();
    const to = Math.max(0, Math.min(durationS, s));
    setPosition(to);
    if (audio.current) audio.current.currentTime = to;
  };
  // One callback for every line's time (lines are drawn again only when their own parts change).
  const playFromRef = useRef<(i: number) => void>(() => undefined);
  const playLine = useCallback((i: number) => playFromRef.current(i), []);
  const playFrom = (i: number) => {
    seek(segments[i]?.start ?? 0);
    void audio.current?.play().catch(() => undefined);
  };
  playFromRef.current = playFrom;
  listenAgainRef.current = (i) => {
    const a = audio.current;
    const line = tDetail?.segments[i];
    if (!a || !line) return;
    seek(line.start_ms / 1000);
    // A line without a length still gets a moment to be heard.
    slowEnd.current = Math.max(line.end_ms, line.start_ms + 1000) / 1000;
    a.preservesPitch = true;
    a.playbackRate = SLOWER;
    void a.play().catch(endSlow);
  };

  // UX-22 (3b): the player's, a line's, a speaker's and selected words' right-click menus, from actions.json. On a Mac
  // selected words keep the system's own text menu (Look Up, Translate, Copy, Share…); elsewhere ours: Copy · Copy with
  // time · Play from here · Select all.
  const [pageMenu, setPageMenu] = useState<{ label: string; at: { x: number; y: number }; items: MenuItem[] } | null>(null);
  const showPageMenu = (label: string, at: { x: number; y: number }, items: MenuItem[]) => {
    if (!items.length) return;
    if (currentPlatform() !== "macos") return setPageMenu({ label, at, items });
    void popupNative(items, at).then((shown) => { if (!shown) setPageMenu({ label, at, items }); });
  };
  const copyWords = (text: string, said = t("Copied")) => void navigator.clipboard?.writeText(text).then(() => onMessage(said)).catch(() => sayProblem(onMessage, t("Couldn't copy.")));
  useActions("transcript", {
    // From a line's or selected words' start (state.at), or the waveform's moment (value).
    "player.playFromHere": (c) => {
      seek(Number(c.state?.at ?? c.value) || 0);
      void audio.current?.play().catch(() => undefined);
    },
    "speaker.rename": () => setTool("speakers"),
    "speaker.mergeWith": (c) => {
      const [from, to] = (c.value ?? "").split("\u0000");
      // Not before the names are read: the other speaker's name would be its label.
      if (!from || !to || detail.state !== "ready") return;
      const id = tDetail?.id;
      if (!id) return;
      void api.renameSpeakers(item.id, id, { [from]: speakerName(names, to) }, false).then((r) => {
        takeNames(r.speaker_names, id);
        onMessage(t("Merged into :name", { name: speakerName(names, to) }));
      }).catch((e) => {
        const now = newerTranscript(e);
        if (now) showNewer(id, now);
        sayProblem(onMessage, errorMessage(e));
      });
    },
    "edit.copy": (c) => { if (c.value) copyWords(c.value); },
    "text.copyWithTime": (c) => {
      const at = Number(c.state?.at) || 0;
      if (c.value) copyWords(`[${timestamp(at * 1000)}] ${c.value}`, t("Copied with its time"));
    },
    "edit.selectAll": () => {
      const list = page.current?.querySelector<HTMLElement>("ol.el-transcript");
      const selection = window.getSelection?.();
      if (list && selection) selection.selectAllChildren(list);
    },
  });
  /** A right-click in the transcript: selected words, a speaker's name, or a line. */
  const transcriptMenu = (e: TranscriptMenuEvent) => {
    const line = segments[e.index];
    if (!line) return;
    const platform = currentPlatform();
    const ctx: ActionContext = { platform, kind: "transcript", state: { hasAudio: canPlay, hasTranscript: true, at: String(line.start) } };
    if (e.selected) {
      if (platform === "macos") return;
      e.preventDefault();
      showPageMenu(t("Selected words"), e.at, contextItems(["edit.copy", "text.copyWithTime", "text.ask", "-", "player.playFromHere", "-", "edit.selectAll"],
        { ...ctx, value: e.selected }));
      return;
    }
    e.preventDefault();
    // In a version that the recording doesn't show a voice gets no name: it would be one of the version of now.
    if (e.onSpeaker && (tDetail?.kind === "final" || tDetail?.kind === "live")) {
      const label = rawSegments?.[e.index]?.speaker;
      const others = speakerLabels(rawSegments ?? []).filter((l) => l !== label);
      showPageMenu(line.speaker, e.at, contextItems(["speaker.rename", "speaker.mergeWith"], ctx, {
        "speaker.mergeWith": label && detail.state === "ready" ? choiceItems("speaker.mergeWith", others.map((o) => ({ value: `${label}\u0000${o}`, label: speakerName(names, o) })), ctx) : [],
      }));
      return;
    }
    showPageMenu(t("Line at :time", { time: timestamp(line.start * 1000) }), e.at, contextItems(["player.playFromHere"], { ...ctx, value: String(line.start) }));
  };
  // The selected-words bar (3b), on every platform: [Play from here] [Ask about this] [Copy with time] [Share] above the
  // words selected in the transcript (what can't run here is left out).
  const [picked, setPicked] = useState<{ text: string; at: number; x: number; y: number } | null>(null);
  useEffect(() => {
    const changed = () => {
      const selection = typeof window.getSelection === "function" ? window.getSelection() : null;
      // By its class: its name is in the window's language.
      const list = page.current?.querySelector("ol.el-transcript");
      const node = selection?.anchorNode ?? null;
      const text = selection && !selection.isCollapsed ? selection.toString().trim() : "";
      if (!selection || !text || !list || !node || !list.contains(node)) return setPicked(null);
      const li = (node instanceof Element ? node : node.parentElement)?.closest("li.el-segment");
      const index = li ? [...list.querySelectorAll(":scope > li.el-segment")].indexOf(li) : -1;
      const range = selection.rangeCount ? selection.getRangeAt(0) : null;
      const box = range && typeof range.getBoundingClientRect === "function" ? range.getBoundingClientRect() : null;
      setPicked({ text, at: segments[index]?.start ?? 0, x: box ? box.left + box.width / 2 : 0, y: box?.top ?? 0 });
    };
    // One update a frame, on a change of the selection and on any scroll (the bar follows the words it is over).
    let frame = 0;
    const soon = () => {
      if (!frame) frame = requestAnimationFrame(() => { frame = 0; changed(); });
    };
    document.addEventListener("selectionchange", soon);
    window.addEventListener("scroll", soon, true);
    return () => {
      document.removeEventListener("selectionchange", soon);
      window.removeEventListener("scroll", soon, true);
      cancelAnimationFrame(frame);
    };
  }, [segments]);
  const pickedItems = picked ? contextItems(["player.playFromHere", "text.ask", "text.copyWithTime", "text.share"],
    { platform: currentPlatform(), kind: "transcript", value: picked.text, state: { hasAudio: canPlay, hasTranscript: true, at: String(picked.at) } }) : [];
  /** The waveform's right-click: Play from here, at the moment under the pointer. */
  const waveMenu = (ms: number, at: { x: number; y: number }) =>
    showPageMenu(t("Waveform"), at, contextItems(["player.playFromHere"], { platform: currentPlatform(), kind: "transcript", value: String(ms / 1000), state: { hasAudio: canPlay } }));
  // Space plays or pauses, the arrows jump 5 s and Shift with an arrow 10 s, as classic; never while typing.
  const keys = useRef<(e: KeyboardEvent) => void>(() => undefined);
  keys.current = (e: KeyboardEvent) => {
    if (outsidePane(e)) return;
    // Behind a window or a menu nothing plays and nothing opens, wherever the keyboard stands.
    if (overPage(".el-drawer")) return;
    // Esc outside the Find field (one of its buttons, or nothing has the keyboard) closes Find, not the recording.
    if (e.key === "Escape" && findOpen && !e.defaultPrevented && !(e.target as HTMLElement | null)?.closest?.("input, textarea, select")) {
      e.preventDefault();
      closeFind();
      return;
    }
    // Nothing to find (no transcript): Cmd/Ctrl+F is left to app search.
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === "f" && !e.altKey && !inField(e.target)) {
      if (!segments.length) return;
      e.preventDefault();
      setFindOpen(true);
      return;
    }
    if (e.defaultPrevented || e.metaKey || e.ctrlKey || e.altKey || inField(e.target)) return;
    const target = e.target as HTMLElement | null;
    const key = playerKey(e.key, target?.tagName ?? "", !!target?.isContentEditable, e.shiftKey);
    if (!key || !audio.current) return;
    e.preventDefault();
    inPaneRef.current?.onUse?.();
    if (key === "toggle") toggle();
    else seek(position + KEY_SECONDS[key]);
  };
  useEffect(() => {
    const on = (e: KeyboardEvent) => keys.current(e);
    document.addEventListener("keydown", on);
    return () => document.removeEventListener("keydown", on);
  }, []);
  // UX-17: the player for the list beside the pane (Space and ←/→ on its current row), and its moment.
  const paneKey = useRef<PaneHandle>({ key: () => false, at: () => 0 });
  paneKey.current = {
    key: (key) => {
      if (!audio.current) return false;
      if (key === "toggle") toggle();
      else seek(position + KEY_SECONDS[key]);
      return true;
    },
    at: () => Math.round(position * 1000),
  };
  const handle = inPane?.handle;
  useEffect(() => {
    if (!handle) return;
    const mine: PaneHandle = { key: (key) => paneKey.current.key(key), at: () => paneKey.current.at() };
    handle.current = mine;
    return () => {
      if (handle.current === mine) handle.current = null;
    };
  }, [handle]);
  // Opened at a moment: once the page has its audio and transcript, the player goes there (once per request) and the
  // line of that moment is shown and marked.
  const startedAt = useRef<number | null>(null);
  useEffect(() => {
    if (!startAt || startedAt.current === startAt.seq || detail.state === "loading" || transcript.state === "loading") return;
    startedAt.current = startAt.seq;
    seek(startAt.ms / 1000);
    window.requestAnimationFrame?.(() => page.current?.querySelector(".el-segment--active")?.scrollIntoView?.({ block: "center" }));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [startAt?.seq, detail.state, transcript.state]);
  // An audio that comes once the page has a place in it (Try again, a fresh link, a copy made first) starts there.
  const audioUrl = detail.state === "ready" ? detail.value.url : null;
  useEffect(() => {
    if (audioUrl && audio.current && position > 0) audio.current.currentTime = position;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [audioUrl]);
  // Try again on the audio's line, pressed with the keyboard: its place is then Play, or the button again.
  const askedAgain = useRef(false);
  useEffect(() => {
    if (detail.state === "loading" || !askedAgain.current) return;
    askedAgain.current = false;
    if (document.activeElement === document.body) page.current?.querySelector<HTMLElement>(".el-page__player :is(.el-player__play, .el-banner button)")?.focus();
  }, [detail.state]);
  // Follow: the line being played stays in view.
  useEffect(() => {
    if (!follow || active < 0 || !playing) return;
    page.current?.querySelector(".el-segment--active")?.scrollIntoView?.({ block: "nearest", behavior: "smooth" });
  }, [active, follow, playing]);
  const timeUpdate = (a: HTMLAudioElement) => {
    if (slowEnd.current !== null && a.currentTime >= slowEnd.current) {
      endSlow();
      a.pause();
    }
    if (skipSilence && !a.paused && rawSegments) {
      const to = skipTarget(rawSegments, a.currentTime * 1000);
      if (to !== null) {
        a.currentTime = to / 1000;
        return;
      }
    }
    setPosition(a.currentTime);
  };
  const act = async (fn: () => Promise<unknown>, done?: string) => {
    setBusy(true);
    try {
      await fn();
      if (done) onMessage(done);
    } catch (e) {
      sayProblem(onMessage, errorMessage(e));
    } finally {
      setBusy(false);
    }
  };

  /** Where it was recorded, in words (an id the app doesn't know yet as it is). */
  const deviceWords = (device: string) => (device === "phone" ? t("Phone") : device === "desktop" ? t("Computer") : device === "web" ? t("Web") : device);

  // Only when nothing came at all; with the words here, or on their way, the player's place says what is missing.
  if (detail.state === "error" && transcript.state === "error") {
    return (
      <div className="el-page">
        {!inPane && !alone && <Button variant="quiet" size="sm" icon={Icons.ChevronStartIcon} directional className="el-page__back" onClick={onBack}>{t("Library")}</Button>}
        <EmptyState tone="error" icon={Icons.ErrorIcon} title={t("This recording didn't open")} body={detail.message}
          action={<Button variant="primary" onClick={() => setAttempt((n) => n + 1)}>{t("Try again")}</Button>} />
      </div>
    );
  }

  return (
    <div className={inPane ? "el-page el-page--pane" : "el-page"} ref={page}>
      {inPane ? (
        <Button variant="quiet" size="sm" icon={Icons.OpenFullIcon} className="el-page__back el-pane__open" onClick={() => inPane.onOpenFull(Math.round(position * 1000))}
          aria-keyshortcuts="Enter" title={t("Open full page (Enter or double-click the row)")}>{t("Open full page")}</Button>
      ) : alone ? null : (
        <Button variant="quiet" size="sm" icon={Icons.ChevronStartIcon} directional className="el-page__back" onClick={onBack} aria-keyshortcuts="Escape">{t("Library")}</Button>
      )}
      <header className="el-page__head el-page__head--top el-recording__head">
        <div className="el-page__titles">
          <span className="el-visually-hidden" id="el-recording-rename-hint">{t("Press the title to rename the recording")}</span>
          <h1 className="el-title-l" dir="auto">
            <button type="button" ref={titleButton} className="el-recording__title" title={t("Rename")} aria-describedby="el-recording-rename-hint" aria-haspopup="dialog"
              onClick={(e) => {
                // A Mac doesn't focus a button on a click: the dialog gives the keyboard back to what had it when it opened.
                e.currentTarget.focus();
                setRenaming(true);
              }}>
              {title}
            </button>
          </h1>
          {/* One line of facts, then the chips. What is as it should be (transcribed) needs none; the language and why it
              stands in its project are in Details, so the first window shows words of the transcript. */}
          <div className="el-page__meta el-secondary">
            <SourceAvatar item={item} size="sm" />
            {/* Pieces joined by dots: in Urdu the list reads right to left from its first piece, each piece in its own
                isolate (a Latin app name and a number would otherwise run together left to right); English as always. */}
            <span dir={rtl ? "rtl" : "auto"}>{rtl ? metaParts.flatMap((part, i) => [i ? " · " : null, <bdi key={i}>{part}</bdi>]) : meta}</span>
            {item.client && (onOpenProject
              ? <Button size="sm" variant="quiet" icon={Icons.FolderIcon} onClick={() => onOpenProject(item.client!.id)} aria-label={t("Open project :name", { name: item.client.name })}>{item.client.name}</Button>
              : <span dir="auto">{item.client.name}</span>)}
            {item.title_auto && item.title?.trim() && <Badge>{t("Automatic title")}</Badge>}
            {/* On its way the steps under this line say what goes on: no chip says it again. */}
            {state === "ready" || wayOf(item, rowState(item), null) ? null
              : state === "failed" ? <Badge tone="danger">{t("Transcription failed")}</Badge>
                : state === "no_audio" ? <Badge>{t("Nothing was heard")}</Badge>
                  : <Badge>{rowState(item)?.text ?? STATE_WORDS.audio_only}</Badge>}
            {(item.labels?.length ?? 0) > 0 && (
              <ul className="el-recording__labels" aria-label={t("Labels")}>
                {item.labels!.map((l) => {
                  const look = labelLook?.(l);
                  return <li key={l}><LabelChip name={l} colour={look ? look.colour : item.label_colors?.[l] ?? null} icon={look?.icon} onRemove={() => void removeLabel(l)} /></li>;
                })}
              </ul>
            )}
          </div>
          <RecordingStepsV2 item={item} improving={barView !== null && tDetail?.kind === "final"} making={convertingText(barView, null)} percent={barPercent} progress={item.transcript?.final_progress ?? tDetail?.progress} say={onMessage} />
          {/* What the plan leaves out here, each with the plan that has it (classic's locked chips; none when all are in). */}
          <p className="el-recording__locked el-caption" data-testid="locked-chips">
            {item.transcript?.final_status && <LockedChip feature="premium_engines" label={t("Premium engines")} />}
            {tDetail?.kind === "final" && <LockedChip feature="views" label={`${viewLabel("roman")} · ${viewLabel("english")} · ${viewLabel("urdu")}`} />}
            {tDetail?.kind === "final" && <LockedChip feature="double_check" label={t("Double-check")} />}
            {!screens?.length && <LockedChip feature="screen_moments" label={t("Screens")} />}
            <LockedChip feature="connector" label={t("Ask an AI assistant")} />
          </p>
          {engineRetry && <p className="el-caption el-secondary" role="status" dir={lineDir(engineRetry)}>{engineRetry}</p>}
          {warning && (
            <p className="el-suggestions el-caption el-row__error" role="status" dir={lineDir(warning)}>
              <span>{warning}</span>
              {canChangeLanguage && improveOwn && !improving && (
                <Button size="sm" onClick={(e) => {
                  // As the title above: a Mac gives a clicked button no focus, and the window gives it back here.
                  e.currentTarget.focus();
                  setLanguageOpen(true);
                }}>{t("Re-transcribe…")}</Button>
              )}
            </p>
          )}
        </div>
        <div className="el-page__actions">
          <Button variant="quiet" icon={Icons.LinkIcon} onClick={() => setSharing(true)} title={t("Share a view-only link or send to a teammate")}>{t("Share")}</Button>
          <Menu label={t("Recording actions")} items={recordingMenu} beside button={{ variant: "quiet", icon: Icons.MoreIcon, title: t("More") }} />
        </div>
      </header>
      {/* RTX-01: the Improve line as wide as the player, not in the title's column beside Share and ⋯. */}
      {improveBanner && <div className="el-recording__improve">{improveBanner}</div>}
      <ImproveAnnouncer line={line} stopped={improveStopped} acted={improveActed} cancelFailed={cancelProblem !== null} />
      {screens && screens.length > 0 && <ScreensStrip screens={screens} onOpen={setScreenOpen} />}
      {(soundThere || (detail.state === "ready" && detail.value.url)) && <Card className="el-page__player">
        {audioTrash ? (
          <AudioTrashLine id={item.id} state={audioTrash} say={(text, error) => (error ? sayProblem(onMessage, text) : onMessage(text))}
            onGone={() => setAudioTrash("gone")}
            onRestored={(restored) => {
              setAudioTrash(null);
              onItemChanged?.({ id: item.id, audio_deleted_at: restored?.audio_deleted_at ?? null });
              setAttempt((n) => n + 1);
              void api.refreshLibrary().catch(() => undefined);
            }} />
        ) : detail.state === "loading" ? (
          <Loading label={t("Loading the audio")}><Skeleton shape="block" /></Loading>
        ) : detail.state === "error" ? (
          <Banner tone="danger" icon={Icons.ErrorIcon} testId="audio-error" action={
            <Button size="sm" onClick={(e) => {
              askedAgain.current = document.activeElement === e.currentTarget;
              setDetailAttempt((n) => n + 1);
            }}>{t("Try again")}</Button>
          }>{t("The audio didn't load.")}</Banner>
        ) : (
          <>
            {detail.state === "ready" && detail.value.url && (
              <audio ref={audio} src={detail.value.url} preload="metadata" onPlay={() => setPlaying(true)} onPause={() => { endSlow(); setPlaying(false); }}
                onLoadedMetadata={(e) => setMediaSeconds(e.currentTarget.duration)}
                onEnded={() => setPlaying(false)} onTimeUpdate={(e) => timeUpdate(e.currentTarget)} onError={audioError} />
            )}
            {detail.state === "ready" && !detail.value.url && detail.value.preparing && <Loading label={t("Preparing audio…")}><Skeleton shape="line" /></Loading>}
            {playbackError && <Banner tone="warning" icon={Icons.WarningIcon}>{playbackError}</Banner>}
            {waveBars.length > 0 && <Waveform bars={waveBars} marks={bookmarks.map((b) => ({ id: b.id, atMs: b.at_ms, title: `${timestamp(b.at_ms)}${b.tag ? ` ${b.tag}` : ""}${b.note ? ` · ${b.note}` : ""}` }))}
              durationMs={durationS * 1000} nowMs={position * 1000} onSeek={(ms) => seek(ms / 1000)} onMenu={waveMenu} />}
            <Player playing={playing} position={Math.round(position)} duration={durationS} onToggle={toggle} onSeek={seek}
              onSkip={(s) => seek(position + s)}
              end={<Select label={t("Playback speed")} hideLabel value={speed} onChange={setSpeed} className="el-page__speed"
                options={SPEEDS.map((v) => ({ value: v, label: `${v}×`, dir: "ltr" as const }))} />} />
            <div className="el-recording__toggles">
              <Toggle label={t("Skip silence")} checked={skipSilence} onChange={setSkipSilence} />
              <Toggle label={t("Follow")} checked={follow} onChange={setFollow} />
              <span className="el-caption el-secondary el-recording__keys">{playerHint()}</span>
            </div>
            {bookmarks.length > 0 && (
              <ul className="el-bookmarks" aria-label={t("Bookmarks")}>
                {bookmarks.map((b) => (
                  <li key={b.id}>
                    <Button size="sm" variant="secondary" icon={Icons.BookmarkIcon} title={b.note ?? undefined} disabled={!(detail.state === "ready" && detail.value.url)}
                      onClick={() => { seek(b.at_ms / 1000); void audio.current?.play().catch(() => undefined); }}>
                      {`${timestamp(b.at_ms)}${b.tag ? ` ${b.tag}` : ""}`}
                    </Button>
                  </li>
                ))}
              </ul>
            )}
          </>
        )}
      </Card>}
      {canExport && (
        <div className="el-recording__actions" role="toolbar" aria-label={t("Share, copy and export")}>
          <Button icon={Icons.SendIcon} disabled={busy} onClick={sendToWhatsApp}>{t("Send to WhatsApp…")}</Button>
          {/* Copy: the main part copies the text without timestamps at once; the chevron has the other ways. */}
          <SplitButton label={t("Copy")} icon={Icons.CopyIcon} mainLabel={t("Copy text")} onClick={() => void copy(false)} menuLabel={t("More copy options")}
            items={copyMenuItems({ withTimestamps: () => void copy(true), forAi: () => void copy(false, true) })} />
          <Menu label={exportView ? t("Export as :view", { view: viewLabel(exportView) }) : exportWord} items={exportItems} beside
            button={{ icon: Icons.DownloadIcon, iconEnd: Icons.ChevronDownIcon, text: exportView ? t("Export as :view", { view: viewLabel(exportView) }) : exportWord, title: pdfHint() }} />
        </div>
      )}
      <Tabs label={t("Recording")} value={tab} onChange={setTab} tabs={[{ value: "transcript", label: t("Transcript") }, ...(item.client ? [{ value: "notes" as Tab, label: t("Call notes") }] : []), { value: "details", label: t("Details") }]}>
        {tab === "notes" ? (
          <CallNotesV2 sessionId={item.id} say={onMessage} onSeek={(ms) => { setTab("transcript"); seek(ms / 1000); void audio.current?.play().catch(() => undefined); }} />
        ) : tab === "transcript" ? (
          transcript.state === "loading" ? (
            <Loading label={t("Loading the transcript")}>
              {Array.from({ length: 4 }, (_, i) => <Skeleton key={i} width={i % 2 ? "medium" : "long"} />)}
            </Loading>
          ) : transcript.state === "error" ? (
            <EmptyState tone="error" icon={Icons.ErrorIcon} title={t("The transcript didn't load")} body={transcript.message}
              action={<Button onClick={() => setAttempt((n) => n + 1)}>{t("Try again")}</Button>} />
          ) : segments.length > 0 ? (
            <>
              {alternateId && (
                <div className="el-recording__viewbar">
                  <Segmented label={t("Version")} value={version} onChange={(v) => { setEditing(false); setVersion(v); }}
                    options={[{ value: "final" as const, label: t("Current") },
                      { value: "alternate" as const, label: item.transcript?.alternate_language ? t("Previous (:language)", { language: languageLabel(item.transcript.alternate_language) }) : t("Previous") }]} />
                </div>
              )}
              {liveLine && <p className="el-caption el-secondary" role="status" data-testid="live-line" dir={lineDir(liveLine)}>{liveLine}</p>}
              {(viewsInfo?.available.length ?? 0) > 0 && tDetail?.kind === "final" && (
                <div className="el-recording__viewbar">
                  {editing ? <span className="el-caption el-secondary">{t("While you edit, you see the words as they were heard.")}</span> : <Segmented label={t("Show as")} value={showAs} onChange={(v) => void chooseView(v)}
                    options={[...VIEW_ORDER.filter((v) => viewsInfo!.available.includes(v)).map((v) => ({ value: v as ShowAs, label: viewLabel(v), lang: viewLang(v) })),
                      { value: "original" as ShowAs, label: t("Original") }]} />}
                  {barView && <ConvertingLine view={barView} percent={barPercent} />}
                  {!barView && failedView && <ConvertingLine view={failedView} failed retrying={retrying} onRetry={() => void retryViews()} />}
                  {/* The converting line says it while the view is written or could not be (U19): no second caption then. */}
                  {showAs !== "original" && !barView && !failedView && (
                    <span className="el-caption el-secondary" role="status">
                      {views?.status === "ready" ? t(":view view. The transcript itself is unchanged.", { view: viewLabel(showAs) })
                        : views?.status === "failed" ? (views.error ? t("The view could not be made: :reason", { reason: t(views.error) }) : t("The view could not be made: try again later."))
                          : t("Writing the :view view… this takes a minute or two.", { view: viewLabel(showAs) })}
                    </span>
                  )}
                </div>
              )}
              {canEdit && (
                <div className="el-recording__viewbar" role="toolbar" aria-label={t("Transcript tools")}>
                  <Button size="sm" variant="quiet" icon={Icons.SearchIcon} aria-pressed={findOpen} aria-keyshortcuts="Meta+F Control+F" onClick={() => setFindOpen(!findOpen)}>{t("Find")}</Button>
                  <Button size="sm" variant={editing ? "primary" : "quiet"} icon={editing ? Icons.CheckIcon : Icons.RenameIcon} aria-pressed={editing} onClick={() => { if (!editing) void chooseView("original"); setEditing(!editing); setEditLine(null); }}>{editing ? t("Done editing") : t("Edit text")}</Button>
                  <Button size="sm" variant="quiet" onClick={() => setTool("replace")}>{t("Find and replace")}</Button>
                  <Button size="sm" variant="quiet" icon={Icons.UserIcon} onClick={() => setTool("speakers")}>{t("Speakers")}</Button>
                  <Button size="sm" variant="quiet" icon={Icons.ClockIcon} onClick={() => setTool("history")}>{t("History")}</Button>
                </div>
              )}
              {findOpen && <FindBar query={findQuery} onQuery={setFindQuery} count={matches.length} current={Math.max(0, findCurrent)}
                onStep={(d) => matches.length && setFindAt((findCurrent + d + matches.length) % matches.length)} onClose={closeFind} />}
              {learn[0] && <LearnOfferV2 key={`${learn[0].from}-${learn[0].to}`} offer={learn[0]} onAnswer={(yes) => void answerLearn(yes)} />}
              {!learn.length && <VocabularyOfferV2 terms={vocabTerms} projectName={item.client?.name ?? null} onAdd={(t) => void addToVocabulary(t)} onDismiss={() => setVocabTerms([])} />}
              {fixesShown.length > 0 && (
                <p className="el-suggestions el-caption" role="status" dir={rtl ? "rtl" : "auto"}>
                  <span>{tc(":count suggested fix: words that may have been misheard are underlined.|:count suggested fixes: words that may have been misheard are underlined.", fixesShown.length)}</span>
                  <Button ref={reviewButton} size="sm" variant="quiet" icon={Icons.SparkleIcon} onClick={() => openFixAndFocus(fixesShown[0].id)}>{t("Review")}</Button>
                </p>
              )}
              <Transcript label={t("Transcript")} grouped segments={segments} renderText={renderText} activeIndex={active >= 0 ? active : undefined} onPlayLine={canPlay ? playLine : undefined}
                onMenu={transcriptMenu}
                lang={showAs === "urdu" ? "ur" : showAs === "arabic" ? "ar" : showAs === "original" ? normalizeLanguage(tDetail?.language) ?? undefined : undefined}
                note={(i) => parts[i]?.note} lineTitle={(i) => parts[i]?.title} after={(i) => parts[i]?.after} />
              {/* The selected words' bar, right after the transcript (Tab reaches it from the words). */}
              {picked && pickedItems.length > 0 && (
                // A press here keeps the selection (the words stay chosen while the bar acts on them).
                <div role="toolbar" aria-label={t("Selected words")} className="el-selection-bar" style={{ left: picked.x, top: picked.y }} onMouseDown={(e) => e.preventDefault()}>
                  {pickedItems.map((i) => (
                    <Button key={i.action} size="sm" variant="quiet" icon={i.icon} data-action={i.action} onClick={() => i.onPick?.()}>{i.label}</Button>
                  ))}
                </div>
              )}
            </>
          ) : transcript.state === "ready" && transcript.value?.status === "completed" && transcript.value.segments.length === 0 ? (
            <EmptyState icon={Icons.TranscriptIcon} title={t("The transcript is empty")} body={t("No speech was detected in this recording.")} />
          ) : state === "processing" && item.transcript?.final_status ? (
            // The steps say how far it is; here stands only that the words come.
            <EmptyState icon={Icons.TranscriptIcon} body={t("The transcript appears here when it is ready. You can keep working meanwhile.")} />
          ) : rowState(item)?.key === "waiting_to_upload" ? (
            <UploadPlace item={item} say={onMessage} />
          ) : state === "no_audio" ? (
            <EmptyState icon={Icons.MicIcon} title={t("Nothing was heard")} body={t("The recording has no sound to transcribe. Check the microphone and system audio before the next call.")} />
          ) : (
            <EmptyState icon={Icons.TranscriptIcon} title={state === "failed" ? t("The transcription failed") : rowState(item)?.text ?? STATE_WORDS.audio_only}
              body={state === "failed" ? (failureCode === "needs_transcription_key" ? needsKeyText()
                : needsKeyAction(failureCode) ? failureLine(failureCode) : `${failureLine(failureCode)} ${t("Transcribe it again to read, search and share what was said.")}`)
                : item.duration_ms ? t("Transcribe this recording to read, search and share what was said. It is :length long.", { length: formatDuration(item.duration_ms) })
                  : t("Transcribe this recording to read, search and share what was said.")}
              action={state === "failed" && needsKeyAction(failureCode)
                ? <Button variant="primary" icon={Icons.SettingsIcon} onClick={() => openSettingsSection("transcription-key")}>{failureCode === "own_key_rejected" ? t("Check my Groq key") : t("Add my Groq key")}</Button>
                : state === "failed" && canTryAgain(failureCode)
                ? <Button variant="primary" loading={busy} loadingLabel={t("Starting…")} onClick={() => void tryAgain()}>{t("Try again")}</Button>
                : <Button variant="primary" loading={busy} loadingLabel={t("Starting…")} onClick={() => setTranscribeOpen(true)}>{t("Transcribe")}</Button>} />
          )
        ) : (
          // The values that are names (the app, the device, the project, the labels, the engine) take their own direction,
          // and a number its own (.el-num), each inline: in Urdu every value still starts at the right, beside its term.
          <dl className="el-details">
            <dt>{t("Recorded")}</dt><dd>{formatWhen(item.started_at) || t("Unknown")}</dd>
            <dt>{t("Length")}</dt><dd>{formatDuration(item.duration_ms) ? <span className="el-num">{formatDuration(item.duration_ms)}</span> : t("Unknown")}</dd>
            {source && <><dt>{t("Source")}</dt><dd><span dir="auto">{source}</span></dd></>}
            {item.file_name && <><dt>{t("File name")}</dt><dd><span dir="auto">{item.file_name}</span></dd></>}
            {item.source_device && <><dt>{t("Recorded on")}</dt><dd>{deviceWords(item.source_device)}</dd></>}
            {item.device?.name && <><dt>{t("Device")}</dt><dd><span dir="auto">{item.device.name}</span></dd></>}
            {item.client?.name && <><dt>{t("Project")}</dt><dd><span dir="auto">{item.client.name}</span><FiledByLineV2 item={item} /></dd></>}
            {/* The language the words are in, by its name; the short code only while there is no transcript. */}
            {(engine || item.language_chip) && <><dt>{t("Language")}</dt><dd>{engine ?? item.language_chip}</dd></>}
            {detail.state === "ready" && detail.value.sizeBytes ? <><dt>{t("File size")}</dt><dd><span className="el-num">{fileSize(detail.value.sizeBytes)}</span></dd></> : null}
            {item.transcript?.final_provider_label || item.transcript?.final_provider
              ? <><dt>{t("Transcription engine")}</dt><dd><span dir="auto">{item.transcript.final_provider_label || providerName(item.transcript.final_provider)}</span></dd></> : null}
            <dt>{t("Kept")}</dt><dd>{item.keep ? t("Forever")
              : <button type="button" className="el-details__link" onClick={() => openSettings("storage", "storage.retention")}>{t("Until auto clean-up (Settings › Storage)")}</button>}</dd>
            <dt>{t("Labels")}</dt><dd><span dir="auto">{item.labels?.length ? item.labels.join(", ") : t("None")}</span></dd>
            <dt>{t("Pinned")}</dt><dd>{item.pinned ? t("Yes") : t("No")}</dd>
          </dl>
        )}
      </Tabs>
      {whatsApp && <WhatsAppDialog item={item} onClose={() => setWhatsApp(false)} say={onMessage}
        text={lines.length ? copiedTranscript(lines, viewText, false, unsure, false, undefined, (i) => checkText(checks(i))) : null} hasAudio={detail.state === "ready" && !!detail.value.url} />}
      {tool === "replace" && transcript.state === "ready" && transcript.value && (
        <ReplaceDialog transcriptId={transcript.value.id} segments={transcript.value.segments} onClose={() => setTool(null)} say={onMessage}
          onReplaced={showTranscript} onNewer={showNewer} />
      )}
      {pageMenu && <ContextMenu label={pageMenu.label} items={pageMenu.items} at={pageMenu.at} onClose={() => setPageMenu(null)} />}
      {tool === "speakers" && transcript.state === "ready" && transcript.value && (
        <SpeakersDialog sessionId={item.id} transcriptId={transcript.value.id} segments={transcript.value.segments} heard={heardLang} names={detail.state === "ready" ? names : null}
          failed={detail.state === "error"} onReload={() => setDetailAttempt((n) => n + 1)} hasProject={!!item.client}
          onClose={() => setTool(null)} say={onMessage}
          onSaved={(id, n) => takeNames(n, id)} onNewer={showNewer} />
      )}
      {tool === "history" && transcript.state === "ready" && transcript.value && (
        <HistoryDialog transcriptId={transcript.value.id} edited={!!transcript.value.edited_at} onClose={() => setTool(null)} say={onMessage}
          onRestored={showTranscript} onNewer={showNewer} />
      )}
      {sharing && (
        <ShareDialog target={{ kind: "session", id: item.id, title: item.title ?? null, hasAudio: detail.state === "ready" && !!detail.value.url }}
          view={exportView} onClose={() => setSharing(false)} notify={(t, error) => onMessage(t, undefined, error)} />
      )}
      {transcribeOpen && <TranscribeDialog ids={[item.id]} onClose={() => setTranscribeOpen(false)} say={onMessage} />}
      {renaming && (
        <RenameDialog item={item} onClose={closeRename} say={onMessage}
          onRenamed={(saved) => onItemChanged?.({ id: item.id, title: saved.title, title_auto: saved.title_auto ?? false, title_source: saved.title_source })} />
      )}
      {languageOpen && <ImproveDialog item={item} offer={improveOffer} onClose={() => setLanguageOpen(false)} onImprove={(language, speakers) => void startImprove(language, speakers)} />}
      {versionsOpen && <VersionsDialog sessionId={item.id} onClose={() => setVersionsOpen(false)}
        onUsed={() => { setVersion("final"); void api.refreshLibrary().catch(() => undefined); setAttempt((n) => n + 1); }} />}
      {screenOpen !== null && screens?.[screenOpen] && (
        <ScreenViewerV2 screens={screens} index={screenOpen} onIndex={setScreenOpen} onClose={() => setScreenOpen(null)} onExpired={reloadScreens}
          said={(s) => screenSaid(s, lines)}
          onPlay={detail.state === "ready" && detail.value.url ? (s) => {
            setScreenOpen(null);
            seek(s.at_ms / 1000);
            void audio.current?.play().catch(() => undefined);
          } : undefined}
          onDelete={(s) => void deleteScreen(s)} />
      )}
    </div>
  );
}
