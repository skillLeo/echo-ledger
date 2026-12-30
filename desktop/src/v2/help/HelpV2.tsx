// Help in the new look (v1.8 P6.4, docs/API.md 2.0.0-d), opened from Settings › Help: search over the user guide and
// its sections to read, What's new for this platform, and Contact support (an email to the server's support address;
// this computer's last device check goes with it only when the person ticks it), with WhatsApp support (the server's
// own WhatsApp link, hidden without one) and Send feedback (an idea, a problem or anything else, POST /api/v1/feedback).
import { useEffect, useRef, useState } from "react";
import { api, errorMessage, type FeedbackKind, type HelpGuide, type HelpGuideHit, type Settings, type ShortcutAction, type SupportContact, type WhatsNewRelease } from "../../lib/ipc";
import { prettyShortcut } from "../../lib/format";
import { GLOBAL_SHORTCUTS, captureHelp, windowKeys } from "../../views/main/HelpDialog";
import { DURING_CALLS, SHORTCUT_ACTIONS, WINDOW_SIZE_KEYS, shortcutWhen } from "../../lib/settingsRegistry";
import { usePrivacyMode } from "../../components/ShareVisibility";
import { rowDate, sentenceDate } from "../../lib/format";
import { Button, Card, Checkbox, Chip, EmptyState, Icons, List, ListRow, Loading, SearchField, Sheet, Skeleton, SkeletonRow, Tabs, TextArea, TextField } from "../components";
import { Markdown, previewLine } from "./markdown";
import { t as tNow, tc as tcNow, useT } from "../../i18n";

export type HelpTab = "guides" | "shortcuts" | "whats_new" | "contact";
type Tab = HelpTab;
type Load<T> = { state: "loading" } | { state: "error"; message: string } | { state: "ready"; value: T };

/** An error in words: a core without the help commands yet says so plainly, never as a command name. */
export function helpError(e: unknown): string {
  const text = errorMessage(e);
  return /command .* not found|unknown command/i.test(text) ? tNow("Help isn't available in this version of the app yet. Update EchoLedger to use it.") : text;
}

export const SUBJECT_MAX = 120;
export const MESSAGE_MAX = 5000;
/** The longest feedback, in characters (the server's limit). */
export const FEEDBACK_MAX = 2000;

export type HelpV2Props = {
  platform: string;
  onBack: () => void;
  /** This computer's device check (today's page): the Mac check on a Mac, the Windows check on Windows. */
  onMacCheck?: () => void;
  /** Open on a tab ("?" opens Shortcuts); `seq` opens it again. */
  start?: { tab: HelpTab; seq: number } | null;
  /** A Settings page (Keyboard shortcuts, Screen-share privacy). */
  onSettings?: (page: string) => void;
  /** Where Back goes, in words already in the window's language ("Library" when "?" was pressed there); Settings by default. */
  backLabel?: string;
};

export function HelpV2({ platform, onBack, onMacCheck, start = null, onSettings, backLabel, threeLevels = false, zoom = false, screenHelp = false, compactFloating = false }: HelpV2Props & {
  /** The rail · panel · page layout: its keys in place of the sidebar's "[". */
  threeLevels?: boolean;
  /** Zoom is on (UX-07): its keys are listed. */
  zoom?: boolean;
  /** The Call Assistant's screen help is on (`ca_screen_help`): its keys, Help me now and Look at screen, are listed. */
  screenHelp?: boolean;
  /** The captions and the card are small by default (`ui_compact_floating`): their size keys are listed. */
  compactFloating?: boolean;
}) {
  const { t } = useT();
  const [tab, setTab] = useState<Tab>(start?.tab ?? "guides");
  useEffect(() => {
    if (start) setTab(start.tab);
  }, [start?.seq]); // eslint-disable-line react-hooks/exhaustive-deps
  return (
    <div className="el-page el-page--narrow" data-v2="help">
      <Button variant="quiet" size="sm" icon={Icons.ChevronStartIcon} directional className="el-page__back" onClick={onBack}>{backLabel ?? t("Settings")}</Button>
      <header className="el-page__head"><h1 className="el-title-l">{t("Help")}</h1></header>
      <Tabs label={t("Help")} value={tab} onChange={setTab}
        tabs={[{ value: "guides", label: t("Guides") }, { value: "shortcuts", label: t("Shortcuts") }, { value: "whats_new", label: t("What's new") }, { value: "contact", label: t("Contact support") }]}>
        {tab === "guides" ? <Guides platform={platform} onMacCheck={onMacCheck} />
          : tab === "shortcuts" ? <Shortcuts platform={platform} onSettings={onSettings} threeLevels={threeLevels} zoom={zoom} screenHelp={screenHelp} compactFloating={compactFloating} />
          : tab === "whats_new" ? <WhatsNew /> : <ContactSupport platform={platform} onMacCheck={onMacCheck} />}
      </Tabs>
    </div>
  );
}

