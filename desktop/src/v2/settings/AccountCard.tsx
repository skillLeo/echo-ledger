// Settings in the new look (v1.8 P2.5/P2.6): the profile with the plan and Upgrade, the storage numbers (the
// account's from the plan, this computer's free space) and "Switch back to classic" while any redesigned screen is on
// (docs/API.md "Interface flags"). Today's Settings already shows the profile, so the app shows the storage numbers
// and the switch above it; the profile card waits for Settings' own flag (ui_v2.settings).
import { newNames } from "../../i18n/names";
import { useEffect, useState } from "react";
import { api, errorMessage, type Account, type Entitlements, type StorageInfo } from "../../lib/ipc";
import { fileSize, rowDate } from "../../lib/format";
import { goesOnWithOwnKey, openUpgradeSheet, plansAbove, trialOffer, useEntitlements } from "../../lib/entitlements";
import { startTrialInBrowser, trialLine } from "../../lib/trial";
import { Avatar, Badge, Button, Card, EmptyState, Icons, List, ListRow, Loading, Progress, Skeleton, SkeletonRow } from "../components";
import { useDesignSwitch, type UiState } from "../flags";
import { initials } from "./initials";
import { useAvatar } from "../../views/main/AccountFlows";
import { t, tc } from "../../i18n";

export { initials };

/** "212 of 300 minutes used this month"; without a limit, just what was used. */
export function minutesLine(used: number | null | undefined, limit: number | null | undefined): string | null {
  if (used == null) return null;
  const u = Math.round(used);
  // One English form (as the app has always said it); Urdu's two follow the number.
  return limit != null ? tc(":used of :limit minutes used this month", u, { used: u, limit: Math.round(limit) }) : tc(":used minutes used this month", u, { used: u });
}

/** "52 of 120 free minutes left this month" ("free" only on Free); never below zero. */
export function minutesLeftLine(used: number, limit: number, free: boolean): string {
  const max = Math.round(limit);
  const left = Math.max(0, Math.min(max, Math.round(limit - used)));
  return free
    ? tc(":left of :limit free minutes left this month", left, { left, limit: max })
    : tc(":left of :limit minutes left this month", left, { left, limit: max });
}

/**
 * "Live Assist: 12 of 30 minutes left" from the plan's seconds (whole minutes left, never below zero); "Live Assist: No
 * time limit" when the server sends no limit (the super admin); none when it is not in the plan (0) or not sent at all.
 */
export function assistLeftLine(usedSeconds: number | null | undefined, limitSeconds: number | null | undefined): string | null {
  if (limitSeconds === null) return t("Live Assist: No time limit");
  if (limitSeconds === undefined || limitSeconds <= 0) return null;
  const limit = Math.round(limitSeconds / 60);
  const left = Math.max(0, Math.min(limit, Math.floor((limitSeconds - (usedSeconds ?? 0)) / 60)));
  // The Call Assistant's name (ca_names): its own line, with Urdu's two forms (tc() alone chooses).
  if (newNames()) return tc("Call Assistant: :left of :limit minutes left", left, { left, limit });
  return tc("Live Assist: :left of :limit minutes left", left, { left, limit });
}

