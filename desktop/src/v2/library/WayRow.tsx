// A file that is still on this computer, as a row of the Library: the list's own mark, name and line, so nothing changes
// its place when the server has it and the recording's row takes over. Its mark is its kind (a film, a sound) with no
// colour yet; while it goes up the ring goes round it; once the recording is ready the circle is filled (RecordingRow).
// One line says how it stands, and at the row's end, where the others have their time, when it will be ready. Cancel comes
// there with the pointer or the keyboard; what needs the person stays in sight.
import { useId, useLayoutEffect, useRef, type ReactNode, type Ref } from "react";
import type { UploadItem } from "../../lib/ipc";
import { kindOfUpload } from "../../lib/films";
import { uploadTitle } from "../../lib/pending";
import { stoppedLine, uploadLine } from "../../lib/progress";
import { useUploadNow } from "../../lib/uploadsNow";
import { hasSourceLogo, SourceLogo } from "../../components/SourceLogos";
import { Icon, Icons, Ring } from "../components";
import { rowWhen } from "./model";
import { useReadyIn } from "./readyIn";
import { piecesDir, t } from "../../i18n";

/**
 * What it is, as its sign: a file the person brought is a film or a sound (sound alone where this window doesn't know), a
 * recording made here its app's own logo, or what made it where the app has none.
 */
function Sign({ item }: { item: UploadItem }) {
  if (!item.imported && hasSourceLogo(item.sourceApp) && item.sourceApp !== "voice_note") return <SourceLogo app={item.sourceApp} size={20} />;
  const kind = item.imported ? kindOfUpload(item) : item.sourceApp === "voice_note" ? "sound" : null;
  return <Icon icon={kind === "film" ? Icons.FilmIcon : kind === "sound" ? Icons.VoiceNoteIcon : Icons.WaveIcon} />;
}

/**
 * One small action at a row's or a heading's end, in words. `main`: the one thing that helps here (the accent). `quiet`:
 * only with the pointer or the keyboard on the row (always where there is no pointer). `expanded`, `controls`: it opens
 * and closes that list. What it runs hears whether the keyboard pressed it (a click without a pointer has no count).
 * While it is `disabled` it does nothing and keeps the keyboard, which a disabled button would lose.
 */
export function WayAct({ children, onClick, disabled = false, main = false, quiet = false, expanded, controls, ref }: {
  children: ReactNode; onClick: (keys: boolean) => void; disabled?: boolean; main?: boolean; quiet?: boolean; expanded?: boolean; controls?: string; ref?: Ref<HTMLButtonElement>;
}) {
  const cls = ["el-way__act", main && "el-way__act--main", quiet && "el-way__act--quiet"].filter(Boolean).join(" ");
  return <button type="button" ref={ref} className={cls} aria-disabled={disabled || undefined} aria-expanded={expanded} aria-controls={controls} onClick={(e) => !disabled && onClick(e.detail === 0)}>{children}</button>;
}

/**
 * Try again, the same in every row that failed: at the end of its second line, in the accent. It goes once the row says
 * something else; the keyboard then stays on the row.
 */
export function TryAgain({ busy, onClick }: { busy: boolean; onClick: (keys: boolean) => void }) {
  const button = useRef<HTMLButtonElement>(null);
  useLayoutEffect(() => {
    const mine = button.current;
    return () => {
      if (mine && document.activeElement === mine) [...(mine.closest("li, tr")?.querySelectorAll<HTMLElement>(".el-rec__hit, [data-row-id], .el-way__act") ?? [])].find((b) => b !== mine)?.focus();
    };
  }, []);
  return <WayAct main ref={button} disabled={busy} onClick={onClick}>{t("Try again")}</WayAct>;
}

/**
 * The row: `line` under the name (the reason it waits for the person may take two lines; one that stopped is in the red of
 * every failure, `stopped`), with `acts` at its end: what helps, always in sight. At the name's end, where the other rows
 * have their time, stands when it will be ready (`soon`, once that is known), or when a recording made here was made;
 * `quiet`, the way out of it, comes to the same place with the pointer or the keyboard. `ring`: how far it is, round its
 * mark (left out: nothing goes on). `onOpen`: the recording's own page, once there is one.
 */