/**
 * Every key of the window (classic's "In this window"), the shortcuts that work anywhere on this computer as set in
 * Settings (with screen help, the Call Assistant's too, each saying it works during calls only, as Settings does), and
 * how to get a screenshot of EchoLedger and what to send for support.
 */
function Shortcuts({ platform, onSettings, threeLevels = false, zoom = false, screenHelp = false, compactFloating = false }: {
  platform: string; onSettings?: (page: string) => void; threeLevels?: boolean; zoom?: boolean; screenHelp?: boolean; compactFloating?: boolean;
}) {
  const privacyMode = usePrivacyMode();
  const { t, lang } = useT();
  const [settings, setSettings] = useState<Settings | null>(null);
  const [unread, setUnread] = useState(false);
  useEffect(() => {
    api.settings().then(setSettings, () => setUnread(true));
  }, []);
  const keyList = (label: string, rows: readonly (readonly [string, string, string?])[]) => (
    <dl className="el-keys" aria-label={label}>
      {rows.map(([keys, what, note]) => (
        <div key={`${keys}-${what}`} className="el-keys__row">
          <dt><kbd className="el-kbd" dir="ltr">{keys}</kbd></dt>
          <dd>{t(what)}{note && <span className="el-keys__note el-caption el-secondary">{t(note)}</span>}</dd>
        </div>
      ))}
    </dl>
  );
  // The Call Assistant's keys (Settings' order and names), only while screen help is on, and the window sizes' while the
  // captions and the card are small by default, as Settings lists them.
  const anywhere = [...GLOBAL_SHORTCUTS, ...SHORTCUT_ACTIONS.filter(([action]) => (screenHelp && DURING_CALLS.has(action)) || (compactFloating && WINDOW_SIZE_KEYS.has(action)))];
  return (
    <div className="el-help-keys">
      <h2 className="el-title-s">{t("In this window")}</h2>
      <p className="el-caption el-secondary">{t("They work while EchoLedger is in front, never while you type in a field.")}</p>
      {keyList(t("In this window"), windowKeys(platform, threeLevels, zoom, lang))}
      <h2 className="el-title-s">{t("Anywhere on this computer")}</h2>
      {/* Shortcuts that couldn't be read are said to be so, never shown as "Not set". */}
      {unread && <p className="el-caption el-row__error" role="status" data-testid="shortcuts-unread">{t("Your shortcuts couldn't be read. See them in Keyboard shortcuts.")}</p>}
      {keyList(t("Anywhere on this computer"), anywhere.map(([action, what]) => [
        unread || !settings ? "…" : settings.shortcuts[action as ShortcutAction] ? prettyShortcut(settings.shortcuts[action as ShortcutAction], platform) : t("Not set"), what,
        shortcutWhen(action) ?? undefined,
      ] as const))}
      {onSettings && <Button size="sm" variant="quiet" onClick={() => onSettings("shortcuts")}>{t("Change them in Keyboard shortcuts")}</Button>}
      <Card className="el-help-keys__tip">
        <h2 className="el-body-strong">{t("Screenshots and support")}</h2>
        <p className="el-caption" data-testid="capture-help">{t(captureHelp(privacyMode))}</p>
        {onSettings && <Button size="sm" onClick={() => onSettings("share_privacy")}>{t("Open Screen-share privacy")}</Button>}
      </Card>
    </div>
  );
}

