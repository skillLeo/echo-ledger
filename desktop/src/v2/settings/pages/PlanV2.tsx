// Settings › Plan & usage in the new look, with today's data and rules (Upgrade.tsx): the plan with its one main
// button, an open or recent upgrade request stage by stage, this month's meters, what the plan includes and every
// feature, the plans above it, the plans below it (since 2.0.0-ap, through Change plan, which says what changes first),
// and payments. Buying goes through today's upgrade flow (openUpgradeSheet).
import { useEffect, useState, type ReactNode } from "react";
import { api, errorMessage, type Entitlements, type LimitEntitlement, type UpgradeRequest } from "../../../lib/ipc";
import {
  afterTrial, featureWords, freeLine, goesOnWithOwnKey, isLocked, isTopPlan, monthlyPrice, noteUpgradeRequest, offeredFreeLine, openRequest, openUpgradeSheet, planDescription, planName, plansAbove, plansBelow, priceText, refreshEntitlements, refreshUpgradeRequest,
  requestStage,
} from "../../../lib/entitlements";
import { keepStop, nextLine, openChangePlan } from "../../../lib/planChange";
import { trialLine } from "../../../lib/trial";
import { CancelChange } from "../../plan/CancelChange";
import { count, formatTime, rowDate, rowDateWithYear, rupees, sentenceDate } from "../../../lib/format";
import { fillWidth } from "../../../lib/motion";
import { setting } from "../../../lib/settingsRegistry";
import { longDate } from "../../../views/main/AccountSettings";
import { canUpgrade, dismissRequest, limitText, percentOf, planHighlights, planMoveCancelled, planMoveWaiting, requestShown, usageText } from "../../../views/main/Upgrade";
import { Badge, Banner, Button, Card, Dialog, Icons, ListRow } from "../../components";
import { Group, SectionTitle, type Run } from "./rows";
import { dateLocale, isolate, isRtl, language, lineDir, t, tc, withParts } from "../../../i18n";

/** The meters under Transcription: the limit, its name in the window's language, the row's id. */
const meters = (): readonly (readonly [string, string, string])[] => [
  ["storage_bytes", t("Storage"), "plan.usage.storage"],
  ["devices", t("Devices"), "plan.usage.devices"],
  ["seats", t("Team members"), "plan.usage.members"],
];

/**
 * "You've used 85% of your minutes.": what a meter at 80 % says, its words for each limit (minutes, storage, devices,
 * daily uploads; a team's seats never block, so never warn). `upgrade`: with the word Upgrade in its place (withParts).
 */
function usedLine(limitKey: string, percent: number, resets: string | null, upgrade: boolean): string {
  const date = resets ? rowDate(resets) : null;
  if (limitKey === "monthly_minutes") {
    if (upgrade) return date ? t("You've used :percent% of your minutes. :upgrade or wait until :date.", { percent, date }) : t("You've used :percent% of your minutes. :upgrade.", { percent });
    return date ? t("You've used :percent% of your minutes. They reset on :date.", { percent, date }) : t("You've used :percent% of your minutes.", { percent });
  }
  if (limitKey === "storage_bytes") return upgrade ? t("You've used :percent% of your storage. :upgrade.", { percent }) : t("You've used :percent% of your storage.", { percent });
  if (limitKey === "devices") return upgrade ? t("You've used :percent% of your devices. :upgrade.", { percent }) : t("You've used :percent% of your devices.", { percent });
  // D-230: the uploads a day are uploads (they were called team members).
  if (limitKey === "uploads_per_day") return upgrade ? t("You've used :percent% of your daily uploads. :upgrade.", { percent }) : t("You've used :percent% of your daily uploads.", { percent });
  return upgrade ? t("You've used :percent% of your team members. :upgrade.", { percent }) : t("You've used :percent% of your team members.", { percent });
}

/**
 * A plan's price as this page says it: the server's words in English; in another language the app's own, from the
 * amount when the server gives it, as the upgrade sheet says it.
 */
function planPrice(plan: Parameters<typeof priceText>[0]): string | null {
  return monthlyPrice(plan);
}

/** The month's minutes left, never below zero; none without a monthly limit (that row says the minutes used). */
function minutesLeft(limitKey: string, limit: LimitEntitlement): number | null {
  return limitKey === "monthly_minutes" && limit.limit ? Math.max(0, limit.limit - (limit.used ?? 0)) : null;
}

