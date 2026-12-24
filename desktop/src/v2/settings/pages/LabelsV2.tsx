// Settings › Labels (LABELS.md 1–4, flag labels_v2, contract 2.0.0-ce): the person's labels with their icon, colour and
// how many recordings each is on; Edit opens the label editor, Delete asks first and can be undone for a few seconds;
// New label; and the suggested labels (Urgent, Pending, In progress, Follow up, Done), added only where missing. The
// same labels as the sidebar's, live (lists.tsx useLists). Every word is the window's language; names are the person's.
import { useState } from "react";
import { errorMessage, type ListItem } from "../../../lib/ipc";
import { api } from "../../../lib/ipc";
import { lineDir, t, tc, useLanguage } from "../../../i18n";
import { Button, Card, Dialog, Icons, LabelMark, ListRow, Toast, ToastRegion } from "../../components";
import { reservedNames, useLists } from "../../library/lists";
import { LabelEditor } from "../../labels/LabelEditor";
import { deleteLabel, deleteQuestion, restoreLabel, saveLabel } from "../../labels/labelActions";
import { Group, PageLoading, SectionTitle } from "./rows";

type Said = { id: number; text: string; error?: boolean; undo?: ListItem };

export function LabelsPageV2() {
  useLanguage();
  const { lists, setLists } = useLists();
  const [editing, setEditing] = useState<ListItem | "new" | null>(null);
  const [deleting, setDeleting] = useState<ListItem | null>(null);
  const [busy, setBusy] = useState(false);
  const [said, setSaid] = useState<Said | null>(null);
  // A problem is said as one (`error` true); a delete that can be undone carries its label for Undo.
  const say = (text: string, error = false, undo?: ListItem) => setSaid({ id: Date.now(), text, error, undo });
  if (lists === null) return <PageLoading />;
  const all = lists;
  const reserved = reservedNames();

  const suggest = async () => {
    setBusy(true);
    try {
      const { data, added } = await api.addDefaultLists();
      setLists(data);
      say(added.length ? tc(":count suggested label added|:count suggested labels added", added.length) : t("You already have every suggested label."));
    } catch (e) {
      say(errorMessage(e), true);
    } finally {
      setBusy(false);
    }
  };
  const remove = async (list: ListItem) => {
    setBusy(true);
    try {
      const { undoable } = await deleteLabel(list);
      setLists(all.filter((l) => l.key !== list.key));
      setDeleting(null);
      say(t(":name deleted · its recordings are still in your Library", { name: list.name }), false, undoable ? list : undefined);
    } catch (e) {
      say(errorMessage(e), true);
    } finally {
      setBusy(false);
    }
  };
  const restore = async (list: ListItem) => {
    try {
      const { back, row } = await restoreLabel(list, all);
      setLists(row);
      say(t(":name is back", { name: back.name }));
    } catch (e) {
      say(errorMessage(e), true);
    }
  };
  const question = deleting ? deleteQuestion(deleting, deleting.count ?? 0) : null;

  return (
    <div className="el-labels-page">
      {all.length === 0 ? (
        // None yet: what labels are for, and the two ways to start (a card, not a list: there are no rows).
        <section className="el-group" aria-labelledby="el-labels-page-empty">
          <SectionTitle id="el-labels-page-empty">{t("Labels")}</SectionTitle>
          <Card>
            <div className="el-labels-page__empty">
              <p className="el-labels-page__empty-text">{t("Labels help you sort recordings.")}</p>
              <div className="el-labels-page__actions">
                <Button variant="primary" loading={busy} loadingLabel={t("Adding…")} onClick={() => void suggest()}>{t("Add suggested labels")}</Button>
                <Button icon={Icons.PlusIcon} onClick={() => setEditing("new")}>{t("New label")}</Button>
              </div>
            </div>
          </Card>
        </section>
      ) : (
        <Group title={t("Your labels")} footer={t("Drag labels in the sidebar to change their order.")}>
          {all.map((l) => (
            <ListRow key={l.key} compact iconStyle="plain"
              leading={<span className="el-row__leading el-labels-page__mark"><LabelMark name={l.name} colour={l.color} icon={l.icon} decorative /></span>}
              title={<span dir={lineDir(l.name)}>{l.name}</span>}
              meta={tc(":count recording|:count recordings", l.count ?? 0)}
              control={
                <div className="el-labels-page__row-actions">
                  <Button size="sm" onClick={() => setEditing(l)} aria-label={t("Edit :name", { name: l.name })}>{t("Edit")}</Button>
                  <Button size="sm" variant="quiet" icon={Icons.TrashIcon} aria-label={t("Delete :name", { name: l.name })} title={t("Delete :name", { name: l.name })}
                    onClick={() => setDeleting(l)} />
                </div>
              } />
          ))}
        </Group>
      )}
      {all.length > 0 && (
        <div className="el-labels-page__actions">
          <Button icon={Icons.PlusIcon} onClick={() => setEditing("new")}>{t("New label")}</Button>
          <Button variant="quiet" loading={busy} loadingLabel={t("Adding…")} onClick={() => void suggest()}>{t("Restore default labels")}</Button>
        </div>
      )}
      <p className="el-labels-page__note el-caption el-secondary">
        {t("Restore default labels adds Urgent, Pending, In progress, Follow up and Done where you don't have them. Labels you already have stay as they are.")}
      </p>
      {editing && (
        <LabelEditor label={editing === "new" ? null : editing} lists={all} reserved={reserved} onClose={() => setEditing(null)}
          onSave={async (fields) => {
            const { saved, row } = await saveLabel(fields, editing === "new" ? null : editing, all);
            setLists(row);
            setEditing(null);
            if (saved) say(editing === "new" ? t(":name added", { name: saved.name }) : t("Saved"));
          }} />
      )}
      <Dialog open={!!deleting} alert title={question?.title ?? ""} description={question?.body} onClose={() => setDeleting(null)} closeLabel={t("Close")}
        actions={<><Button onClick={() => setDeleting(null)}>{t("Cancel")}</Button><Button variant="danger" loading={busy} loadingLabel={t("Deleting…")} onClick={() => deleting && void remove(deleting)}>{t("Delete")}</Button></>} />
      <ToastRegion>
        {said && (
          <Toast key={said.id} message={said.text} error={said.error} onClose={() => setSaid(null)}
            {...(said.undo ? { actionLabel: t("Undo"), onAction: () => void restore(said.undo!) } : { undo: false })} />
        )}
      </ToastRegion>
    </div>
  );
}
