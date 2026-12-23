// Change plan (contract 2.0.0-ap): the plans above this one, then the plans below it. Choosing a lower plan says what
// changes before anything is asked (GET /api/v1/plan-change), in the web's words, with the person's storage over the
// new plan first; a plan that keeps recordings for fewer days needs the box ticked. A higher plan goes on to today's
// upgrade (promo code, note, bank details); a lower one with something to pay goes on to the same payment screens, and
// Free needs none. Who may not change the plan is told who can. Opened from Settings › Storage and Plan & usage.
import { Fragment, useEffect, useId, useRef, useState } from "react";
import { api, errorMessage, type Entitlements, type OfferedPlan, type PlanChangePreview, type UpgradeRequest } from "../../lib/ipc";
import {
  monthlyPrice, noteUpgradeRequest, openUpgradeSheet, planName, plansAbove, plansBelow, refreshEntitlements, requestStage, useEntitlements,
} from "../../lib/entitlements";
import { askLabel, changeRows, closeChangePlan, nextLine, notAllowedLine, refusalLine, useChangePlan, waitingLine } from "../../lib/planChange";
import { CancelChange } from "./CancelChange";
import { canUpgrade } from "../../views/main/Upgrade";
import { useAccount } from "../../views/main/AccountSettings";
import { rupees, sentenceDate } from "../../lib/format";
import { Button, Checkbox, Dialog, Loading, Radio, Skeleton } from "../components";
import { lineDir, t } from "../../i18n";
import { assistantPlanRows } from "../assistant/planRows";
import "./plan.css";

/**
 * The one Change plan sheet, held by the main window and opened from Storage and Plan & usage. `assistantRows`
 * (ca_tiers): Call Assistant's rows (Get ready, Go deeper, Screen help, Best model, Project folder) under the plans.
 */
export function ChangePlanSheet({ assistantRows = false }: { assistantRows?: boolean } = {}) {
  const request = useChangePlan();
  const e = useEntitlements();
  if (!request || !e) return null;
  return <ChangePlan key={request.seq} e={e} initial={request.plan} assistantRows={assistantRows} />;
}

/** A plan's price as the sheet says it: the server's words in English, the app's own from the amount in another language. */
function priceOf(plan: OfferedPlan): string | null {
  const pkr = typeof plan.price_pkr === "number" && plan.price_pkr > 0 ? plan.price_pkr : null;
  if (pkr === null && plan.key === "free") return t("Transcripts use your own free Groq key.");
  return monthlyPrice(plan);
}

/** What is paid for the chosen plan: Nothing (a free lower plan), else its price in rupees. */
function toPay(plan: OfferedPlan | null, preview: PlanChangePreview | null | undefined): string | null {
  if (!plan) return null;
  if (preview?.payment === false) return t("Nothing");
  return typeof plan.price_pkr === "number" && plan.price_pkr > 0 ? rupees(plan.price_pkr) : null;
}

type Preview = { plan: string; data: PlanChangePreview | null; error: string | null } | null;
type Refused = "not_allowed" | "waiting" | null;

function ChangePlan({ e, initial, assistantRows }: { e: Entitlements; initial: string | null; assistantRows: boolean }) {
  if (e.plan?.next?.starts_at) return <Waiting e={e} />;
  return <Choose e={e} initial={initial} assistantRows={assistantRows} />;
}

/** While a change waits to start: the line and Cancel this change only (no plan is offered until it is cancelled). */
function Waiting({ e }: { e: Entitlements }) {
  const line = nextLine(e) ?? "";
  const current = e.plan ? planName(e.plan) : "";
  // Who may cancel: the workspace's owner or an admin (`workspace.role`); nothing until the account is read.
  const [account] = useAccount();
  const allowed = account !== undefined && canUpgrade(account?.workspace?.role ?? null);
  return (
    <Dialog open title={t("Change plan")} onClose={closeChangePlan}
      actions={<Button variant="secondary" onClick={closeChangePlan}>{t("Close")}</Button>}>
      <div className="el-change-plan" data-testid="change-plan">
        <p className="el-change-plan__waiting" dir={lineDir(line)}>{line}</p>
        {allowed && <div><CancelChange plan={current} onCancelled={closeChangePlan} /></div>}
      </div>
    </Dialog>
  );
}

