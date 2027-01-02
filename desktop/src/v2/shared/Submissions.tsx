// What people sent through request links (contract 2.0.0-cc, flag request_messages): one card per submission, with
// who sent it and when, the message (the server's cleaned HTML, drawn from an allow-list by lib/messageHtml, never as
// HTML), and its parts: voice notes and recordings (they open as recordings), screenshots and files (in the project's
// Files, or kept with the submission when it has no project). A project shows its own; the Library's Submissions
// (Shared › Submissions) those with no project. Each card's ⋮: Move to project…, Copy message, Download all (a ZIP,
// saved where the person chooses), Delete; each part's: Move to project…, Remove (Trash, 7 days) or Restore.
// A very long message comes cut in the list (`message_cut`, 2.0.0-cn): its card shows the first words and Show more,
// which reads the submission by itself; Copy message reads it the same way, so it never copies only the first words.
import { useEffect, useId, useRef, useState } from "react";
import { api, errorMessage, type ClientFolder, type RequestSubmission, type SubmissionPart } from "../../lib/ipc";
import { messageNodes } from "../../lib/messageHtml";
import { fileSize, formatWhen } from "../../lib/format";
import { projectLabel, projectTree, visibleRows } from "../../lib/projects";
import { confirmAction } from "../../lib/confirm";
import { NO_TARGET, type Notify } from "../../lib/notice";
import { useT } from "../../i18n";
import { Badge, Banner, Button, Card, Dialog, EmptyState, Icon, Icons, Loading, Menu, Select, SkeletonRow, type IconType, type MenuItem } from "../components";

type Page = { list: RequestSubmission[]; next: string | null };

const PART_ICON: Record<string, IconType> = {
  message: Icons.TranscriptIcon, voice_note: Icons.VoiceNoteIcon, recording: Icons.MicIcon, screenshot: Icons.PhotoIcon, file: Icons.AttachIcon,
};

/** Who sent it: their name, else their email, else "Someone". */
export function senderName(s: Pick<RequestSubmission, "sender">, someone: string): string {
  return s.sender.name?.trim() || s.sender.email?.trim() || someone;
}

/** The submission as the server now has it, its message as its card shows it: one opened with Show more is not cut again
 * by a list, and one still cut does not open by itself with a change's answer (that always has it whole). */
function keepMessage(had: RequestSubmission | undefined, next: RequestSubmission): RequestSubmission {
  if (!had?.message_text || !next.message_text || !!had.message_cut === !!next.message_cut) return next;
  return { ...next, message_html: had.message_html, message_text: had.message_text, message_cut: had.message_cut };
}

