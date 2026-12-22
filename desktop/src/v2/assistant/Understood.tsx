// "Here's what I understood" (V23-22, CA-B3): Get ready's result, to read and fix. While it runs, its progress lines;
// then a summary in the window's language (with the other language a switch away), up to 3 quick questions answered by
// typing or speaking, the likely questions with their answers (Edit keeps them as "Your words", Practice this), the
// stories, the questions to ask, and for a client or boss call what they asked for, what is done and left, and the
// opening (Edit, Shorter). "Something wrong? Tell me" fixes it on the spot; the opening's Edit and Shorter and the quick
// answers are corrections too, and say so. After the prep's corrections (corrections_left 0, or the server's 429
// corrections_used) the page asks for Get ready again. Then Practice first or Start the call.
import { useEffect, useId, useRef, useState, type ReactNode } from "react";
import { isRtl, lineDir, t, tc } from "../../i18n";
import type { AssistPrepV2, PrepResult } from "../../lib/ipc";
import { Badge, Button, Card, Icon, Icons, Loading, Skeleton } from "../components";
import { progressLine, readyState, tierName, type CallKind } from "./prep";

/** The last spoken answer to a quick question: its words for the field `key`; `n` counts them, so the same words
 * said again still come. */
export type Spoken = { key: string; text: string; n: number } | null;

/** A quick question's own line under its field: why its spoken answer was refused (`error`), or a note. */
export type QuickLine = { text: string; error: boolean };

export type UnderstoodActions = {
  /** "Something wrong? Tell me" and the quick questions' answers: true when the prep took it. */
  correct: (text: string) => Promise<boolean>;
  ownAnswer: (n: number, text: string) => Promise<boolean>;
  /** A quick question answered by speaking: the microphone until Send, then its words into the field ([`Spoken`]). */
  speak: (key: string) => Promise<void>;
  /** The spoken answer is in its field: it is used, and never comes again (a page drawn again included). */
  spokenUsed?: () => void;
  /** Something was typed into quick question `key`: its line goes. */
  quickTyped?: (key: string) => void;
  /** The one way to practise ("Practice first", "Practice this"). */
  practise: (question: number | null) => void;
  start: () => void;
  prepare: () => void;
  edit: () => void;
};

const list = (items: (string | null | undefined)[] | null | undefined) => (items ?? []).map((s) => (s ?? "").trim()).filter(Boolean);

/** The summary to show first and the other one (pure): the window's language first, when both are there and differ. */
export function summaries(result: PrepResult, urduWindow: boolean): { shown: string; other: string | null; otherLabel: string } {
  const own = (result.summary ?? "").trim();
  const en = (result.summary_en ?? "").trim();
  if (!own || !en || own === en) return { shown: own || en, other: null, otherLabel: "" };
  return urduWindow ? { shown: own, other: en, otherLabel: t("Show in English") } : { shown: en, other: own, otherLabel: t("Show in my language") };
}

function Section({ title, children, count }: { title: string; children: React.ReactNode; count?: number }) {
  const id = useId();
  return (
    <section className="el-understood__part" aria-labelledby={id}>
      <h3 className="el-caption el-body-strong el-understood__head" id={id} dir="auto">{title}{count !== undefined ? ` (${count})` : ""}</h3>
      {children}
    </section>
  );
}

/** What a change here costs (pure): one of the prep's corrections, with how many are left when the server said. */
export function correctionLine(left: number | null): string {
  return typeof left === "number" && left >= 0 ? tc("Uses 1 correction. :count left.|Uses 1 correction. :count left.", left) : t("Uses 1 correction.");
}

