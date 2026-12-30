// Settings › Calls & meetings in the new look, with today's data and rules (CaptureSettings.tsx): auto-record and
// each call app, unknown apps, browser tabs on a Mac; After each call (the call choice: four choices with their help
// lines, and When to ask under Ask me) and which short calls are skipped; the
// call sites (built-in rules, the person's own, never-record); and why a call wasn't recorded, read while on screen.
import { useEffect, useState } from "react";
import { api, type MicUser, type NotRecordedMic, type Settings, type SiteRule } from "../../../lib/ipc";
import { CALL_APPS, setting } from "../../../lib/settingsRegistry";
import { skipShorterThan } from "../../../lib/pending";
import { decisionText, lastNotRecordedLine, micTone, micUserName, sameMicApp } from "../../../lib/explainer";
import { useWindowShown } from "../../../lib/visibility";
import { sourceAppLabel } from "../../../lib/format";
import { BUILTIN_SITE_RULES, SITE_RULE_APPS, builtinEnabled, customRules, hasSameRule, isNeverRule, ruleDetail, ruleFromInput, ruleName, rulePattern, withBuiltinEnabled } from "../../../lib/sites";
import { AUTO_RECORD_APPS, appRecords } from "../../../views/main/CaptureSettings";
import { AFTER_EACH_CALL_OPTIONS, ASK_WHEN_OPTIONS, CALL_WORDS, REMINDER_OPTIONS, REMINDER_WORDS, afterEachCallOf, afterEachCallPatch } from "../../../lib/callChoice";
import { ACCOUNT_DEFAULTS, CALL_ACTIONS, RULE_SOURCES, accountAfterCall, cleanName, accountAfterEachCall, accountAskWhen, actionWords, confirmContactDontRecord, ruleLine, ruleProblem, ruleSubject, startNotes, useCallRules, useOffersReset } from "../../../lib/callRules";
import type { CallAction, CallRule } from "../../../lib/ipc";
import { Button, Card, Icons, List, ListRow, Select, Status, TextField, Toggle } from "../../components";
import { ChoiceSetting, Group, LinkSetting, ResetDefaults, SectionTitle, SelectSetting, SwitchSetting, type Patch } from "./rows";
import { isRtl, lineDir, t, tc, withParts } from "../../../i18n";

const optionDefault = (id: string) => setting(id).options?.find((o) => o.default)?.value ?? "";

