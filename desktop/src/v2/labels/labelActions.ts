// What the label editor's Create and Save, Delete and Undo do (labels_v2, contract 2.0.0-ce), the same from the
// sidebar's Labels and from Settings › Labels: only what changed is sent, a delete says how many recordings it was on,
// and Undo brings the label back with its place and its recordings for as long as the server keeps them (a minute).
import { api, type ListItem } from "../../lib/ipc";
import { t, tc } from "../../i18n";
import { rememberIcon } from "./labelIcons";
import type { LabelFields } from "./LabelEditor";

/** A new label at the end of the row, or the changes to one; the row as it is now, and whether recordings changed. */
export async function saveLabel(fields: LabelFields, list: ListItem | null, all: readonly ListItem[]): Promise<{ saved: ListItem | null; row: ListItem[]; relabelled: boolean }> {
  if (!list) {
    const made = await api.createList(fields.name, fields.color, fields.icon);
    if (fields.icon) rememberIcon(fields.icon);
    return { saved: made, row: [...all, made], relabelled: false };
  }
  const change: { name?: string; color?: string; icon?: string | null } = {};
  if (fields.name !== list.name) change.name = fields.name;
  if (fields.color !== (list.color ?? "").toLowerCase()) change.color = fields.color;
  if (fields.icon !== (list.icon ?? null)) change.icon = fields.icon;
  if (!Object.keys(change).length) return { saved: null, row: [...all], relabelled: false };
  const saved = await api.updateList(list.key, change);
  if (fields.icon && change.icon !== undefined) rememberIcon(fields.icon);
  return { saved, row: all.map((l) => (l.key === list.key ? saved : l)), relabelled: !!(change.name || change.color) };
}

/** The Delete question: its title, and how many recordings the label is on (they stay). */
export function deleteQuestion(list: Pick<ListItem, "name">, count: number): { title: string; body: string } {
  return {
    title: t("Delete “:name”?", { name: list.name }),
    body: count > 0
      ? tc("It's on :count recording. The recording stays; only the label is removed.|It's on :count recordings. The recordings stay; only the label is removed.", count)
      : t("It isn't on any recording."),
  };
}

/** Deletes a label; whether Undo can bring it back (a 2.0.0-ce server says until when). */
export async function deleteLabel(list: ListItem): Promise<{ undoable: boolean }> {
  const gone = await api.deleteList(list.key);
  return { undoable: !!gone && typeof gone === "object" && !!gone.restore_until };
}

/** Undo: the label back in its place and on the recordings that lost it; the row as the server has it now. */
export async function restoreLabel(list: ListItem, all: readonly ListItem[]): Promise<{ back: ListItem; row: ListItem[] }> {
  const { data } = await api.restoreList(list.key);
  const row = (await api.lists()) ?? [...all, data];
  return { back: data, row };
}