function QuickQuestions({ questions, actions, spoken, recording, left, voice, lines }: {
  questions: { key: string; question: string }[];
  actions: UnderstoodActions;
  spoken: Spoken;
  /** A question answered by voice now: its recording bar stands in place of its field. */
  recording: { key: string; bar: ReactNode } | null;
  left: number | null;
  /** A spoken answer is taken (the server reads its words without keeping a voice note). */
  voice: boolean;
  /** Each question's own line under its field. */
  lines: Record<string, QuickLine | null>;
}) {
  const [answers, setAnswers] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  // A spoken answer's words come into its field, after anything typed there: nothing the person wrote is lost. Once:
  // the page is told it was used, so a page drawn again never adds it twice.
  useEffect(() => {
    if (!spoken) return;
    setAnswers((a) => {
      const typed = (a[spoken.key] ?? "").trimEnd();
      return { ...a, [spoken.key]: typed ? `${typed} ${spoken.text.trim()}` : spoken.text.trim() };
    });
    actions.spokenUsed?.();
  }, [spoken?.n]); // eslint-disable-line react-hooks/exhaustive-deps -- once for each spoken answer
  // The keyboard follows the recording: to its Done as it starts (the bar draws it focused), back to the question's
  // field when the bar goes (Done, Cancel, a refusal, speaking turned off). Only from nowhere (the Done went with the
  // bar) or from that question's row: a keyboard taken elsewhere meanwhile ("Something wrong? Tell me", another
  // question) stays there.
  const recordedKey = useRef<string | null>(null);
  useEffect(() => {
    const was = recordedKey.current;
    recordedKey.current = recording?.key ?? null;
    if (!was || was === recording?.key) return;
    const field = document.getElementById(`quick-${was}`);
    const active = document.activeElement;
    const free = !active || active === document.body || !active.isConnected || !!field?.closest("li")?.contains(active);
    if (free) field?.focus();
  }, [recording?.key]);
  const given = questions.filter((q) => (answers[q.key] ?? "").trim());
  const send = async () => {
    setBusy(true);
    try {
      const text = given.map((q) => `${q.question}\n${answers[q.key].trim()}`).join("\n\n");
      if (await actions.correct(text)) setAnswers({});
    } finally {
      setBusy(false);
    }
  };
  return (
    <Section title={t("A few quick questions")}>
      <p className="el-secondary" dir="auto">{t("Your answers make the help better.")}</p>
      <ul className="el-understood__quick">
        {questions.map((q) => (
          <li key={q.key} className="el-understood__quick-row">
            <label className="el-field__label" htmlFor={`quick-${q.key}`} dir="auto">{q.question}</label>
            {recording?.key === q.key ? (
              <div className="el-box__input el-box__input--recording">{recording.bar}</div>
            ) : (
              <span className="el-understood__quick-input">
                <input id={`quick-${q.key}`} className="el-input el-understood__quick-field" dir="auto" value={answers[q.key] ?? ""}
                  aria-describedby={lines[q.key] ? `quick-${q.key}-line` : undefined}
                  onChange={(e) => {
                    setAnswers((a) => ({ ...a, [q.key]: e.target.value }));
                    actions.quickTyped?.(q.key);
                  }} />
                {voice && (
                  <Button variant="quiet" icon={Icons.MicIcon} aria-label={t("Answer by speaking: :question", { question: q.question })}
                    disabled={!!recording} onClick={() => void actions.speak(q.key)} />
                )}
              </span>
            )}
            {/* Its own refusal (or that speaking is off now) under it, never at the foot of the page. */}
            {lines[q.key] && (
              <p id={`quick-${q.key}-line`} className={lines[q.key]!.error ? "el-field__error" : "el-caption"} role={lines[q.key]!.error ? "alert" : "status"}
                dir={lineDir(lines[q.key]!.text)}>{lines[q.key]!.text}</p>
            )}
          </li>
        ))}
      </ul>
      <Button size="sm" variant="secondary" disabled={given.length === 0} loading={busy} loadingLabel={t("Updating…")} onClick={() => void send()}>{t("Update my preparation")}</Button>
      <p className="el-caption" dir="auto">{correctionLine(left)}</p>
    </Section>
  );
}

