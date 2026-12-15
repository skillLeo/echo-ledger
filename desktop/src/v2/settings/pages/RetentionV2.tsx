// Settings › Storage › Keep recordings for and What to delete (STO-A, contract 2.0.0-al): how long the person's
// recordings are kept and what goes then, kept on the server for the person so the phone, this computer and the web say
// the same. The choices, and which of them the plan leaves out, are the server's (`options`): one it leaves out wears the
// tag of the plan the server names and opens the plans, or says Not available when it names none. A shorter choice
// (or Everything in place of Audio only) first asks the server what it would move to Trash now, and asks the person when
// that is anything.
import { useState } from "react";
import { api, type Account, type Retention, type RetentionPreview, type RetentionScope } from "../../../lib/ipc";
import { replyText, type AccountReply } from "../../../lib/account";
import { openUpgradeSheet, planName, useEntitlements } from "../../../lib/entitlements";
import { fileSize } from "../../../lib/format";
import { setting } from "../../../lib/settingsRegistry";
import { storageChanged } from "../../../lib/storage";
import { Button, Dialog, ListRow, Select, TextField, type SelectOption } from "../../components";
import { Group, type Run } from "./rows";
import { t, tc } from "../../../i18n";

/** The choice values that aren't days: the plan's days (null on the server), Custom…, Never delete (0). */
const PLAN_DEFAULT = "default";
const CUSTOM = "custom";
const NEVER = "0";
/** How many days before anything moves to Trash the server warns (the web's RetentionPolicy::WARN_DAYS). */
const WARN_DAYS = 3;
/** Days as the server takes them for Custom… when it says no range. */
const MOST_DAYS = 3650;

const daysWords = (days: number) => tc(":days days", days, { days });
/** What the row says: the days in use, or Never delete. */
const keptWords = (effective: number | null) => (effective === null ? t("Never delete") : daysWords(effective));
/** A plan as people read it: its name from the plans on offer, else its key with a capital ("business" → "Business"). */
function planWords(key: string, plans: readonly { key: string; name: string }[] | undefined): string {
  return planName(plans?.find((p) => p.key === key) ?? { key, name: key.charAt(0).toUpperCase() + key.slice(1) });
}
/** Days compared: never deleted is the longest. */
const span = (days: number | null) => (days === null ? Infinity : days);

/** The account's `retention` when it can be shown (an older server sends none). 0 days in use means never deleted. */
export function retentionOf(account: Pick<Account, "retention"> | null | undefined): Retention | null {
  const r = account?.retention as Partial<Retention> | null | undefined;
  const whole = (n: unknown): n is number => typeof n === "number" && Number.isInteger(n) && n >= 0;
  const days = (n: unknown) => (whole(n) && n > 0 ? n : null);
  if (!r || typeof r !== "object" || !Array.isArray(r.options)) return null;
  const options = r.options.filter((o) => o && whole(o.days))
    .map((o) => ({ days: o.days, available: o.available === true, lowest_plan: typeof o.lowest_plan === "string" && o.lowest_plan ? o.lowest_plan : null }));
  if (options.length === 0) return null;
  const max = days(r.max_days);
  const custom = r.custom && whole(r.custom.min) && whole(r.custom.max) && r.custom.min >= 1 ? { min: r.custom.min, max: r.custom.max } : { min: 1, max: max ?? MOST_DAYS };
  return {
    days: whole(r.days) ? r.days : null,
    scope: r.scope === "all" ? "all" : "audio",
    effective_days: days(r.effective_days),
    default_days: days(r.default_days),
    max_days: max,
    never_allowed: r.never_allowed === true,
    options,
    custom,
    trash_days: days(r.trash_days),
    trash_hours: days(r.trash_hours),
  };
}

/** What applies once `days` is chosen (null: the plan's; 0: never deleted). */
const effectiveAfter = (r: Retention, days: number | null) => (days === null ? r.default_days : days === 0 ? null : days);

type Change = { days?: number | null; scope?: RetentionScope };
type Asking = { change: Change; effective: number; scope: RetentionScope; preview: RetentionPreview };