function Choose({ e, initial, assistantRows }: { e: Entitlements; initial: string | null; assistantRows: boolean }) {
  const higher = plansAbove(e);
  const lower = plansBelow(e);
  const all = [...higher, ...lower];
  const [chosen, setChosen] = useState<string | null>(all.find((p) => p.key === initial)?.key ?? all[0]?.key ?? null);
  const [preview, setPreview] = useState<Preview>(null);
  const [attempt, setAttempt] = useState(0);
  const [confirmed, setConfirmed] = useState(false);
  const [mustConfirm, setMustConfirm] = useState(false);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  // The server asked for the box: what to do, under the box (it is said as the keyboard goes to it).
  const [tickLine, setTickLine] = useState<string | null>(null);
  const confirmBox = useRef<HTMLInputElement>(null);
  const tickLineId = useId();
  const [refused, setRefused] = useState<Refused>(null);
  const [done, setDone] = useState<UpgradeRequest | null>(null);
  const [account] = useAccount();
  const headId = useId();
  const changesId = useId();
  const assistantId = useId();
  const assistantOtherId = useId();

  useEffect(() => {
    if (!chosen) return;
    let live = true;
    setPreview(null);
    api.planChangePreview(chosen).then(
      (data) => live && setPreview({ plan: chosen, data, error: null }),
      (err) => live && setPreview({ plan: chosen, data: null, error: errorMessage(err) }),
    );
    return () => {
      live = false;
    };
  }, [chosen, attempt]);

  // The server wants the box ticked: the keyboard goes to it, and its line under it is read with it.
  useEffect(() => {
    if (tickLine) confirmBox.current?.focus();
  }, [tickLine]);

  const choose = (key: string) => {
    setChosen(key);
    setConfirmed(false);
    setMustConfirm(false);
    setTickLine(null);
    setProblem(null);
    if (refused === "waiting") setRefused(null);
  };

  const current = e.plan ? planName(e.plan) : planName({ key: "free", name: "" });
  const plan = all.find((p) => p.key === chosen) ?? null;
  const name = plan ? planName(plan) : "";
  const isLower = !!plan && lower.some((p) => p.key === plan.key);
  const loaded = preview && preview.plan === chosen ? preview : null;
  const data = loaded?.data ?? null;
  const waiting = e.plan?.next ?? data?.waiting ?? null;
  const waitingText = waiting ? waitingLine(waiting.name || waiting.key, waiting.starts_at) : null;
  // Someone who may not change the plan (their role says so, or the server does): the plans to read, nothing to pick.
  const member = account !== undefined && !canUpgrade(account?.workspace?.role ?? null);
  const allowed = !member && data?.allowed !== false && refused !== "not_allowed";
  const needsConfirm = allowed && (data?.needs_confirm === true || mustConfirm);
  const rows = data && allowed ? changeRows(data, e) : [];
  // A higher plan with nothing to confirm goes on to today's upgrade (promo code, note, bank details).
  const handOver = !isLower && !needsConfirm;
  const canAsk = allowed && !waiting && refused !== "waiting" && !!plan;

  const ask = async () => {
    if (!plan) return;
    setBusy(true);
    setProblem(null);
    try {
      const answer = await api.requestPlanChange(plan.key, needsConfirm && confirmed);
      if (answer.result === "made") {
        noteUpgradeRequest(answer.request);
        void refreshEntitlements();
        if (requestStage(answer.request) === "approved") {
          setDone(answer.request);
        } else {
          closeChangePlan();
          openUpgradeSheet(null, { step: requestStage(answer.request) === "awaiting_payment" ? "pay" : "status" });
        }
        return;
      }
      if (answer.result === "needs_confirm") {
        setMustConfirm(true);
        setConfirmed(false);
        setTickLine(refusalLine(answer, e));
      } else {
        setProblem(refusalLine(answer, e));
        setRefused(answer.result);
      }
    } catch (err) {
      setProblem(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  if (done) {
    const doneName = planName(e.plans.find((p) => p.key === done.plan) ?? { key: done.plan, name: "" });
    const line = done.starts_at ? t("Your plan moves to :plan on :date.", { plan: doneName, date: sentenceDate(done.starts_at) }) : t("You're on :plan.", { plan: doneName });
    return (
      <Dialog open title={t("Change plan")} onClose={closeChangePlan} actions={<Button variant="primary" onClick={closeChangePlan}>{t("Done")}</Button>}>
        <div className="el-change-plan__done" role="status" data-testid="change-plan-done">
          <p className="el-title-s" dir={lineDir(line)}>{line}</p>
          {done.starts_at && <p className="el-secondary" dir={lineDir(t("Your plan stays as it is until then. Nothing is deleted."))}>{t("Your plan stays as it is until then. Nothing is deleted.")}</p>}
        </div>
      </Dialog>
    );
  }

  const groups: [string, string, OfferedPlan[]][] = [["higher", t("Higher plans"), higher], ["lower", t("Lower plans"), lower]];
  const both = higher.length > 0 && lower.length > 0;
  const pay = canAsk && !handOver ? toPay(plan, data) : null;
  const intro = t("You're on :plan.", { plan: current });
  return (
    <Dialog open title={t("Change plan")} description={intro} onClose={closeChangePlan}
      actions={<>
        {/* The box the request needs sits right above its button, never under the fold of a long list: a button that waits
            for it always shows why. */}
        {needsConfirm && canAsk && (
          <div className="el-change-plan__confirm el-change-plan__confirm--foot" data-testid="change-plan-confirm">
            <Checkbox ref={confirmBox} checked={confirmed} aria-describedby={tickLine ? tickLineId : undefined}
              onChange={(ev) => {
                setConfirmed(ev.currentTarget.checked);
                if (ev.currentTarget.checked) {
                  setProblem(null);
                  setTickLine(null);
                }
              }}
              label={t("I understand that older recordings will move to Trash.")} />
            {tickLine && <p id={tickLineId} className="el-field__error el-change-plan__tick" dir={lineDir(tickLine)}>{tickLine}</p>}
          </div>
        )}
        {pay && (
          <span className="el-change-plan__pay">
            <span className="el-caption">{t("To pay")}</span>
            <span className="el-title-s el-tabular">{pay}</span>
          </span>
        )}
        <Button variant={canAsk ? "quiet" : "secondary"} onClick={closeChangePlan}>{canAsk ? t("Cancel") : t("Close")}</Button>
        {canAsk && (handOver
          ? <Button variant="primary" disabled={!loaded} onClick={() => { closeChangePlan(); openUpgradeSheet(null, { plan: plan!.key }); }}>{t("Continue")}</Button>
          : <Button variant="primary" loading={busy} disabled={!loaded || (isLower && !!loaded.error) || (needsConfirm && !confirmed)} onClick={() => void ask()}>{askLabel(data, name)}</Button>)}
      </>}>
      <div className="el-change-plan" data-testid="change-plan">
        {waitingText && <p className="el-change-plan__note" dir={lineDir(waitingText)}>{waitingText}</p>}
        {!allowed && refused !== "not_allowed" && <p className="el-change-plan__note" dir={lineDir(notAllowedLine())}>{notAllowedLine()}</p>}
        {groups.filter(([, , plans]) => plans.length > 0).map(([id, title, plans]) => (
          <div key={id} className="el-change-plan__group">
            {both && <h3 className="el-caption el-body-strong el-change-plan__head" id={`${headId}-${id}`}>{title}</h3>}
            {allowed ? (
              <div role="radiogroup" className="el-change-plan__plans" {...(both ? { "aria-labelledby": `${headId}-${id}` } : { "aria-label": title })}>
                {plans.map((p) => (
                  <div key={p.key} className={`el-plan-pick${p.key === chosen ? " el-plan-pick--chosen" : ""}`} data-testid={`pick-${p.key}`}>
                    <Radio name={`${headId}-plan`} value={p.key} checked={p.key === chosen} onChange={() => choose(p.key)}
                      label={<span className="el-body-strong">{planName(p)}</span>} hint={priceOf(p) ?? undefined} />
                  </div>
                ))}
              </div>
            ) : (
              // Not theirs to change: the plans as rows to read, with no choice and none marked chosen.
              <ul className="el-change-plan__rows" data-testid="change-plan-read" {...(both ? { "aria-labelledby": `${headId}-${id}` } : { "aria-label": title })}>
                {plans.map((p) => {
                  const hint = priceOf(p);
                  return (
                    <li key={p.key} className="el-change-row" data-testid={`plan-row-${p.key}`}>
                      <span className="el-change-row__main">
                        <span className="el-change-row__title el-body-strong" dir="auto">{planName(p)}</span>
                        {hint && <span className="el-caption el-change-row__sub" dir={lineDir(hint)}>{hint}</span>}
                      </span>
                    </li>
                  );
                })}
              </ul>
            )}
          </div>
        ))}
        {allowed && !loaded && isLower && (
          <Loading label={t("Loading what changes")} className="el-change-plan__loading">
            <Skeleton width="medium" /><Skeleton width="long" /><Skeleton width="long" />
          </Loading>
        )}
        {rows.length > 0 && (
          <section className="el-change-plan__changes">
            <h3 className="el-caption el-body-strong el-change-plan__head" id={changesId}>{t("What changes")}</h3>
            <ul className="el-change-plan__rows" aria-labelledby={changesId} data-testid="change-plan-rows">
              {rows.map((row) => (
                <li key={row.id} className={`el-change-row${row.tone ? ` el-change-row--${row.tone}` : ""}`} data-row={row.id}>
                  <span className="el-change-row__main">
                    <span className="el-change-row__title" dir={lineDir(row.title)}>{row.title}</span>
                    {row.sub && <span className="el-caption el-change-row__sub" dir={lineDir(row.sub)}>{row.sub}</span>}
                  </span>
                  {row.value && <span className="el-change-row__value el-tabular" dir={lineDir(row.value)}>{row.value}</span>}
                </li>
              ))}
            </ul>
          </section>
        )}
        {assistantRows && (() => {
          const assistant = assistantPlanRows(e, plan);
          // The plan in use's rows under its heading; the plan being looked at's own (Screen help, Best model, Project
          // folder) under that plan's name, so a Business account looking at Pro never reads Pro's as its own.
          const other = assistant.find((row) => row.plan)?.plan ?? null;
          const groups = [
            { id: assistantId, title: t("Call Assistant on your plan"), rows: assistant.filter((row) => !row.plan) },
            { id: assistantOtherId, title: other ? t("Call Assistant on :plan", { plan: other }) : "", rows: assistant.filter((row) => !!row.plan) },
          ].filter((group) => group.rows.length > 0);
          return groups.length > 0 && (
            <section className="el-change-plan__changes" data-testid="change-plan-assistant">
              {groups.map((group) => (
                <Fragment key={group.id}>
                  <h3 className="el-caption el-body-strong el-change-plan__head" id={group.id} dir={lineDir(group.title)}>{group.title}</h3>
                  <ul className="el-change-plan__rows" aria-labelledby={group.id}>
                    {group.rows.map((row) => (
                      <li key={row.id} className="el-change-row" data-row={`assistant-${row.id}`}>
                        <span className="el-change-row__main">
                          <span className="el-change-row__title" dir={lineDir(row.title)}>{row.title}</span>
                          {row.sub && <span className="el-caption el-change-row__sub" dir={lineDir(row.sub)}>{row.sub}</span>}
                        </span>
                        <span className="el-change-row__value el-tabular" dir={lineDir(row.value)}>{row.value}</span>
                      </li>
                    ))}
                  </ul>
                </Fragment>
              ))}
            </section>
          );
        })()}
        {loaded?.error && (
          <div className="el-change-plan__problem">
            <p className="el-field__error" role="alert" dir={lineDir(loaded.error)}>{loaded.error}</p>
            <Button size="sm" variant="quiet" onClick={() => setAttempt((n) => n + 1)}>{t("Try again")}</Button>
          </div>
        )}
        {problem && <p className="el-field__error el-change-plan__problem" role="alert" dir={lineDir(problem)}>{problem}</p>}
      </div>
    </Dialog>
  );
}