function LikelyQuestion({ n, q, actions }: { n: number; q: NonNullable<PrepResult["questions"]>[number]; actions: UnderstoodActions }) {
  const [open, setOpen] = useState(n === 0);
  const [editing, setEditing] = useState(false);
  const [draft, setDraft] = useState(q.answer ?? "");
  const [saving, setSaving] = useState(false);
  const answerId = useId();
  const save = async () => {
    setSaving(true);
    try {
      if (await actions.ownAnswer(n, draft)) setEditing(false);
    } finally {
      setSaving(false);
    }
  };
  return (
    <li className="el-understood__q">
      <button type="button" className="el-understood__q-head" aria-expanded={open} aria-controls={answerId} onClick={() => setOpen((o) => !o)}>
        <Icon icon={open ? Icons.ChevronDownIcon : Icons.ChevronEndIcon} />
        <span dir="auto">{q.q}</span>
        {q.own && <Badge tone="accent">{t("Your words")}</Badge>}
        {q.type === "out_of_scope" && <Badge>{t("Outside this role")}</Badge>}
      </button>
      {open && (
        <div className="el-understood__q-body" id={answerId}>
          {editing ? (
            <>
              <textarea className="el-input el-understood__edit" aria-label={t("Your answer")} dir="auto" rows={4} value={draft} onChange={(e) => setDraft(e.target.value)} autoFocus />
              <span className="el-understood__actions">
                <Button size="sm" variant="quiet" onClick={() => setEditing(false)}>{t("Cancel")}</Button>
                <Button size="sm" variant="primary" loading={saving} disabled={!draft.trim()} onClick={() => void save()}>{t("Save")}</Button>
              </span>
            </>
          ) : (
            <>
              {q.answer && <p className="el-understood__answer" dir="auto">{q.answer}</p>}
              <span className="el-understood__actions">
                <Button size="sm" variant="quiet" icon={Icons.RenameIcon} onClick={() => { setDraft(q.answer ?? ""); setEditing(true); }}>{t("Edit")}</Button>
                <Button size="sm" variant="quiet" icon={Icons.PracticeIcon} onClick={() => actions.practise(n)}>{t("Practice this")}</Button>
              </span>
            </>
          )}
        </div>
      )}
    </li>
  );
}

function Opening({ text, actions, left }: { text: string; actions: UnderstoodActions; left: number | null }) {
  const [editing, setEditing] = useState(false);
  const [draft, setDraft] = useState(text);
  const [busy, setBusy] = useState<"save" | "shorter" | null>(null);
  const run = async (kind: "save" | "shorter", line: string) => {
    setBusy(kind);
    try {
      if (await actions.correct(line) && kind === "save") setEditing(false);
    } finally {
      setBusy(null);
    }
  };
  return (
    <Section title={t("Your opening")}>
      <p className="el-secondary" dir="auto">{t("Shown on the card when the call starts.")}</p>
      {editing ? (
        <>
          <textarea className="el-input el-understood__edit" aria-label={t("Your opening")} dir="auto" rows={4} value={draft} onChange={(e) => setDraft(e.target.value)} autoFocus />
          <span className="el-understood__actions">
            <Button size="sm" variant="quiet" onClick={() => setEditing(false)}>{t("Cancel")}</Button>
            <Button size="sm" variant="primary" loading={busy === "save"} disabled={!draft.trim()}
              onClick={() => void run("save", `Use this opening, word for word:\n${draft.trim()}`)}>{t("Save")}</Button>
          </span>
        </>
      ) : (
        <>
          <blockquote className="el-understood__opening" dir="auto">{text}</blockquote>
          <span className="el-understood__actions">
            <Button size="sm" variant="quiet" icon={Icons.RenameIcon} onClick={() => { setDraft(text); setEditing(true); }}>{t("Edit")}</Button>
            <Button size="sm" variant="quiet" loading={busy === "shorter"} onClick={() => void run("shorter", "Make the opening shorter.")}>{t("Shorter")}</Button>
          </span>
        </>
      )}
      <p className="el-caption" dir="auto">{correctionLine(left)}</p>
    </Section>
  );
}

function TellMe({ actions, correctionsLeft, used: refused, interview, held }: { actions: UnderstoodActions; correctionsLeft: number | null; used: boolean; interview: boolean; held: boolean }) {
  const [text, setText] = useState("");
  const [busy, setBusy] = useState(false);
  const send = async () => {
    setBusy(true);
    try {
      if (await actions.correct(text)) setText("");
    } finally {
      setBusy(false);
    }
  };
  const used = correctionsLeft === 0 || refused;
  // Empty, the field reads as its example does (right to left in Urdu); typed, as its words do.
  const example = interview ? t("e.g. I left that job in March.") : t("e.g. The payment page is done now.");
  return (
    <div className="el-understood__tell">
      <label className="el-field__label" htmlFor="understood-tell" dir="auto">{t("Something wrong? Tell me")}</label>
      {used ? (
        <span className="el-understood__actions">
          <span className="el-secondary" dir="auto">{t("Press Get ready again.")}</span>
          <Button size="sm" variant="secondary" disabled={held} onClick={actions.prepare}>{t("Get ready again")}</Button>
        </span>
      ) : (
        <span className="el-understood__quick-input">
          <input id="understood-tell" className="el-input el-understood__quick-field" dir={text ? "auto" : lineDir(example)} value={text} placeholder={example}
            onChange={(e) => setText(e.target.value)} onKeyDown={(e) => { if (e.key === "Enter" && text.trim()) void send(); }} />
          <Button size="sm" variant="secondary" loading={busy} disabled={!text.trim()} onClick={() => void send()}>{t("Send")}</Button>
        </span>
      )}
    </div>
  );
}