/**
 * The meter's value said in full for a screen reader, the row's minutes as "minutes" (it shows "min"): "370 of 600 minutes
 * left", "230 minutes used"; the others as the row shows them, "120 MB of 1 GB used".
 */
function spokenUsage(label: string, limitKey: string, limit: LimitEntitlement, shown: string, date: string | null): string {
  const left = minutesLeft(limitKey, limit);
  if (left !== null) {
    const value = tc(":left of :limit minutes left", left, { left: count(left), limit: count(limit.limit!) });
    return date ? t(":label, :value, resets :date.", { label, value, date }) : t(":label, :value.", { label, value });
  }
  const value = limitKey === "monthly_minutes" ? tc(":used minutes", limit.used ?? 0, { used: count(limit.used ?? 0) }) : shown;
  return date ? t(":label, :value used, resets :date.", { label, value, date }) : t(":label, :value used.", { label, value });
}

/** "1 December" for a sentence: English as it always was (the sentence date without its year); in Urdu its own. */
function dayAndMonth(iso: string): string {
  if (language() === "en") return sentenceDate(iso).replace(/ \d{4}$/, "");
  return new Date(iso.length === 10 ? `${iso}T00:00:00` : iso).toLocaleDateString(dateLocale(), { day: "numeric", month: "long" });
}

/** A word inside a sentence that acts ("upgrade"). */
function InlineAction({ children, onClick }: { children: ReactNode; onClick?: () => void }) {
  return <button type="button" className="el-inline-action" onClick={onClick}>{children}</button>;
}

/**
 * A line of the page's own words, in the direction of its words (lineDir): in Urdu "Pro پلان" starts with the plan's name
 * in its isolate, which the browsers' dir="auto" would read as left to right. English: dir="auto", as before.
 */
function Line({ text, className }: { text: string; className?: string }) {
  return <p dir={lineDir(text)} className={className}>{text}</p>;
}

/** One meter: "370 of 600 min left" or "120 MB of 1 GB", the bar of what is used (amber from 80 %, red when full) and its line. */
function MeterRow({ id, label, limitKey, limit, quiet, onUpgrade, keyGoesOn = false }: {
  id: string; label: string; limitKey: string; limit: LimitEntitlement; quiet: boolean; onUpgrade?: () => void;
  /** The minutes' own: once they are used up the person's key is used, so nothing is paused (goesOnWithOwnKey). */
  keyGoesOn?: boolean;
}) {
  const share = percentOf(limit);
  const percent = share ?? 0;
  const blocks = limitKey !== "seats";
  const tone = percent >= 100 && blocks ? "full" : percent >= 80 ? "warn" : "";
  const left = minutesLeft(limitKey, limit);
  const text = left === null ? usageText(limitKey, limit) : t(":left of :limit min left", { left: count(left), limit: count(limit.limit!) });
  const resets = limitKey === "monthly_minutes" && limit.resets_at ? limit.resets_at : null;
  // The line's words (its direction is theirs: lineDir), and the line, with the word Upgrade as a button in it.
  let words: string | null = share === null ? (limitKey === "monthly_minutes" ? t("No monthly limit") : null) : resets ? t("Resets :date", { date: rowDate(resets) }) : null;
  let action: ReactNode = null;
  if (percent >= 100 && blocks) {
    words = limitKey === "monthly_minutes" && keyGoesOn ? (resets ? t("Your own Groq key is used until :date.", { date: rowDate(resets) }) : t("Your own Groq key is used."))
      : limitKey === "monthly_minutes" ? (resets ? t("Transcription is paused until :date.", { date: rowDate(resets) }) : t("Transcription is paused."))
      : limitKey === "storage_bytes" ? (quiet ? t("New recordings can't upload until you free up space.") : t("New recordings can't upload until you free up space or :upgrade."))
        : limitKey === "devices" ? t("Sign out a device to add another.") : null;
    if (limitKey === "storage_bytes" && !quiet) action = <InlineAction onClick={onUpgrade}>{t("upgrade")}</InlineAction>;
  } else if (percent >= 80 && blocks) {
    words = usedLine(limitKey, percent, resets, !quiet && !!onUpgrade);
    if (!quiet && onUpgrade) action = <InlineAction onClick={onUpgrade}>{t("plan_context.upgrade")}</InlineAction>;
  }
  const line: ReactNode = words !== null && action ? withParts(words, { upgrade: action }) : words;
  const spoken = spokenUsage(label, limitKey, limit, text, resets && share !== null ? dayAndMonth(resets) : null);
  return (
    <li className="el-row el-row--compact el-meter-row" id={`setting-${id}`} data-setting={id} tabIndex={-1} data-testid={`meter-${limitKey}`}>
      <span className="el-meter-row__line">
        <span className="el-row__title">{label}</span>
        {/* "370 of 600 min left" left to right in English; in Urdu its own words' direction (":limit میں سے :left"). */}
        <span className={`el-meter-row__value${tone ? ` el-storage-value--${tone}` : ""}`} dir={isRtl() ? lineDir(text) : "ltr"}>{text}</span>
      </span>
      {share !== null
        ? <span className={`el-meter el-meter--wide${tone ? ` el-meter--${tone}` : ""}`} role="meter" aria-label={spoken} aria-valuemin={0} aria-valuemax={100} aria-valuenow={percent}>
          <span className="el-meter__fill" style={fillWidth(percent / 100)} />
        </span>
        : <span className="el-visually-hidden">{spoken}</span>}
      {line && <span className={`el-caption ${tone ? `el-storage-value--${tone}` : "el-secondary"}`} dir={lineDir(words)}>{line}</span>}
    </li>
  );
}