export function SubmissionsPanel({ clientId, projects, notify, onOpenRecording, onCount }: {
  /** A project's id, or "none": the Library's Submissions (no project). */
  clientId: string;
  projects: readonly ClientFolder[];
  notify: Notify;
  onOpenRecording: (id: string) => void;
  /** How many the first page holds (a tab's count); null while loading or without them. */
  onCount?: (count: number | null) => void;
}) {
  const { t } = useT();
  const [page, setPage] = useState<Page | null | "none">(null);
  const [error, setError] = useState<string | null>(null);
  const [more, setMore] = useState(false);
  const [moving, setMoving] = useState<{ submission: RequestSubmission; part: SubmissionPart | null } | null>(null);
  const seq = useRef(0);

  const load = () => {
    const mine = ++seq.current;
    setError(null);
    api.requestSubmissions(clientId).then((answer) => {
      if (mine !== seq.current) return;
      setPage((p) => {
        if (!answer) return "none";
        const had = p === null || p === "none" ? [] : p.list;
        return { list: answer.data.map((s) => keepMessage(had.find((h) => h.id === s.id), s)), next: answer.next_cursor };
      });
      onCount?.(answer ? answer.data.length : null);
    }, (e) => {
      if (mine !== seq.current) return;
      setError(errorMessage(e));
      setPage({ list: [], next: null });
    });
  };
  useEffect(load, [clientId]); // eslint-disable-line react-hooks/exhaustive-deps

  const loadMore = async () => {
    if (page === null || page === "none" || !page.next) return;
    const mine = seq.current;
    setMore(true);
    try {
      const answer = await api.requestSubmissions(clientId, page.next);
      // Added to the list as it is by then: a message opened meanwhile stays open. A list loaded anew leaves it out.
      if (answer && mine === seq.current) {
        setPage((p) => (p === null || p === "none" ? p : { list: [...p.list, ...answer.data.filter((s) => !p.list.some((had) => had.id === s.id))], next: answer.next_cursor }));
      }
    } catch (e) {
      notify(errorMessage(e), true);
    } finally {
      setMore(false);
    }
  };
  /** The submission as the server now has it; gone from this list when it left this place (moved whole elsewhere). */
  const replace = (next: RequestSubmission) => setPage((p) => {
    if (p === null || p === "none") return p;
    const stays = clientId === "none" ? next.client_id === null : next.client_id === clientId;
    return { ...p, list: stays ? p.list.map((s) => (s.id === next.id ? keepMessage(s, next) : s)) : p.list.filter((s) => s.id !== next.id) };
  });
  const drop = (id: string) => setPage((p) => (p === null || p === "none" ? p : { ...p, list: p.list.filter((s) => s.id !== id) }));

  const act = async (run: () => Promise<{ data: RequestSubmission }>, done: string) => {
    try {
      replace((await run()).data);
      notify(done, false, NO_TARGET);
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };
  /** Show more on a cut message: the whole of it, in its card. */
  const openMessage = async (id: string) => {
    try {
      const { message_html, message_text } = (await api.requestSubmission(id)).data;
      setPage((p) => (p === null || p === "none" ? p : { ...p, list: p.list.map((s) => (s.id === id ? { ...s, message_html, message_text, message_cut: false } : s)) }));
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };
  const copyMessage = async (s: RequestSubmission) => {
    let text = s.message_text;
    if (s.message_cut) {
      // The list has only its first words: without the rest nothing is copied.
      text = await api.requestSubmission(s.id).then((answer) => answer.data.message_text, () => null);
      if (!text) {
        notify(t("Couldn't copy."), true);
        return;
      }
    }
    try {
      await navigator.clipboard.writeText(text ?? "");
      notify(t("Message copied"), false, NO_TARGET);
    } catch {
      notify(t("Could not access the clipboard"), true);
    }
  };
  const download = async (s: RequestSubmission) => {
    try {
      const path = await api.saveSubmissionZip(s.id);
      if (path) notify(t("Saved"), false, NO_TARGET);
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };
  const remove = async (s: RequestSubmission) => {
    const ok = await confirmAction({
      title: t("Delete this submission?"),
      body: t("Its recordings go to Trash for 7 days. Its message, screenshots and files are deleted now. Parts you moved to another project stay there."),
      confirm: t("Delete"), tone: "danger",
    });
    if (!ok) return;
    try {
      await api.deleteRequestSubmission(s.id);
      drop(s.id);
      notify(t("Submission deleted"), false, NO_TARGET);
    } catch (e) {
      notify(errorMessage(e), true);
    }
  };

  if (page === "none") return null;
  if (page === null) {
    return <Loading label={t("Loading submissions…")}><SkeletonRow /><SkeletonRow /></Loading>;
  }
  return (
    <div className="el-submissions">
      {error && <Banner tone="danger" icon={Icons.ErrorIcon} action={<Button size="sm" onClick={load}>{t("Try again")}</Button>}>{error}</Banner>}
      {!error && page.list.length === 0 && (
        <EmptyState icon={Icons.RequestFilesIcon} title={t("No submissions yet")}
          body={clientId === "none"
            ? t("What people send through a request link with no project comes here: their message, voice notes, screenshots and files.")
            : t("What people send through this project's request links comes here: their message, voice notes, screenshots and files.")} />
      )}
      {page.list.map((s) => (
        <SubmissionCard key={s.id} submission={s} projects={projects} onOpenRecording={onOpenRecording} onOpenMessage={() => openMessage(s.id)}
          menu={[
            { label: t("Move to project…"), icon: Icons.MoveIcon, onPick: () => setMoving({ submission: s, part: null }) },
            ...(s.message_text ? [{ label: t("Copy message"), icon: Icons.CopyIcon, onPick: () => void copyMessage(s) }] : []),
            { label: t("Download all"), icon: Icons.DownloadIcon, onPick: () => void download(s) },
            { label: t("Delete…"), icon: Icons.TrashIcon, danger: true, onPick: () => void remove(s) },
          ]}
          partMenu={(part) => part.removed_at
            ? [{ label: t("Restore"), icon: Icons.BackIcon, onPick: () => void act(() => api.restoreSubmissionPart(s.id, part.id), t("Restored")) }]
            : [
              { label: t("Move to project…"), icon: Icons.MoveIcon, onPick: () => setMoving({ submission: s, part }) },
              { label: t("Remove"), icon: Icons.TrashIcon, danger: true, onPick: () => void act(() => api.removeSubmissionPart(s.id, part.id), t("Moved to Trash. You can restore it for 7 days.")) },
            ]} />
      ))}
      {page.next && (
        <div className="el-submissions__more">
          <Button loading={more} loadingLabel={t("Loading…")} onClick={() => void loadMore()}>{t("Show more")}</Button>
        </div>
      )}
      {moving && (
        <MoveDialog projects={projects} part={moving.part} from={moving.part ? moving.part.client_id : moving.submission.client_id}
          onClose={() => setMoving(null)}
          onMove={async (to) => {
            const { submission, part } = moving;
            const answer = await api.moveRequestSubmission(submission.id, to, part ? [part.id] : []);
            replace(answer.data);
            const where = to ? projectLabel(projects, to) || t("A project") : t("No project");
            notify(t("Moved to :project", { project: where }), false, NO_TARGET);
          }} />
      )}
    </div>
  );
}

function SubmissionCard({ submission: s, projects, onOpenRecording, onOpenMessage, menu, partMenu }: {
  submission: RequestSubmission;
  projects: readonly ClientFolder[];
  onOpenRecording: (id: string) => void;
  /** Shows a cut message whole; done once it is there, or could not be had. */
  onOpenMessage: () => Promise<void>;
  menu: MenuItem[];
  partMenu: (part: SubmissionPart) => MenuItem[];
}) {
  const { t } = useT();
  const heading = useId();
  const [opening, setOpening] = useState(false);
  const open = async () => {
    setOpening(true);
    await onOpenMessage();
    setOpening(false);
  };
  const who = senderName(s, t("Someone"));
  const body = messageNodes(s.message_html, s.message_text, (url) => void api.openMessageLink(url).catch(() => undefined), (url) => t("Opens :link outside the app", { link: url }));
  const recordings = s.parts.filter((p) => p.kind === "voice_note" || p.kind === "recording");
  const files = s.parts.filter((p) => p.kind === "screenshot" || p.kind === "file");
  const where = (p: SubmissionPart) => (p.client_id && p.client_id !== s.client_id ? t("In :project", { project: projectLabel(projects, p.client_id) || t("A project") }) : null);
  const partRow = (p: SubmissionPart) => {
    const name = p.name || (p.kind === "voice_note" ? t("Voice note") : t("File"));
    const removed = !!p.removed_at;
    const opens = !removed && !!p.session_id;
    const label = <span dir="auto" className="el-submission__part-name">{name}</span>;
    return (
      <li key={p.id} className={`el-submission__part${removed ? " is-removed" : ""}`}>
        {opens
          ? <button type="button" className="el-submission__part-main" onClick={() => onOpenRecording(p.session_id!)}><Icon icon={PART_ICON[p.kind] ?? Icons.AttachIcon} />{label}</button>
          : <span className="el-submission__part-main"><Icon icon={PART_ICON[p.kind] ?? Icons.AttachIcon} />{label}</span>}
        <span className="el-caption el-secondary el-submission__part-meta">
          {/* The size is digits and a Latin unit: isolated left to right, so Urdu keeps "0.4 MB", not "MB 0.4". */}
          {p.size_bytes ? <bdi dir="ltr">{fileSize(p.size_bytes)}</bdi> : null}
          {p.size_bytes && (removed || where(p)) ? " · " : null}
          {removed ? t("In Trash") : where(p)}
        </span>
        <Menu label={t("More for :name", { name })} items={() => partMenu(p)} button={{ variant: "quiet", size: "sm", icon: Icons.MoreIcon }} />
      </li>
    );
  };
  return (
    <Card className="el-submission" label={t("Submission from :name", { name: who })}>
      <header className="el-submission__head">
        <div className="el-submission__who">
          <h3 id={heading} className="el-body-strong"><bdi>{who}</bdi></h3>
          <span className="el-caption el-secondary">
            {[s.sender.name && s.sender.email ? s.sender.email : null, s.request_link_title ? t("Through :link", { link: s.request_link_title }) : null, formatWhen(s.created_at)].filter(Boolean).join(" · ")}
          </span>
        </div>
        <Menu label={t("Actions for :name", { name: who })} items={() => menu} button={{ variant: "quiet", size: "sm", icon: Icons.MoreIcon }} />
      </header>
      {body.length > 0 ? <div className="el-message" data-ptr="text" aria-labelledby={heading}>{body}</div> : <p className="el-secondary el-caption">{t("No message, only files.")}</p>}
      {s.message_cut && (
        <div className="el-submission__whole">
          <Button variant="quiet" size="sm" loading={opening} loadingLabel={t("Loading…")} onClick={() => void open()}>{t("Show more")}</Button>
        </div>
      )}
      {recordings.length > 0 && (
        <section className="el-submission__group" aria-label={t("Voice notes and recordings")}>
          <h4 className="el-caption el-secondary">{t("Voice notes and recordings")} <Badge tone="neutral">{recordings.length}</Badge></h4>
          <ul className="el-submission__parts">{recordings.map(partRow)}</ul>
        </section>
      )}
      {files.length > 0 && (
        <section className="el-submission__group" aria-label={t("Screenshots and files")}>
          <h4 className="el-caption el-secondary">{t("Screenshots and files")} <Badge tone="neutral">{files.length}</Badge></h4>
          <ul className="el-submission__parts">{files.map(partRow)}</ul>
        </section>
      )}
    </Card>
  );
}

/** Move to project…: a project, or none (back to the submission; a recording to no project). */
function MoveDialog({ projects, part, from, onMove, onClose }: {
  projects: readonly ClientFolder[];
  part: SubmissionPart | null;
  from: string | null;
  onMove: (to: string | null) => Promise<void>;
  onClose: () => void;
}) {
  const { t } = useT();
  const [to, setTo] = useState(from ?? "");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const places = [{ value: "", label: t("No project") }, ...visibleRows(projectTree(projects), "all").map(({ project }) => ({ value: project.id, label: projectLabel(projects, project.id) }))];
  const go = async () => {
    setBusy(true);
    setError(null);
    try {
      await onMove(to || null);
      onClose();
    } catch (e) {
      setError(errorMessage(e));
      setBusy(false);
    }
  };
  return (
    <Dialog open title={part ? t("Move :name", { name: part.name || t("File") }) : t("Move this submission")}
      description={part ? t("Only this part moves. The rest stays where it is.") : t("Its message, voice notes, screenshots and files move together.")}
      onClose={() => { if (!busy) onClose(); }}
      actions={<>
        <Button disabled={busy} onClick={onClose}>{t("Cancel")}</Button>
        <Button variant="primary" disabled={(to || null) === from} loading={busy} loadingLabel={t("Moving…")} onClick={() => void go()}>{t("Move")}</Button>
      </>}>
      <div className="el-form el-form--flush">
        <Select label={t("Move to")} options={places} value={to} onChange={setTo} />
        {error && <Banner tone="danger" icon={Icons.ErrorIcon}>{error}</Banner>}
      </div>
    </Dialog>
  );
}
