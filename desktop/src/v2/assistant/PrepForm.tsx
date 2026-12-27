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
import { hintLine } from "../../lib/hintWords";
import { Badge, Button, Card, Icon, Icons, RadioGroup, Segmented, Select, TextArea, TextField } from "../components";
import { assist, CONSENT_LINE, type LanguageHelp, type PrepDraft, type SessionActive } from "../assist/adapter";
import { isSessionActive, sessionActiveOf, sessionActiveWords } from "../assist/card";
import { ScreenHelpPrepSwitch } from "../assist/screenHelp/PrepSwitch";
import { Composer, RecordingBar, type BoxActions, type Recording } from "./Composer";
import { Understood, type QuickLine, type Spoken, type UnderstoodActions } from "./Understood";
import { ProjectRow, WhoChips } from "./PrepClient";
import { SaveCvOffer } from "./PrepInterview";
import { replacePractice, startPractice } from "./practiceEntry";
import {
  ANSWER_LANGUAGES, ANSWER_UNHEARD, boxesOf, draftOf, fileName, filesFull, firstTier, getReady, itemsOf, KIND_WORDS, limitsLine, limitsOf, localInput, needsPolling,
  planTiers, POLL_MS, PREP_INTRO, QUALITY_LABEL, readyState, refusalWords, remember, remembered, rememberWho, sizesOf, TIER_KEY, TIER_WORDS, tierName, tooLong, voiceFull,
  quickRefusalWords, quickVoiceOn, SPEAKING_OFF, spokenRefusal, voiceNotesUsed, whoOf, type CallKind, type Tier, type Who,
} from "./prep";