/** The guides and the release notes are the server's, in English only: in another language the page says so above them. */
function EnglishOnly() {
  const { t, lang } = useT();
  return lang === "en" ? null : <p className="el-caption el-secondary">{t("These texts are only in English for now.")}</p>;
}

/** The guide's sections, searched on the server as the person types; one opens to read. */
function Guides({ platform, onMacCheck }: { platform: string; onMacCheck?: () => void }) {
  const { t } = useT();
  const [query, setQuery] = useState("");
  const [hits, setHits] = useState<Load<HelpGuideHit[]>>({ state: "loading" });
  const [attempt, setAttempt] = useState(0);
  const [openId, setOpenId] = useState<string | null>(null);

  useEffect(() => {
    let live = true;
    const q = query.trim();
    const read = () => api.helpGuides(q.length >= 2 ? q : null)
      .then((r) => live && setHits({ state: "ready", value: r?.data ?? [] }))
      .catch((e) => live && setHits({ state: "error", message: helpError(e) }));
    // All of them at once; a search once the typing pauses.
    const timer = q ? window.setTimeout(() => void read(), 300) : (void read(), undefined);
    return () => {
      live = false;
      window.clearTimeout(timer);
    };
  }, [query, attempt]);

  if (openId) return <GuideReader id={openId} onBack={() => setOpenId(null)} />;
  return (
    <div className="el-help">
      <SearchField label={t("Search help")} value={query} onChange={setQuery} />
      {hits.state === "loading" ? (
        <Loading label={t("Loading the guides")}>{Array.from({ length: 4 }, (_, i) => <SkeletonRow key={i} end={false} />)}</Loading>
      ) : hits.state === "error" ? (
        <EmptyState tone="error" icon={Icons.ErrorIcon} title={t("The guides didn't load")} body={hits.message}
          action={<Button onClick={() => { setHits({ state: "loading" }); setAttempt((n) => n + 1); }}>{t("Try again")}</Button>} />
      ) : hits.value.length === 0 ? (
        query.trim() ? (
          <EmptyState icon={Icons.SearchIcon} title={t("No guide matches")} body={t("Try other words, or ask us in Contact support.")}
            action={<Button onClick={() => setQuery("")}>{t("Clear search")}</Button>} />
        ) : (
          <EmptyState icon={Icons.HelpIcon} title={t("No guides yet")} body={t("The user guide isn't here yet. Contact support can help.")} />
        )
      ) : (
        <>
          <EnglishOnly />
          <Card>
            <List label={query.trim() ? t("Matching guides") : t("Guides")} className="el-group__rows">
              {/* The guides are the server's, in English in every language (their titles and lines too): said so. */}
              {hits.value.map((g) => <ListRow key={g.id} compact iconStyle="plain" icon={Icons.TranscriptIcon} title={g.title} meta={previewLine(g.excerpt ?? "") || undefined} lang="en" chevron onClick={() => setOpenId(g.id)} />)}
            </List>
          </Card>
        </>
      )}
      {(platform === "macos" || platform === "windows") && onMacCheck && (
        <Card>
          <List label={t("Checks")} className="el-group__rows">
            {platform === "windows"
              ? <ListRow compact iconStyle="plain" icon={Icons.ReadyIcon} title={t("Windows check")} meta={t("What Windows allows EchoLedger, and how to fix the rest")} chevron onClick={onMacCheck} />
              : <ListRow compact iconStyle="plain" icon={Icons.ReadyIcon} title={t("Mac check")} meta={t("What macOS allows EchoLedger, and how to fix the rest")} chevron onClick={onMacCheck} />}
          </List>
        </Card>
      )}
    </div>
  );
}

