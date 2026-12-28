// People & projects on the server (docs/MADAD_API.md), through the app's core. Names, quotes and rules are private: what goes
// wrong comes back as a code, and nothing here writes a log.
import { claimFileDrops } from "../../lib/dropTarget";
import { api, errorMessage } from "../../lib/ipc";
import { t } from "../../i18n";
import { CLIENT_FILE_TYPES, fileExtension, whyNotAdded } from "../../views/main/ClientWorkspace";
import { whereAnswer } from "../../madad/pages/beforeAnswer";
import { calledName } from "../../madad/pages/entries";
import { listFrom, meaningOf, personFrom, teachingFrom, type ListAnswer, type PageAnswer, type PlaceAnswer, type RuleAnswer, type RuleReading, type SpeakAnswer } from "./answers";
import { PeopleError, whyOf, WHYS, type PeopleSource, type Rating, type RuleDraft, type TryAnswer, type Why } from "./data";
import { oldFrom, type OldAnswer } from "./oldAnswer";
import { triedFrom, type About, type Tried } from "./tried";
import { wordsOf, type PeopleLang } from "./words";

const codeOf = (e: unknown): string => { const code = (e as { code?: unknown } | null)?.code; return typeof code === "string" ? code : ""; };
const whyFrom = (code: string): Why => (code === "offline" ? "offline" : WHYS.find((why) => why === code) ?? "failed");

/** The core's answer. What went wrong is one of our own errors, which holds no word of the person's. */
async function asked<T>(answer: Promise<unknown>): Promise<T> {
  try {
    return (await answer) as T;
  } catch (e) {
    throw new PeopleError(whyFrom(codeOf(e)));
  }
}
/** A part that this account or this server does not have is no failure of the page. */
async function part<T>(answer: Promise<unknown>): Promise<T | null> {
  try {
    return (await answer) as T;
  } catch (e) {
    if (codeOf(e) === "not_found") return null;
    throw new PeopleError(whyFrom(codeOf(e)));
  }
}

const fieldsOf = (rule: RuleDraft, version?: string): Record<string, string> => ({
  text: rule.text, ...(rule.op && { op: rule.op }), ...(rule.topicId ? { topic_id: rule.topicId } : rule.kind && { kind: rule.kind }), ...(rule.language && { language: rule.language }), ...(version && { updated_at: version }),
});
const baseName = (path: string) => path.split(/[\\/]/).pop() ?? path;

/** `onChanged`: a name or the place of a recording changed, and the rest of the app shows both. `tries`: this person has the
 *  checks of a call (md_check), so a sentence can be tried. `texts`: the server takes texts to learn from (md_window). `pages`: a call has a page for the
 *  other person (md_page). */