/** The month's minutes on the card: what is left with the bar on a plan with a limit, only what was used without one. */
function Meter({ entitlements }: { entitlements: Entitlements | null | undefined }) {
  const minutes = entitlements?.limits.monthly_minutes;
  const assist = entitlements?.limits.assist_seconds;
  const assistLine = assistLeftLine(assist?.used, assist?.limit);
  const limited = minutes?.limit != null && minutes.limit > 0;
  const used = Math.max(0, minutes?.used ?? 0);
  const resets = minutes?.resets_at ?? assist?.resets_at ?? null;
  if (!limited) {
    // Unlimited (or no server minutes at all): what was used, and Live Assist's time when it is limited.
    const usage = minutes?.limit == null ? minutesLine(minutes?.used, null) : null;
    if (!usage && !assistLine) return null;
    return (
      <span className="el-profile__meter">
        {usage && <span className="el-caption">{usage}</span>}
        {assistLine && <span className="el-caption el-secondary">{assistLine}</span>}
      </span>
    );
  }
  const left = minutesLeftLine(used, minutes.limit!, entitlements?.plan?.key === "free");
  // As Account & plan's meter says it: amber from 80 %, red with transcription paused once the minutes are used up.
  const share = used / minutes.limit!;
  const tone = share >= 1 ? "full" : share >= 0.8 ? "warn" : undefined;
  return (
    <span className="el-profile__meter" data-testid="profile-meter">
      <span className="el-caption el-body-strong">{left}</span>
      <Progress label={t("Minutes used this month")} value={Math.min(used, minutes.limit!)} max={minutes.limit!} valueText={left} tone={tone} />
      {assistLine && <span className="el-caption">{assistLine}</span>}
      {tone === "full" && goesOnWithOwnKey(entitlements)
        ? <span className="el-caption">{resets ? t("Your own Groq key is used until :date.", { date: rowDate(resets) }) : t("Your own Groq key is used.")}</span>
        : tone === "full"
        ? <span className="el-caption el-profile__paused">{resets ? t("Transcription is paused until :date.", { date: rowDate(resets) }) : t("Transcription is paused.")}</span>
        : resets && <span className="el-caption el-secondary">{t("Resets :date", { date: rowDate(resets) })}</span>}
    </span>
  );
}

/** Who is signed in, the plan with Upgrade and the month's minutes (for Settings in the new look, ui_v2.settings). */
export function AccountCard() {
  const [account, setAccount] = useState<Account | null | undefined>(undefined);
  const [error, setError] = useState<string | null>(null);
  const [attempt, setAttempt] = useState(0);
  const entitlements = useEntitlements();
  // Since 2.0.0-l the person's picture, kept on this computer by its version; the initials without one.
  const picture = useAvatar(account);

  useEffect(() => {
    let live = true;
    setError(null);
    api.account().then((a) => live && setAccount(a)).catch((e) => {
      if (!live) return;
      setAccount(null);
      setError(errorMessage(e));
    });
    return () => {
      live = false;
    };
  }, [attempt]);

  if (account === undefined) {
    return (
      <Loading label={t("Loading your account")}>
        <Card className="el-profile"><Skeleton shape="circle" /><span className="el-profile__who"><Skeleton shape="title" width="medium" /><Skeleton width="long" /></span></Card>
      </Loading>
    );
  }
  if (!account) {
    return (
      <Card className="el-profile-error">
        <EmptyState tone="error" icon={Icons.ErrorIcon} title={t("Your account didn't load")}
          body={error ?? t("Settings on this computer still work. Your plan and profile show once the server answers.")}
          action={<Button onClick={() => setAttempt((n) => n + 1)}>{t("Try again")}</Button>} />
      </Card>
    );
  }

  const plan = entitlements?.plan?.name ?? null;
  const canUpgrade = !!entitlements && plansAbove(entitlements).length > 0;
  // A new account from the app may still start its free trial on the console's trial page (2.0.0-bt): that comes first,
  // and Upgrade stays beside it.
  const offer = trialOffer(entitlements);
  // While it runs, its days left stand under the plan: it costs nothing now, and it ends.
  const trial = trialLine(entitlements?.plan?.trial);
  return (
    <>
      <Card className="el-profile" label={account.name || account.email}>
        <Avatar initials={initials(account.name, account.email)} photo={picture} color={account.avatar_color} seed={account.email} />
        <div className="el-profile__who">
          <span className="el-title-s" dir="auto">{account.name || account.email}</span>
          {account.name && <span className="el-caption el-profile__email">{account.email}</span>}
          {plan && <span className="el-profile__plan"><Badge>{plan}</Badge></span>}
          {trial && <span className="el-caption el-profile__offer" data-testid="trial-line" dir="auto">{trial}</span>}
          {offer && <span className="el-caption el-profile__offer" data-testid="trial-offer">{t("Everything in :plan for :days days. No payment needed.", { plan: offer.plan, days: offer.days })}</span>}
          <Meter entitlements={entitlements} />
        </div>
        {(offer || canUpgrade) && (
          <span className="el-profile__actions">
            {offer && <Button variant="primary" onClick={() => void startTrialInBrowser().catch(() => undefined)}>{t("Start your free trial")}</Button>}
            {canUpgrade && <Button variant={offer ? "secondary" : "primary"} onClick={() => openUpgradeSheet(null, { plan: plansAbove(entitlements)[0]?.key ?? null })}>{t("Upgrade")}</Button>}
          </span>
        )}
      </Card>
    </>
  );
}