/** A short field of the brief, kept when the person leaves it. A [name] is listened for: with a number in it, the line says how. */
function ShortField({ label, saved, name, onSave }: { label: string; saved: string; name: boolean; onSave: (typed: string) => void }) {
  const [typed, setTyped] = useState(saved);
  return (
    <TextField label={label} defaultValue={saved} hint={(name && hintLine(typed)) || undefined}
      onChange={(e) => setTyped(e.target.value)} onBlur={(e) => e.target.value !== saved && onSave(e.target.value)} />
  );
}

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
  // The meeting's time as it is here (the server keeps it in UTC); Start schedules again only when it was changed.
  const givenAt = useMemo(() => localInput(given?.scheduled_at), [given?.scheduled_at]);
  const [at, setAt] = useState(givenAt);
  const [answerLanguage, setAnswerLanguage] = useState("english");
  const languageRef = useRef(answerLanguage);
  languageRef.current = answerLanguage;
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
  /** The last spoken answer to a quick question, for its field. */
  const [spoken, setSpoken] = useState<Spoken>(null);
  /** The server said it can't hear spoken words now (503 voice_not_set_up): the quick questions' microphone goes. */
  const [voiceWordsOff, setVoiceWordsOff] = useState(false);
  /** Each quick question's own line under its field: why its spoken answer was refused, or that speaking is off now. */
  const [quickLines, setQuickLines] = useState<Record<string, QuickLine | null>>({});
  const setQuickLine = (key: string, line: QuickLine | null) => setQuickLines((l) => ({ ...l, [key]: line }));
  /** A new result (Get ready again, or a change it took): the refusals under its questions have said their piece; only
   * the note that speaking isn't available stays, as speaking stays off. */
  const quickLinesForNewResult = () => setQuickLines((l) => Object.fromEntries(Object.entries(l).filter(([, line]) => line && !line.error)));
  // Voice notes removed here: the plan still counts them, whether or not the server says so yet.
  const [voiceGone, setVoiceGone] = useState(0);
  /** The server said this prep's corrections are used (429 corrections_used): Tell me asks for Get ready again. */
  const [correctionsUsed, setCorrectionsUsed] = useState(false);
  const creating = useRef<Promise<AssistPrepV2> | null>(null);
  /** The tier's mode being saved to the prep: Start waits for it, so the call starts with the tier chosen. */
  const tierSave = useRef<Promise<unknown> | null>(null);
  /** A voice note's start is on its way; and the page has gone (a start that finishes after it is cancelled). */
  const voiceStarting = useRef(false);
  const gone = useRef(false);
  useEffect(() => {
    // Set again on mount: a development build mounts twice.
    gone.current = false;
    return () => {
      gone.current = true;
    };
  }, []);

  // Opened, and between the boxes and the result: the page starts at its top.
  const root = useRef<HTMLDivElement | null>(null);
  useEffect(() => {
    const box = scroller(root.current);
    if (box) box.scrollTop = 0;
  }, [view]);

  const boxes = useMemo(() => boxesOf(kind), [kind]);
  const limits = limitsOf(prep, entitlements);
  const tiers = tiersOn ? planTiers(limits, entitlements) : null;
  // A saved prep opens with its own tier (its mode); a new one with the tier kept from last time.
  const saved = given ? { mode: given.mode } : undefined;
  const [tier, setTier] = useState<Tier | null>(() => firstTier(tiers, remembered(TIER_KEY), limits, saved));
  useEffect(() => {
    if (tiers && (!tier || !tiers.includes(tier))) setTier(firstTier(tiers, remembered(TIER_KEY), limits, saved));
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
        // What was chosen before the prep existed is kept with it: who it is with, and the answer language.
        rememberWho(made.id, who);
        if (languageRef.current !== "english") await api.assistAnswerLanguageSet(made.id, languageRef.current).catch(() => undefined);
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

  // The saved CVs for an interview.
  useEffect(() => {
    if (kind === "interview") getReady.library().then((l) => setLibrary(Array.isArray(l) ? l : []), () => undefined);
  }, [kind]);
  // This prep's answer language, kept on this computer with the prep (a new prep answers in English).
  const prepId = prep?.id ?? null;
  useEffect(() => {
    if (!prepId) return;
    let live = true;
    api.assistAnswerLanguage(prepId).then((l) => live && setAnswerLanguage(l || "english"), () => undefined);
    return () => {
      live = false;
    };
  }, [prepId]);

  // A voice note's level and time; at the plan's longest it is sent by itself.
  const voiceSendRef = useRef<() => Promise<void>>(async () => undefined);
  useEffect(() => {
    const offs = [
      listenTo("voice_note:level", (l) => setRecording((r) => (r ? { ...r, seconds: l.seconds, level: l.level } : r))),
      listenTo("voice_note:full", () => void voiceSendRef.current()),
    ];
    return () => {
      offs.forEach((off) => void off.then((f) => f()).catch(() => undefined));
      // Leaving the page drops a note still recording or starting (its file goes too); a start still on its way is
      // cancelled when it finishes (startVoice).
      if (recordingRef.current || voiceStarting.current) void api.voiceNoteCancel().catch(() => undefined);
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

  /** A text past the server's `item_chars`, refused here in the window's language (the server would refuse it too). */
  const refusedAsLong = (section: string, text: string): boolean => {
    const line = tooLong(text, limits);
    if (line) setError(section, line);
    return !!line;
  };

  const actions: BoxActions = {
    text: async (section, text) => !refusedAsLong(section, text) && !!(await step(section, async () => {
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
    photoRefused: (section) => setError(section, words({ code: "file_type_not_supported" })),
    photo: async (section, fname, data) => {
      const full = filesFull(prepRef.current?.items ?? [], section, limits, perBox);
      if (full) return setError(section, full);
      await step(section, async () => putItem(await getReady.addData((await ensure()).id, section, fname, data, sizesOf(limits))));
    },
    saved: async (section, cv) => {
      await step(section, async () => putItem(await getReady.addSaved((await ensure()).id, section, cv.id)));
    },
    edit: async (item, text) => !refusedAsLong(item.section, text) && !!(await step(item.section, async () => {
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
        if (item.kind === "voice") setVoiceGone((n) => n + 1);
      });
    },
    voiceStart: async (section) => startVoice(section),
    voiceSend: async () => voiceSendRef.current(),
    voiceCancel: () => {
      setRecording(null);
      void api.voiceNoteCancel().catch(() => undefined);
    },
  };

  // A quick question's spoken answer: busy and refused under its own question, never at the foot of the page.
  const quickStep = async (key: string, fn: () => Promise<void>) => {
    setBusy(`quick:${key}`);
    setQuickLine(key, null);
    try {
      await fn();
    } catch (e) {
      setQuickLine(key, { text: quickRefusalWords(e, limits, (k) => planName(entitlements?.plans.find((p) => p.key === k) ?? { key: k, name: "" })), error: true });
    } finally {
      setBusy(null);
    }
  };

  // The microphone starts with nothing made on the server: the prep is made when the note is sent (a microphone that
  // is refused, or a note cancelled, leaves nothing behind). A quick answer's words take none of the prep's voice notes.
  const startVoice = async (section: PrepSection, quick?: string) => {
    const full = quick ? null : voiceFull(voiceNotesUsed(prepRef.current, voiceGone), limits);
    if (full) return setError(section, full);
    const run = (fn: () => Promise<void>) => (quick ? quickStep(quick, fn) : step(section, fn));
    await run(async () => {
      voiceStarting.current = true;
      try {
        await api.voiceNoteStart(limits?.voice_seconds ?? null);
      } finally {
        voiceStarting.current = false;
      }
      // The page went while the microphone was starting: nothing records without it.
      if (gone.current) {
        void api.voiceNoteCancel().catch(() => undefined);
        return;
      }
      setRecording({ section, seconds: 0, level: 0, quick });
    });
  };
  voiceSendRef.current = async () => {
    const r = recordingRef.current;
    if (!r) return;
    const run = (fn: () => Promise<void>) => (r.quick ? quickStep(r.quick, fn) : step(r.section, fn));
    await run(async () => {
      try {
        let id: string;
        try {
          id = (await ensure()).id;
        } catch (e) {
          // No prep to send it to: the note goes (its file too), and the refusal shows.
          void api.voiceNoteCancel().catch(() => undefined);
          throw e;
        }
        if (r.quick) {
          // A quick question's answer: only its words come back, for its field; nothing is added to the prep.
          const key = r.quick;
          let text: string;
          try {
            text = await api.voiceNoteWords(id);
          } catch (e) {
            const refused = spokenRefusal(e);
            // The server can't hear spoken words now: the microphone goes, and the question says to type instead.
            if (refused === "off") {
              setVoiceWordsOff(true);
              return setQuickLine(key, { text: t(SPEAKING_OFF), error: false });
            }
            if (refused === "unheard") return setQuickLine(key, { text: t(ANSWER_UNHEARD), error: true });
            throw e;
          }
          if (!text.trim()) return setQuickLine(key, { text: t(ANSWER_UNHEARD), error: true });
          setSpoken((was) => ({ key, text, n: (was?.n ?? 0) + 1 }));
          return;
        }
        putItem(await api.voiceNoteSend(id, r.section));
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
    if (p) rememberWho(p.id, next);
    if (p) void step("who", async () => keep({ ...p, ...(await getReady.save({ ...draftFields(p), meeting_type: next === "client" ? "existing_client" : "boss" })), items: p.items, prep: p.prep, limits: p.limits }));
  };
  const saveDraft = (key: string, patch: Partial<PrepDraft>) => step(key, async () => {
    const p = await ensure();
    const saved = await getReady.save({ ...draftFields(p), ...patch });
    keep((cur) => (cur ? { ...cur, ...saved, items: cur.items, prep: cur.prep, limits: cur.limits, my_name: cur.my_name, use_project: cur.use_project, keep: cur.keep } : cur));
  });
  const saveOld = (patch: Partial<PrepDraft>) => void saveDraft("more", patch);
  // Kept with the prep (on this computer): its calls answer in it, never every later call. A prep not made yet gets it
  // when it is made (ensure).
  const chooseLanguage = (value: string) => {
    setAnswerLanguage(value);
    const p = prepRef.current;
    if (p) void step("language", async () => api.assistAnswerLanguageSet(p.id, value === "english" ? null : value));
  };
  // The tier's mode is saved to a prep that exists (a new one is made with it), and Start waits for that save.
  const chooseTier = (value: Tier) => {
    setTier(value);
    remember(TIER_KEY, value);
    if (prepRef.current) tierSave.current = saveDraft("tier", { mode: TIER_WORDS[value].mode });
  };

  const prepare = async () => {
    await step("go", async () => {
      const p = await ensure();
      setCorrectionsUsed(false);
      try {
        keep(await getReady.prepare(p.id, tier));
      } catch (e) {
        // Already building: its progress shows.
        if ((e as { code?: string })?.code !== "prep_building") throw e;
        keep(await getReady.get(p.id));
      }
      quickLinesForNewResult();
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

  // Start: a call running gets it now; otherwise the prep waits for the call (now, or at the time chosen). A tier's mode
  // still being saved is saved first.
  // What was chosen under the boxes before anything was sent (the answer language, the name, who it is with): a Start
  // on a call makes the prep first, so the call has them.
  const chosenHere = answerLanguage !== "english" || name.trim() !== profileName.trim() || who !== whoOf(null);
  const start = () => {
    void step("result", async () => {
      await tierSave.current;
      if (callRef) {
        if (!prepRef.current && chosenHere) await ensure();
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
      // The field's local time; the meeting's own time when the field wasn't changed (never moved by a time zone).
      const time = when === "later" && at ? (at === givenAt && given?.scheduled_at ? given.scheduled_at : new Date(at).toISOString()) : new Date().toISOString();
      keep({ ...p, ...(await assist.schedule(p.id, time)), items: p.items, prep: p.prep, limits: p.limits, my_name: p.my_name, use_project: p.use_project, keep: p.keep });
      setArmed(true);
    });
  };
  const replace = () => {
    if (!activeFor) return;
    const { practice, running } = activeFor;
    setActiveFor(null);
    void step("result", async () => {
      const prepId = prepRef.current?.id ?? null;
      if (practice) await replacePractice(running.session_id, { prepId, question: activeFor.question, opening: !interview && activeFor.question === null });
      else await assist.startReplacing(running.session_id, prepId, mode, false, callRef);
      onStarted();
    });
  };

  /** A correction the server refused as the prep's last (429 corrections_used): Tell me asks for Get ready again. */
  const corrected = async (fn: () => Promise<AssistPrepV2>): Promise<boolean> => !!(await step("result", async () => {
    try {
      keep(await fn());
      quickLinesForNewResult();
    } catch (e) {
      if ((e as { code?: string })?.code === "corrections_used") setCorrectionsUsed(true);
      throw e;
    }
    return true;
  }));
  const understoodActions: UnderstoodActions = {
    correct: async (text) => corrected(async () => getReady.correct((await ensure()).id, text)),
    ownAnswer: async (n, text) => corrected(async () => getReady.ownAnswer((await ensure()).id, n, text)),
    // Its words come back for the question's field alone (the box is only the recording's, never sent to).
    speak: (key) => startVoice(boxes[0].section, key),
    // Applied to its field once: a page drawn again never brings it back.
    spokenUsed: () => setSpoken(null),
    // A new answer typed: the question's line has said its piece.
    quickTyped: (key) => setQuickLines((l) => (l[key] ? { ...l, [key]: null } : l)),
    practise,
    start,
    prepare: () => void prepare(),
    edit: () => setView("boxes"),
  };

  const startLabel = armed ? t("Ready for your call") : callRef ? t("Start on this call") : when === "later" ? t("Start at that time") : t("Start the call");
  const rtl = isRtl();
  const english = rtl ? { lang: "en", dir: "ltr" as const } : {};
  // A quick question's voice note: its recording bar in place of that question's field.
  const quickRecording = recording?.quick
    ? { key: recording.quick, bar: <RecordingBar recording={recording} longest={limits?.voice_seconds ?? null} busy={busy === `quick:${recording.quick}`} onCancel={actions.voiceCancel} onSend={() => void voiceSendRef.current()} answer /> }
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
          <Understood prep={prep} kind={kind} actions={understoodActions} error={errors.result ?? null} spoken={spoken} startLabel={startLabel} ready={armed}
            correctionsUsed={correctionsUsed} quickRecording={quickRecording} quickVoice={quickVoiceOn(limits) && !voiceWordsOff} quickLines={quickLines} />
          {armed && <p className="el-secondary el-prep__armed" role="status" dir="auto">{t("Ready for your call. When it starts, the card asks to help.")}</p>}
          {sessionActive}
        </>
      ) : (
        <>
          {/* Said once for every box: what they take, and that any language is fine. */}
          <p className="el-secondary el-page__line" dir="auto">{t(PREP_INTRO)}</p>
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
                savedCvs={spec.section === "cv" ? library : undefined} footer={i === boxes.length - 1 ? limitsLine(items, limits, voiceNotesUsed(prep, voiceGone)) : null} />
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
                hint={hintLine(name) ?? t("How you introduce yourself.")} />
              <div className="el-field">
                <span className="el-field__label">{t("When")}</span>
                <Segmented label={t("When")} options={[{ value: "now", label: t("Now") }, { value: "later", label: t("Pick a time") }]} value={when} onChange={(v) => setWhen(v as "now" | "later")} />
                {when === "later" && <TextField label={t("Date and time")} type="datetime-local" value={at} onChange={(e) => setAt(e.target.value)} />}
              </div>
              <Select label={t("Answers in")} value={answerLanguage} onChange={chooseLanguage} options={ANSWER_LANGUAGES.map((l) => ({ value: l.value, label: t(l.label) }))} />
              {tiers && tier && (
                <RadioGroup legend={t(QUALITY_LABEL)} name="assistant-tier" value={tier} onChange={chooseTier}
                  options={tiers.map((value) => ({
                    value, label: tierName(value),
                    hint: t(TIER_WORDS[value].line),
                  }))} />
              )}
              <ScreenHelpPrepSwitch />
              {(errors.tier || errors.language) && <p className="el-field__error" role="alert" dir={lineDir(errors.tier ?? errors.language ?? "")}>{errors.tier ?? errors.language}</p>}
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
            <details className="el-more el-prep__more">
              <summary className="el-body-strong"><Icon icon={Icons.ChevronEndIcon} directional />{t("More options")}</summary>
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
                    : <ShortField key={f} label={t(label)} saved={value} name={f !== "title"} onSave={(typed) => saveOld({ [f]: typed })} />;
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
                {items.length > 0 && <Button variant="secondary" loading={busy === "go"} loadingLabel={t("Getting ready…")} disabled={!!recording} onClick={() => void prepare()}>{t("Get ready")}</Button>}
              </>
            ) : (
              <>
                {/* Not while a box's voice note records: its words would be missing from the result. */}
                <Button variant="primary" loading={busy === "go"} loadingLabel={t("Getting ready…")} disabled={!!recording} onClick={() => void prepare()}>{t("Get ready")}</Button>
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
