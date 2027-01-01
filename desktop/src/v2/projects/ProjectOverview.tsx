// A project's Overview in the redesigned Projects (flag projects_v2, PROJECTS_REDESIGN 3), its first tab: what the
// project is and where it stands, read from its own brief and memory (the goal, the open questions, the decisions: the
// contract's summary, which costs nothing to read), only while its AI is on; an Ask box that opens Ask with the
// question; its five newest recordings with View all. A project with nothing in it yet shows three first steps instead
// (Record here, Request files, Add a filing rule). Every word is the window's language; the project's own text is its own.
import { useState, type FormEvent, type ReactNode } from "react";
import type { ClientWorkspace, LibraryItem, MemoryLine, ViewsSummary } from "../../lib/ipc";
import { rowDate, timestamp } from "../../lib/format";
import { fieldDir, lineDir, t, useLanguage } from "../../i18n";
import { Button, Card, Icons, List, TextField } from "../components";
import { RecordingRow } from "../library/RecordingRow";
import { rowModel } from "../library/model";
import { rowLabels, useLabelsByKey } from "../library/lists";

/** At most this many recent recordings, open items and decisions (the contract's Overview). */
export const OVERVIEW_MAX = 5;

export type OverviewSummary = { whatItIs: string | null; openItems: MemoryLine[]; decisions: MemoryLine[] };

/** The contract's summary from a workspace: the brief's goal, the memory's questions and decisions, pinned first, then the newest. */
export function overviewSummary(ws: Pick<ClientWorkspace, "brief" | "memory">): OverviewSummary | null {
  const pick = (kind: MemoryLine["kind"]) => ws.memory.filter((l) => l.kind === kind)
    .sort((a, b) => Number(b.pinned) - Number(a.pinned) || (b.happened_on ?? "").localeCompare(a.happened_on ?? ""))
    .slice(0, OVERVIEW_MAX);
  const whatItIs = ws.brief?.sections?.goal?.trim() || null;
  const openItems = pick("question");
  const decisions = pick("decision");
  return whatItIs || openItems.length || decisions.length ? { whatItIs, openItems, decisions } : null;
}

export type ProjectOverviewProps = {
  projectName: string;
  /** Its recordings, newest first; null while they load. */
  recent: LibraryItem[] | null;
  /** Its workspace (brief, memory, files); null while it loads. */
  ws: ClientWorkspace | null;
  /** The project's AI runs (on for it, in the plan, set up on the server): the summary shows. */
  aiOn: boolean;
  summaryFor?: (item: LibraryItem) => ViewsSummary | null;
  /** A failed recording's Try again, as in the Library (tryAgain.tsx). */
  again?: (item: LibraryItem) => ReactNode;
  onAsk?: ((question: string) => void) | null;
  onOpenRecording: (id: string, ms?: number) => void;
  onRecordings: () => void;
  onRecordHere?: (() => void) | null;
  onRequest?: (() => void) | null;
  /** Its Settings, where the filing rules are. */
  onRules?: (() => void) | null;
  /** labels_v2: its rows' labels as the Library's chips (icon and name), not dots. */
  labelsV2?: boolean;
};

/** A line from memory, with Open at the moment of the call it came from. */
function Line({ line, onOpenRecording, date }: { line: MemoryLine; onOpenRecording: (id: string, ms?: number) => void; date?: boolean }) {
  const call = line.source?.type === "call" && line.source.id ? line.source : null;
  return (
    <li className="el-pv2-overview__item">
      <span dir="auto">{line.text}</span>
      {date && line.happened_on && <span className="el-caption el-secondary">{rowDate(line.happened_on)}</span>}
      {call && (
        // A link at the line's end, lighter than the line it belongs to (the breadcrumbs' and the web's way).
        <button type="button" className="el-pv2-overview__open el-caption" aria-label={call.at_ms != null ? t("Open the call at :time", { time: timestamp(call.at_ms) }) : t("Open the call")}
          onClick={() => onOpenRecording(call.id!, call.at_ms ?? 0)}>{t("Open")}</button>
      )}
    </li>
  );
}

