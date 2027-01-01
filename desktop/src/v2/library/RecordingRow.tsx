// A recording's row in the Library list (docs/PLAN_V2_1_POLISH.md UX-06 + DES-04): 56 px (44 px compact), a 32 px mark
// (a caller's initials on a tinted circle, a voice note's mic, a meeting's calendar) with the app's 14 px badge, then two
// lines: who or what and when; the first words or the state in the glossary's words, and how long ("2m 38s"). No device
// badge, no pin, nothing coloured but a failure and its Try again; a meeting's screens mark stays (the project and the bookmarks are
// the Table's, the recording's and the filters'). On hover or keyboard focus the end side shows the row's actions
// (Transcribe for Audio only · Pin · Label · ⋯) in place of when and how long; the row's height doesn't change.
// On its way (uploading, transcribed, improved) its mark is an outline without a colour, the ring round it as far as the app
// knows, line 2 says what goes on, and when it will be ready stands where its time does; the moment it is ready the circle
// is filled and its first words stand there.
// With row_menu_v2 (ROW_MENU.md) it is a chat app's row instead: no hover buttons and no hover box (the box shows only
// in selection mode); one chevron at the end of line 2, under the time, shown on hover or keyboard focus in room kept
// for it, opening the row's one menu; and its state drawn on it: a pin and a star by the time, an unread row's title in
// bold with its dot, up to three label dots then "+2".
import type { MouseEvent as ReactMouseEvent, PointerEvent as ReactPointerEvent, ReactNode } from "react";
import { useId, useRef } from "react";
import type { LibraryItem } from "../../lib/ipc";
import { isFilmOf } from "../../lib/films";
import { uploadLine } from "../../lib/progress";
import { useSessionUpload } from "../../lib/uploadsNow";
import { hasSourceLogo, SourceLogo } from "../../components/SourceLogos";
import { Badge, Icon, Icons, LabelDot, LabelMark, PickBox, Ring } from "../components";
import type { RowModel } from "./model";
import { useReadyIn } from "./readyIn";
import { sourceWords } from "./SourceAvatar";
import { lineDir, t } from "../../i18n";
import { ScreensMark } from "./screens";

const AVATAR_ICONS = { mic: Icons.VoiceNoteIcon, calendar: Icons.CalendarIcon, person: Icons.UserIcon, file: Icons.WaveIcon } as const;

/**
 * Line 2's words: the first words, in the recording's own language (an Arabic line in the Arabic face), or the state
 * (grey; only a failure is in the danger colour, with its sign).
 */
export function RowMetaText({ r }: { r: Pick<RowModel, "meta" | "state" | "converting" | "words" | "wordsLang"> & Partial<Pick<RowModel, "from">> }) {
  const heard = r.words && r.wordsLang && r.meta.endsWith(r.words) ? r.words : null;
  const failed = r.state?.tone === "danger";
  const tone = failed ? " el-rec-state--danger" : r.state ? " el-rec-state--quiet" : "";
  return (
    <span className={`el-rec-state${tone}`} data-state={r.state?.key} data-testid={r.converting === "making" ? "row-converting" : undefined}>
      {failed && <Icon icon={Icons.WarningIcon} />}
      {/* A file's Latin name opens the line, and the browser's "auto" would read the whole line by it. */}
      <span dir={r.from ? lineDir(r.meta) : "auto"}>{heard ? <>{r.meta.slice(0, -heard.length)}<span lang={r.wordsLang}>{heard}</span></> : r.meta}</span>
    </span>
  );
}

/** Line 2's words of a recording in any list: while it goes up from this computer, as far as its queue knows; else its state or its first words. */
export function RowWords({ item, r }: { item: Pick<LibraryItem, "id">; r: RowModel }) {
  return r.way?.step === "upload" ? <UploadWords item={item} r={r} /> : <RowMetaText r={r} />;
}