export function CallsPageV2({ settings, patch, platform, onSites, onConsent, onRules }: {
  settings: Settings;
  patch: Patch;
  platform: string;
  onSites: () => void;
  onConsent: () => void;
  /** Call rules (contract 2.0.0-w), while the person's flag is on. */
  onRules?: () => void;
}) {
  // As many as the page behind the row lists: the built-in sites, also one switched off, and the person's own.
  const sites = BUILTIN_SITE_RULES.length + customRules(settings.siteRules).length;
  // While the person's call_rules flag is on, After each call, When to ask and Short calls are the account's, the same
  // on every device; this computer's own apply again when it is off.
  const { rules: account, set: setAccount } = useCallRules();
  const [problem, setProblem] = useState<string | null>(null);
  const saveAccount = async (change: Parameters<typeof api.callRulesSettingsSet>[0]) => {
    setProblem(null);
    try {
      setAccount(await api.callRulesSettingsSet(change));
    } catch (e) {
      setProblem(ruleProblem(e));
    }
  };
  // "Show these offers again" (2.0.0-x): every "Always … for <name>?" turned down, on any device, can come again.
  const offers = useOffersReset(setAccount);
  const after = account ? accountAfterEachCall(account) : afterEachCallOf(settings);
  const recordsByThemselves = after !== "off";
  return (
    <>
      <Group title={CALL_WORDS.setting_title} footer={problem ? <p role="alert">{problem}</p> : undefined}>
        <ChoiceSetting id="calls.after" value={after} options={AFTER_EACH_CALL_OPTIONS}
          onChange={(v) => void (account ? saveAccount({ after_call: accountAfterCall(v) }) : patch(afterEachCallPatch(v)))} />
      </Group>
      {after === "ask" && (
        <Group title={CALL_WORDS.when_title}>
          <ChoiceSetting id="calls.ask_when" value={account ? accountAskWhen(account) : settings.askWhen ?? "after"} options={ASK_WHEN_OPTIONS}
            onChange={(v) => void (account ? saveAccount({ ask_when: v === "start" ? "at_start" : "after_call" }) : patch({ askWhen: v }))} />
        </Group>
      )}
      {/* PR-H07: "Let them know you're recording" by the pill when a call starts recording; Remind me by default. */}
      <Group title={REMINDER_WORDS.setting_title} footer={<p>{REMINDER_WORDS.why}</p>}>
        <ChoiceSetting id="calls.reminder" value={settings.recordingReminder === false ? "off" : "remind"} options={REMINDER_OPTIONS}
          onChange={(v) => void patch({ recordingReminder: v === "remind" })} />
      </Group>
      {account && onRules && (
        // The row says "Call rules": the group needs no title of its own.
        <Group footer={<>
          <p>{t("For a contact or an app, on your computers and the website. The phone keeps its own After each call setting.")}</p>
          {offers.problem && <p role="alert">{offers.problem}</p>}
        </>}>
          <LinkSetting id="calls.rules" value={String(account.rules.length)} onOpen={onRules} />
          <ListRow compact anchor="calls.offers_reset" title={t("Show these offers again")} value={offers.done ? t("Done") : undefined}
            disabled={offers.busy} onClick={() => void offers.reset()} />
        </Group>
      )}
      {/* One setting: Don't record calls is the only switch for recording calls by themselves; the apps wait under it. */}
      <Group title={t("Record automatically")} footer={!recordsByThemselves ? <p data-testid="apps-off-reason">{CALL_WORDS.setting_off_help}</p> : undefined}>
        {CALL_APPS.map(([app, name]) => {
          const on = appRecords(settings.autoRecordApps, app);
          return (
            <ListRow key={app} compact anchor={`calls.app.${app}`} icon={(p) => <Icons.SourceAppIcon app={app} {...p} />} iconStyle="plain" title={name}
              control={<Toggle label={t("Auto-record :name", { name })} hideLabel checked={on} disabled={!recordsByThemselves}
                onChange={() => void patch({ autoRecordApps: { [app]: !on } })} />} />
          );
        })}
        <SwitchSetting id="calls.ask_unknown" on={settings.askUnknownApps} onChange={(v) => void patch({ askUnknownApps: v })} />
        {platform === "macos" && <SwitchSetting id="calls.browser_tabs" on={settings.browserAutomation} onChange={(v) => void patch({ browserAutomation: v })} />}
      </Group>
      {account ? (
        // The account's Short calls: kept or not, at the server's fixed 30 seconds; this computer's own choice of
        // seconds doesn't apply meanwhile.
        <Group footer={<p>{t("Automatically recorded calls shorter than :seconds seconds, and missed calls, aren't kept. This is your account's setting, the same on your computers and the website; this computer's own seconds don't apply while it is on. The phone keeps its own setting for short calls.", { seconds: account.short_call_seconds ?? 30 })}</p>}>
          <ListRow compact anchor="calls.short_calls" title={t("Don't keep short calls")}
            control={<Toggle label={t("Don't keep short calls")} hideLabel checked={account.short_calls !== "keep"}
              onChange={() => void saveAccount({ short_calls: account.short_calls === "keep" ? "dont_keep" : "keep" })} />} />
        </Group>
      ) : (
        <Group footer={<p>{t("Automatic calls this short, or where nobody spoke, are skipped quietly. Activity can bring them back for 24 hours.")}</p>}>
          <SelectSetting id="calls.skip_short" value={String(settings.skipCallsShorterThanS)} options={skipShorterThan().map(([s, label]) => ({ value: String(s), label }))}
            onChange={(v) => void patch({ skipCallsShorterThanS: Number(v) })} />
        </Group>
      )}
      <Group title={t("Websites")}>
        <LinkSetting id="calls.sites" value={tc(":count site|:count sites", sites)} onOpen={onSites} />
      </Group>
      <WhyNotRecordedV2 />
      {!settings.consentAcknowledged && (
        <div className="el-settings-v2__reset"><Button variant="quiet" onClick={onConsent}>{t("Read the recording consent notice")}</Button></div>
      )}
      {/* While the account's rules are kept, its After each call, When to ask and Short calls are reset as well: the
          question says so, and that calls are recorded by themselves again (also after Don't record calls). */}
      <ResetDefaults page={t("Calls & meetings")} what={[
        t("Calls in every listed app are recorded by themselves, and you are asked after each call. The other choices go back too."),
        account ? t("Your call sites and call rules stay.") : t("Your call sites stay."),
        account ? t("The choices for after each call and for short calls change on your other computers and the website too.") : "",
      ].filter(Boolean).join(" ")} onReset={() => {
        void patch({
          autoMode: true, askUnknownApps: false, browserAutomation: false, afterCall: optionDefault("calls.after") as Settings["afterCall"], askWhen: optionDefault("calls.ask_when") as Settings["askWhen"],
          skipCallsShorterThanS: Number(optionDefault("calls.skip_short")), recordingReminder: optionDefault("calls.reminder") === "remind", autoRecordApps: Object.fromEntries(AUTO_RECORD_APPS.map((a) => [a, true])),
        });
        if (account) void saveAccount({ ...ACCOUNT_DEFAULTS });
      }} />
    </>
  );
}