/** One section of the guide. */
function GuideReader({ id, onBack }: { id: string; onBack: () => void }) {
  const { t } = useT();
  const [guide, setGuide] = useState<Load<HelpGuide>>({ state: "loading" });
  const [attempt, setAttempt] = useState(0);
  const heading = useRef<HTMLHeadingElement>(null);
  useEffect(() => {
    let live = true;
    api.helpGuide(id).then((g) => live && setGuide({ state: "ready", value: g }), (e) => live && setGuide({ state: "error", message: helpError(e) }));
    return () => {
      live = false;
    };
  }, [id, attempt]);
  // The guide's title takes the focus when it opens, so a screen reader starts there.
  useEffect(() => {
    if (guide.state === "ready") heading.current?.focus();
  }, [guide.state]);
  return (
    <article className="el-help el-help__guide" aria-busy={guide.state === "loading" || undefined}>
      <Button variant="quiet" size="sm" icon={Icons.ChevronStartIcon} directional className="el-page__back" onClick={onBack}>{t("All guides")}</Button>
      {guide.state === "loading" ? (
        <Loading label={t("Loading the guide")}><Skeleton shape="title" /><Skeleton width="long" /><Skeleton width="medium" /></Loading>
      ) : guide.state === "error" ? (
        <EmptyState tone="error" icon={Icons.ErrorIcon} title={t("This guide didn't open")} body={guide.message}
          action={<Button onClick={() => { setGuide({ state: "loading" }); setAttempt((n) => n + 1); }}>{t("Try again")}</Button>} />
      ) : (
        <>
          {/* The server keeps a guide's text in English in every language: said so, for a screen reader's voice and the
              type. The app's own words round it stay the window's. */}
          <h2 className="el-title-m" ref={heading} tabIndex={-1} dir="auto" lang="en">{guide.value.title}</h2>
          <Markdown text={stripTitle(guide.value.markdown, guide.value.title)} top={3} lang="en" />
        </>
      )}
    </article>
  );
}

/** The section's own heading line is the page's title already. */
export function stripTitle(markdown: string, title: string): string {
  const [first, ...rest] = markdown.replace(/^\s+/, "").split("\n");
  const heading = /^#{1,6}\s+(.*)$/.exec(first ?? "");
  return heading && heading[1].trim() === title.trim() ? rest.join("\n") : markdown;
}

/** This platform's last releases, newest first. */
function WhatsNew() {
  const { t } = useT();
  const [releases, setReleases] = useState<Load<WhatsNewRelease[]>>({ state: "loading" });
  const [attempt, setAttempt] = useState(0);
  useEffect(() => {
    let live = true;
    api.helpWhatsNew().then((r) => live && setReleases({ state: "ready", value: r?.data ?? [] }), (e) => live && setReleases({ state: "error", message: helpError(e) }));
    return () => {
      live = false;
    };
  }, [attempt]);
  if (releases.state === "loading") return <Loading label={t("Loading what's new")}>{Array.from({ length: 3 }, (_, i) => <SkeletonRow key={i} end={false} />)}</Loading>;
  if (releases.state === "error") {
    return (
      <EmptyState tone="error" icon={Icons.ErrorIcon} title={t("What's new didn't load")} body={releases.message}
        action={<Button onClick={() => { setReleases({ state: "loading" }); setAttempt((n) => n + 1); }}>{t("Try again")}</Button>} />
    );
  }
  if (releases.value.length === 0) return <EmptyState icon={Icons.HelpIcon} title={t("No release notes yet")} body={t("Notes for each new version of the app appear here.")} />;
  return (
    <div className="el-help">
      <EnglishOnly />
      {releases.value.map((r) => (
        <Card key={`${r.platform}-${r.version}`}>
          <section className="el-help__release" aria-labelledby={`release-${r.version}`}>
            <h2 className="el-body-strong" id={`release-${r.version}`}>{t("Version :version", { version: r.version })}</h2>
            {r.released_at && <p className="el-caption el-secondary">{rowDate(r.released_at)}</p>}
            <Markdown text={r.notes} top={3} />
          </section>
        </Card>
      ))}
    </div>
  );
}

/** Exactly what "Include a report from this computer" attaches (undefined: still asking the core), in the window's
 * language: "Mac check" on a Mac and "Windows check" on Windows, where the report comes from; "device check" elsewhere. */
export function reportLine(platform: string, sentAt: string | null | undefined): string {
  if (sentAt === undefined) return tNow("Looking for this computer's last report…");
  if (!sentAt) return tNow("No report from this computer yet");
  const date = sentenceDate(sentAt) || sentAt;
  if (platform === "macos") return tNow("Your last Mac check report, from :date", { date });
  return platform === "windows" ? tNow("Your last Windows check report, from :date", { date }) : tNow("Your last device check report, from :date", { date });
}

