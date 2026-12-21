// Get ready for one call (V23-22, CA-B2/CA-B3): the kind's boxes (Composer), then under them the name, when, the
// answer language, the tier (only the plan's, with ca_tiers) and Screen help; More options (folded) holds the old brief
// fields; [Get ready] shows its progress, then "Here's what I understood" (Understood). Start arms the prep until the
// call begins ("Ready for your call"); a call already running gets it at once. Start works with nothing typed at all,
// and nothing needs a project. A prep is made on the server the first time something is sent, so an empty page leaves
// nothing behind. Every limit and refusal is the server's (prep.ts).
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { isRtl, lineDir, t } from "../../i18n";
import { api, listenForFileDrops, listenTo, type AssistPrepV2, type Entitlements, type LibraryFile, type PrepItem, type PrepSection } from "../../lib/ipc";
import { claimFileDrops } from "../../lib/dropTarget";
import { planName } from "../../lib/entitlements";
import { unlessStarting } from "../../lib/assistButton";
import { Badge, Button, Card, Icons, RadioGroup, Segmented, Select, TextArea, TextField } from "../components";
import { assist, CONSENT_LINE, type LanguageHelp, type PrepDraft, type SessionActive } from "../assist/adapter";
import { isSessionActive, sessionActiveOf, sessionActiveWords } from "../assist/card";
import { ScreenHelpPrepSwitch } from "../assist/screenHelp/PrepSwitch";
import { Composer, RecordingBar, type BoxActions, type Recording } from "./Composer";
import { Understood, type UnderstoodActions } from "./Understood";
import { ProjectRow, WhoChips } from "./PrepClient";
import { SaveCvOffer } from "./PrepInterview";
import { startPractice } from "./practiceEntry";
import {
  ANSWER_LANGUAGES, BEST_COUNTS, boxesOf, draftOf, fileName, filesFull, firstTier, getReady, itemsOf, KIND_WORDS, limitsLine, limitsOf, needsPolling,
  planTiers, POLL_MS, readyState, refusalWords, remember, remembered, sizesOf, TIER_KEY, TIER_WORDS, tierName, voiceFull, type CallKind, type Tier, type Who,
} from "./prep";

export type PrepFormProps = {
  kind: CallKind;
  /** A prep opened from Coming up; none: a new one. */
  prep?: AssistPrepV2 | null;
  projects: { id: string; name: string }[];
  /** The call recording now (its client ref): Start joins it at once. */
  callRef: string | null;
  entitlements: Entitlements | null | undefined;
  /** ca_tiers: the tier row. */
  tiersOn: boolean;
  /** The profile's name: how Me introduces themself, unless changed. */
  profileName: string;
  /** The page it goes back to. */
  onBack: () => void;
  onStarted: () => void;
};

const OLD_FIELDS = ["title", "counterpart", "company", "goals", "done", "not_done", "to_discuss", "instructions"] as const;
type OldField = (typeof OLD_FIELDS)[number];

function whoOf(prep: AssistPrepV2 | null | undefined): Who {
  return prep?.meeting_type === "boss" ? "boss" : "client";
}

/** The page's point → the box under it (its data-prep-box), when there is one. */
function boxAt(at: { x: number; y: number } | null): PrepSection | null {
  if (!at || typeof document === "undefined" || typeof document.elementFromPoint !== "function") return null;
  const box = document.elementFromPoint(at.x, at.y)?.closest("[data-prep-box]");
  return (box?.getAttribute("data-prep-box") as PrepSection | null) ?? null;
}

/** The box the page scrolls in (the nearest one that scrolls), to start it at its top. */
function scroller(from: HTMLElement | null): HTMLElement | null {
  for (let el = from?.parentElement ?? null; el; el = el.parentElement) {
    const { overflowY } = getComputedStyle(el);
    if ((overflowY === "auto" || overflowY === "scroll") && el.scrollHeight > el.clientHeight) return el;
  }
  return null;
}

/** The draft fields of a prep, to save it whole (the server takes them all). */
function draftFields(prep: AssistPrepV2): PrepDraft & { id: string } {
  return {
    id: prep.id, meeting_type: prep.meeting_type, title: prep.title, counterpart: prep.counterpart, company: prep.company, project_id: prep.project_id,
    goals: prep.goals, done: prep.done, not_done: prep.not_done, to_discuss: prep.to_discuss, instructions: prep.instructions, hint_level: prep.hint_level,
    mode: prep.mode, language_help: prep.language_help, scheduled_at: prep.scheduled_at,
  };
}