/** The same in a line of its own (the table's Status): the ring before the words, and after them when it will be ready. */
export function WayLine({ item, r }: { item: Pick<LibraryItem, "id">; r: RowModel }) {
  const soon = useReadyIn(r.way && item.id);
  return <span className="el-converting">{r.way && <WayRing item={item} r={r} size="line" />}<RowWords item={item} r={r} />{soon && <span className="el-secondary">{soon}</span>}</span>;
}

/** At the end of line 1, while it is on its way: when it will be ready, once that is known; until then when it was. */
function Soon({ item, r }: { item: Pick<LibraryItem, "id">; r: Pick<RowModel, "when"> }) {
  return useReadyIn(item.id) ?? r.when;
}

/** A recording that goes up: one from another device only waits. */
function UploadWords({ item, r }: { item: Pick<LibraryItem, "id">; r: RowModel }) {
  const now = useSessionUpload(item.id);
  return <RowMetaText r={now ? { ...r, meta: uploadLine({ ...now, progress: now.percent }) } : r} />;
}

/**
 * The row's mark: initials or an icon on a tinted circle, the app's badge on it (named together: "WhatsApp, on a phone").
 * On its way the circle is an outline (`ring`) and the letters have no colour; `ready`: it was on its way until now.
 */
export function RowAvatar({ item, r, ring, ready = false }: {
  item: Pick<LibraryItem, "id" | "source_app" | "source_app_label" | "source_device" | "file_name">;
  r: Pick<RowModel, "avatar" | "app">;
  ring?: ReactNode;
  ready?: boolean;
}) {
  // A film's mark says what it is, and has no badge: the server's word for it is a voice note.
  const film = r.avatar.icon === "mic" && isFilmOf(item);
  const icon = film ? Icons.FilmIcon : AVATAR_ICONS[r.avatar.icon];
  // A voice note's badge says what its mark says: it comes with the colour, and leaves the ring whole until then.
  const late = !!ring && r.app === "voice_note";
  return (
    <>
      {/* Under the mark: the app's badge cuts the ring as it cuts the circle, and the colour closes over it. */}
      {ring}
      <span className={`el-rec-avatar ${ring && !ready ? "el-rec-avatar--way" : `el-rec-avatar--tint-${r.avatar.tint}`}`} role="img" aria-label={sourceWords(item)}>
        {r.avatar.initials ? <span className="el-rec-avatar__initials" aria-hidden="true">{r.avatar.initials}</span> : <Icon icon={icon} />}
        {!film && (!late || ready) && (
          <span className={`el-rec-avatar__badge${late ? " el-rec-avatar__badge--late" : ""}`} aria-hidden="true">
            {hasSourceLogo(r.app) ? <SourceLogo app={r.app} size={14} />
              : <Icon icon={(p) => <Icons.SourceAppIcon app={r.app} {...p} />} />}
          </span>
        )}
      </span>
    </>
  );
}

/**
 * The ring of a recording on its way: what its stage knows; an upload from this computer, what the queue knows. Once it is
 * ready the ring closes, and goes as the circle fills (v2.css).
 */
function WayRing({ item, r, size }: { item: Pick<LibraryItem, "id">; r: RowModel; size?: "line" }) {
  const now = useSessionUpload(r.way?.step === "upload" ? item.id : null);
  if (!r.way) return <Ring size={size} value={100} />;
  const upload = now && { value: now.state === "verifying" ? 100 : now.percent, still: now.state === "queued" };
  return <Ring size={size} value={upload ? upload.value : r.way.percent} still={upload?.still} label={now ? t("Upload of :title", { title: r.title }) : r.way.says} />;
}

