// Settings › Storage (STO-C, PLAN_STORAGE §2), the page of its own row in Settings, in this order: what is used against
// the total (or Unlimited) with what uses it (Audio · Screen moments · Files · Trash) and about how many hours of calls
// are left; the plan (with bonus and added storage) and Change plan; Extra storage (the add-ons running and to come, and
// Get more storage); Free up space and what waits on this computer; how long recordings are kept (the page's own rows,
// `kept`); and how the safety net keeps new recordings on this computer while the storage is full. On a server without
// storage (contract before 2.0.0-al) the page's earlier rows show instead.
import { useEffect, useId, useState, type ReactNode } from "react";
import { api, type StorageAddon, type StorageHeld, type StorageSpace } from "../../lib/ipc";
import { useEntitlements } from "../../lib/entitlements";
import {
  fillOf, getMoreLabel, heldLine, hoursLeftLine, levelOf, openFreeUp, safetyNetLine, sizeText, toneOf, unlimited, usedLine, usedPercentLine, useStorageSpace,
} from "../../lib/storage";
import { Button, ListRow, SkeletonRow } from "../components";
import { Group } from "../settings/pages/rows";
import { openChangePlanFrom, openGetMore } from "./getMore";
import { rowDateWithYear } from "../../lib/format";
import { lineDir, t, useLanguage } from "../../i18n";
import "./storage.css";

const PARTS = ["audio", "screens", "files", "trash"] as const;

/** What each part of the storage is called. */
function partName(part: (typeof PARTS)[number]): string {
  switch (part) {
    case "audio": return t("Audio");
    case "screens": return t("Screen moments");
    case "files": return t("Files");
    case "trash": return t("Trash");
  }
}

/** The page's parts, or `fallback` (the page's earlier rows) when the server has no storage to say. */
export function StorageSpaceRows({ fallback, kept }: { fallback: ReactNode; kept?: ReactNode }) {
  useLanguage();
  const { space, held } = useStorageSpace();
  if (space === undefined) return <><Group part="usage"><li className="el-storage-loading"><SkeletonRow end={false} /></li></Group>{kept}</>;
  if (space === null) return <>{fallback}</>;
  return <StorageSpaceView space={space} held={held} kept={kept} />;
}

/** The add-ons still to start (GET /api/v1/storage/addons `upcoming`); none from an older server. */
function useUpcomingAddons(): StorageAddon[] {
  const [upcoming, setUpcoming] = useState<StorageAddon[]>([]);
  useEffect(() => {
    let live = true;
    api.storageAddons().then((a) => live && setUpcoming(a?.upcoming ?? []), () => undefined);
    return () => {
      live = false;
    };
  }, []);
  return upcoming;
}

/** An add-on's row: as the server names it ("+5 GB"), with the day it ends, or for one to come the day it starts. */
function AddonRow({ addon, upcoming }: { addon: StorageAddon; upcoming?: boolean }) {
  const day = upcoming ? addon.starts_at : addon.ends_at;
  return (
    <ListRow compact title={addon.name?.trim() || `+${sizeText(addon.bytes)}`}
      value={day ? upcoming ? t("From :from", { from: rowDateWithYear(day) }) : t("Until :date", { date: rowDateWithYear(day) }) : undefined} />
  );
}

