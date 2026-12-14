// Settings › Storage's own block (STO-C, PLAN_STORAGE §2): the account's storage from the server, in the page's first
// card. A bar of what is used against the total (or Unlimited), what uses it (Audio · Screen moments · Files · Trash),
// about how many hours of calls are left, the plan (with bonus and added storage), the two actions (Free up space,
// Get more storage or Upgrade), how the safety net keeps new recordings on this computer while the storage is full,
// and what waits here now. On a server without storage (contract before 2.0.0-al) the page's earlier row shows instead.
import { useId, type ReactNode } from "react";
import type { StorageHeld, StorageSpace } from "../../lib/ipc";
import { useEntitlements } from "../../lib/entitlements";
import {
  fillOf, getMoreLabel, heldLine, hoursLeftLine, levelOf, openFreeUp, safetyNetLine, sizeText, toneOf, unlimited, usedLine, usedPercentLine, useStorageSpace,
} from "../../lib/storage";
import { Button, ListRow, SkeletonRow } from "../components";
import { openGetMore } from "./getMore";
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

/** The rows, or `fallback` (the page's earlier row) when the server has no storage to say. */
export function StorageSpaceRows({ fallback }: { fallback: ReactNode }) {
  useLanguage();
  const { space, held } = useStorageSpace();
  if (space === undefined) return <li className="el-storage-loading"><SkeletonRow end={false} /></li>;
  if (space === null) return <>{fallback}</>;
  return <StorageSpaceView space={space} held={held} />;
}

/** The block for a storage answer (its own component so tests and pictures can give it one). */
export function StorageSpaceView({ space, held }: { space: StorageSpace; held: StorageHeld }) {
  const entitlements = useEntitlements();
  const usingId = useId();
  const level = levelOf(space);
  const tone = toneOf(space);
  const used = usedLine(space);
  const hours = hoursLeftLine(space);
  const percentLine = usedPercentLine(space);
  const fill = fillOf(space);
  const free = space.total_bytes === null ? 0 : Math.max(0, space.total_bytes - space.used_bytes);
  const extras = [
    space.bonus_bytes > 0 ? t("Bonus storage :size", { size: `+${sizeText(space.bonus_bytes)}` }) : null,
    space.addon_bytes > 0 ? t("Extra storage :size", { size: `+${sizeText(space.addon_bytes)}` }) : null,
  ].filter((x): x is string => !!x);
  const planValue = space.plan.storage_bytes === null || unlimited(space)
    ? t(":plan · Unlimited", { plan: space.plan.name })
    : `${space.plan.name} · ${sizeText(space.plan.storage_bytes)}`;
  return (
    <>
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
        <div className="el-storage-space__actions">
          <Button size="sm" variant={level === "ok" || level === "notice" ? "secondary" : "primary"} onClick={openFreeUp}>{t("Free up space")}</Button>
          {!unlimited(space) && <Button size="sm" variant="secondary" onClick={() => openGetMore(entitlements, space)}>{getMoreLabel(space)}</Button>}
        </div>
      </li>
      <ListRow compact title={t("Plan")} value={planValue} meta={extras.length > 0 ? extras.join(" · ") : undefined} />
      {/* The running add-ons under it (STO-D), each as the server names it, with the day it ends. */}
      {(space.addons ?? []).map((addon, i) => (
        <ListRow key={addon.id ?? i} compact title={addon.name?.trim() || `+${sizeText(addon.bytes)}`}
          value={addon.ends_at ? t("Until :date", { date: rowDateWithYear(addon.ends_at) }) : undefined} />
      ))}
      {held.count > 0 && (
        <ListRow compact title={t("Waiting on this computer")} value={heldLine(held)} meta={t("They upload once there's space.")} />
      )}
      {!unlimited(space) && <NoteRow text={safetyNetLine(space)} />}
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
