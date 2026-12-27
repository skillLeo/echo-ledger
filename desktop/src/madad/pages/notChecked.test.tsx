// What a program read, and nobody has looked at, never stands anywhere without its mark, and never as a deal or as something that is due.
// The answers of the server go through the real readers and the real pages; a page that shows such a fact in a new way is red here.
import { fireEvent, render, screen, within } from "@testing-library/react";
import { readdirSync, readFileSync } from "node:fs";
import { join, sep } from "node:path";
import { describe, expect, it, vi } from "vitest";
import { before as beforePage, after as afterPage } from "../../../scripts/screens/madadPagesData";
import { FilePanel } from "../side/FilePanel";
import { listFrom, personFrom, teachingFrom, type ListAnswer, type PageAnswer, type TopicRow } from "../../v2/people/answers";
import { PeopleList } from "../../v2/people/PeopleList";
import { PeoplePlace } from "../../v2/people/context";
import { PersonPage, type PersonActions } from "../../v2/people/PersonPage";
import { TeachMadad } from "../../v2/people/TeachMadad";
import { wordsOf } from "../../v2/people/words";
import { word, type WindowLang } from "../words";
import { After } from "./After";
import { afterFrom, type AfterAnswer } from "./afterAnswer";
import { Before } from "./Before";
import { beforeFrom, type BeforeAnswer } from "./beforeAnswer";
import { factsFrom } from "./fileFacts";
import { LearnedCards } from "./LearnedCards";

const LANGS: WindowLang[] = ["en", "ar", "ur"];
const names = (en: string) => ({ en, ar: `${en} ع`, ur: `${en} ا` });
const topic = (en: string) => ({ id: en, kind: "price", names: names(en) });
const proof = [{ kind: "call", recording_id: "r_1", start_ms: 872_000, end_ms: 878_000, said_by: "them", quote: "This is how it was said.", quote_lang: "en", at: "2026-12-01T15:12:00+03:00", playable: true }] as const;
const sar = (value: number) => ({ kind: "amount", value, unit: "SAR" }) as const;
const fact = (id: string, value: number, checked?: false) => ({ id, topic: topic(`Topic ${id}`), by: "them", value: sar(value), proof, ...(checked === false && { checked }) }) as const;
const promise = (id: string, checked?: false) => ({ what: "promise", id, topic: topic(`Topic ${id}`), by: "them", due: "2026-12-03", late: true, times: 1, proof, ...(checked === false && { checked }) }) as const;

const file = { id: "p1", name: "James · Harbor Foods", kind: "client" };
const beforeAnswer = {
  file, where: null, where_guess: null, where_ask: false, read: { done: 1, of: 1 }, counts: { calls: 1, voice_notes: 0, documents: 1 },
  last_agreed: fact("deal", 5000),
  open: [promise("late", false), { ...fact("offer", 6617, false), what: "offer" }, { ...fact("seen", 1234), what: "offer" }],
  which: { topic_id: "w", topic: topic("Hour"), facts: [
    { ...fact("nine", 0, false), value: { kind: "date", value: { day: 14, month: 12 } }, time: { min: 540, half: "am" } },
    { ...fact("ten", 0), value: { kind: "date", value: { day: 14, month: 12 } }, time: { min: 600, half: "am" } },
  ] },
} as unknown as BeforeAnswer;
const afterAnswer = {
  kept: true, state: "ready", file, steps: [{ ...promise("mine", false), by: "me" }], open: [{ ...fact("half", 4876, false), what: "offer" }],
  learned: [{ ...fact("read", 8421, false), status: "said" }, { ...fact("known", 1111), status: "said", answer: "right" }],
} as unknown as AfterAnswer;

const text = (of: Element) => (of.textContent ?? "").replace(/[⁦-⁩‎‏]/g, "");
/** Every element that says `value` stands inside something that is marked, and the mark is there in words. */
function marked(container: HTMLElement, value: string, lang: WindowLang, times = 1) {
  const own = [...container.querySelectorAll("*")].filter((one) => text(one).includes(value) && ![...one.children].some((child) => text(child).includes(value)));
  expect(own.length, value).toBeGreaterThanOrEqual(times);
  for (const one of own) {
    const box = one.closest("[data-unchecked]");
    expect(box, `${value} stands without a mark`).not.toBeNull();
    expect(text(box!)).toContain(word("fact.notChecked", lang));
  }
}