export function PrepForm({ kind, prep: given = null, projects, callRef, entitlements, tiersOn, profileName, onBack, onStarted }: PrepFormProps) {
  const [prep, setPrep] = useState<AssistPrepV2 | null>(given);
  const prepRef = useRef<AssistPrepV2 | null>(given);
  const keep = useCallback((next: AssistPrepV2 | null | ((p: AssistPrepV2 | null) => AssistPrepV2 | null)) => {
    const value = typeof next === "function" ? next(prepRef.current) : next;
    prepRef.current = value;
    setPrep(value);
  }, []);
  const [view, setView] = useState<"boxes" | "result">(() => (given && readyState(given) !== "none" ? "result" : "boxes"));
  const [who, setWho] = useState<Who>(() => whoOf(given));
  const [name, setName] = useState(() => given?.my_name || profileName);
  const [when, setWhen] = useState<"now" | "later">(given?.scheduled_at ? "later" : "now");
  const [at, setAt] = useState(given?.scheduled_at?.slice(0, 16) ?? "");
  const [answerLanguage, setAnswerLanguage] = useState("english");
  const [errors, setErrors] = useState<Record<string, string | null>>({});
  const [busy, setBusy] = useState<string | null>(null);
  const [recording, setRecording] = useState<(Recording & { quick?: string }) | null>(null);
  const recordingRef = useRef(recording);
  recordingRef.current = recording;
  const [perBox, setPerBox] = useState<number | null>(null);
  const [library, setLibrary] = useState<LibraryFile[]>([]);
  const [cvOffer, setCvOffer] = useState<string | null>(null);
  const [dropOver, setDropOver] = useState<PrepSection | null>(null);
  const [armed, setArmed] = useState(given?.status === "armed");
  const [activeFor, setActiveFor] = useState<{ practice: boolean; question: number | null; running: SessionActive } | null>(null);
  const [spoken, setSpoken] = useState<Record<string, string>>({});
  const creating = useRef<Promise<AssistPrepV2> | null>(null);

  // Opened, and between the boxes and the result: the page starts at its top.
  const root = useRef<HTMLDivElement | null>(null);
  useEffect(() => {
    const box = scroller(root.current);
    if (box) box.scrollTop = 0;
  }, [view]);

  const boxes = useMemo(() => boxesOf(kind), [kind]);
  const limits = limitsOf(prep, entitlements);
  const tiers = tiersOn ? planTiers(limits, entitlements) : null;
  const [tier, setTier] = useState<Tier | null>(() => firstTier(tiers, remembered(TIER_KEY), limits));
  useEffect(() => {
    if (tiers && (!tier || !tiers.includes(tier))) setTier(firstTier(tiers, remembered(TIER_KEY), limits));
  }, [tiers?.join(), limits?.default_tier]); // eslint-disable-line react-hooks/exhaustive-deps
  const mode = tier ? TIER_WORDS[tier].mode : prep?.mode ?? null;
  const items = prep?.items ?? [];
  const interview = kind === "interview" || kind === "practice";
  const setError = (key: string, line: string | null) => setErrors((e) => ({ ...e, [key]: line }));
  const words = (e: unknown) => refusalWords(e, limits, (key) => planName(entitlements?.plans.find((p) => p.key === key) ?? { key, name: "" }));

  // The prep, made on the server the first time it is needed (once, however many boxes ask together).
  const ensure = useCallback(async (): Promise<AssistPrepV2> => {
    if (prepRef.current) return prepRef.current;
    if (!creating.current) {
      creating.current = (async () => {
        const made = await getReady.create(draftOf(kind, who, mode ?? "balanced"));
        const named = name.trim() ? await getReady.fields(made.id, { myName: name.trim() }).catch(() => made) : made;
        keep(named);
        return named;
      })();
      creating.current.catch(() => { creating.current = null; });
    }
    return creating.current;
  }, [kind, who, mode, name, keep]);

  const putItem = (item: PrepItem) => keep((p) => (p ? { ...p, items: [...p.items.filter((i) => i.id !== item.id), item] } : p));

  // Asked again every 2 s while a bubble is read or Get ready runs.
  const polling = needsPolling(prep);
  useEffect(() => {
    if (!polling || !prep) return;
    const id = prep.id;
    const timer = setTimeout(() => {
      getReady.get(id).then((fresh) => keep((p) => (p && p.id === id ? fresh : p)), () => undefined);
    }, POLL_MS);
    return () => clearTimeout(timer);
  }, [polling, prep, keep]);

  // The answer language kept on this computer; the saved CVs for an interview.
  useEffect(() => {
    api.assistAnswerLanguage().then((l) => l && setAnswerLanguage(l), () => undefined);
    if (kind === "interview") getReady.library().then((l) => setLibrary(Array.isArray(l) ? l : []), () => undefined);
  }, [kind]);

  // A voice note's level and time; at the plan's longest it is sent by itself.
  const voiceSendRef = useRef<() => Promise<void>>(async () => undefined);
  useEffect(() => {
    const offs = [
      listenTo("voice_note:level", (l) => setRecording((r) => (r ? { ...r, seconds: l.seconds, level: l.level } : r))),
      listenTo("voice_note:full", () => void voiceSendRef.current()),
    ];
    return () => {
      offs.forEach((off) => void off.then((f) => f()).catch(() => undefined));
      // Leaving the page drops a note still recording (its file goes too).
      if (recordingRef.current) void api.voiceNoteCancel().catch(() => undefined);
    };
  }, []);

  const addPaths = async (section: PrepSection, paths: string[]) => {
    for (const path of paths) {
      const full = filesFull(prepRef.current?.items ?? [], section, limits, perBox);
      if (full) return setError(section, full);
      setBusy(section);
      try {
        const id = (await ensure()).id;
        const item = await getReady.addFile(id, section, path, sizesOf(limits));
        putItem(item);
        setError(section, null);
        if (section === "cv" && library.length === 0 && !cvOffer) setCvOffer(path);
      } catch (e) {
        const r = e as { code?: string; limit?: string; value?: number };
        if (r?.code === "limit_reached" && r.limit === "files_per_box" && typeof r.value === "number") setPerBox(r.value);
        setError(section, words(e));
        return;
      } finally {
        setBusy(null);
      }
    }
  };
  const addPathsRef = useRef(addPaths);
  addPathsRef.current = addPaths;

  // Files dropped on the window go to the box under them (the first box when dropped elsewhere on the page).
  useEffect(() => {
    if (view !== "boxes") return;
    const release = claimFileDrops((paths, point) => void addPathsRef.current(boxAt(point) ?? boxes[0].section, paths));
    const un = listenForFileDrops({ onOver: (point) => setDropOver(boxAt(point) ?? boxes[0].section), onLeave: () => setDropOver(null), onDrop: () => setDropOver(null) });
    return () => {
      release();
      void un.then((f) => f()).catch(() => undefined);
    };
  }, [view, boxes]);

  const step = async <T,>(key: string, fn: () => Promise<T>): Promise<T | undefined> => {
    setBusy(key);
    setError(key, null);
    try {
      return await fn();
    } catch (e) {
      setError(key, words(e));
      return undefined;
    } finally {
      setBusy(null);
    }
  };

  const actions: BoxActions = {
    text: async (section, text) => !!(await step(section, async () => {
      const item = await getReady.addText((await ensure()).id, section, text);
      putItem(item);
      return true;
    })),
    attach: async (section) => {
      const full = filesFull(prepRef.current?.items ?? [], section, limits, perBox);
      if (full) return setError(section, full);
      const paths = await getReady.pickFiles().catch(() => [] as string[]);
      if (paths.length) await addPaths(section, paths);
    },
    photo: async (section, fname, data) => {
      const full = filesFull(prepRef.current?.items ?? [], section, limits, perBox);
      if (full) return setError(section, full);
      await step(section, async () => putItem(await getReady.addData((await ensure()).id, section, fname, data, sizesOf(limits))));
    },
    saved: async (section, cv) => {
      await step(section, async () => putItem(await getReady.addSaved((await ensure()).id, section, cv.id)));
    },
    edit: async (item, text) => !!(await step(item.section, async () => {
      putItem(await getReady.change((await ensure()).id, item.id, { text }));
      return true;
    })),
    move: async (item, section) => {
      await step(item.section, async () => putItem(await getReady.change((await ensure()).id, item.id, { section })));
    },
    remove: async (item) => {
      await step(item.section, async () => {
        await api.assistPrepItemDelete((await ensure()).id, item.id);
        keep((p) => (p ? { ...p, items: p.items.filter((i) => i.id !== item.id) } : p));
      });
    },
    voiceStart: async (section) => startVoice(section),
    voiceSend: async () => voiceSendRef.current(),
    voiceCancel: () => {
      setRecording(null);
      void api.voiceNoteCancel().catch(() => undefined);
    },
  };

  const startVoice = async (section: PrepSection, quick?: string) => {
    const full = voiceFull(prepRef.current?.items ?? [], limits);
    if (full) return setError(quick ? "result" : section, full);
    await step(quick ? "result" : section, async () => {
      await ensure();
      await api.voiceNoteStart(limits?.voice_seconds ?? null);
      setRecording({ section, seconds: 0, level: 0, quick });
    });
  };
  voiceSendRef.current = async () => {
    const r = recordingRef.current;
    const id = prepRef.current?.id;
    if (!r || !id) return;
    await step(r.quick ? "result" : r.section, async () => {
      try {
        const item = await api.voiceNoteSend(id, r.section);
        putItem(item);
        if (r.quick && item.text) setSpoken((s) => ({ ...s, [r.quick as string]: item.text as string }));
      } finally {
        setRecording(null);
      }
    });
  };

  // Under the boxes: each change is kept at once.
  const saveName = () => {
    const p = prepRef.current;
    if (p && name.trim() !== p.my_name) void step("name", async () => keep(await getReady.fields(p.id, { myName: name.trim() })));
  };
  const chooseWho = (next: Who) => {
    setWho(next);
    const p = prepRef.current;
    if (p) void step("who", async () => keep({ ...p, ...(await getReady.save({ ...draftFields(p), meeting_type: next === "client" ? "existing_client" : "boss" })), items: p.items, prep: p.prep, limits: p.limits }));
  };
  const saveOld = (patch: Partial<PrepDraft>) => {
    void step("more", async () => {
      const p = await ensure();
      const saved = await getReady.save({ ...draftFields(p), ...patch });
      keep((cur) => (cur ? { ...cur, ...saved, items: cur.items, prep: cur.prep, limits: cur.limits, my_name: cur.my_name, use_project: cur.use_project, keep: cur.keep } : cur));
    });
  };
  const chooseLanguage = (value: string) => {
    setAnswerLanguage(value);
    void api.assistAnswerLanguageSet(value === "english" ? null : value).catch(() => undefined);
  };
  const chooseTier = (value: Tier) => {
    setTier(value);
    remember(TIER_KEY, value);
  };

  const prepare = async () => {
    await step("go", async () => {
      const p = await ensure();
      try {
        keep(await getReady.prepare(p.id, tier));
      } catch (e) {
        // Already building: its progress shows.
        if ((e as { code?: string })?.code !== "prep_building") throw e;
        keep(await getReady.get(p.id));
      }
      setView("result");
    });
  };

  // The one way to practise from here ("Practice first", "Practice this", Start practice).
  const practise = (question: number | null) => {
    void step("result", async () => {
      const id = prepRef.current?.id ?? null;
      try {
        await unlessStarting(() => startPractice({ prepId: id, question, opening: !interview && question === null }));
        onStarted();
      } catch (e) {
        if (!isSessionActive(e)) throw e;
        setActiveFor({ practice: true, question, running: sessionActiveOf(e) });
      }
    });
  };

  // Start: a call running gets it now; otherwise the prep waits for the call (now, or at the time chosen).
  const start = () => {
    void step("result", async () => {
      if (callRef) {
        const id = prepRef.current?.id ?? null;
        try {
          await unlessStarting(() => assist.start(id, mode, callRef));
          onStarted();
        } catch (e) {
          if (!isSessionActive(e)) throw e;
          setActiveFor({ practice: false, question: null, running: sessionActiveOf(e) });
        }
        return;
      }
      const p = await ensure();
      const time = when === "later" && at ? new Date(at) : new Date();
      keep({ ...p, ...(await assist.schedule(p.id, time.toISOString())), items: p.items, prep: p.prep, limits: p.limits, my_name: p.my_name, use_project: p.use_project, keep: p.keep });
      setArmed(true);
    });
  };
  const replace = () => {
    if (!activeFor) return;
    const { practice, running } = activeFor;
    setActiveFor(null);
    void step("result", async () => {
      await assist.startReplacing(running.session_id, prepRef.current?.id ?? null, practice ? null : mode, practice, practice ? null : callRef);
      onStarted();
    });
  };

  const understoodActions: UnderstoodActions = {
    correct: async (text) => !!(await step("result", async () => {
      keep(await getReady.correct((await ensure()).id, text));
      return true;
    })),
    ownAnswer: async (n, text) => !!(await step("result", async () => {
      keep(await getReady.ownAnswer((await ensure()).id, n, text));
      return true;
    })),
    speak: (key) => startVoice(interview ? "extra" : "notes", key),
    practise,
    start,
    prepare: () => void prepare(),
    edit: () => setView("boxes"),
  };

  const startLabel = armed ? t("Ready for your call") : callRef ? t("Start on this call") : when === "later" ? t("Start at that time") : t("Start the call");
  const rtl = isRtl();
  const english = rtl ? { lang: "en", dir: "ltr" as const } : {};
  const recordingBar = recording?.quick
    ? <div className="el-box__input el-box__input--recording"><RecordingBar recording={recording} longest={limits?.voice_seconds ?? null} busy={busy === "result"} onCancel={actions.voiceCancel} onSend={() => void voiceSendRef.current()} /></div>
    : null;
  const sessionActive = activeFor && (
    <div className="el-consent" role="alert">
      <span dir={lineDir(sessionActiveWords(activeFor.running).text)}>{sessionActiveWords(activeFor.running).text}</span>
      <span className="el-page__actions">
        <Button size="sm" variant="primary" onClick={replace}>{sessionActiveWords(activeFor.running).action}</Button>
        <Button size="sm" variant="quiet" onClick={() => { setActiveFor(null); void assist.keepRunning().catch(() => undefined); }}>{t("Keep running")}</Button>
      </span>
    </div>
  );

  return (
    <div ref={root} className="el-page el-page--narrow el-prep" data-v2="assistant-prep" data-kind={kind}>
      <Button variant="quiet" size="sm" icon={Icons.ChevronStartIcon} directional className="el-page__back" onClick={onBack}>{t("Call Assistant")}</Button>
      <header className="el-page__head el-prep__head">
        <h1 className="el-title-l" dir="auto">{t(KIND_WORDS[kind].name)}</h1>
        {prep && <Badge tone="neutral">{t("Saved")}</Badge>}
      </header>

      {view === "result" && prep ? (
        <>
          <Understood prep={prep} kind={kind} actions={understoodActions} error={errors.result ?? null} spoken={spoken} startLabel={startLabel} ready={armed} />
          {recordingBar}
          {armed && <p className="el-secondary el-prep__armed" role="status" dir="auto">{t("Ready for your call. When it starts, the card asks to help.")}</p>}
          {sessionActive}
        </>
      ) : (
        <>
          {(kind === "client") && <WhoChips who={who} onWho={chooseWho} />}
          {!interview && (
            <ProjectRow projects={projects} projectId={prep?.project_id ?? null} useProject={prep?.use_project !== false}
              onProject={(id) => saveOld({ project_id: id })}
              onUseProject={(on) => void step("more", async () => keep(await getReady.fields((await ensure()).id, { useProject: on })))} />
          )}

          <div className="el-prep__boxes">
            {boxes.map((spec, i) => (
              <Composer key={spec.section} spec={spec} items={itemsOf(items, spec.section)} boxes={boxes} actions={actions}
                recording={recording && !recording.quick && recording.section === spec.section ? recording : null}
                otherRecording={!!recording && recording.section !== spec.section} error={errors[spec.section] ?? null}
                busy={busy === spec.section} dropOver={dropOver === spec.section} longest={limits?.voice_seconds ?? null}
                savedCvs={spec.section === "cv" ? library : undefined} footer={i === boxes.length - 1 ? limitsLine(items, limits) : null} />
            ))}
            {cvOffer && (
              <SaveCvOffer name={fileName(cvOffer)} busy={busy === "cv-save"}
                onSave={() => void step("cv-save", async () => {
                  const saved = await getReady.saveCv(cvOffer, sizesOf(limits));
                  setLibrary((l) => [...l, saved]);
                  setCvOffer(null);
                })}
                onNotNow={() => setCvOffer(null)} />
            )}
            {errors["cv-save"] && <p className="el-field__error" role="alert" dir={lineDir(errors["cv-save"])}>{errors["cv-save"]}</p>}
          </div>

          {kind !== "practice" && (
            <Card className="el-prep__under">
              <TextField label={t("Your name")} value={name} onChange={(e) => setName(e.target.value)} onBlur={saveName}
                hint={t("How you introduce yourself.")} />
              <div className="el-field">
                <span className="el-field__label">{t("When")}</span>
                <Segmented label={t("When")} options={[{ value: "now", label: t("Now") }, { value: "later", label: t("Pick a time") }]} value={when} onChange={(v) => setWhen(v as "now" | "later")} />
                {when === "later" && <TextField label={t("Date and time")} type="datetime-local" value={at} onChange={(e) => setAt(e.target.value)} />}
              </div>
              <Select label={t("Answers in")} value={answerLanguage} onChange={chooseLanguage} options={ANSWER_LANGUAGES.map((l) => ({ value: l.value, label: t(l.label) }))} />
              {tiers && tier && (
                <RadioGroup legend={t("Go deeper and Get ready use")} name="assistant-tier" value={tier} onChange={chooseTier}
                  options={tiers.map((value) => ({
                    value, label: tierName(value),
                    hint: value === "best" ? `${t(TIER_WORDS.best.line)} ${t("Counts as :count Get ready.", { count: BEST_COUNTS })}` : t(TIER_WORDS[value].line),
                  }))} />
              )}
              <ScreenHelpPrepSwitch />
            </Card>
          )}

          {kind !== "interview" && kind !== "practice" && (
            <div className="el-consent" role="note">
              <span className="el-caption el-body-strong">{t("Say this at the start")}</span>
              <p {...english}>{CONSENT_LINE}</p>
              <Button size="sm" variant="quiet" onClick={() => void navigator.clipboard?.writeText(CONSENT_LINE)}>{t("Copy")}</Button>
            </div>
          )}

          {kind !== "practice" && (
            <details className="el-prep__more">
              <summary className="el-body-strong">{t("More options")}</summary>
              <div className="el-form">
                <TextArea label={t("Instructions for the assistant")} defaultValue={prep?.instructions ?? ""} maxLength={4000}
                  hint={t("It never invents experience, numbers or promises that aren't in this brief.")}
                  onBlur={(e) => e.target.value !== (prep?.instructions ?? "") && saveOld({ instructions: e.target.value })} />
                <Select label={t("Language help")} value={prep?.language_help ?? "off"} onChange={(v) => saveOld({ language_help: v as LanguageHelp })}
                  options={[{ value: "off", label: t("Off") }, { value: "urdu", label: t("Urdu") }, { value: "roman_urdu", label: t("Roman Urdu") }, { value: "arabic", label: t("Arabic") }]} />
                {(OLD_FIELDS.filter((f) => f !== "instructions") as OldField[]).map((f) => {
                  const label = { title: "Title", counterpart: "prep_context.with", company: "Company", goals: "Goals", done: "Done so far", not_done: "Not done yet", to_discuss: "To discuss" }[f as Exclude<OldField, "instructions">];
                  const long = f !== "title" && f !== "counterpart" && f !== "company";
                  const value = prep?.[f] ?? "";
                  return long
                    ? <TextArea key={f} label={t(label)} defaultValue={value} maxLength={4000} onBlur={(e) => e.target.value !== value && saveOld({ [f]: e.target.value })} />
                    : <TextField key={f} label={t(label)} defaultValue={value} onBlur={(e) => e.target.value !== value && saveOld({ [f]: e.target.value })} />;
                })}
              </div>
              {errors.more && <p className="el-field__error" role="alert" dir={lineDir(errors.more)}>{errors.more}</p>}
            </details>
          )}

          {errors.go && <p className="el-field__error" role="alert" dir={lineDir(errors.go)}>{errors.go}</p>}
          {errors.result && <p className="el-field__error" role="alert" dir={lineDir(errors.result)}>{errors.result}</p>}
          {sessionActive}
          <div className="el-prep__actions">
            {kind === "practice" ? (
              <>
                <Button variant="primary" icon={Icons.PracticeIcon} loading={busy === "result"} loadingLabel={t("Starting…")} onClick={() => practise(null)}>{t("Start practice")}</Button>
                {items.length > 0 && <Button variant="secondary" loading={busy === "go"} loadingLabel={t("Getting ready…")} onClick={() => void prepare()}>{t("Get ready")}</Button>}
              </>
            ) : (
              <>
                <Button variant="primary" loading={busy === "go"} loadingLabel={t("Getting ready…")} onClick={() => void prepare()}>{t("Get ready")}</Button>
                <Button variant="secondary" icon={armed ? Icons.CheckIcon : Icons.HeadsetIcon} disabled={armed || (when === "later" && !at && !callRef)}
                  loading={busy === "result"} loadingLabel={t("Starting…")} onClick={start}>{startLabel}</Button>
              </>
            )}
          </div>
          {armed && <p className="el-secondary el-prep__armed" role="status" dir="auto">{t("Ready for your call. When it starts, the card asks to help.")}</p>}
        </>
      )}
    </div>
  );
}