export function serverSource(lang: PeopleLang, { onChanged = () => undefined, tries = false, texts = false, pages = false }: { onChanged?: () => void; tries?: boolean; texts?: boolean; pages?: boolean } = {}): PeopleSource {
  const words = wordsOf(lang);
  /** The people whose page was read. */
  const known = new Map<string, About>();
  /** Two parts of one page that need the same answer at the same moment ask once. */
  const running = new Map<string, Promise<unknown>>();
  const once = <T,>(key: string, ask: () => Promise<unknown>): Promise<T> => {
    const now = running.get(key) ?? asked(ask()).finally(() => running.delete(key));
    running.set(key, now);
    return now as Promise<T>;
  };
  const list = async () => listFrom(await once<ListAnswer>("list", api.peopleList), words);
  const page = (id: string) => once<PageAnswer>(id, () => api.person(id));
  const saveRule = (id: string, rule: RuleDraft, old: { id: string; version?: string } | null = null) => asked<void>(api.savePersonRule(id, old?.id ?? null, fieldsOf(rule, old?.version)));

  return {
    list,
    person: async (id) => {
      const [answer, where, rules, speak] = await Promise.all([
        page(id), part<PlaceAnswer>(api.personWhere(id)), part<{ data: RuleAnswer[] }>(api.personRules(id)), part<SpeakAnswer>(api.personSpeak(id)),
      ]);
      known.set(id, { name: calledName(answer.project), rules: rules?.data.map((rule) => rule.id) ?? [] });
      return personFrom(answer, where, rules?.data ?? null, words, speak);
    },
    teaching: async (id) => {
      const [answer, { loose }] = await Promise.all([page(id), list()]);
      return teachingFrom(answer, loose, words);
    },
    add: async (name, label) => {
      const { data } = await asked<{ data: { id: string } }>(api.createClient(name));
      // The person is there now. A label that did not arrive must not say "not saved": it would be added a second time.
      if (label) await asked(api.personLabel(data.id, label)).catch(() => undefined);
      onChanged();
      return data.id;
    },
    pagePicture: (id, file, page) => asked(api.personPagePicture(id, file, page)),
    rename: async (id, name) => { await asked(api.updateClient(id, { name })); onChanged(); },
    setLabel: (id, label) => asked(api.personLabel(id, label)),
    setWhere: (id, place) => { const { country, city } = whereAnswer(place === null ? "skip" : { place }); return asked(api.setPersonWhere(id, country, city ?? null)); },
    setForm: (id, name, form) => asked(api.setPersonSpeak(id, name, form)),
    file: async (ids, to) => {
      const move = async (target: string | null) => { await asked(api.bulkSessions(ids, "move", target)); onChanged(); };
      await move(to);
      return () => move(null);
    },
    files: { pick: () => asked(api.pickClientFiles()), drops: (take) => claimFileDrops((paths) => take(paths)) },
    addFiles: async (id, files) => {
      const paths = files.filter((file): file is string => typeof file === "string");
      const wanted = paths.filter((path) => (CLIENT_FILE_TYPES as readonly string[]).includes(fileExtension(path)));
      let wrong = whyNotAdded(paths.filter((path) => !wanted.includes(path)), t, words.w("heicPhoto"));
      // One that is refused does not stop the others.
      for (const path of wanted) await api.uploadClientFile(id, path).catch((e: unknown) => { wrong = `${baseName(path)}: ${errorMessage(e)}`; });
      if (wrong) throw new PeopleError("failed", wrong);
    },
    readRule: async (id, text) => meaningOf((await asked<{ data: RuleReading }>(api.readPersonRule(id, text))).data, words),
    addRule: (id, rule) => saveRule(id, rule),
    changeRule: (id, old, rule) => saveRule(id, rule, old),
    deleteRule: async (id, rule) => {
      await asked(api.deletePersonRule(id, rule.id));
      const { op, kind, language } = rule.meaning ?? {};
      return () => saveRule(id, { text: rule.text, op: op ?? undefined, kind: kind ?? undefined, topicId: rule.topicId, language });
    },
    verdict: (_, fact, verdict) => asked(verdict.say === "fixed" ? api.answerFact(fact, "fix", verdict.value) : api.answerFact(fact, verdict.say, null)),
    choose: (_, topic, fact) => asked(api.answerTopic(topic, fact)),
    oldCalls: (id) => {
      const answered = async (answer: Promise<unknown>) => oldFrom((await asked<{ data: OldAnswer }>(answer)).data);
      return {
        // A server that does not have it yet, or a file that somebody else made: nothing is said about earlier calls.
        look: async () => { const answer = await part<{ data: OldAnswer }>(api.oldCalls(id)); return answer && oldFrom(answer.data); },
        read: async ({ calls, usd }) => {
          try {
            return { dearer: false, calls: await answered(api.readOldCalls(id, calls, usd)) };
          } catch (e) {
            if (whyOf(e) !== "price_changed") throw e;
            return { dearer: true, calls: await answered(api.oldCalls(id)) };
          }
        },
        stop: () => answered(api.stopOldCalls(id)),
        iAm: (ask, voice) => answered(api.myVoice(id, ask.callId, voice, ask.usd)),
      };
    },
    ...(pages && { callPage: (call: string) => asked<void>(api.personCallPage(call, lang)) }),
    ...(texts && { addText: (id: string, text: string) => asked<void>(api.addPersonText(id, text)) }),
    ...(tries && texts && {
      rateTry: async (id: string, { check }: TryAnswer, rating: Rating) => {
        if (!rating.good) await asked(api.addPersonText(id, rating.text));
        // Only a count: without it nothing of the person's is lost, and what they wrote is saved already.
        await api.rateTry(id, check ?? 0, rating.good).catch(() => undefined);
      },
    }),
    ...(tries && {
      tryIt: async (id: string, text: string) => {
        const answer = await (api.trySentence(id, text) as Promise<Tried>).catch((e: unknown) => {
          // The relay is away, or it had no room: nobody could look.
          throw new PeopleError(codeOf(e) === "relay_unavailable" ? "not_checked" : whyFrom(codeOf(e)));
        });
        return triedFrom(answer, known.get(id) ?? { rules: [] }, words);
      },
    }),
  };
}