/** The page for a storage answer (its own component so tests and pictures can give it one); `kept`: the retention rows. */
export function StorageSpaceView({ space, held, kept }: { space: StorageSpace; held: StorageHeld; kept?: ReactNode }) {
  const entitlements = useEntitlements();
  const upcoming = useUpcomingAddons();
  const usingId = useId();
  const level = levelOf(space);
  const tone = toneOf(space);
  const used = usedLine(space);
  const hours = hoursLeftLine(space);
  const percentLine = usedPercentLine(space);
  const fill = fillOf(space);
  const free = space.total_bytes === null ? 0 : Math.max(0, space.total_bytes - space.used_bytes);
  const running = space.addons ?? [];
  const extras = [
    space.bonus_bytes > 0 ? t("Bonus storage :size", { size: `+${sizeText(space.bonus_bytes)}` }) : null,
    space.addon_bytes > 0 ? t("Extra storage :size", { size: `+${sizeText(space.addon_bytes)}` }) : null,
  ].filter((x): x is string => !!x);
  const planValue = space.plan.storage_bytes === null || unlimited(space)
    ? t(":plan · Unlimited", { plan: space.plan.name })
    : `${space.plan.name} · ${sizeText(space.plan.storage_bytes)}`;
  // Extra storage when the plan takes add-ons (Get more storage) or some are running or to come; else Change plan is the way.
  const getMore = !unlimited(space) && space.addons_allowed;
  const extra = getMore || running.length > 0 || upcoming.length > 0;
  return (
    <>
      <Group part="usage">
        <li className={`el-row el-storage-space${tone ? ` el-storage-space--${tone}` : ""}`} id="setting-storage.used" data-setting="storage.used" tabIndex={-1}
          data-level={level} data-testid="storage-space">
          <div className="el-storage-space__head">
            <span className="el-title-s el-storage-space__used" dir={lineDir(used)}>{used}</span>
            {unlimited(space) && <span className="el-storage-space__unlimited el-secondary">{t("Unlimited")}</span>}
          </div>
          {fill !== null && (
            <div className="el-storage-bar" role="meter" aria-label={t("Storage, :value used", { value: used })} aria-valuemin={0} aria-valuemax={100}
              aria-valuenow={Math.round(fill * 100)}>
              {PARTS.map((key) => space.breakdown[key] > 0 && (
                <span key={key} className={`el-storage-bar__part el-storage-bar__part--${key}`} style={{ flexGrow: space.breakdown[key] }} />
              ))}
              {free > 0 && <span className="el-storage-bar__part el-storage-bar__part--free" style={{ flexGrow: free }} />}
            </div>
          )}
          <h3 className="el-caption el-secondary el-storage-legend__title" id={usingId}>{t("What's using space")}</h3>
          <ul className="el-storage-legend" aria-labelledby={usingId}>
            {PARTS.map((key) => (
              <li key={key} className="el-storage-legend__item">
                <span className={`el-storage-dot el-storage-dot--${key}`} aria-hidden="true" />
                <span>{partName(key)}</span>
                <span className="el-storage-legend__size el-secondary" dir="ltr">{sizeText(space.breakdown[key])}</span>
              </li>
            ))}
          </ul>
          {(hours || percentLine) && (
            <p className="el-caption el-storage-space__lines">
              {percentLine && <span className={`el-storage-space__percent${tone ? ` el-storage-value--${tone}` : ""}`} dir={lineDir(percentLine)}>{percentLine}</span>}
              {hours && <span className="el-secondary" dir={lineDir(hours)}>{hours}</span>}
            </p>
          )}
        </li>
      </Group>
      <Group part="plan">
        <ListRow compact title={t("Plan")} value={planValue} meta={extras.length > 0 ? extras.join(" · ") : undefined}
          control={<Button size="sm" variant="secondary" onClick={() => openChangePlanFrom(entitlements)}>{t("Change plan")}</Button>} />
      </Group>
      {extra && (
        <Group part="extra" title={t("Extra storage")}>
          {running.map((addon, i) => <AddonRow key={addon.id ?? `running-${i}`} addon={addon} />)}
          {upcoming.map((addon, i) => <AddonRow key={addon.id ?? `upcoming-${i}`} addon={addon} upcoming />)}
          {getMore && (
            <li className="el-row el-row--compact el-storage-actions">
              <Button size="sm" variant="secondary" onClick={() => openGetMore(entitlements, space)}>{getMoreLabel(space)}</Button>
            </li>
          )}
        </Group>
      )}
      <Group part="free-up">
        {held.count > 0 && (
          <ListRow compact title={t("Waiting on this computer")} value={heldLine(held)} meta={t("They upload once there's space.")} />
        )}
        <li className="el-row el-row--compact el-storage-actions">
          <Button size="sm" variant={level === "ok" || level === "notice" ? "secondary" : "primary"} onClick={openFreeUp}>{t("Free up space")}</Button>
        </li>
      </Group>
      {kept}
      {!unlimited(space) && <Group part="safety-net"><NoteRow text={safetyNetLine(space)} /></Group>}
    </>
  );
}

/** A row of one sentence that wraps (a row's meta line is cut to one line): the safety net. */
function NoteRow({ text }: { text: string }) {
  return (
    <li className="el-row el-row--compact el-storage-note" data-testid="storage-safety-net">
      <span className="el-row__main">
        <span className="el-caption el-secondary el-storage-note__text" dir={lineDir(text)}>{text}</span>
      </span>
    </li>
  );
}