const TONE_KIND = { live: "recording", ok: "ready", ask: "setup", idle: "idle" } as const;

/**
 * Each app using the microphone now and what EchoLedger does with it, and the last one that wasn't recorded (the core
 * keeps it since EchoLedger started). Read every 2 s, only while the window is on screen.
 */
function WhyNotRecordedV2() {
  const [users, setUsers] = useState<MicUser[]>([]);
  const [last, setLast] = useState<NotRecordedMic | null>(null);
  const shown = useWindowShown();
  useEffect(() => {
    if (!shown) return;
    let alive = true;
    const tick = () => {
      api.micUsers().then((list) => alive && setUsers(Array.isArray(list) ? list : [])).catch(() => undefined);
      api.micLastNotRecorded().then((kept) => alive && setLast(kept?.user ? kept : null)).catch(() => undefined);
    };
    tick();
    const timer = window.setInterval(tick, 2000);
    return () => {
      alive = false;
      window.clearInterval(timer);
    };
  }, [shown]);
  return (
    <section className="el-group" aria-labelledby="el-why-not">
      <SectionTitle id="el-why-not">{t("Why a call wasn't recorded")}</SectionTitle>
      <Card>
        <div className="el-why" data-testid="why-not-recorded" aria-live="polite">
          {users.length === 0 ? <p className="el-secondary">{t("No app is using the microphone now.")}</p> : (
            <ul className="el-why__list">
              {users.map((u, i) => (
                // D-232: one line, the app's name in it as a value; it reads in the direction of what it says (lineDir of
                // the decision, the line's own words: the name and the decision are values). The name is the app's own
                // ("Code" is VS Code), never a word to translate.
                <li key={`${u.name}-${i}`} dir={isRtl() ? lineDir(decisionText(u)) : undefined}>
                  <Status kind={TONE_KIND[micTone(u)]}>{withParts(t(":app: :decision", { decision: decisionText(u) }), { app: <span className="el-body-strong" dir="auto" translate="no">{micUserName(u)}</span> })}</Status>
                </li>
              ))}
            </ul>
          )}
          {last && !users.some((u) => sameMicApp(u, last.user)) && <p className="el-secondary" data-testid="last-not-recorded" dir={lineDir(lastNotRecordedLine(last))}>{lastNotRecordedLine(last)}</p>}
        </div>
      </Card>
      <p className="el-group__note el-caption el-secondary">{t("EchoLedger records a call when a call app uses your microphone and plays sound.")}</p>
    </section>
  );
}

