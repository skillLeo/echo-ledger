// Settings › Storage in the new look, Settings' own row (like a phone's "Storage and data"): the account's storage from
// the server in its parts (StorageSpaceRows), then, after Free up space, Keep recordings for (RET-01, `retention`) and
// today's data (SecuritySettings.tsx): how many recordings, how long the plan keeps them, and how long Trash keeps a
// deleted one (the server's setting, from the core; the server's default from an older one, lib/trash.ts). An older
// server without storage keeps today's page: what is stored against the plan's limit, then those rows.
import { useEffect, useState, type ReactNode } from "react";
import { api, errorMessage, type StorageInfo } from "../../../lib/ipc";
import { fillWidth } from "../../../lib/motion";
import { setting, titleV2 } from "../../../lib/settingsRegistry";
import { useTrashKeepHours } from "../../../lib/trash";
import { count } from "../../../lib/format";
import { trashTime } from "../../library/model";
import { storageValue } from "../../../views/main/SecuritySettings";
import { ListRow } from "../../components";
import { StorageSpaceRows } from "../../storage/StorageSpaceRows";
import { Group } from "./rows";
import { keptTime } from "../../../lib/storage";
import { lineDir, t, tc } from "../../../i18n";

/** "1 year", "2 years", "30 days". */
export function retentionWords(days: number): string {
  // 0: nothing is deleted (Never delete, STO-A).
  if (days <= 0) return t("Until you delete them");
  return keptTime(days);
}

/**
 * `retention`: Keep recordings for (STO-A, RET-01: RetentionV2's group) once the account says it; it says and changes the
 * days in place of the Recordings kept row, after Free up space (or after today's rows on an older server).
 * `onTrash`: opens the Library's Trash from its row; without it (a window with no such place) the row only says the time.
 */
export function StoragePageV2({ limitBytes = null, retention = null, onTrash }: { limitBytes?: number | null; retention?: ReactNode; onTrash?: () => void }) {
  const [info, setInfo] = useState<StorageInfo | null>(null);
  const [error, setError] = useState<string | null>(null);
  const trashHours = useTrashKeepHours();
  useEffect(() => {
    api.storage().then(setInfo, (e) => setError(errorMessage(e)));
  }, []);
  const percent = info && limitBytes ? Math.min(100, Math.round((info.recordings_bytes / limitBytes) * 100)) : null;
  const tone = percent === null ? "" : percent >= 100 ? "full" : percent >= 80 ? "warn" : "";
  const used = info ? storageValue(info.recordings_bytes, limitBytes) : t("Checking…");
  // With Keep recordings for above (its own note says what is kept), Trash's note as on the web; else today's whole note.
  const footer = <>
    <p>{retention
      ? t("Trash keeps them for :trash, so you can still bring them back. After that they are erased for good.", { trash: trashTime(trashHours) })
      : t("Recordings are deleted after the time your plan keeps them, unless you keep them or their project does. Deleted recordings stay in Trash for :time.", { time: trashTime(trashHours) })}</p>
    {error && <p className="el-field__error" role="alert">{error}</p>}
  </>;
  const keptRows = <>
    <ListRow compact anchor="storage.count" title={setting("storage.count").title}
      value={info ? tc(":count recording|:count recordings", info.recordings_count, { count: count(info.recordings_count) }) : undefined} />
    {!retention && <ListRow compact anchor="storage.retention" title={setting("storage.retention").title} value={info ? retentionWords(info.retention_days) : undefined} />}
    <ListRow compact anchor="storage.bin" title={titleV2(setting("storage.bin"))} value={trashTime(trashHours)} chevron={!!onTrash} onClick={onTrash} />
  </>;
  // The account's storage (STO-C) from a server that says it, with these rows after Free up space; today's page from an older one.
  return (
    <StorageSpaceRows kept={<>{retention}<Group part="kept" footer={footer}>{keptRows}</Group></>} fallback={
      <>
        <Group footer={footer}>
          <ListRow compact anchor="storage.used" title={setting("storage.used").title}
            value={<span className={tone ? `el-storage-value el-storage-value--${tone}` : "el-storage-value"} dir={lineDir(used)}>{used}</span>}
            meta={percent !== null ? (
              <span className={`el-meter el-meter--wide${tone ? ` el-meter--${tone}` : ""}`} role="meter" aria-label={t("Storage, :value used", { value: used })} aria-valuemin={0} aria-valuemax={100} aria-valuenow={percent}>
                <span className="el-meter__fill" style={fillWidth(percent / 100)} />
              </span>
            ) : undefined} />
          {keptRows}
        </Group>
        {retention}
      </>
    } />
  );
}