describe.each(LANGS)("a fact that nobody has looked at, in %s", (lang) => {
  const w = wordsOf(lang);
  const mark = word("fact.notChecked", lang);

  it("has its mark on the page before a call, and is never what was agreed or what is late", () => {
    const data = { ...beforePage(lang, "ready"), ...beforeFrom(beforeAnswer, lang) };
    const { container } = render(<Before lang={lang} assistant="Madad" data={data} goal="" onGoal={() => {}} onCheck={() => {}} onPick={() => {}} onHear={() => {}} onConfirm={() => {}} onWhich={() => {}} />);
    marked(container, "6,617", lang);
    marked(container, "Topic late", lang);
    // What a person looked at has none.
    const seen = [...container.querySelectorAll(".mdp-looked")].find((one) => text(one).includes("1,234"))!;
    expect(seen.hasAttribute("data-unchecked")).toBe(false);
    expect(text(seen)).not.toContain(mark);
    expect(text(container)).not.toContain(word("before.late", lang, { day: "" }).trim().slice(0, 8));
    expect(beforeFrom({ ...beforeAnswer, last_agreed: { ...beforeAnswer.last_agreed!, checked: false } }, lang).lastAgreed).toBeNull();
  });

  it("shows the hour where two choices differ in nothing else, and which of them is not checked", () => {
    const [{ options }] = beforeFrom(beforeAnswer, lang).which!;
    expect(options[0].text).not.toBe(options[1].text);
    expect([options[0].text.includes("9:00"), options[1].text.includes("10:00")]).toEqual([true, true]);
    expect([Boolean(options[0].look), Boolean(options[1].look)]).toEqual([true, false]);
  });

  it("is no next step after a call, and has its mark there and among what was learned", () => {
    const read = afterFrom(afterAnswer, lang);
    expect([read.steps, read.heard!.map(({ id }) => id)]).toEqual([[], ["mine"]]);
    const data = { ...afterPage(lang, "agreed"), ...read, card: { state: "none" as const, sides: [] }, message: null };
    const { container } = render(<><After lang={lang} assistant="Madad" data={data} goal="" onStep={null} onRemind={null} onWhatsApp={null} onCopy={null} onEdit={null} learned={null} onAnswer={() => {}} />
      <LearnedCards lang={lang} learned={data.learned} onAnswer={() => {}} /></>);
    for (const value of ["Topic mine", "4,876", "8,421"]) marked(container, value, lang);
    expect(text(container)).toContain(word("fact.heard", lang));
    expect(text(container)).toContain(word("fact.noStepYet", lang));
    const card = [...container.querySelectorAll(".mdp-learned")].find((one) => text(one).includes("1,111"))!;
    expect(text(card)).not.toContain(mark);
  });

  it("has its mark in the file beside a call, without the colour of a deal", () => {
    const { facts } = factsFrom({ ...beforeAnswer, last_agreed: { ...beforeAnswer.last_agreed!, checked: false } }, lang);
    expect(facts.map(({ id }) => id)).not.toContain("deal");
    expect(facts.filter(({ unchecked }) => unchecked).map(({ tone }) => tone)).toEqual([undefined, undefined]);
    const { container } = render(<FilePanel lang={lang} assistant="Madad" name="James" live privacy="private" facts={facts} onOpenFile={() => {}} />);
    marked(container, "6,617", lang);
    marked(container, "Topic late", lang);
  });

  it("has its mark in the list of people, on a person's page and where Madad is taught", () => {
    const row = (id: string, value: number, more: object = {}): TopicRow => ({ state: "said", at: "2026-12-01T10:12:00Z", ...fact(id, value), ...more }) as unknown as TopicRow;
    const page = {
      project: file, next_call_at: null, last_call_at: null, read: { done: 1, of: 1 }, counts: { calls: 1, voice_notes: 0, documents: 0, agreed: 1, open: 2 }, calls: [], documents: [],
      // The last one: words without a value, and beside them a promise that the person looked at. The one says nothing about the other.
      topics: [row("terms", 0, { checked: false, value: undefined, proof: [{ ...proof[0], quote: "Only if you pay 7,531 first." }], open: [{ ...promise("start"), topic: topic("Topic terms"), late: false }] }), row("paper", 7313, { checked: false }), row("deal", 5000, { state: "agreed", open: [{ ...fact("beside", 4876, false), topic: topic("Topic deal"), what: "yes_waits", by: "me", yes_by: "them" }] })],
    } as unknown as PageAnswer;
    const list = {
      projects: [{ ...file, parent_id: null, calls: 1, voice_notes: 0, documents: 0, agreed: 1, open: 2, last_call_at: null, next_call_at: null, last_agreed: [{ ...fact("no", 9238, false), what: "agreed" }], to_settle: [{ ...fact("offer", 6617, false), what: "offer" }, promise("late", false)] }],
      loose: { count: 0, calls: [] }, suggestion: null,
    } as unknown as ListAnswer;
    const person = personFrom(page, null, null, w);
    const onOpen = vi.fn();
    const actions = new Proxy({}, { get: (_, key) => (key === "tryIt" || key === "setAuto" ? undefined : key === "files" ? { add: () => {}, busy: false } : () => () => {}) }) as PersonActions;
    const { container } = render(<PeoplePlace lang={lang} now={() => new Date("2026-12-27T00:00:00Z")}>
      <PeopleList data={listFrom(list, w)} onOpen={onOpen} onAdd={() => {}} onFile={() => {}} onChoose={() => {}} filing={false} />
      <PersonPage person={person} tab="facts" onTab={() => {}} actions={actions} />
    </PeoplePlace>);
    for (const value of ["6,617", "Topic late", "7,313", "4,876", "7,531"]) marked(container, value, lang);
    // Its mark answers for the words that stand there, not for the promise.
    const terms = person.topics.find(({ name }) => name === topic("Topic terms").names[lang]);
    expect(terms).toMatchObject({ look: { id: "terms" }, notes: [expect.any(String)] });
    expect(terms).not.toHaveProperty("unseen");
    expect(text(container)).not.toContain("9,238");
    const agreed = [...container.querySelectorAll(".el-people-fact")].find((one) => text(one).includes("5,000"))!;
    expect(agreed.hasAttribute("data-unchecked")).toBe(false);
    fireEvent.click(within(container.querySelector<HTMLElement>(".el-people-card__lines")!).getAllByRole("button")[0]);
    expect(onOpen).toHaveBeenCalledWith("p1", "offer");
    const teaching = teachingFrom(page, [], w);
    expect(teaching.toCheck.map(({ id, unchecked }) => [id, unchecked])).toEqual([["beside", true]]);
    const taught = render(<PeoplePlace lang={lang}><TeachMadad person={person} teaching={teaching} actions={{ back: () => {}, files: { add: () => {}, busy: false }, addCalls: async () => {}, onRead: () => {}, verdict: async () => {}, choose: async () => {}, openProof: () => undefined, failed: () => {} }} /></PeoplePlace>);
    marked(taught.container, "4,876", lang);
  });
});