/** WhatsApp support and Send feedback above the message to support. */
function ContactSupport({ platform, onMacCheck }: { platform: string; onMacCheck?: () => void }) {
  return (
    <div className="el-help">
      <SupportRows />
      <EmailSupport platform={platform} onMacCheck={onMacCheck} />
    </div>
  );
}

/** WhatsApp support (only with the server's WhatsApp link) and Send feedback, as rows. */
function SupportRows() {
  const { t } = useT();
  // null: no link from the server, or a core without the command yet; WhatsApp support is then hidden.
  const [contact, setContact] = useState<SupportContact | null>(null);
  const [feedback, setFeedback] = useState(false);
  const [openError, setOpenError] = useState<string | null>(null);
  useEffect(() => {
    let live = true;
    api.supportContact().then((c) => live && setContact(c?.whatsappUrl ? c : null), () => live && setContact(null));
    return () => {
      live = false;
    };
  }, []);
  const whatsapp = () => {
    setOpenError(null);
    api.supportWhatsappOpen().catch((e) => setOpenError(helpError(e)));
  };
  return (
    <>
      <Card>
        <List label={t("Talk to us")} className="el-group__rows">
          {contact && (
            <ListRow compact iconStyle="plain" icon={Icons.ChatAppIcon} title={t("WhatsApp support")} meta={contact.whatsapp ? <span dir="ltr">{contact.whatsapp}</span> : t("Chat with the team")}
              chevron onClick={whatsapp} />
          )}
          <ListRow compact iconStyle="plain" icon={Icons.FeedbackIcon} title={t("Send feedback")} meta={t("An idea or a problem? Tell the team.")} chevron onClick={() => setFeedback(true)} />
        </List>
        {openError && <p className="el-field__error el-help__row-error" role="alert">{openError}</p>}
      </Card>
      {feedback && <FeedbackSheet onClose={() => setFeedback(false)} />}
    </>
  );
}

/** What the person is told when feedback wasn't sent: too many at once (with when to try again), offline, or the refusal. */
export function feedbackError(e: unknown): string {
  const code = typeof e === "object" && e ? (e as { code?: unknown }).code : undefined;
  if (code === "too_many_attempts") {
    const seconds = Number((e as { retry_after?: unknown }).retry_after);
    if (!Number.isFinite(seconds) || seconds <= 0) return tNow("You've sent a lot of feedback. Try again in a few minutes.");
    const minutes = Math.max(1, Math.ceil(seconds / 60));
    return tcNow("You've sent a lot of feedback. Try again in :count minute.|You've sent a lot of feedback. Try again in :count minutes.", minutes);
  }
  if (code === "offline") return tNow("You're offline. Send it again when you're back online.");
  return helpError(e);
}

/** The kinds of feedback in the window's language, Idea first. */
const kinds = (): readonly (readonly [FeedbackKind, string])[] => [["idea", tNow("Idea")], ["problem", tNow("Problem")], ["other", tNow("Other")]];

/** Send feedback: its kind (Idea first), the words and Send; thanks once it went, the words kept when it didn't. */
function FeedbackSheet({ onClose }: { onClose: () => void }) {
  const { t } = useT();
  const [kind, setKind] = useState<FeedbackKind>("idea");
  const [message, setMessage] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [sent, setSent] = useState(false);
  const send = async () => {
    if (!message.trim() || busy) return;
    setBusy(true);
    setError(null);
    try {
      await api.appFeedback(message.trim(), kind);
      setSent(true);
    } catch (e) {
      setError(feedbackError(e));
    } finally {
      setBusy(false);
    }
  };
  return (
    <Sheet open title={t("Send feedback")} description={sent ? undefined : t("The team reads every message. Please don't include passwords or private details.")} onClose={onClose}
      actions={sent ? <Button variant="primary" onClick={onClose}>{t("Done")}</Button> : (
        <>
          <Button onClick={onClose}>{t("Cancel")}</Button>
          <Button variant="primary" disabled={!message.trim()} loading={busy} loadingLabel={t("Sending…")} onClick={() => void send()}>{t("Send")}</Button>
        </>
      )}>
      {sent ? (
        <div className="el-help__sent" role="status">
          <p className="el-body-strong">{t("Thanks. Your feedback went straight to the team.")}</p>
        </div>
      ) : (
        <form className="el-form" onSubmit={(e) => { e.preventDefault(); void send(); }}>
          <div className="el-filterbar el-help__kinds" role="group" aria-label={t("What's it about?")}>
            {kinds().map(([value, label]) => <Chip key={value} label={label} selected={kind === value} onToggle={() => setKind(value)} />)}
          </div>
          <TextArea label={t("Your feedback")} value={message} rows={6} maxLength={FEEDBACK_MAX} onChange={(e) => setMessage(e.target.value)}
            hint={t(":count of :max characters", { count: message.length.toLocaleString("en"), max: FEEDBACK_MAX.toLocaleString("en") })} />
          {error && <p className="el-field__error" role="alert">{error}</p>}
        </form>
      )}
    </Sheet>
  );
}