/** Calls & meetings › Call sites: built-in rules with a switch, the person's own with Remove, and Add a site. */
export function CallSitesPageV2({ rules, onSave }: { rules: SiteRule[]; onSave: (rules: SiteRule[]) => Promise<boolean> }) {
  const [app, setApp] = useState<string>(SITE_RULE_APPS[0][0]);
  const [text, setText] = useState("");
  const mine = customRules(rules);
  const add = async () => {
    const rule = ruleFromInput(app, text);
    if (!rule) return;
    if (hasSameRule(rules, rule) || (await onSave([...rules, rule]))) setText("");
  };
  const icon = (rule: SiteRule) => (p: { className?: string }) => <Icons.SourceAppIcon app={isNeverRule(rule) ? undefined : rule.app} {...p} />;
  const builtinRow = (rule: SiteRule) => {
    const on = builtinEnabled(rule, rules);
    const pattern = rulePattern(rule);
    return (
      <ListRow key={rule.id} compact iconStyle="plain" icon={icon(rule)} title={<span dir="ltr">{pattern}</span>} meta={isNeverRule(rule) ? undefined : sourceAppLabel(rule.app)}
        control={<Toggle label={isNeverRule(rule) ? t("Never record :pattern", { pattern }) : t("Record calls on :pattern", { pattern })} hideLabel checked={on} onChange={() => void onSave(withBuiltinEnabled(rules, rule, !on))} />} />
    );
  };
  // The person's own rules and those the "Record?" prompt kept (Always record, Never for), each by its site or app's name.
  const userRow = (rule: SiteRule) => {
    const meta = [ruleDetail(rule), isNeverRule(rule) ? null : sourceAppLabel(rule.app)].filter(Boolean).join(" · ") || undefined;
    return (
      <ListRow key={rule.id} compact iconStyle="plain" icon={icon(rule)} title={<span dir="auto">{ruleName(rule)}</span>} meta={meta}
        control={<Button size="sm" variant="quiet" aria-label={t("Remove :name", { name: ruleName(rule) })} onClick={() => void onSave(rules.filter((r) => r.id !== rule.id))}>{t("Remove")}</Button>} />
    );
  };
  return (
    <>
      <section className="el-group" aria-label={t("Record calls on")}>
        <SectionTitle>{t("Record calls on")}</SectionTitle>
        <Card><List label={t("Call sites")} className="el-group__rows">{BUILTIN_SITE_RULES.filter((r) => !isNeverRule(r)).map(builtinRow)}{mine.filter((r) => !isNeverRule(r)).map(userRow)}</List></Card>
      </section>
      <section className="el-group" aria-label={t("Never record")}>
        <SectionTitle>{t("Never record")}</SectionTitle>
        <Card><List label={t("Never record")} className="el-group__rows">{BUILTIN_SITE_RULES.filter(isNeverRule).map(builtinRow)}{mine.filter(isNeverRule).map(userRow)}</List></Card>
      </section>
      <Card label={t("Add a site")}>
        <form className="el-form" onSubmit={(e) => { e.preventDefault(); void add(); }}>
          <SectionTitle className="el-body-strong">{t("Add a site")}</SectionTitle>
          <div className="el-settings-v2__pair">
            <Select label={t("App")} value={app} onChange={setApp} options={SITE_RULE_APPS.map(([value, label]) => ({ value, label }))} />
            <TextField label={t("Address or title contains")} value={text} dir="ltr" onChange={(e) => setText(e.target.value)} />
          </div>
          <div className="el-page__actions"><Button type="submit" disabled={!text.trim()}>{t("Add")}</Button></div>
        </form>
      </Card>
    </>
  );
}

/**
 * Settings › Calls › Call rules (contract 2.0.0-w): the account's rules in the contract's order (contact, group,
 * Source), each with its choice; add one for an app or a contact by name, change or remove one. Group rules are the
 * phone's: listed, read only. A contact's Don't record says what it does here, honestly (decision 25).
 */
