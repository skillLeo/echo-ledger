// The storage banner under the title row of every page of the main window (STO-C, PLAN_STORAGE §3): amber at warning
// (it can be hidden for a day, and comes back after 24 hours or as soon as the level rises), red at urgent and at full
// (never hidden). Both carry the same two actions: Free up space and Get more storage (Upgrade when the plan takes no
// storage add-ons). Nothing shows below warning, with Unlimited storage, or on a server without storage. One banner
// shows at a time (BannerSlot): this one is high in the order, as new recordings stop reaching the account when full.
import { useState } from "react";
import type { StorageSpace } from "../../lib/ipc";
import { bannerText, closable, closeBanner, closedBanner, getMoreLabel, levelOf, storageBanner } from "../../lib/storage";
import { useBannerTurn } from "../../components/BannerSlot";
import { Button, Icon, Icons } from "../components";
import { lineDir, t, useLanguage } from "../../i18n";
import "./storage.css";

export function StorageBanner({ space, onFreeUp, onGetMore }: {
  space: StorageSpace | null | undefined;
  onFreeUp: () => void;
  onGetMore: () => void;
}) {
  useLanguage();
  const [closed, setClosed] = useState(closedBanner);
  const banner = space ? storageBanner(space, closed) : null;
  const shown = useBannerTurn("storage", !!banner);
  if (!shown || !banner || !space) return null;
  const text = bannerText(banner, space);
  const tone = banner === "warning" ? "warning" : "danger";
  return (
    <div className={`el-banner el-banner--${tone} el-banner--app el-storage-banner`} role={banner === "warning" ? "status" : "alert"}
      data-testid="storage-banner" data-level={banner}>
      {/* Icon, words, the two actions and ✕ in a row; in a narrow banner the actions go under the words, ✕ stays at the
          top's end (storage.css), so the banner grows with its words in every language and at every width. */}
      <div className="el-storage-banner__body">
      <span className="el-banner__icon el-storage-banner__icon" aria-hidden="true"><Icon icon={Icons.StorageIcon} /></span>
      <span className="el-banner__text el-storage-banner__text" dir={lineDir(text)}>{text}</span>
      <span className="el-banner__actions el-storage-banner__actions">
        <Button size="sm" variant="secondary" onClick={onFreeUp}>{t("Free up space")}</Button>
        <Button size="sm" variant="secondary" onClick={onGetMore}>{getMoreLabel(space)}</Button>
      </span>
      {closable(banner) && (
        <Button size="sm" variant="quiet" icon={Icons.CloseIcon} aria-label={t("Hide for a day")} title={t("Hide for a day")}
          onClick={() => setClosed(closeBanner(levelOf(space)))} className="el-storage-banner__close" />
      )}
      </div>
    </div>
  );
}