export type RecordingRowProps = {
  item: LibraryItem;
  r: RowModel;
  compact: boolean;
  /** Selection mode: the box shows on every row, and a click ticks the row. */
  choosing: boolean;
  picked: boolean;
  labels: readonly { name: string; key: string; colour: string | null; icon?: string | null }[];
  /** A label's dot shows only that label (the Library's filter); without it the dots only say the labels. */
  onLabel?: (key: string) => void;
  recovered: ReactNode;
  onClick: (e: ReactMouseEvent<HTMLButtonElement>) => void;
  onPointerDown: (e: ReactPointerEvent<HTMLButtonElement>) => void;
  onContextMenu: (e: ReactMouseEvent<HTMLElement>) => void;
  /** The box that picks the row; without it (a list with no selection, a project's page) there is none. */
  onPick?: (e: ReactMouseEvent<HTMLElement>) => void;
  /** The hover actions (in place of when and how long), the ⋯ last. */
  actions?: ReactNode;
  /** Try again, for one that failed: at the end of line 2, where a file that didn't go up has it (WayRow.tsx). */
  again?: ReactNode;
  /** The recording you came back from (UX-25): a quiet tint, not the selection's. */
  last?: boolean;
  /** Not opened yet by this person: the dot before its title (the web's and the phone's). */
  unread?: boolean;
  /** UX-17: the recording the preview pane shows beside the list (aria-current; a neutral grey with a start-side bar, never the selection's accent). */
  current?: boolean;
  /** Just arrived in an open list (imported, moved here, filed by a rule): a short highlight, no jump (PROJECT_LIVE.md). */
  fresh?: boolean;
  /** row_menu_v2: the chevron that opens the row's menu (its name, whether its menu is open), in place of the hover actions. */
  menu?: { label: string; open: boolean; onOpen: (chevron: HTMLElement) => void; active?: boolean };
  /** row_menu_v2: marked important (a small star by the time). */
  important?: boolean;
  /** labels_v2: the labels as chips (icon and name, up to three then "+N"), dots alone when the list is narrow. */
  labelChips?: boolean;
};