export function RetentionGroup({ account, onAccount, run }: { account: Account; onAccount: (a: Account) => void; run: Run }) {
  const entitlements = useEntitlements();
  const [asking, setAsking] = useState<Asking | null>(null);
  const [custom, setCustom] = useState(false);
  const [busy, setBusy] = useState(false);
  const r = retentionOf(account);
  if (!r) return null;
  const keepTitle = setting("storage.retention").title;
  const scopeTitle = setting("storage.retention_scope").title;

  const save = async (change: Change, effective: number | null) => {
    setAsking(null);
    setBusy(true);
    const words = effective === null ? t("Recordings are kept until you delete them.") : t("Keeping recordings for :days days.", { days: effective });
    const reply = await run(async () => {
      const answer = (await api.setRetention(change)) as AccountReply<Retention>;
      if (!answer.ok) throw new Error(replyText(answer));
      return answer;
    }, words);
    setBusy(false);
    if (!reply) return;
    // Settings' Storage row says the person's days (storage's retention_days): read the storage again.
    storageChanged();
    // What shows is the server's answer, never the choice made here; an answer this can't read reads the account again.
    const fresh = retentionOf({ retention: reply.data });
    if (fresh) return onAccount({ ...account, retention: fresh });
    const again = await api.account().catch(() => null);
    if (again) onAccount(again);
  };
  /** Asks the server what would go now; asks the person when that is anything, else saves. */
  const ask = async (change: Change, effective: number, scope: RetentionScope) => {
    setBusy(true);
    const preview = await run(() => api.retentionPreview(effective, scope));
    setBusy(false);
    if (!preview) return;
    if (preview.recordings > 0) setAsking({ change, effective, scope, preview });
    else void save(change, effective);
  };
  const apply = (days: number | null) => {
    const effective = effectiveAfter(r, days);
    if (effective !== null && span(effective) < span(r.effective_days)) void ask({ days }, effective, r.scope);
    else void save({ days }, effective);
  };
  const choose = (next: string) => {
    if (next === CUSTOM) return setCustom(true);
    const days = next === PLAN_DEFAULT ? null : Number(next);
    const option = r.options.find((o) => o.days === days);
    if (option && !option.available) {
      if (option.lowest_plan) openUpgradeSheet(null, { plan: option.lowest_plan });
      return;
    }
    apply(days);
  };
  const chooseScope = (next: string) => {
    const scope: RetentionScope = next === "all" ? "all" : "audio";
    if (scope === r.scope) return;
    if (scope === "all" && r.effective_days !== null) void ask({ scope }, r.effective_days, scope);
    else void save({ scope }, r.effective_days);
  };

  // The server's choices in its order: the days, then Custom…, then Never delete (0).
  const dayOptions = r.options.filter((o) => o.days > 0);
  const never = r.options.find((o) => o.days === 0);
  const listed = (days: number) => dayOptions.some((o) => o.days === days);
  const planDefault = (r.days === null && r.effective_days !== null && !listed(r.effective_days))
    || (r.default_days !== null && !listed(r.default_days));
  const value = r.days !== null
    ? (r.days === 0 ? NEVER : listed(r.days) ? String(r.days) : CUSTOM)
    : r.effective_days === null ? NEVER : listed(r.effective_days) ? String(r.effective_days) : PLAN_DEFAULT;
  /** One server option: open, locked with the plan the server names, or not available. */
  const choice = (o: Retention["options"][number], label: string): SelectOption => {
    if (o.available) return { value: String(o.days), label };
    if (!o.lowest_plan) return { value: String(o.days), label, disabled: true, end: <span className="el-menu__shortcut el-caption" aria-hidden="true">{t("Not available")}</span> };
    const plan = planWords(o.lowest_plan, entitlements?.plans);
    return { value: String(o.days), label, name: t(":title, in :plan", { title: label, plan }), end: <span className="plan-badge static mark" aria-hidden="true">{plan}</span> };
  };
  const options: SelectOption[] = [
    ...(planDefault && r.default_days !== null ? [{ value: PLAN_DEFAULT, label: t("Plan default (:days days)", { days: r.default_days }) }] : []),
    ...dayOptions.map((o) => choice(o, daysWords(o.days))),
    { value: CUSTOM, label: t("Custom…") },
    ...(never ? [choice(never, t("Never delete"))] : []),
  ];
  const scopes: SelectOption[] = [{ value: "audio", label: t("Audio only") }, { value: "all", label: t("Everything") }];
  // Trash's days in words with their singular ("1 day", "7 days"), the server's own number.
  const trash = tc(":count day|:count days", asking?.preview.trash_days ?? r.trash_days ?? 7);

  return (
    <>
      {/* Under it, as on the web: what is never deleted, and the warning before anything moves (RetentionPolicy::WARN_DAYS). */}
      <Group footer={<p>{t("Recordings you keep forever, projects kept forever, and recordings still uploading or transcribing are never deleted automatically.")}{" "}
        {t("We tell you :days days before anything moves to Trash.", { days: WARN_DAYS })}</p>}>
        <ListRow compact anchor="storage.retention" title={keepTitle}
          control={<Select label={keepTitle} hideLabel value={value} options={options} shown={keptWords(r.effective_days)} disabled={busy} onChange={choose} className="el-setting__select" />} />
        <ListRow compact anchor="storage.retention_scope" title={scopeTitle} meta={r.scope === "audio" ? t("Keep transcripts, summaries and screen moments. Recommended.") : undefined}
          control={<Select label={scopeTitle} hideLabel value={r.scope} options={scopes} disabled={busy} onChange={chooseScope} className="el-setting__select" />} />
      </Group>
      {custom && <CustomDays retention={r} title={keepTitle} onClose={() => setCustom(false)} onSave={(days) => { setCustom(false); apply(days); }} />}
      {asking && (
        <Dialog open alert title={t("Keep recordings for :days days?", { days: asking.effective })}
          description={asking.scope === "audio"
            ? tc("The audio of :count recording (:size) moves to Trash at the next daily cleanup, around 03:00, and stays there for :trash.|The audio of :count recordings (:size) moves to Trash at the next daily cleanup, around 03:00, and stays there for :trash.", asking.preview.recordings, { size: fileSize(asking.preview.bytes), trash })
            : tc(":count recording (:size) moves to Trash at the next daily cleanup, around 03:00, and stays there for :trash.|:count recordings (:size) move to Trash at the next daily cleanup, around 03:00, and stay there for :trash.", asking.preview.recordings, { size: fileSize(asking.preview.bytes), trash })}
          onClose={() => setAsking(null)}
          actions={<><Button onClick={() => setAsking(null)}>{t("Cancel")}</Button><Button variant="danger" onClick={() => void save(asking.change, asking.effective)}>{t("Move to Trash")}</Button></>} />
      )}
    </>
  );
}