/** The storage numbers (v1.8 P2.5): the account's from the plan, this computer's free space, how long recordings stay. */
export function StorageCard() {
  const [storage, setStorage] = useState<StorageInfo | null | undefined>(undefined);
  const entitlements = useEntitlements();
  useEffect(() => {
    let live = true;
    api.storage().then((s) => live && setStorage(s ?? null)).catch(() => live && setStorage(null));
    return () => {
      live = false;
    };
  }, []);
  const stored = entitlements?.limits.storage_bytes;
  const usedBytes = stored?.used ?? storage?.recordings_bytes ?? null;
  if (storage === undefined) {
    return <Loading label={t("Loading storage")}><Card className="el-group__rows"><SkeletonRow end={false} /><SkeletonRow end={false} /></Card></Loading>;
  }
  return (
    <>
      {(usedBytes != null || storage) && (
        <section className="el-group" aria-label={t("Storage")}>
          <h2 className="el-caption el-body-strong el-group__title">{t("Storage")}</h2>
          <Card>
            <List label={t("Storage")} className="el-group__rows">
              {usedBytes != null && (
                <ListRow compact icon={Icons.StorageIcon} iconStyle="plain" title={t("Your recordings")}
                  meta={stored?.limit ? undefined : storage ? tc(":count recordings", storage.recordings_count) : undefined}
                  value={stored?.limit ? t(":used of :limit", { used: fileSize(usedBytes), limit: fileSize(stored.limit) }) : fileSize(usedBytes)} />
              )}
              {stored?.limit && usedBytes != null && (
                <li className="el-group__progress">
                  <Progress label={t("Storage used")} value={usedBytes} max={stored.limit} valueText={t(":used of :limit", { used: fileSize(usedBytes), limit: fileSize(stored.limit) })} />
                </li>
              )}
              {storage?.disk_free_bytes != null && (
                <ListRow compact icon={Icons.ScreenIcon} iconStyle="plain" title={t("Free on this computer")} value={fileSize(storage.disk_free_bytes)} />
              )}
              {storage && (
                <ListRow compact icon={Icons.ClockIcon} iconStyle="plain" title={t("Recordings are kept")}
                  value={storage.retention_days > 0 ? tc(":days days", storage.retention_days, { days: storage.retention_days }) : t("Until you delete them")} />
              )}
            </List>
          </Card>
        </section>
      )}
    </>
  );
}

/** "Switch back to classic" while a redesigned screen is on; "Use the new look" once the person went back. */
export function ClassicSwitch(_props: { state?: UiState; onState?: (next: UiState) => void }) {
  // At the foot of the new design's Settings, as in its Appearance; classic offers the new design from its Appearance.
  const design = useDesignSwitch();
  if (!design.canSwitchBack) return null;
  return (
    <Card className="el-classic" label={t("Look")}>
      <List label={t("Look")}>
        <ListRow compact icon={Icons.AppearanceIcon} iconStyle="plain" title={t("You're using the new design")}
          meta={design.error ?? t("Classic stays available while the new design is finished.")}
          control={<Button size="sm" loading={design.busy} loadingLabel={t("Switching…")} onClick={() => void design.choose("classic")}>{t("Switch back to classic")}</Button>} />
      </List>
    </Card>
  );
}