describe("the mark", () => {
  it("opens the question in its place, sends the answer under its own id, and Fix begins with the value alone", () => {
    const onConfirm = vi.fn();
    const data = { ...beforePage("en", "ready"), ...beforeFrom(beforeAnswer, "en"), which: [], confirm: [] };
    render(<Before lang="en" assistant="Madad" data={data} goal="" onGoal={() => {}} onCheck={() => {}} onPick={() => {}} onHear={() => {}} onConfirm={onConfirm} />);
    fireEvent.click(screen.getByRole("button", { name: /^Not checked yet: Topic offer/ }));
    const card = screen.getByRole("region", { name: "Topic offer" });
    expect(text(card)).toContain("minute 14:32");
    expect(card.contains(document.activeElement)).toBe(true);
    fireEvent.click(within(card).getByRole("button", { name: /^Right/ }));
    expect(onConfirm).toHaveBeenLastCalledWith("offer", { answer: "right" });
    fireEvent.click(within(card).getByRole("button", { name: /^Fix/ }));
    expect(within(card).getByRole<HTMLInputElement>("textbox").value).toBe("6,617 SAR");
  });

  it("is only read where nobody can answer", () => {
    const data = { ...beforePage("en", "ready"), ...beforeFrom(beforeAnswer, "en"), which: [], confirm: [] };
    const { container } = render(<Before lang="en" assistant="Madad" data={data} goal="" onGoal={() => {}} onCheck={() => {}} onPick={() => {}} onHear={() => {}} />);
    expect(screen.queryByRole("button", { name: /^Not checked yet/ })).toBeNull();
    marked(container, "6,617", "en");
  });

  it("goes at once with the answer", () => {
    const looked = beforeFrom(beforeAnswer, "en").open.map((one) => (one.look ? { ...one, look: { ...one.look, answer: "right" as const, unchecked: undefined } } : one));
    const { container } = render(<Before lang="en" assistant="Madad" data={{ ...beforePage("en", "ready"), ...beforeFrom(beforeAnswer, "en"), which: [], confirm: [], open: looked }} goal="" onGoal={() => {}} onCheck={() => {}} onPick={() => {}} onHear={() => {}} onConfirm={() => {}} />);
    expect(text(container)).not.toContain("Not checked yet");
  });
});

it("a new place that reads kept facts says here how it marks them", () => {
  const root = join(__dirname, "../..");
  const files = (dir: string): string[] => readdirSync(dir, { withFileTypes: true }).flatMap((one) => (one.isDirectory() ? files(join(dir, one.name)) : /\.tsx?$/.test(one.name) && !/\.test\.tsx?$/.test(one.name) ? [join(dir, one.name)] : []));
  const reads = /\bentriesIn\b|\bmadad(Before|After)\b|["/]answers"/;
  const readers = files(root).filter((path) => reads.test(readFileSync(path, "utf8"))).map((path) => path.slice(root.length + 1).split(sep).join("/")).sort();
  expect(readers).toEqual([
    // The door itself.
    "lib/ipc.ts",
    // The readers: what is not checked gets its `look` here.
    "madad/pages/afterAnswer.ts", "madad/pages/afterLive.tsx", "madad/pages/beforeAnswer.ts", "madad/pages/entries.ts", "madad/pages/fileFacts.ts", "madad/pages/live.tsx", "madad/pages/pickLive.tsx",
    "v2/people/answers.ts", "v2/people/server.ts",
    // What Madad says to a tried sentence: the server answers it out of checked facts only.
    "v2/people/tried.ts",
  ]);
});