/** Custom…: a number of days within the plan's range, with what it would delete said as it is typed. */
function CustomDays({ retention: r, title, onClose, onSave }: { retention: Retention; title: string; onClose: () => void; onSave: (days: number) => void }) {
  const range = r.custom ?? { min: 1, max: MOST_DAYS };
  const [typed, setTyped] = useState(() => String(r.days && r.days > 0 ? r.days : r.effective_days ?? ""));
  const days = /^\d+$/.test(typed.trim()) ? Number(typed.trim()) : null;
  const over = days !== null && days > range.max;
  const ok = days !== null && days >= range.min && !over;
  const line = days !== null && days >= range.min && !over
    ? (r.scope === "all" ? t("Recordings older than :days days will be deleted", { days }) : t("Audio of recordings older than :days days will be deleted", { days }))
    : undefined;
  return (
    <Dialog open title={title} onClose={onClose}
      actions={<><Button onClick={onClose}>{t("Cancel")}</Button><Button variant="primary" disabled={!ok} onClick={() => { if (ok) onSave(days); }}>{t("Save")}</Button></>}>
      <form className="el-form el-form--flush" onSubmit={(e) => { e.preventDefault(); if (ok) onSave(days); }}>
        <TextField label={t("Number of days")} type="number" inputMode="numeric" min={range.min} max={range.max} value={typed} onChange={(e) => setTyped(e.target.value)}
          error={over ? t("Up to :max days on your plan", { max: range.max }) : undefined} hint={line} autoFocus />
      </form>
    </Dialog>
  );
}