/** The request's card, stage by stage, with today's words and buttons. */
function RequestCardV2({ e, request, onOpen, onPay, onReceipt, onCancel, onAgain, onDismiss }: {
  e: Entitlements; request: UpgradeRequest; onOpen: () => void; onPay: () => void; onReceipt: () => void; onCancel: () => void; onAgain?: () => void; onDismiss: () => void;
}) {
  const stage = requestStage(request);
  const name = planName(e.plans.find((p) => p.key === request.plan) ?? { key: request.plan, name: "" });
  const amount = request.amount_due_pkr ? rupees(request.amount_due_pkr) : request.amount_due ?? null;
  const until = request.approved_until ?? e.plan?.expires_at ?? null;
  const paidAt = request.payment?.paid_at ?? request.timeline?.find((step) => step.step === "receipt_sent")?.at ?? null;
  const send = request.reference_code
    ? t("Send :amount to the account shown in Payment details (bank transfer or JazzCash), then add a screenshot of the receipt. Reference :reference.", { amount: amount ?? t("the amount") })
    : t("Send :amount to the account shown in Payment details (bank transfer or JazzCash), then add a screenshot of the receipt.", { amount: amount ?? t("the amount") });
  const received = paidAt ? `${t("We got your receipt on :date at :time.", { date: rowDate(paidAt), time: formatTime(new Date(paidAt)) })} ` : "";
  // The server's sentence about when receipts are checked, in the window's language when known, else in its own isolate so
  // an English sentence after the Urdu one keeps its full stop where it belongs.
  const hours = request.payment?.review_hours;
  const review = hours ? (t(hours) === hours && isRtl() ? isolate(hours) : t(hours)) : t("We check receipts every day.");
  const thanks = until ? t("Thank you. :plan is on until :date.", { plan: name, date: sentenceDate(until) }) : t("Thank you. :plan is on.", { plan: name });
  type Shape = { title: string; tag: string; tone?: "warning" | "success"; body: ReactNode; primary?: [string, () => void]; secondary?: [string, () => void, boolean?] };
  const cards: Record<string, Shape> = {
    awaiting_payment: {
      title: t(":plan requested", { plan: name }), tag: t("Waiting for payment"),
      body: <p dir={lineDir(send)}>{request.reference_code ? withParts(send, { reference: <span className="el-mono" data-ptr="text" dir="ltr">{request.reference_code}</span> }) : send}</p>,
      primary: [t("Payment details"), onPay], secondary: [t("Cancel request"), onCancel, true],
    },
    in_review: {
      title: t("Checking your payment"), tag: t("In review"),
      body: <p dir={lineDir(`${received}${review}`)}>{received}{review}</p>,
      primary: [t("View request"), onOpen],
    },
    needs_receipt: {
      title: t("We need another receipt"), tag: t("Action needed"), tone: "warning",
      body: <>{request.payment?.proof_request?.note && <p dir="auto" className="el-pre-line">{request.payment.proof_request.note}</p>}<p dir={lineDir(t("Your request is still open. You don't need to pay again."))}>{t("Your request is still open. You don't need to pay again.")}</p></>,
      primary: [t("Add receipt"), onReceipt], secondary: [t("Payment details"), onPay],
    },
    declined: {
      title: t("We couldn't confirm your payment"), tag: t("Not approved"),
      body: <>{request.reply && <p dir="auto" className="el-pre-line">{request.reply}</p>}<p dir={lineDir(t("If you've paid, reply to our email with your transaction ID and we'll look again."))}>{t("If you've paid, reply to our email with your transaction ID and we'll look again.")}</p></>,
      primary: onAgain ? [t("Request again"), onAgain] : undefined, secondary: [t("Dismiss"), onDismiss],
    },
    approved: {
      title: t("You're on :plan", { plan: name }), tag: t("Approved"), tone: "success",
      body: <p dir={lineDir(thanks)}>{thanks}</p>,
      secondary: [t("Dismiss"), onDismiss],
    },
  };
  // A plan change waiting to start, or cancelled before it did (2.0.0-ap): the web's words, not a payment's.
  if (planMoveWaiting(request) && request.starts_at) {
    const body = t("Your plan stays as it is until then. Nothing is deleted.");
    cards.approved = { ...cards.approved, title: t("You move to :plan on :date", { plan: name, date: sentenceDate(request.starts_at) }), body: <p dir={lineDir(body)}>{body}</p> };
  }
  const staffReply = request.reply && request.reply !== "Cancelled by you" ? request.reply : null;
  const stayed = t("You stay on your plan. Nothing is deleted.");
  const card: Shape | undefined = planMoveCancelled(request)
    ? { title: t("Your move to :plan is cancelled", { plan: name }), tag: t("Cancelled"),
      body: staffReply ? <p dir="auto" className="el-pre-line">{staffReply}</p> : <p dir={lineDir(stayed)}>{stayed}</p>, secondary: [t("Dismiss"), onDismiss] }
    : stage ? cards[stage] : undefined;
  if (!card) return null;
  return (
    <section className="el-group" data-testid="upgrade-request" data-stage={stage} id="setting-plan.request" data-setting="plan.request" tabIndex={-1}>
      <Card>
        <div className="el-plan-card" role="status">
          {/* Named by what it shows (the title, then the stage), so the spoken name starts with the visible words; the two
              apart (a space the row's flex doesn't draw), never one word run together. */}
          <button type="button" className="el-plan-card__head el-plan-card__head--link" onClick={onOpen}
            aria-label={t(":title, :status. Opens the request", { title: card.title, status: card.tag })}>
            <span className="el-title-s">{card.title}</span>{" "}
            <Badge tone={card.tone}>{card.tag}</Badge>
          </button>
          <div className="el-plan-card__body el-secondary">{card.body}</div>
          {(card.primary || card.secondary) && (
            <div className="el-plan-card__actions">
              {card.primary && <Button variant="primary" onClick={card.primary[1]}>{card.primary[0]}</Button>}
              {card.secondary && <Button variant={card.secondary[2] ? "danger" : "quiet"} onClick={card.secondary[1]}>{card.secondary[0]}</Button>}
            </div>
          )}
        </div>
      </Card>
    </section>
  );
}