export function WayRow({ item, line, soon = null, acts, quiet, ring, compact = false, reason = false, stopped = false, next = false, onOpen }: {
  item: UploadItem;
  line: ReactNode;
  soon?: string | null;
  acts?: ReactNode;
  quiet?: ReactNode;
  ring?: { value: number | null; still?: boolean };
  compact?: boolean;
  reason?: boolean;
  stopped?: boolean;
  /** One of many that only wait, in the opened list: its name alone, its line said and not shown a hundred times. */
  next?: boolean;
  onOpen?: () => void;
}) {
  const id = useId();
  const title = uploadTitle(item);
  // A recording made here says when, as its row will; a file's own day nobody knows before the server has read it.
  const end = soon ?? (item.imported ? null : rowWhen(item.startedAt));
  const cls = ["el-rec", "el-way", compact && "el-rec--compact", (reason || stopped) && "el-way--reason", next && "el-way--next"].filter(Boolean).join(" ");
  return (
    <li className={cls} data-way-id={item.sessionId ?? item.id}>
      {onOpen && <button type="button" className="el-rec__hit" aria-labelledby={`${id}-title`} aria-describedby={end ? `${id}-line ${id}-end` : `${id}-line`} onClick={onOpen} />}
      <span className="el-rec__mark">
        <span className="el-rec-avatar el-rec-avatar--way" aria-hidden="true"><Sign item={item} /></span>
        {ring && <Ring value={ring.value} still={ring.still} label={t("Upload of :title", { title })} />}
      </span>
      <span className="el-rec__main">
        <span className="el-rec__line">
          {/* A file's name can be long, and it has no page yet that shows it whole: the pointer does. */}
          <span className="el-rec__title" id={`${id}-title`} dir="auto" title={item.imported ? title : undefined}>{title}</span>
          {(end || quiet) && (
            <span className="el-rec__end el-way__end">
              {end && <span className="el-way__when" id={`${id}-end`}><bdi>{end}</bdi></span>}
              {quiet && <span className="el-way__acts" role="group" aria-label={title}>{quiet}</span>}
            </span>
          )}
        </span>
        <span className="el-rec__line el-rec__line--2 el-caption">
          <span className={stopped ? "el-way__line el-way__line--stopped" : "el-way__line"} id={`${id}-line`} dir={piecesDir(line)}>{stopped && <Icon icon={Icons.WarningIcon} />}{line}</span>
          {acts && <span className="el-way__acts" role="group" aria-label={title}>{acts}</span>}
        </span>
      </span>
    </li>
  );
}

/**
 * An imported file, from the queue until the list of recordings has it (`land`). Its percent comes from the store
 * (lib/uploadsNow.ts), so a percent draws this row again and nothing else.
 */
export function FileRow({ item, land = false, many = false, compact, busy, onOpen, onCancel, onRetry }: {
  item: UploadItem;
  land?: boolean;
  /** In the opened list of many. */
  many?: boolean;
  compact?: boolean;
  busy: boolean;
  onOpen?: () => void;
  onCancel: (keys: boolean) => void;
  onRetry: (keys: boolean) => void;
}) {
  const now = useUploadNow(item.id);
  const soon = useReadyIn(item.sessionId ?? item.id);
  const percent = land ? 100 : now ? now.percent : item.progress;
  const why = item.lastError;
  const stopped = item.state === "failed" ? stoppedLine(item) : null;
  const paused = item.state === "queued" && !!why;
  const line = land ? t("Uploaded") : stopped?.text ?? uploadLine({ ...item, progress: percent });
  return (
    <WayRow item={item} compact={compact} onOpen={onOpen} stopped={!!stopped} next={many && item.state === "queued" && !why}
      line={paused ? <span title={why ?? undefined}>{line}</span> : line}
      soon={soon}
      ring={land || item.state === "uploading" || item.state === "verifying" ? { value: item.state === "verifying" ? 100 : percent } : paused && percent ? { value: percent, still: true } : undefined}
      quiet={land || item.state === "verifying" ? undefined : <WayAct quiet disabled={busy} onClick={onCancel}>{t("Cancel")}</WayAct>}
      acts={stopped?.again && <TryAgain busy={busy} onClick={onRetry} />} />
  );
}