export function ProjectOverview({ projectName, recent, ws, aiOn, summaryFor, again, onAsk, onOpenRecording, onRecordings, onRecordHere, onRequest, onRules, labelsV2 = false }: ProjectOverviewProps) {
  useLanguage();
  const labelsByKey = useLabelsByKey(labelsV2);
  const [question, setQuestion] = useState("");
  const summary = aiOn && ws ? overviewSummary(ws) : null;
  const empty = recent !== null && recent.length === 0 && (!ws || ws.files.length === 0);
  const ask = (e: FormEvent) => {
    e.preventDefault();
    if (question.trim() && onAsk) onAsk(question.trim());
  };

  return (
    <div className="el-workspace-tab el-pv2-overview">
      {empty && (
        // A new project: three ways to fill it.
        <section className="el-group" aria-labelledby="el-pv2-first-steps">
          <h2 className="el-caption el-body-strong el-group__title" id="el-pv2-first-steps">{t("Get started")}</h2>
          <ol className="el-pv2-steps">
            {onRecordHere && (
              <li className="el-pv2-step">
                <span className="el-pv2-step__text"><span className="el-body-strong">{t("Record here")}</span>
                  <span className="el-secondary" dir={lineDir(t("A call or meeting you record goes straight into :name.", { name: projectName }))}>{t("A call or meeting you record goes straight into :name.", { name: projectName })}</span></span>
                <Button icon={Icons.MicIcon} onClick={onRecordHere}>{t("Record here")}</Button>
              </li>
            )}
            {onRequest && (
              <li className="el-pv2-step">
                <span className="el-pv2-step__text"><span className="el-body-strong">{t("Request files")}</span>
                  <span className="el-secondary">{t("Send a link; voice notes and files people send land here.")}</span></span>
                <Button icon={Icons.RequestFilesIcon} onClick={onRequest}>{t("Request files")}</Button>
              </li>
            )}
            {onRules && (
              <li className="el-pv2-step">
                <span className="el-pv2-step__text"><span className="el-body-strong">{t("Add a filing rule")}</span>
                  <span className="el-secondary">{t("Calls that match a rule go into this project by themselves.")}</span></span>
                <Button onClick={onRules}>{t("Add a filing rule")}</Button>
              </li>
            )}
          </ol>
        </section>
      )}

      {summary && (
        <section className="el-group" aria-labelledby="el-pv2-summary">
          <h2 className="el-caption el-body-strong el-group__title" id="el-pv2-summary">{t("Summary")}</h2>
          <Card className="el-form el-pv2-summary">
            {summary.whatItIs && <p className="el-pv2-summary__what" dir="auto">{summary.whatItIs}</p>}
            {summary.openItems.length > 0 && (
              <div>
                <h3 className="el-caption el-body-strong el-secondary">{t("Open questions")}</h3>
                <ul className="el-pv2-overview__items">{summary.openItems.map((l) => <Line key={l.id} line={l} onOpenRecording={onOpenRecording} />)}</ul>
              </div>
            )}
            {summary.decisions.length > 0 && (
              <div>
                <h3 className="el-caption el-body-strong el-secondary">{t("Decisions")}</h3>
                <ul className="el-pv2-overview__items">{summary.decisions.map((l) => <Line key={l.id} line={l} date onOpenRecording={onOpenRecording} />)}</ul>
              </div>
            )}
          </Card>
        </section>
      )}

      {onAsk && (
        <form className="el-pv2-ask" onSubmit={ask}>
          <TextField label={t("Ask anything about this project")} value={question} dir={fieldDir(question, t("What did we agree on the delivery date?"))}
            placeholder={t("What did we agree on the delivery date?")} onChange={(e) => setQuestion(e.target.value)} />
          <Button type="submit" icon={Icons.SendIcon} disabled={!question.trim()}>{t("Ask")}</Button>
        </form>
      )}

      {recent && recent.length > 0 && (
        <section className="el-group" aria-labelledby="el-pv2-recent">
          <div className="el-group__head">
            <h2 className="el-caption el-body-strong el-group__title" id="el-pv2-recent">{t("Recent")}</h2>
            <Button size="sm" variant="quiet" onClick={onRecordings}>{t("View all")}</Button>
          </div>
          <List label={t("Recent")}>
            {recent.slice(0, OVERVIEW_MAX).map((item) => (
              <RecordingRow key={item.id} item={item} r={rowModel(item, undefined, summaryFor ? summaryFor(item) : item.transcript?.views)} compact={false} choosing={false} picked={false}
                labels={rowLabels(item, labelsByKey, labelsV2)} labelChips={labelsV2}
                recovered={null} again={again?.(item)} onContextMenu={() => undefined} onPointerDown={() => undefined} onClick={() => onOpenRecording(item.id)} />
            ))}
          </List>
        </section>
      )}
    </div>
  );
}