/** Every feature: Free | Pro | Business, a tick where a plan has one, limits as values. */
function FeatureTable({ e }: { e: Entitlements }) {
  // Plan names are names (LEAD 23): Free as written, in every language, and marked so (translate="no").
  const freeName = planName(e.plan?.key === "free" ? e.plan : { key: "free", name: "" });
  const columns: { key: string; name: string; has: (f: string) => boolean; limits: Record<string, number | null | undefined> }[] = [
    { key: "free", name: freeName, has: (f) => e.features[f]?.cost !== "paid", limits: e.plan?.key === "free" ? Object.fromEntries(Object.entries(e.limits).map(([k, v]) => [k, v.limit])) : {} },
    ...e.plans.filter((p) => p.key !== "free").map((p) => ({ key: p.key, name: planName(p), has: (f: string) => p.features.includes(f) || e.features[f]?.cost !== "paid", limits: p.limits })),
  ];
  const limits = ["storage_bytes", "retention_days", "devices", "max_file_minutes", "uploads_per_day"].filter((k) => columns.some((c) => c.limits[k] !== undefined));
  const limitName: Record<string, string> = { storage_bytes: t("Storage"), retention_days: t("Recordings kept"), devices: t("Devices"), max_file_minutes: t("Longest recording"), uploads_per_day: t("Uploads a day") };
  return (
    <section className="el-group">
      <Card>
        <div className="el-table-wrap">
          <table className="el-table" aria-label={t("Every feature")} data-testid="all-features">
            <thead><tr><th scope="col"><span className="el-visually-hidden">{t("Feature")}</span></th>{columns.map((c) => <th key={c.key} scope="col"><bdi translate="no">{c.name}</bdi>{c.key === e.plan?.key && <span className="el-secondary"> {t("(yours)")}</span>}</th>)}</tr></thead>
            <tbody>
              {Object.keys(e.features).map((f) => (
                <tr key={f} data-testid={`feature-${f}`}>
                  <th scope="row">{featureWords(e, f).name}</th>
                  {columns.map((c) => <td key={c.key}>{c.has(f) ? <span role="img" aria-label={t("Included")} className="el-table__tick"><Icons.CheckIcon /></span> : <span className="el-visually-hidden">{t("Not included")}</span>}</td>)}
                </tr>
              ))}
              {limits.map((k) => (
                <tr key={k}>
                  <th scope="row">{limitName[k]}</th>
                  {columns.map((c) => <td key={c.key} className="el-tabular">{c.limits[k] === undefined ? "" : limitText(k, c.limits[k] ?? null)}</td>)}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Card>
    </section>
  );
}

/** "Approved on 9 Nov 2026", "In review since 9 Nov". */
function historyLine(request: UpgradeRequest): string {
  const stage = requestStage(request);
  const decided = rowDateWithYear(request.decided_at);
  const since = rowDate(request.payment?.paid_at ?? request.created_at);
  switch (stage) {
    case "approved": return decided ? t("Approved on :date", { date: decided }) : t("Approved");
    case "declined": return decided ? t("Not approved on :date", { date: decided }) : t("Not approved");
    case "cancelled": return t("Cancelled by you");
    case "in_review": return since ? t("In review since :date", { date: since }) : t("In review");
    case "needs_receipt": return t("New receipt asked for");
    default: return since ? t("Waiting for payment since :date", { date: since }) : t("Waiting for payment");
  }
}

export function PlanPageV2({ e, role, workspace, onKey, run, deletesAt = null }: {
  e: Entitlements; role: string | null; workspace: string | null; onKey: () => void; run?: Run;
  /** When the person's account is going to be deleted, while it is (Privacy & data says the same). */
  deletesAt?: string | null;
}) {
  const [matrix, setMatrix] = useState(false);
  const [, rerender] = useState(0);
  const request = e.upgrade_request;
  const open = openRequest(e);
  const stage = requestStage(request);
  // Each time the page opens while a request is open, the request is read in full (the bank details, the receipts).
  useEffect(() => {
    if (open) void refreshUpgradeRequest();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open?.id, stage]);
  const plan = e.plan;
  const name = plan ? planName(plan) : null;
  const isFree = !plan || plan.key === "free";
  const top = isTopPlan(e);
  // While a change waits to start, no plan is offered: the line and Cancel this change only.
  const waiting = !!e.plan?.next;
  const above = waiting ? [] : plansAbove(e);
  const below = waiting ? [] : plansBelow(e);
  const moves = nextLine(e);
  const allowed = canUpgrade(role);
  const quiet = !!open || !allowed;
  const current = e.plans.find((p) => p.key === plan?.key) ?? null;
  const price = current ? planPrice(current) : null;
  // The free Pro trial: no price and no "No end date" (it costs nothing, and it ends), but its days left and what comes
  // after it, in the website's words. The offers are counted from the plan after it (plansAbove).
  const trial = trialLine(plan?.trial);
  const after = trial ? e.plans.find((p) => p.key === afterTrial(e)) ?? null : null;
  const kept = after?.limits.retention_days;
  const next = above[0] ?? null;
  const flow = (planKey: string | null) => openUpgradeSheet(null, { plan: planKey });
  const status = (step: "status" | "pay" | "receipt") => openUpgradeSheet(null, { step });
  const scrollToPlans = () => document.getElementById("plans-above")?.scrollIntoView?.({ block: "start", behavior: "smooth" });
  const [cancelling, setCancelling] = useState<"ask" | "busy" | null>(null);
  const [cancelError, setCancelError] = useState<string | null>(null);
  const cancel = async () => {
    if (!open) return;
    setCancelling("busy");
    setCancelError(null);
    try {
      noteUpgradeRequest(await api.cancelUpgradeRequest(open.id));
      setCancelling(null);
      void refreshEntitlements();
    } catch (err) {
      setCancelError(errorMessage(err));
      setCancelling("ask");
      void refreshUpgradeRequest();
    }
  };
  const minutes = e.limits.monthly_minutes;
  const ownKey = isLocked(e, "platform_transcription") || !minutes || minutes.limit === 0;
  // Without that key nothing is transcribed: said plainly, with the way to it. (An older server doesn't say: no claim; and
  // while trial minutes are left, EchoLedger still transcribes.)
  const keyMissing = ownKey && e.transcription_key?.set === false && !plan?.trial_minutes_left;
  const uploads = e.limits.uploads_per_day;
  const onUpgrade = next ? () => flow(next.key) : undefined;
  const title = t(":plan plan", { plan: isFree ? planName({ key: "free", name: "" }) : name });
  const included: [string, string][] = [["retention_days", t("Recordings kept")], ["max_file_minutes", t("Longest recording")], ["uploads_per_day", t("Uploads a day")], ["seats", t("Team members")]];
  return (
    <div className="el-settings-v2" data-testid="plan-usage">
      {/* Before the plan: nobody pays for one here without reading that the account goes, and when. Asking for the deletion
          signed every device out, this one too (the server's AccountDeletion::schedule): that the account was kept after all
          can't be read here before the person signs in again, so the line says to. */}
      {deletesAt && (
        <Banner tone="warning" icon={Icons.WarningIcon} live={false} testId="plan-deleting"
          action={<Button size="sm" onClick={() => void api.openServerPage("app/profile").catch(() => undefined)} aria-label={t("Cancel deletion, opens in browser")}>{t("Cancel deletion")}</Button>}>
          {`${t("Your account will be deleted on :date.", { date: longDate(deletesAt) })} ${t("To keep it, sign in on the website and choose Keep my account.")} ${t("Then sign in here again.")}`}
        </Banner>
      )}
      <section className="el-group" id="setting-plan.current" data-setting="plan.current" tabIndex={-1}>
        <Card>
          <div className="el-plan-card">
            <div className="el-plan-card__head"><span className="el-title-m" dir={lineDir(title)}>{title}</span></div>
            <div className="el-plan-card__body el-secondary">
              {!allowed && workspace && <Line text={name !== null ? t(":workspace is on :plan. Its owner manages the plan.", { workspace, plan: name })
                // No plan known (D-230): who manages it.
                : t(":workspace's plan is managed by its owner.", { workspace })} />}
              {isFree && allowed && <Line text={freeLine(!isLocked(e, "platform_transcription"), minutes?.limit)} />}
              {trial && <Line text={trial} />}
              {!isFree && !trial && price && <Line className="el-tabular" text={price} />}
              {!isFree && !trial && <Line text={plan?.expires_at ? t("Paid until :date", { date: sentenceDate(plan.expires_at) }) : t("No end date")} />}
              {plan?.trial_minutes_left ? <Line text={tc(":minutes trial minutes left", plan.trial_minutes_left, { minutes: count(plan.trial_minutes_left) })} /> : null}
              {allowed && !open && top && <Line text={t("You're on our top plan.")} />}
              {moves && <Line className="el-plan-card__next" text={moves} />}
            </div>
            {/* While a change waits to start, Cancel this change takes Change plan's place (the owner or an admin). */}
            {allowed && moves && (
              <div className="el-plan-card__actions" id="setting-plan.cancel-change" data-setting="plan.cancel-change" tabIndex={-1}>
                <CancelChange plan={name ?? ""} onCancelled={() => void run?.(async () => undefined, t("Change cancelled"))} />
              </div>
            )}
            {allowed && !open && (next || below.length > 0) && (
              <div className="el-plan-card__actions" id="setting-plan.upgrade" data-setting="plan.upgrade" tabIndex={-1}>
                {next && <Button variant="primary" onClick={() => flow(next.key)}>{isFree ? t("Upgrade") : t("Upgrade to :plan", { plan: planName(next) })}</Button>}
                {isFree && above.length > 0 && <Button variant="quiet" onClick={scrollToPlans}>{t("Compare plans")}</Button>}
                {below.length > 0 && <Button variant={next ? "quiet" : "secondary"} onClick={() => openChangePlan(null)}>{t("Change plan")}</Button>}
              </div>
            )}
          </div>
        </Card>
        {after && kept !== undefined && (
          <div className="el-group__note el-caption el-secondary">
            <Line text={kept === null ? t("After your trial you are on :plan again. Your recordings stay. There is nothing to cancel.", { plan: planName(after) })
              : t("After your trial you are on :plan again. Then recordings older than :days days move to Trash; we email you 3 days before, and anything you keep forever stays. There is nothing to cancel.", { plan: planName(after), days: kept })} />
          </div>
        )}
        {/* "There is nothing to cancel" would contradict Cancel this change while a change waits. */}
        {!isFree && !trial && plan?.expires_at && !waiting && <div className="el-group__note el-caption el-secondary"><Line text={t("Your plan stops on :date. There is nothing to cancel.", { date: sentenceDate(plan.expires_at) })} /></div>}
      </section>
      {request && requestShown(request) && (
        <RequestCardV2 e={e} request={request} onOpen={() => status("status")} onPay={() => status("pay")} onReceipt={() => status("receipt")} onCancel={() => setCancelling("ask")}
          onAgain={allowed && above.length > 0 ? () => flow(request.plan) : undefined}
          onDismiss={() => { dismissRequest(request.id); rerender((n) => n + 1); }} />
      )}
      {keyMissing && (
        <Banner tone="warning" icon={Icons.WarningIcon} live={false} testId="plan-no-key" action={<Button size="sm" onClick={onKey}>{t("Add key")}</Button>}>
          {t("Your calls are recorded, but they don't become text yet. On this plan you need your own free Groq key for that. It takes about 2 minutes.")}
        </Banner>
      )}
      <Group title={t("This month")} footer={!ownKey ? <Line text={t("Minutes reset on the 1st of each month. Unused minutes don't carry over.")} /> : undefined}>
        {ownKey ? (
          <ListRow compact anchor="plan.usage.minutes" title={t("Transcription")} value={t("Your Groq key")}
            meta={e.transcription_key?.set ? t("Key added") : t("Not added")}
            control={e.transcription_key?.set || keyMissing ? undefined : <Button size="sm" onClick={onKey}>{t("Add key")}</Button>} />
        ) : <MeterRow id="plan.usage.minutes" label={t("Transcription")} limitKey="monthly_minutes" limit={minutes} quiet={quiet} onUpgrade={onUpgrade} keyGoesOn={goesOnWithOwnKey(e)} />}
        {meters().map(([key, label, id]) => {
          const limit = e.limits[key];
          if (!limit || limit.limit === null || limit.limit === undefined) return null;
          if (key === "seats" && (limit.limit ?? 0) <= 1) return null;
          return <MeterRow key={key} id={id} label={label} limitKey={key} limit={limit} quiet={quiet} onUpgrade={onUpgrade} />;
        })}
        {uploads && (percentOf(uploads) ?? 0) >= 80 && <MeterRow id="plan.usage.uploads" label={t("Uploads in the last 24 hours")} limitKey="uploads_per_day" limit={uploads} quiet={quiet} onUpgrade={onUpgrade} />}
      </Group>
      <Group title={t("Included in your plan")} footer={isFree ? <Line text={t("Every plan can record, organise, search, share links and export.")} /> : undefined}>
        {included.map(([key, label]) => {
          const value = e.limits[key]?.limit;
          if (value === undefined) return null;
          return <ListRow key={key} compact anchor={`plan.included.${key}`} title={label} value={limitText(key, value)} />;
        })}
        <ListRow compact anchor="plan.compare" title={setting("plan.compare").title} value={matrix ? t("Shown below") : undefined} expanded={matrix} chevron onClick={() => setMatrix((m) => !m)} />
      </Group>
      {matrix && <FeatureTable e={e} />}
      {allowed && above.length > 0 && (
        <section className="el-group" id="plans-above" aria-labelledby="plans-head">
          <SectionTitle id="plans-head">{below.length > 0 ? t("Higher plans") : t("Plans")}</SectionTitle>
          {above.map((p, i) => {
            const below = i > 0 ? above[i - 1] : after ?? current;
            return (
              <Card key={p.key}>
                <div className="el-plan-card" data-testid={`plan-${p.key}`}>
                  <div className="el-plan-card__head"><span className="el-title-s">{planName(p)}</span>{planPrice(p) && <span className="el-secondary el-tabular">{planPrice(p)}</span>}</div>
                  <div className="el-plan-card__body">
                    {i > 0 && <Line className="el-secondary" text={t("Everything in :plan, plus:", { plan: planName(above[i - 1]) })} />}
                    {/* The server's highlights stay its English (a product call): each line in its own words' direction. */}
                    <ul className="el-plan-card__lines">{planHighlights(e, p, below).map((l) => <li key={l} dir={isRtl() ? lineDir(l) : undefined}>{l}</li>)}</ul>
                  </div>
                  {!open && <div className="el-plan-card__actions"><Button onClick={() => flow(p.key)}>{t("Choose :plan", { plan: planName(p) })}</Button></div>}
                </div>
              </Card>
            );
          })}
        </section>
      )}
      {allowed && below.length > 0 && (
        <section className="el-group" id="plans-below" aria-labelledby="plans-below-head">
          <SectionTitle id="plans-below-head">{t("Lower plans")}</SectionTitle>
          {below.map((p) => (
            <Card key={p.key}>
              <div className="el-plan-card" data-testid={`plan-${p.key}`}>
                <div className="el-plan-card__head"><span className="el-title-s">{planName(p)}</span>{planPrice(p) && <span className="el-secondary el-tabular">{planPrice(p)}</span>}</div>
                {/* Free says how transcripts are made (the web's line); another plan its description, the server's Urdu when sent. */}
                {(p.key === "free" || planDescription(p)) && <div className="el-plan-card__body el-secondary"><Line className="el-plan-card__about" text={keepStop(p.key === "free" ? offeredFreeLine(p) : planDescription(p)!)} /></div>}
                {/* What changes is said in Change plan, before anything is asked; nothing more while a change waits to start. */}
                {!open && <div className="el-plan-card__actions"><Button onClick={() => openChangePlan(p.key)}>{t("Choose :plan", { plan: planName(p) })}</Button></div>}
              </div>
            </Card>
          ))}
        </section>
      )}
      {cancelling && (
        <Dialog open alert title={t("Cancel this request?")} description={t("If you've already paid, add your receipt instead. Cancelling doesn't refund a payment.")}
          onClose={() => { setCancelling(null); setCancelError(null); }}
          actions={<>
            {cancelError && <p dir={lineDir(cancelError)} className="el-field__error" role="alert">{cancelError}</p>}
            <Button onClick={() => { setCancelling(null); setCancelError(null); }}>{t("Keep request")}</Button>
            <Button variant="danger" loading={cancelling === "busy"} onClick={() => void cancel()}>{t("Cancel request")}</Button>
          </>} />
      )}
      {allowed && (request || above.length > 0) && (
        <Group title={t("Payments")} footer={<Line text={t("Payments are by bank transfer or JazzCash. We switch your plan on after we see the money in our account.")} />}>
          {request && stage !== null && (
            <ListRow compact anchor="plan.history" title={t(":plan, 1 month", { plan: planName(e.plans.find((p) => p.key === request.plan) ?? { key: request.plan, name: "" }) })}
              meta={historyLine(request)} value={request.amount_due_pkr ? rupees(request.amount_due_pkr) : request.amount_due ?? undefined} chevron onClick={() => status("status")} />
          )}
          {!open && above.length > 0 && (
            <ListRow compact anchor="plan.promo" title={setting("plan.promo").title} value={t("Add")} chevron onClick={() => openUpgradeSheet(null, { plan: next?.key ?? null, step: "choose" })} />
          )}
        </Group>
      )}
    </div>
  );
}