export function RecordingRow({ item, r, compact, choosing, picked, labels, onLabel, recovered, onClick, onPointerDown, onContextMenu, onPick, actions, again, last = false, unread = false, current = false, fresh = false, menu, important = false, labelChips = false }: RecordingRowProps) {
  const id = useId();
  // It was on its way until now: the circle fills and the words come, once; a row that comes ready simply is. A file's name
  // is then often a name of its own ("Delivery dates…"), which comes the same way.
  const onItsWay = useRef<string | null>(null);
  if (r.way) onItsWay.current = r.title;
  const ready = onItsWay.current !== null && !r.way && !r.state;
  const named = ready && onItsWay.current !== r.title;
  // Said with the row, though not all shown: pinned (its section says so), every label (up to three dots show), Recovered.
  const marks = [item.pinned ? t("Pinned") : null, menu && important ? t("Important") : null, ...labels.map((l) => l.name)].filter(Boolean).join(", ");
  const described = [unread && `${id}-unread`, `${id}-meta`, marks && `${id}-marks`, recovered && `${id}-recovered`, `${id}-when`, !again && `${id}-length`].filter(Boolean).join(" ");
  const cls = ["el-rec", compact && "el-rec--compact", again && "el-rec--stopped", choosing && "el-rec--picking", picked && "el-rec--selected", last && !picked && !current && "el-rec--last", current && !picked && "el-rec--current", actions && !menu && "el-rec--actions", menu && "el-rec--menu-v2", menu?.active && "el-rec--menu-open", menu && unread && "el-rec--unread", fresh && "el-rec--fresh", r.way && "el-rec--way", ready && "el-rec--ready", named && "el-rec--named"].filter(Boolean).join(" ");
  return (
    <li className={cls} onContextMenu={(e) => { e.preventDefault(); onContextMenu(e); }}>
      <button type="button" className="el-rec__hit" aria-labelledby={`${id}-title`} aria-describedby={described}
        aria-pressed={choosing ? picked : undefined} aria-current={current || undefined} onClick={onClick} onPointerDown={onPointerDown} data-row-id={item.id}
        onKeyDown={(e) => { if (e.key === "ContextMenu" || (e.shiftKey && e.key === "F10")) { e.preventDefault(); onContextMenu(e as unknown as ReactMouseEvent<HTMLElement>); } }} />
      {onPick && (
        <span className="el-rec__pick">
          <PickBox checked={picked} label={t("Select :title", { title: r.title })} onClick={(e) => onPick(e)} />
        </span>
      )}
      {/* The mark only says who or what (a label dot still filters; Source is Filters', the kind tabs' and ⌘K's). */}
      <span className="el-rec__mark"><RowAvatar item={item} r={r} ring={(r.way || ready) && <WayRing item={item} r={r} />} ready={ready} /></span>
      <span className="el-rec__main">
        <span className="el-rec__line">
          {/* Not opened yet by this person (the server's `opened`, contract v1.3; Mark as unread brings it back, 2.0.0-t). */}
          {unread && <span className="el-rec__unread" id={`${id}-unread`} role="img" aria-label={t("Not opened yet")} title={t("Not opened yet")} />}
          <span className="el-rec__title" id={`${id}-title`} dir="auto">{r.title}</span>
          {labels.slice(0, 3).map((l) => {
            const look = labelChips
              ? <><LabelMark name={l.name} colour={l.colour} icon={l.icon} decorative /><span className="el-rec__label-name" dir="auto">{l.name}</span></>
              : <LabelDot name={l.name} colour={l.colour} decorative />;
            const className = `el-rec__label${labelChips ? " el-rec__label--chip" : ""}`;
            return onLabel ? (
              <button key={l.key} type="button" className={className} title={t("Show only :name", { name: l.name })} aria-label={t("Show only label :name", { name: l.name })} onClick={() => onLabel(l.key)}>
                {look}
              </button>
            ) : (
              <span key={l.key} className={className} title={l.name}>{look}</span>
            );
          })}
          {(menu || labelChips) && labels.length > 3 && <span className="el-rec__more-labels el-caption el-num" aria-hidden="true">{`+${labels.length - 3}`}</span>}
          {marks && <span className="el-visually-hidden" id={`${id}-marks`}>{marks}</span>}
          {recovered && <span className="el-rec__recovered" id={`${id}-recovered`}>{recovered}</span>}
          {menu && (important || item.pinned) && (
            <span className="el-rec__state" aria-hidden="true" data-testid="row-state">
              {important && <span className="el-rec__state-mark" data-mark="important"><Icon icon={Icons.ImportantIcon} /></span>}
              {item.pinned && <span className="el-rec__state-mark" data-mark="pinned"><Icon icon={Icons.PinIcon} /></span>}
            </span>
          )}
          <span className="el-rec__end" id={`${id}-when`}><bdi>{r.way ? <Soon item={item} r={r} /> : r.when}</bdi></span>
        </span>
        <span className="el-rec__line el-rec__line--2 el-caption">
          <span className="el-rec__meta" id={`${id}-meta`}>{r.screens > 0 && <><ScreensMark count={r.screens} />{" "}</>}<RowWords item={item} r={r} />
            {/* Its Try again stands at the end, so how long it is follows what happened. */}
            {again && r.duration && <span className="el-rec__beside"><span aria-hidden="true">{" · "}</span><bdi>{r.duration}</bdi></span>}</span>
          {!again && <span className="el-rec__end" id={`${id}-length`}><bdi>{r.duration}</bdi></span>}
          {again && actions && !menu && <span className="el-rec__actions">{actions}</span>}
          {/* It stands over the length's end and takes its place under the pointer, so the row never moves as that comes and goes. */}
          {menu && (
            <button type="button" className="el-rec__chevron" aria-label={menu.label} title={menu.label} aria-haspopup="menu" aria-expanded={menu.open}
              onClick={(e) => { e.stopPropagation(); menu.onOpen(e.currentTarget); }}>
              <Icon icon={Icons.ChevronDownIcon} />
            </button>
          )}
          {again && <span className="el-way__acts">{again}</span>}
        </span>
      </span>
      {actions && !menu && !again && <span className="el-rec__actions">{actions}</span>}
    </li>
  );
}

/** A Badge for the rare chip a row still has (Recovered), as other lists show it. */
export const RowChip = ({ children }: { children: ReactNode }) => <Badge tone="accent">{children}</Badge>;