/** A message to support, with this computer's last device check only when ticked. */
function EmailSupport({ platform, onMacCheck }: { platform: string; onMacCheck?: () => void }) {
  const { t } = useT();
  // The last report this computer sent; null when there is none, or when the core can't say yet (an older core).
  const [sentAt, setSentAt] = useState<string | null | undefined>(undefined);
  useEffect(() => {
    let live = true;
    api.lastDeviceReport().then((r) => live && setSentAt(r?.sentAt ?? null), () => live && setSentAt(null));
    return () => {
      live = false;
    };
  }, []);
  const [subject, setSubject] = useState("");
  const [message, setMessage] = useState("");
  const [attach, setAttach] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [sent, setSent] = useState(false);
  const done = useRef<HTMLHeadingElement>(null);
  useEffect(() => {
    if (sent) done.current?.focus();
  }, [sent]);

  if (sent) {
    return (
      <Card>
        <div className="el-help__sent" role="status">
          <h2 className="el-body-strong" ref={done} tabIndex={-1}>{t("Message sent")}</h2>
          <p className="el-secondary">{t("Support replies to your account's email address, usually within a working day.")}</p>
          <Button onClick={() => { setSent(false); setSubject(""); setMessage(""); setAttach(false); }}>{t("Write another")}</Button>
        </div>
      </Card>
    );
  }
  const send = async () => {
    setBusy(true);
    setError(null);
    try {
      await api.supportSend(subject.trim(), message.trim(), attach && !!sentAt);
      setSent(true);
    } catch (e) {
      setError(helpError(e));
    } finally {
      setBusy(false);
    }
  };
  return (
    <Card>
      <form className="el-form" onSubmit={(e) => { e.preventDefault(); void send(); }}>
        <p className="el-secondary">{t("Tell us what happened and what you expected. We reply by email.")}</p>
        <TextField label={t("Subject")} value={subject} maxLength={SUBJECT_MAX} required onChange={(e) => setSubject(e.target.value)} />
        <TextArea label={t("Message")} value={message} rows={8} maxLength={MESSAGE_MAX} required onChange={(e) => setMessage(e.target.value)}
          hint={t(":count of :max characters", { count: message.length.toLocaleString("en"), max: MESSAGE_MAX.toLocaleString("en") })} />
        <div className="el-help__report">
          <Checkbox label={t("Include a report from this computer")} checked={attach && !!sentAt} disabled={!sentAt} onChange={(e) => setAttach(e.target.checked)}
            hint={sentAt ? t(":line: the app version, the system and what it allows EchoLedger. Never your recordings or transcripts.", { line: reportLine(platform, sentAt) })
              : t(":line.", { line: reportLine(platform, sentAt) })} />
          {platform === "macos" && onMacCheck && <Button variant="quiet" size="sm" onClick={onMacCheck}>{t("Run the Mac check first")}</Button>}
          {platform === "windows" && onMacCheck && <Button variant="quiet" size="sm" onClick={onMacCheck}>{t("Run the Windows check first")}</Button>}
        </div>
        {error && <p className="el-field__error" role="alert">{error}</p>}
        <div className="el-page__actions">
          <Button type="submit" variant="primary" disabled={!subject.trim() || !message.trim()} loading={busy} loadingLabel={t("Sending…")}>{t("Send")}</Button>
        </div>
      </form>
    </Card>
  );
}