export function CallRulesPageV2() {
  const { rules, set, failed, reload } = useCallRules();
  const [problem, setProblem] = useState<string | null>(null);
  const [name, setName] = useState("");
  const [nameAction, setNameAction] = useState<CallAction>("always_transcribe");
  const [app, setApp] = useState<string>(RULE_SOURCES[0]);
  const [appAction, setAppAction] = useState<CallAction>("ask");
  const run = async (change: () => Promise<typeof rules>) => {
    setProblem(null);
    try {
      const next = await change();
      if (next) set(next);
      return true;
    } catch (e) {
      setProblem(ruleProblem(e));
      return false;
    }
  };
  if (!rules && failed) {
    return (
      <div className="el-settings-v2__problem">
        <p role="alert">{t("Your call rules can't be read now. Try again when you're online.")}</p>
        <Button variant="quiet" onClick={reload}>{t("Try again")}</Button>
      </div>
    );
  }
  if (!rules) return <p className="el-secondary">{t("Call rules are off for your account.")}</p>;
  const actionOptions = CALL_ACTIONS.map((a) => ({ value: a, label: actionWords(a) }));
  // A contact's Don't record asks first, as the Library's "Always for <name>" does (decision 25).
  const contactDontRecord = async (subject: string, action: CallAction, kind: CallRule["kind"]) => action !== "dont_record" || kind !== "contact" || confirmContactDontRecord(subject);
  // The second line only says what the row's choice doesn't: a contact's Don't record here, a group's choice (it has
  // no Select) and that it was set on the phone.
  const lineOf = (rule: CallRule) => {
    if (rule.kind === "group") return `${ruleLine(rule)} · ${t("Set on the phone")}`;
    return rule.kind === "contact" && rule.action === "dont_record" ? ruleLine(rule) : undefined;
  };
  const row = (rule: CallRule) => (
    <ListRow key={rule.id} compact title={ruleSubject(rule)} meta={lineOf(rule)}
      icon={rule.kind === "source" && rule.source_app ? (p) => <Icons.SourceAppIcon app={rule.source_app!} {...p} /> : Icons.UserIcon} iconStyle="plain"
      control={rule.kind === "group" ? undefined : (
        <span className="el-page__actions">
          <Select label={t("Choice for :name", { name: ruleSubject(rule) })} hideLabel value={rule.action} options={actionOptions}
            onChange={(v) => void contactDontRecord(ruleSubject(rule), v as CallAction, rule.kind).then((ok) => ok && run(() => api.callRuleUpdate(rule.id, { action: v as CallAction })))} />
          <Button size="sm" variant="quiet" icon={Icons.TrashIcon} aria-label={t("Remove the rule for :name", { name: ruleSubject(rule) })}
            onClick={() => void run(() => api.callRuleDelete(rule.id))} />
        </span>
      )} />
  );
  const notes = startNotes(rules);
  return (
    <>
      {problem && <p role="alert" className="el-settings-v2__problem">{problem}</p>}
      <Group title={t("Your rules")} footer={notes.length ? <>{notes.map((n) => <p key={n}>{n}</p>)}</> : <p>{t("A rule for a contact comes first, then one for the app, then After each call.")}</p>}>
        {rules.rules.length ? <List label={t("Call rules")} className="el-call-rules">{rules.rules.map(row)}</List> : <p className="el-secondary">{t("No rules yet.")}</p>}
      </Group>
      <Group title={t("For an app")}>
        <div className="el-call-rule-form">
          <Select label={t("App")} value={app} options={RULE_SOURCES.map((s) => ({ value: s, label: sourceAppLabel(s) }))} onChange={setApp} />
          <Select label={t("Choice")} value={appAction} options={actionOptions} onChange={(v) => setAppAction(v as CallAction)} />
          <Button onClick={() => void run(() => api.callRuleSave({ kind: "source", source_app: app, action: appAction }))}>{t("Add rule")}</Button>
        </div>
      </Group>
      <Group title={t("For a contact")} footer={<p>{nameAction === "dont_record" && cleanName(name)
        ? t("Stops and deletes the recording as soon as :name is known", { name: cleanName(name) })
        : t("By the name the call's window shows.")}</p>}>
        <div className="el-call-rule-form">
          <TextField label={t("Name")} value={name} maxLength={120} onChange={(e) => setName(e.target.value)} />
          <Select label={t("Choice")} value={nameAction} options={actionOptions} onChange={(v) => setNameAction(v as CallAction)} />
          <Button disabled={!cleanName(name)} onClick={() => void contactDontRecord(cleanName(name), nameAction, "contact")
            .then((ok) => ok && run(() => api.callRuleSave({ kind: "contact", name: cleanName(name), action: nameAction })))
            .then((ok) => { if (ok) setName(""); })}>{t("Add rule")}</Button>
        </div>
      </Group>
    </>
  );
}