export function Understood({ prep, kind, actions, error, spoken, startLabel, ready, correctionsUsed = false, quickRecording = null, quickVoice = false, quickLines = {} }: {
  prep: AssistPrepV2;
  kind: CallKind;
  actions: UnderstoodActions;
  error: string | null;
  /** The last spoken answer to a quick question. */
  spoken: Spoken;
  /** The start button's words ("Start the call", or "Ready for your call" once armed). */
  startLabel: string;
  /** Armed: the start button is done. */
  ready: boolean;
  /** The server refused a correction as the prep's last (429 corrections_used). */
  correctionsUsed?: boolean;
  /** A quick question answered by voice now, and its recording bar. */
  quickRecording?: { key: string; bar: ReactNode } | null;
  /** The quick questions take a spoken answer ([`quickVoiceOn`]). */
  quickVoice?: boolean;
  /** Each quick question's own line (a refusal of its spoken answer, or that speaking is off now). */
  quickLines?: Record<string, QuickLine | null>;
}) {
  const state = readyState(prep);
  const [since] = useState(() => Date.now());
  const [now, setNow] = useState(() => Date.now());
  const [other, setOther] = useState(false);
  const [all, setAll] = useState(false);
  useEffect(() => {
    if (state !== "building") return;
    const id = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(id);
  }, [state]);
  const build = prep.prep;
  const result = build?.result ?? null;
  // While a quick question's voice note records, the page stays (Edit prep, Get ready again wait): its words would be lost.
  const held = !!quickRecording;
  const interview = kind === "interview" || kind === "practice";

  if (state === "building" || (state === "none" && !result)) {
    const line = progressLine(prep, kind, now - since);
    return (
      <div className="el-card el-understood" data-testid="understood-progress">
        <Loading label={line}>
          <p className="el-body-strong" aria-hidden="true" dir={lineDir(line)}>{line}</p>
          <Skeleton width="long" /><Skeleton width="medium" /><Skeleton width="long" />
        </Loading>
      </div>
    );
  }
  if (state === "failed" || !result) {
    const line = build?.error === "budget_exhausted" ? t("This month’s preparing is used up. It starts again next month.") : t("Get ready could not finish. Try again.");
    return (
      <div className="el-card el-understood" data-testid="understood-failed">
        <p className="el-body" role="alert" dir={lineDir(line)}>{line}</p>
        <span className="el-understood__actions">
          <Button variant="primary" onClick={actions.prepare}>{t("Try again")}</Button>
          <Button variant="quiet" onClick={actions.edit}>{t("Edit prep")}</Button>
        </span>
      </div>
    );
  }

  const sum = summaries(result, isRtl());
  const questions = (result.questions ?? []).filter((q) => q && q.q);
  const shownQuestions = all ? questions : questions.slice(0, 5);
  const quick = (result.missing_info ?? []).filter((m) => m && m.question).slice(0, 3);
  const notDone = (result.not_done ?? []).filter((n) => n && n.item);
  return (
    <div className="el-understood" data-testid="understood">
      <div className="el-understood__top">
        <h2 className="el-title-s" dir="auto">{t("Here’s what I understood")}</h2>
        <Badge tone={state === "stale" ? "warning" : "success"}>{state === "stale" ? t("Changed") : t("Ready")}</Badge>
        {build?.tier && <span className="el-caption">{tierName(build.tier)}</span>}
        <Button size="sm" variant="quiet" icon={Icons.RenameIcon} disabled={held} onClick={actions.edit}>{t("Edit prep")}</Button>
      </div>
      {state === "stale" && (
        <p className="el-understood__note" role="note" dir="auto">
          {t("You changed something since. Press Get ready again to use it.")}{" "}
          <Button size="sm" variant="secondary" disabled={held} onClick={actions.prepare}>{t("Get ready again")}</Button>
        </p>
      )}
      {build?.notice === "prep_light_to_save" && <p className="el-caption" role="note" dir="auto">{t("Made with Light to save this month’s preparing.")}</p>}

      <Card className="el-understood__card">
        {sum.shown && <p className="el-body el-understood__summary" dir="auto">{other && sum.other ? sum.other : sum.shown}</p>}
        {sum.other && <Button size="sm" variant="quiet" className="el-understood__switch" onClick={() => setOther((o) => !o)}>{other ? (isRtl() ? t("Show in my language") : t("Show in English")) : sum.otherLabel}</Button>}
        {!interview && list(result.asked).length > 0 && (
          <Section title={t("They asked for")}><ul className="el-understood__list">{list(result.asked).map((a) => <li key={a}><span dir="auto">{a}</span></li>)}</ul></Section>
        )}
        {!interview && list(result.done).length > 0 && (
          <Section title={t("Done")}><ul className="el-understood__list">{list(result.done).map((a) => <li key={a}><span dir="auto">{a}</span></li>)}</ul></Section>
        )}
        {!interview && notDone.length > 0 && (
          <Section title={t("Not done yet")}>
            <ul className="el-understood__list">
              {notDone.map((n) => <li key={n.item}><span dir="auto">{[n.item, n.status, n.reason, n.date].filter((p) => p && p.trim()).join(" · ")}</span></li>)}
            </ul>
          </Section>
        )}
        {interview && list(result.gaps).length > 0 && (
          <Section title={t("Be ready to talk about")}><ul className="el-understood__list">{list(result.gaps).map((a) => <li key={a}><span dir="auto">{a}</span></li>)}</ul></Section>
        )}
        <TellMe actions={actions} correctionsLeft={build?.corrections_left ?? null} used={correctionsUsed} interview={interview} held={held} />
      </Card>

      {quick.length > 0 && <Card className="el-understood__card"><QuickQuestions questions={quick} actions={actions} spoken={spoken} recording={quickRecording} left={build?.corrections_left ?? null} voice={quickVoice} lines={quickLines} /></Card>}

      {!interview && result.opening?.trim() && <Card className="el-understood__card"><Opening text={result.opening.trim()} actions={actions} left={build?.corrections_left ?? null} /></Card>}
      {interview && result.intro?.trim() && (
        <Card className="el-understood__card">
          <Section title={t("Your 60-second intro")}><p className="el-understood__answer" dir="auto">{result.intro.trim()}</p></Section>
        </Card>
      )}

      {questions.length > 0 && (
        <Card className="el-understood__card">
          <Section title={interview ? t("Likely questions, and what you can say") : t("They may ask")} count={questions.length}>
            <ul className="el-understood__questions">
              {shownQuestions.map((q) => <LikelyQuestion key={`${questions.indexOf(q)}-${q.q}`} n={questions.indexOf(q)} q={q} actions={actions} />)}
            </ul>
            {questions.length > shownQuestions.length && <Button size="sm" variant="quiet" onClick={() => setAll(true)}>{t("Show all :count", { count: String(questions.length) })}</Button>}
          </Section>
        </Card>
      )}

      {(result.stories ?? []).length > 0 && (
        <Card className="el-understood__card">
          <Section title={t("Your stories")}>
            <ul className="el-understood__list">
              {(result.stories ?? []).filter((s) => s && s.title).map((s) => (
                <li key={s.title}><span className="el-body-strong" dir="auto">{s.title}</span>{[s.situation, s.action, s.result].filter(Boolean).length > 0 && <span className="el-secondary el-understood__story" dir="auto">{[s.situation, s.action, s.result].filter(Boolean).join(" ")}</span>}</li>
              ))}
            </ul>
          </Section>
        </Card>
      )}

      {list(result.ask_them).length > 0 && (
        <Card className="el-understood__card">
          <Section title={t("Questions to ask them")}><ul className="el-understood__list">{list(result.ask_them).map((a) => <li key={a}><span dir="auto">{a}</span></li>)}</ul></Section>
        </Card>
      )}

      {error && <p className="el-field__error" role="alert" dir={lineDir(error)}>{error}</p>}
      <div className="el-understood__go">
        <Button variant="secondary" icon={Icons.PracticeIcon} onClick={() => actions.practise(null)}>{t("Practice first")}</Button>
        <Button variant="primary" icon={ready ? Icons.CheckIcon : Icons.HeadsetIcon} disabled={ready} onClick={actions.start}>{startLabel}</Button>
      </div>
    </div>
  );
}
