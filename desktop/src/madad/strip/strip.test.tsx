import { readdirSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { FrameView } from "../frame";
import { PRIVACY, type PrivacyKind } from "../frame/privacy";
import type { AgreedItem, CallState, CheckCard, Fact, FinishedLine, Say } from "../store/events";
import { createLineStore, type CallView } from "../store/lineStore";
import { word, type WindowLang, type WordKey } from "../words";
import { NOTHING_MS, PRESS_AGAIN_MS } from "./actions";
import { Coming } from "./Coming";
import { ASK_LETTERS, CallStrip, NO_ACTIONS, stripOpen, type CallStripProps, type StripActions } from "./index";
import { answersOf, cardFor, whyNoAsk } from "./shown";

const SAMPLES = join(dirname(fileURLToPath(import.meta.url)), "../../../../docs/madad-samples");
const sample = (name: string) => JSON.parse(readFileSync(join(SAMPLES, `${name}.json`), "utf8")).data;
// The contract's own card first: it is the one meant by its number alone.
const cards: CheckCard[] = [sample("check.card").card, ...readdirSync(join(SAMPLES, "cards")).map((file) => sample(`cards/${file.replace(".json", "")}`).card)];
const cardOf = (check: number, title?: string) => cards.find((card) => card.check === check && (!title || card.title_key === title))!;
const LANGS: WindowLang[] = ["en", "ar", "ur"];
const KINDS = Object.keys(PRIVACY) as PrivacyKind[];

const state: CallState = { ...(sample("call.state") as CallState), state: "live", checks: "on", level: "needed", pack: { state: "ready", read: 7, of: 7 }, sides: { me: { lang: "ar" }, them: { lang: "en", name: "James" } } };
const say: Say = { id: "say-1", purpose: "reply", lang: "en", text: "Shall we keep fifty percent?", meaning: { lang: "ar", text: "هل نبقيها خمسين بالمئة؟" }, why: { line_id: "them-1" } };
const open = { id: "them-88/f1", kind: "percent", state: "ask", readings: [{ value: 15, text: "15%", ears: 1 }, { value: null, text: "", ears: 1 }, { value: 50, text: "50%", ears: 1 }, { value: 50, text: "fifty percent", ears: 1 }] } as unknown as Fact;
const all = () => Object.fromEntries(Object.keys(NO_ACTIONS).map((name) => [name, vi.fn()])) as unknown as { [K in keyof StripActions]: ReturnType<typeof vi.fn> };
const base: CallStripProps = { lang: "en", as: "cards", call: { state }, fact: undefined, choices: { check: true, say: true, digits: "latin" }, privacy: "private", actions: NO_ACTIONS };
const strip = (props: Partial<CallStripProps> = {}) => <CallStrip {...base} {...props} />;
const draw = (props: Partial<CallStripProps> = {}) => render(strip(props));
const button = (name: string | RegExp) => screen.getByRole<HTMLButtonElement>("button", { name });
const text = () => document.body.textContent ?? "";

beforeEach(() => { vi.useFakeTimers(); });
afterEach(() => { vi.useRealTimers(); });

it("draws every card of the contract in every language and place, with no word missing", () => {
  expect(cards.length).toBeGreaterThan(12);
  for (const lang of LANGS) {
    for (const as of ["cards", "row", "stack"] as const) {
      for (const card of cards) {
        draw({ lang, as, call: { state, card, say, agreed: sample("agreed.changed-agreed") }, fact: open, actions: all() });
        expect(document.querySelector(".mdc[data-check]"), `${card.title_key} is drawn`).not.toBeNull();
        expect(text(), `${card.title_key} ${lang} ${as}`).not.toMatch(/\{\w+\}|undefined|NaN/);
        cleanup();
      }
      draw({ lang, as }).unmount();
    }
  }
});

describe("a rule of the user", () => {
  const rules = cards.filter((card) => card.check === 6 && card.vars && "limit" in card.vars);
  const inProof = { ...cardOf(1), proof: [{ kind: "rule", rule_id: "r", text: "Never under 4,500 riyals" }] } as CheckCard;

  it("stands only in a window that the system leaves out of screen shares", () => {
    expect(rules.length).toBeGreaterThan(0);
    for (const card of [...rules, ...rules.map(({ private: _, ...rest }) => rest as CheckCard), inProof]) {
      for (const privacy of KINDS) {
        for (const as of ["cards", "row", "stack"] as const) {
          draw({ privacy, as, call: { state, card } });
          if (as === "row") fireEvent.click(screen.getAllByRole("button")[0]);
          expect(/4,?500/.test(text()), `${privacy} ${as}`).toBe(privacy === "private");
          cleanup();
        }
      }
    }
  });

  it("never stands among the sources of a sentence, and takes the sentence with it where somebody else may see the window", () => {
    const [rule] = inProof.proof!;
    const heard = cardOf(1).proof!.find((proof) => proof.kind === "call")!;
    const onHear = vi.fn();
    for (const privacy of KINDS) {
      for (const as of ["cards", "row", "stack"] as const) {
        draw({ privacy, as, actions: { ...NO_ACTIONS, onHear }, call: { state, say: { ...say, sources: [rule, heard] } } });
        const isMine = privacy === "private";
        // Its words may say the rule, so for others there is no sentence at all, also not for a screen reader.
        expect(/fifty percent/i.test(text()), `${privacy} ${as}`).toBe(isMine);
        if (isMine && as === "row") fireEvent.click(button(/keep fifty percent/));
        expect(text(), `${privacy} ${as}`).not.toMatch(/4,?500|Never under/);
        if (isMine) {
          fireEvent.click(button(/^Hear it: /));
          expect(onHear).toHaveBeenLastCalledWith(heard);
        }
        cleanup();
      }
    }
  });

  it("leaves every other card whole, and hands on nothing but that a private one is there", () => {
    const [rule] = rules;
    expect(cardFor(cardOf(1), "visible")).toBe(cardOf(1));
    expect(cardFor(rule, "not_checked")).toEqual({ id: rule.id, check: 6, level: "amber", title_key: "check.your_rule", private: true });
    expect(cardFor(undefined, "visible")).toBeUndefined();
  });
});

describe("while no card is open", () => {
  const CASES: [Partial<CallState> | null, WordKey][] = [
    [{}, "L.okQuiet"],
    [{ looks: "on" }, "L.okQuiet"],
    // Nobody writes a sentence, and the lines are looked at as before.
    [{ sentences: "off" }, "L.okQuiet"],
    [{ sentences: "off", sentences_why: "used_up" }, "L.okQuiet"],
    [null, "strip.emptyCheck"],
    [{ checks: "paused" }, "strip.noChecks"],
    [{ checks: "off", pack: undefined, looks: "off" }, "strip.noChecks"],
    [{ file_id: undefined, pack: undefined }, "strip.noFile"],
    [{ pack: undefined }, "strip.fileNotRead"],
    [{ pack: { state: "none" } }, "strip.fileNotRead"],
    [{ pack: { state: "reading", read: 3, of: 10 } }, "strip.fileNotRead"],
    [{ looks: "off" }, "strip.notAll"],
    [{ looks: "off", pack: undefined }, "strip.fileNotRead"],
  ];
  const calm = [...new Set(CASES.map(([, key]) => key))];

  it("says that nothing is wrong only when all of it is checked, and else what is not", () => {
    for (const lang of LANGS) {
      for (const [change, key] of CASES) {
        draw({ lang, call: { state: change ? { ...state, ...change } : undefined } });
        expect(calm.filter((other) => text().includes(word(other, lang))), `${lang} ${JSON.stringify(change)}`).toEqual([key]);
        cleanup();
      }
    }
  });

  it("says the same in a low window, where the tick is the sign for it", () => {
    // In a word or two: the name of the place alone would not say that nothing is checked, or that there is no file.
    const SHORT: Partial<Record<WordKey, WordKey>> = { "L.okQuiet": "L.okQuiet", "strip.noChecks": "line.notChecked", "strip.noFile": "L.noFile" };
    for (const lang of LANGS) {
      for (const [change, key] of CASES) {
        draw({ lang, as: "row", call: { state: change ? { ...state, ...change } : undefined } });
        const line = document.querySelector(".mds-row .mds-line")!;
        const isGood = key === "L.okQuiet";
        expect([line.getAttribute("data-tone") === "good", line.textContent], `${lang} ${JSON.stringify(change)}`).toEqual([isGood, word(SHORT[key] ?? "switch.check", lang)]);
        fireEvent.click(document.querySelector(".mds-row button")!);
        expect(document.querySelector(".mds-over")!.textContent).toContain(word(key, lang));
        cleanup();
      }
    }
  });

  it("says that the captions go on only while they do", () => {
    const OFF = { en: "Checks are off right now.", ar: "التنبيهات متوقفة الآن.", ur: "ابھی تنبیہات بند ہیں۔" };
    const GO_ON = { en: "The captions go on", ar: "الترجمة مستمرة", ur: "ترجمہ جاری ہے" };
    for (const lang of LANGS) {
      for (const captions of ["on", "reconnecting", "off"] as const) {
        draw({ lang, call: { state: { ...state, checks: "paused", captions } } });
        const why = screen.getByRole<HTMLInputElement>("textbox").placeholder;
        expect([text().includes(OFF[lang]), why.includes(OFF[lang])], `${lang} ${captions}`).toEqual([true, true]);
        expect([text().includes(GO_ON[lang]), why.includes(GO_ON[lang])], `${lang} ${captions}`).toEqual([captions === "on", captions === "on"]);
        cleanup();
      }
    }
  });

  it("writes who said a point the way the window is read, also when the name is in other letters", () => {
    const price = (value: number) => ({ kind: "amount", value, unit: "SAR" }) as const;
    const names = { en: "Website", ar: "Website", ur: "Website" };
    const offer = { value: price(4000), by: "them", state: "proposed", proof: [] } as const;
    const items = [{ id: "1", version: 1, topic: { id: "w", names }, deal: { value: price(5000), proof: [] }, offer }, { id: "2", version: 1, topic: { id: "p", names }, offer }] as unknown as AgreedItem[];
    for (const [lang, name, dir] of [["en", "جیمز", "ltr"], ["ar", "James", "rtl"], ["ur", "James", "rtl"]] as const) {
      draw({ lang, call: { state: { ...state, sides: { ...state.sides, them: { lang: "en", name } } }, agreed: { state: "draft", items } } });
      expect([...document.querySelectorAll(".mds-tile-state > bdi")].map((who) => [who.getAttribute("dir"), who.textContent!.includes(name)]), lang).toEqual([[dir, true], [dir, true]]);
      cleanup();
    }
  });

  it("lets a number that is longer than its tile go on after one of its commas, and nowhere else", () => {
    const price = (value: number, unit = "SAR") => ({ kind: "amount", value, unit }) as const;
    const names = { en: "Website", ar: "الموقع", ur: "ویب سائٹ" };
    const items = [{ id: "1", version: 1, topic: { id: "w", names }, deal: { value: price(375000000), proof: [] }, offer: { value: price(1250000), by: "them", state: "proposed", proof: [] } },
      { id: "2", version: 1, topic: { id: "p", names }, deal: { value: { kind: "text", names: { en: "Logo, 3 pages,900", ar: "-", ur: "-" } }, proof: [] } }] as unknown as AgreedItem[];
    const pieces = (place: string) => [...document.querySelectorAll(place)].map((value) => value.innerHTML.replace(/<\/?span[^>]*>/g, "").split("<wbr>"));
    draw({ call: { state, agreed: { state: "draft", items } } });
    expect(pieces(".mds-tile-value")).toEqual([["375,", "000,", "000 SAR"], ["Logo, 3 pages,900"]]);
    expect(pieces(".mds-asks > span:last-child")).toEqual([["1,", "250,", "000 SAR"]]);
    cleanup();
    draw({ lang: "ar", choices: { ...base.choices, digits: "local" }, call: { state, agreed: { state: "draft", items: items.slice(0, 1) } } });
    expect(pieces(".mds-tile-value")[0]).toEqual(["٣٧٥٬", "٠٠٠٬", expect.stringMatching(/^٠٠٠/)]);
  });

  it("writes each number in one piece, a day and a time whole, and the words that may give way apart from it", () => {
    const price = (value: number, unit = "SAR") => ({ kind: "amount", value, unit }) as const;
    const names = { en: "Website", ar: "الموقع", ur: "ویب سائٹ" };
    const day = (year: number) => ({ kind: "date", value: { day: 14, month: 12, year } }) as const;
    const values = [[price(150000000), price(125000000)], [day(2026), day(2028)], [{ kind: "time", value: { min: 210, half: "pm" } }, { kind: "duration", value: 30, unit: "day" }],
      [{ kind: "text", names: { en: "Logo, 3 pages", ar: "الشعار و3 صفحات", ur: "لوگو، 3 صفحات" } }, { kind: "percent", value: 50 }]];
    const items = values.map(([deal, offer], n) => ({ id: String(n), version: 1, topic: { id: String(n), names }, deal: { value: deal, proof: [] }, offer: { value: offer, by: "them", state: "proposed", proof: [] } })) as unknown as AgreedItem[];
    vi.useFakeTimers({ toFake: ["Date"], now: new Date(2027, 0, 2, 12) });
    for (const lang of ["en", "ar", "ur"] as const) {
      draw({ lang, call: { state, agreed: { state: "draft", items } } });
      const pieces = (place: string, which: string) => [...document.querySelectorAll(place)].map((value) => [...value.querySelectorAll(which)].map((piece) => piece.textContent));
      const [agreed, asked] = [".mds-tile-value", ".mds-asks > span:last-child"];
      expect([pieces(agreed, ".mds-number"), pieces(asked, ".mds-number")], lang).toEqual([
        [["150,000,000"], [expect.stringMatching(/^14 \S+ 2026$/)], [expect.stringMatching(/3:30.*\S/)], ["3"]],
        [["125,000,000"], [expect.stringMatching(/^14 \S+ 2028$/)], ["30"], [expect.stringMatching(/^50[%٪]$/)]],
      ]);
      // The unit, and what else is said beside a number; nothing of a day or a time is there.
      expect(pieces(agreed, ".mds-rest").map((words) => words.length), lang).toEqual([1, 0, 0, 2]);
      // With a wish at every point the heading gives its line to the last one (strip.css).
      expect(document.querySelector(".mds-quiet + .mds-tiles")!.getAttribute("data-asks"), lang).toBe("4");
      cleanup();
    }
  });

  it("shows the deal so far: what both agreed, what one side said, and what nobody said yet", () => {
    const topic = (en: string) => ({ id: en, names: { en, ar: en, ur: en } });
    const sar = (value: number) => ({ kind: "amount", value, unit: "SAR" }) as const;
    const quote = { quote: "Fine.", quote_lang: "en", start_ms: 0, end_ms: 1, said_by: "them" } as const;
    const items: AgreedItem[] = [
      { id: "1", version: 1, topic: topic("Website"), deal: { value: sar(5000), proof: [{ kind: "call", recording_id: "r", at: "2026-12-01T15:12:00+03:00", playable: true, ...quote }] } },
      { id: "2", version: 1, topic: topic("App"), deal: { value: sar(3000), proof: [{ kind: "document", file_id: "f", name: "Q.pdf", quote: "x", quote_lang: "en" }] }, offer: { value: sar(2000), by: "them", state: "proposed", proof: [] } },
      { id: "3", version: 1, topic: topic("First payment"), offer: { value: { kind: "percent", value: 50 }, by: "me", state: "proposed", proof: [] } },
      { id: "4", version: 1, topic: topic("Go live") },
      { id: "5", version: 1, topic: topic("Logo") },
    ];
    // The day of an older deal, in another year with that year.
    vi.useFakeTimers({ toFake: ["Date"], now: new Date(2027, 0, 2, 12) });
    draw({ call: { state, agreed: { state: "draft", items } } });
    expect(screen.getAllByRole("listitem").map((tile) => [...tile.children].map((part) => part.textContent))).toEqual([
      // Its day is one piece, which goes to the next line whole.
      ["Website", "5,000 SAR", "Agreed 1 Dec 2026"], ["App", "3,000 SAR", "James: 2,000 SAR"], ["First payment", "50%", "You said"], ["Go live", "…", "Not said yet"],
    ]);
    expect(screen.getByText("4/5")).toBeTruthy();
    expect(screen.getByText("1 Dec 2026")).toHaveClass("mds-tile-day");
    cleanup();
    // They say the very price that is agreed: that is no other wish. While it is read back it waits; a day of another year is another day.
    const day = (year: number) => ({ kind: "date", value: { day: 14, month: 1, year } }) as const;
    const again = (state: "proposed" | "read_back" | "yes_me") => ({ ...items[0], offer: { value: sar(5000), by: "them", state, proof: [] } }) as AgreedItem;
    draw({ call: { state, agreed: { state: "reading_back", items: [again("proposed"), again("read_back"), again("yes_me"), { ...items[0], deal: { ...items[0].deal!, value: day(2027) }, offer: { value: day(2028), by: "them", state: "proposed", proof: [] } } as AgreedItem] } } });
    expect(screen.getAllByRole("listitem").map((tile) => tile.children[2].textContent)).toEqual(["Agreed 1 Dec 2026", "Waiting", "Waiting", expect.stringMatching(/^James: /)]);
    cleanup();
    draw({ lang: "ar", choices: { ...base.choices, digits: "local" }, call: { state, agreed: { state: "draft", items: items.slice(0, 1) } } });
    expect(screen.getByRole("listitem").textContent).toContain("٥٬٠٠٠");
    cleanup();
    // Nobody has said the name yet, or it came empty.
    for (const name of [undefined, ""]) {
      const nameless: CallState = { ...state, sides: { ...state.sides, them: { lang: "en", name } } };
      const said: AgreedItem = { id: "6", version: 1, topic: topic("Logo"), offer: { value: sar(900), by: "them", state: "proposed", proof: [] } };
      draw({ call: { state: nameless, agreed: { state: "draft", items: [items[1], said] } } });
      expect(screen.getAllByRole("listitem").map((tile) => tile.lastElementChild!.textContent)).toEqual(["The other side: 2,000 SAR", "The other side said"]);
      cleanup();
    }
  });
});

describe("while a line of the call is still open", () => {
  const SAID = "Fifteen percent, then the rest";
  const line = (id: string, now: FinishedLine["state"], more: Partial<FinishedLine> = {}): FinishedLine => {
    const [side, n] = [id.split("-")[0] as "me" | "them", Number(id.split("-")[1])];
    const facts = now === "clear" ? [] : [{ id: `${id}/f1`, kind: "word", value: "fifteen", state: now, in_shown: [0, 7], in_heard: [0, 7], sound: [0, 400], ears: 1, readings: [], tries: 1 } as unknown as Fact];
    return { id, side, n, rev: 1, state: now, start_ms: n * 1000, end_ms: n * 1000 + 900, lang: "en", ears: 1, heard: { text: SAID }, shown: { text: SAID, from: "ear1" }, facts, ...more };
  };
  const doubted = { lang: "ar", text: "خمسون بالمئة", state: "settled", doubt: [{ at: [0, 5] }] } as const;
  const OPEN: [string, FinishedLine, WordKey][] = [
    ["it is heard again", line("them-1", "checking"), "line.listening"],
    ["its question is open and the card was put away", line("them-1", "ask"), "strip.unclear"],
    ["a word stayed unclear", line("them-1", "unsure"), "strip.unclear"],
    ["its translation says another value", line("them-1", "clear", { translation: doubted }), "strip.mayBeWrong"],
    ["a price was heard once only", line("them-1", "not_checked"), "strip.someNotChecked"],
    ["it was cut off, and nothing in it could be checked", line("them-1", "not_checked", { facts: [], cut: true }), "strip.someNotChecked"],
  ];
  const CALM: WordKey[] = ["L.okQuiet", "strip.notAll", ...new Set(OPEN.map(([, , key]) => key))];
  /** A call as the window keeps it: its messages go through the real store. */
  const heard = (...lines: FinishedLine[]) => {
    const store = createLineStore();
    let seq = 0;
    const say = (now: FinishedLine) => store.push({ v: 1, call: "c", seq: ++seq, at_ms: seq * 1000, type: "line.settled", data: { line: now, changed: false } });
    store.push({ v: 1, call: "c", seq: ++seq, at_ms: 1000, type: "call.state", data: { ...state, captions: "on" } });
    lines.forEach(say);
    return { store, say };
  };
  const says = (lang: WindowLang) => CALM.filter((key) => text().includes(word(key, lang)));

  it("never says that nothing is to fix: it says what is open, also behind newer lines, until that line is clear", () => {
    for (const [when, open, key] of OPEN) {
      const { store, say } = heard(open, line("me-2", "clear"), line("them-3", "clear"));
      for (const lang of LANGS) {
        for (const as of ["cards", "stack", "row"] as const) {
          draw({ lang, as, call: store.call() });
          expect(says(lang), `${when}: ${lang} ${as}`).toEqual([key]);
          expect(document.querySelector('[data-tone="good"]'), `${when}: no tick, ${lang} ${as}`).toBeNull();
          if (as === "row") {
            fireEvent.click(document.querySelector(".mds-row button")!);
            expect(document.querySelector(".mds-over")!.textContent, `${when}: opened, ${lang}`).toContain(word(key, lang));
            // The sentence of a doubt is read to its end in a narrow window too: "What to say" beside it is only its sign there.
            expect(document.querySelector(".mds-line")!.hasAttribute("data-doubt"), `${when}: ${lang}`).toBe(key !== "line.listening");
            // That sign says its name when the mouse is on it, below it (a red note stands above), and a screen reader hears it from the button alone.
            const hints = [...document.querySelectorAll(".mds-row > .mdf-tip--below")];
            expect(hints.map((hint) => [hint.textContent, hint.getAttribute("aria-hidden")]), `${when}: ${lang}`).toEqual([[word(key, lang), "true"], [word("L.whatT", lang), "true"]]);
          }
          cleanup();
        }
      }
      say(line("them-1", "clear", { rev: 2 }));
      draw({ call: store.call() });
      expect(says("en"), `${when}: it is clear now`).toEqual(["L.okQuiet"]);
      cleanup();
    }
  });

  it("says first what goes on now, and then what our user can look at", () => {
    const { store, say } = heard(line("them-1", "not_checked"), line("them-2", "clear", { translation: doubted }), line("me-3", "unsure"), line("them-4", "checking"));
    const said: WordKey[] = [];
    for (const id of ["them-4", "me-3", "them-2", "them-1", ""]) {
      draw({ call: store.call() });
      said.push(...says("en"));
      cleanup();
      if (id) say(line(id, "clear", { rev: 2 }));
    }
    expect(said).toEqual(["line.listening", "strip.unclear", "strip.mayBeWrong", "strip.someNotChecked", "L.okQuiet"]);
  });

  it("keeps the deal so far beside it", () => {
    const { store } = heard(line("them-1", "unsure"));
    const items = [{ id: "a", version: 1, topic: { id: "a", names: { en: "Website", ar: "a", ur: "a" } }, deal: { value: { kind: "percent", value: 50 }, proof: [] } }] as unknown as AgreedItem[];
    draw({ call: { ...store.call(), agreed: { state: "draft", items } } });
    expect(screen.getAllByRole("listitem")).toHaveLength(1);
    expect(says("en")).toEqual(["strip.unclear"]);
  });

  it("does not promise anything while the captions do not come, and keeps the deal then too", () => {
    for (const captions of ["reconnecting", "off"] as const) for (const lang of LANGS) for (const as of ["cards", "row"] as const) {
      draw({ lang, as, call: { state: { ...state, captions } } });
      expect(says(lang), `${captions} ${lang} ${as}`).toEqual(["strip.notAll"]);
      cleanup();
    }
  });
});

it("calls a point that only stands in a document by its document, not by who wrote it", () => {
  const items: AgreedItem[] = [{ id: "1", version: 0, topic: { id: "app", names: { en: "Mobile app", ar: "التطبيق", ur: "موبائل ایپ" } }, offer: { value: { kind: "text", names: { en: "Separate price", ar: "سعر منفصل", ur: "الگ قیمت" } }, by: "me", state: "proposed", proof: [{ kind: "document", file_id: "f", name: "Quotation-v2.pdf", page: 2, quote: "Mobile app: separate price.", quote_lang: "en" }] } }];
  draw({ call: { state, agreed: { state: "draft", items } } });
  expect(screen.getByRole("listitem").textContent).toBe("Mobile appSeparate priceDocument");
});

it("writes a day in a tile short enough to be read whole, without its year", () => {
  const items: AgreedItem[] = [{ id: "1", version: 1, topic: { id: "live", names: { en: "Go live", ar: "الإطلاق", ur: "آغاز" } }, offer: { value: { kind: "date", value: { day: 14, month: 1, year: 2027 } }, by: "me", state: "proposed", proof: [] } }];
  const says = LANGS.map((lang) => { draw({ lang, call: { state, agreed: { state: "draft", items } } }); const day = document.querySelector(".mds-tile-value")!.textContent; cleanup(); return day; });
  expect(says).toEqual(["Thu 14 Jan", "14 يناير", "14 جنوری"]);
});

it("leaves the place as it is for a sentence it cannot read", () => {
  const newer = { id: "say-20", purpose: "of_a_newer_contract", lang: "ar", why: { line_id: "them-236" }, words: ["متى؟"] } as unknown as Say;
  const empty = { id: "say-21", purpose: "missed", lang: "ar", why: { line_id: "them-236" }, points: [] } as unknown as Say;
  for (const as of ["cards", "row", "stack"] as const) {
    for (const it of [newer, empty]) {
      draw({ as, call: { state, say: it } });
      expect(document.querySelector(".mds-in, .mds-row:nth-of-type(2)[data-full]"), `${it.purpose} ${as}`).toBeNull();
      expect(text()).toContain(word("L.whatT", "en"));
      cleanup();
    }
  }
});

describe("What did I miss?", () => {
  const name = word("phone.missed", "en");
  const nothing = () => text().includes(word("missed.nothing", "en"));

  it("stands beside the title of What to say, and says why while it cannot be asked", () => {
    draw({ actions: all() });
    expect(button(name).closest(".mds-ask-head")).not.toBeNull();
    expect(button(name).getAttribute("aria-disabled")).not.toBe("true");
    cleanup();
    draw({ actions: { ...all(), onMissed: undefined } });
    expect([button(name).getAttribute("aria-disabled"), text().includes(word(whyNoAsk(state), "en"))]).toEqual(["true", true]);
  });

  it("asks once, and says calmly that there is nothing when no point came in time", () => {
    const actions = all();
    draw({ missed: true, actions });
    fireEvent.click(button(name));
    fireEvent.click(button(name));
    expect(actions.onMissed).toHaveBeenCalledTimes(1);
    act(() => { vi.advanceTimersByTime(NOTHING_MS - 1); });
    expect(nothing()).toBe(false);
    act(() => { vi.advanceTimersByTime(1); });
    expect([nothing(), screen.getAllByRole("status").some((el) => el.textContent === word("missed.nothing", "en"))]).toEqual([true, true]);
    fireEvent.click(button(name));
    expect([actions.onMissed.mock.calls.length, nothing()]).toEqual([2, false]);
  });

  it("goes while a sentence is open, and that sentence is its answer", () => {
    const { rerender } = draw({ missed: true, actions: all() });
    fireEvent.click(button(name));
    rerender(strip({ missed: true, actions: all(), call: { state, say } }));
    expect(screen.queryByRole("button", { name })).toBeNull();
    rerender(strip({ missed: true, actions: all() }));
    act(() => { vi.advanceTimersByTime(NOTHING_MS * 2); });
    expect(nothing()).toBe(false);
  });

  it("stays grey with the reason while it cannot be asked", () => {
    draw({ missed: true });
    fireEvent.click(button(name));
    act(() => { vi.advanceTimersByTime(NOTHING_MS * 2); });
    expect([button(name).getAttribute("aria-disabled"), nothing()]).toEqual(["true", false]);
  });
});

it("opens what was missed from one line, each point with who said it and when", () => {
  const missed = sample("say.text-missed") as Say;
  draw({ as: "row", call: { state, say: missed }, lineStart: (id) => (id === "them-236" ? 521_000 : undefined) });
  const button = screen.getByRole("button", { name: word("phone.missed", "en") });
  expect(document.querySelector(".mdc-point")).toBeNull();
  fireEvent.click(button);
  expect(document.querySelector(".mds-over .mdc-point:last-child")!.textContent).toMatch(/James\u2069? said · .*8:41/);
});

it("shows what was missed, each point with who said it and when, and tells it to a screen reader", () => {
  const missed = sample("say.text-missed") as Say & { points: { line_id: string; text: string }[] };
  draw({ call: { state, say: missed }, lineStart: (id) => (id === "them-236" ? 521_000 : undefined) });
  expect([...document.querySelectorAll(".mdc-point-says")].map((el) => el.textContent)).toEqual(missed.points.map((point) => point.text));
  expect(document.querySelector(".mdc-point:last-child")!.textContent).toMatch(/James\u2069? said · .*8:41/);
  const plain = (text: string | null) => (text ?? "").replace(/[\u2066-\u2069]/g, "");
  expect(screen.getAllByRole("status").map((el) => plain(el.textContent))).toContain(missed.points.map(({ line_id, text }) => `${line_id.startsWith("me-") ? "You" : "James"} said: ${text}`).join(" "));
  // Nothing in it is to be said aloud, so there is nothing to copy and no other way to say it.
  expect(document.querySelector(".mds-place--say button")).toBeNull();
});

describe("words that need more room than their place has", () => {
  const needs = (heights: Record<string, number>) => {
    vi.spyOn(Element.prototype, "clientHeight", "get").mockReturnValue(100);
    vi.spyOn(Element.prototype, "scrollHeight", "get").mockImplementation(function (this: Element) { return this.matches(".mdc-main") ? heights[this.closest<HTMLElement>(".mds-in")!.dataset.fit!] : 100; });
  };
  const step = () => document.querySelector<HTMLElement>(".mds-in")!.dataset.fit;
  afterEach(() => { vi.restoreAllMocks(); });

  it("get smaller letters, scroll only when that is not enough, and are large again for a shorter sentence", () => {
    needs({ "": 100 });
    const { rerender } = draw({ call: { state, say } });
    expect(step()).toBe("");
    needs({ "": 130, small: 101 });
    rerender(strip({ call: { state, say: { ...say } } }));
    expect(step()).toBe("small");
    needs({ "": 180, small: 140, scroll: 140 });
    rerender(strip({ call: { state, say: { ...say } } }));
    expect(step()).toBe("scroll");
    needs({ "": 90 });
    rerender(strip({ call: { state, say: { ...say } } }));
    expect(step()).toBe("");
  });

  it.each([
    ["the call window", () => draw({ call: { state, say } })],
    ["the web page", () => render(<Coming><div className="mdc"><div className="mdc-main" /></div></Coming>)],
  ])("are measured again in %s when its letters are there: the ones in their place before that are narrower or lower", async (_, show) => {
    needs({ "": 100 });
    show();
    expect(step()).toBe("");
    needs({ "": 130, small: 100 });
    await act(async () => {});
    expect(step()).toBe("small");
  });

  it("lose the air between their lines before any letter gets smaller", () => {
    const heights: Record<string, number> = {};
    const box = () => document.querySelector<HTMLElement>(".mds-in")!;
    const at = (el: HTMLElement) => (el.hasAttribute("data-airy") ? "airy " : "") + el.dataset.fit;
    vi.spyOn(Element.prototype, "clientHeight", "get").mockReturnValue(100);
    vi.spyOn(Element.prototype, "scrollHeight", "get").mockImplementation(function (this: Element) { return this.matches(".mdc-main") ? heights[at(this.closest<HTMLElement>(".mds-in")!)] : 100; });
    const found = [];
    const { rerender } = draw({ call: { state, say } });
    for (const now of [{ "airy ": 100 }, { "airy ": 120, "": 100 }, { "airy ": 180, "": 150, "airy small": 100 }, { "airy ": 180, "": 150, "airy small": 120, small: 100 }]) {
      Object.assign(heights, now);
      rerender(strip({ call: { state, say: { ...say } } }));
      found.push(at(box()));
    }
    expect(found).toEqual(["airy ", "", "airy small", "small"]);
  });
});

it("shows under the green card the points that both said yes to, and no other", () => {
  const point = (id: string): AgreedItem => ({ id, version: 2, topic: { id, names: { en: `Point ${id}`, ar: id, ur: id } }, deal: { value: { kind: "percent", value: 50 }, proof: [] } });
  draw({ call: { state, card: { ...cardOf(9), vars: { item_ids: ["a", "c"] } } as CheckCard, agreed: { state: "agreed", items: ["a", "b", "c"].map(point) } } });
  expect(text()).toMatch(/Point a.*Point c/);
  expect(text()).not.toContain("Point b");
});

describe("the green card", () => {
  const deal = sample("agreed.changed-agreed") as NonNullable<CallView["agreed"]>;
  const green = { ...cardOf(9), vars: { item_ids: deal.items.map(({ id }) => id) } } as CheckCard;
  const plain = (words: string | null | undefined) => (words ?? "").replace(/[\u2066-\u2069]/g, "");

  it("says when both said yes, in every place", () => {
    for (const as of ["cards", "row", "stack"] as const) {
      draw({ as, call: { state, card: green, agreed: deal } });
      expect(plain(document.querySelector('.mdc[data-tone="green"] .mdc-head')?.textContent), as).toMatch(/Agreed\. Both said yes.*11:11\sAM/);
      cleanup();
    }
  });

  it("goes at once when a point is open again, also before the core takes it away", () => {
    for (const over of ["live", "after"] as const) {
      for (const as of ["cards", "row", "stack"] as const) {
        draw({ as, call: { state: { ...state, state: over }, card: green, agreed: { ...deal, state: "draft", agreed_at: undefined } } });
        expect(document.querySelector('[data-tone="green"]'), `${over} ${as}`).toBeNull();
        expect(text()).not.toContain("Both said yes");
        cleanup();
      }
    }
    // After the call nothing else keeps the place open.
    expect(stripOpen({ state: { ...state, state: "after" }, card: green }, base.choices)).toBe(false);
  });
});

describe("the level and the switches", () => {
  const places = (props: Partial<CallStripProps>) => {
    const { container, unmount } = draw(props);
    const names = [...container.querySelectorAll(".mds-place")].map((el) => el.className.split("--")[1]);
    unmount();
    return names;
  };

  it("give both places, one, or none", () => {
    const call = (level: CallState["level"]): CallView => ({ state: { ...state, level }, card: cardOf(1), say });
    expect([places({ call: call("needed") }), places({ call: call("every_line") }), places({ call: call("captions") })]).toEqual([["check", "say"], ["check", "say"], []]);
    expect([places({ choices: { ...base.choices, check: false } }), places({ choices: { ...base.choices, say: false } })]).toEqual([["say"], ["check"]]);
    expect([stripOpen(call("captions"), base.choices), stripOpen(call("needed"), { check: false, say: false }), stripOpen(call("needed"), { check: false, say: true }), stripOpen({}, base.choices)]).toEqual([false, false, true, true]);
  });

  it("after the call leave only what still holds something, and never say that the captions go on", () => {
    const deal = { state: "agreed", items: [{ id: "a", version: 1, topic: { id: "a", names: { en: "Website", ar: "a", ur: "a" } }, deal: { value: { kind: "percent", value: 50 }, proof: [] } }] } as CallView["agreed"];
    for (const over of ["after", "ended"] as const) {
      for (const checks of ["on", "off"] as const) {
        const call = (more: Partial<CallView> = {}): CallView => ({ state: { ...state, state: over, checks, pack: undefined }, ...more });
        const kept: [CallView, string[]][] = [[call(), []], [call({ agreed: deal }), ["check"]], [call({ card: cardOf(1) }), ["check"]], [call({ say }), ["say"]], [call({ agreed: deal, say }), ["check", "say"]]];
        for (const [view, names] of kept) expect([places({ call: view }), stripOpen(view, base.choices)]).toEqual([names, names.length > 0]);
        for (const as of ["cards", "row", "stack"] as const) {
          draw({ as, call: call({ agreed: deal }) });
          expect(text()).toContain("The deal so far");
          if (as === "row") fireEvent.click(screen.getByRole("button"));
          expect(text()).toContain("Website");
          expect(text()).not.toMatch(/captions go on|Nothing to fix|during the call/);
          expect(screen.queryByRole("textbox")).toBeNull();
          cleanup();
        }
      }
    }
  });

  it("after the call a low window ticks only a deal that both sides said yes to", () => {
    const items = [{ id: "a", version: 1, topic: { id: "a", names: { en: "Website", ar: "a", ur: "a" } }, offer: { value: { kind: "percent", value: 50 }, by: "me", state: "proposed", proof: [] } }] as unknown as AgreedItem[];
    for (const said of ["draft", "waiting_them", "agreed"] as const) {
      const { container, unmount } = draw({ as: "row", call: { state: { ...state, state: "ended" }, agreed: { state: said, items } } });
      expect(container.querySelector(".mds-line")!.getAttribute("data-tone") === "good", said).toBe(said === "agreed");
      unmount();
    }
  });

  it("closed, the captions get the room and the level can still be changed", () => {
    const frame = (stripOpen: boolean | undefined, sideView: boolean) => {
      const { container, unmount } = render(<FrameView lang="en" moment="live" time={{ ms: 0, running: false }} assistant="Madad" file={null} them="James" privacy="private" layout="split" onLayout={() => {}} onAction={() => {}} captionsOn ownButtons={false}
        sideView={sideView} panel={() => null} strip={() => <p>card</p>} stripOpen={stripOpen} stripHead={<b>level</b>}>{null}</FrameView>);
      const is = [container.querySelector(".mdf-strip-cards") !== null, container.querySelector(".mdf-strip") !== null];
      unmount();
      return is;
    };
    expect([frame(undefined, false), frame(false, false), frame(true, true), frame(false, true)]).toEqual([[true, true], [false, true], [true, true], [false, false]]);
  });
});

describe("the buttons", () => {
  it("say what they are for", () => {
    const actions = all();
    const card = cardOf(1);
    draw({ call: { state, card, say }, actions });
    for (const name of ["Not important", /^Hear it: /, /^Open: Quotation/, "Say it another way", "Copy"]) fireEvent.click(button(name));
    expect(actions.onNotImportant).toHaveBeenCalledExactlyOnceWith(card);
    expect(actions.onHear).toHaveBeenCalledExactlyOnceWith(card.proof![0]);
    expect(actions.onOpen).toHaveBeenCalledExactlyOnceWith(card.proof![1]);
    expect(actions.onAnother).toHaveBeenCalledExactlyOnceWith(say);
    expect(actions.onCopy).toHaveBeenCalledExactlyOnceWith(say.text);
    expect(button("Copied")).toBeTruthy();
    act(() => { vi.advanceTimersByTime(1500); });
    expect(button("Copy")).toBeTruthy();
  });

  it("give the right reading of an open question, and its sound again", () => {
    const actions = all();
    const card = cardOf(7);
    draw({ call: { state, card }, fact: open, actions });
    expect(answersOf(open, "en")).toEqual([{ reading: 0, text: "15%" }, { reading: 2, text: "50%" }]);
    fireEvent.click(button("Hear it again"));
    fireEvent.click(button("50%"));
    fireEvent.click(button("15%"));
    expect(actions.onHearAgain).toHaveBeenCalledExactlyOnceWith(card.why);
    expect(actions.onPick).toHaveBeenCalledExactlyOnceWith(card.why, 2);
  });

  it("read a reading of another kind as what it is, and one without a value as it was said", () => {
    const mixed = { ...open, kind: "amount", readings: [{ kind: "percent", value: 50, text: "fifty", ears: 1 }, { value: 15, unit: "SAR", text: "fifteen", ears: 1 }, { text: "fifty something", ears: 1 }] } as unknown as Fact;
    expect(answersOf(mixed, "en").map((answer) => answer.text)).toEqual(["50%", "15 SAR", "fifty something"]);
    expect(answersOf(undefined, "en")).toEqual([]);
  });

  it("ask once, and can ask again when nothing answers", () => {
    const actions = all();
    const { rerender } = draw({ call: { state, say }, actions });
    const again = () => button("Say it another way");
    fireEvent.click(again());
    fireEvent.click(again());
    expect([actions.onAnother!.mock.calls.length, again().getAttribute("aria-busy")]).toEqual([1, "true"]);
    act(() => { vi.advanceTimersByTime(PRESS_AGAIN_MS); });
    fireEvent.click(again());
    expect(actions.onAnother).toHaveBeenCalledTimes(2);
    rerender(strip({ call: { state, say: { ...say, id: "say-2" } }, actions }));
    expect(again().getAttribute("aria-busy")).toBeNull();
  });

  it("stay in their place, grey and with the reason, while their work cannot be done", () => {
    draw({ call: { state, card: cardOf(1), say } });
    const reason = word("after.notYet", "en");
    for (const name of ["Not important", /^Hear it: /, /^Open: /, "Say it another way", "Copy"]) {
      expect(button(name).getAttribute("aria-disabled"), String(name)).toBe("true");
      expect(document.getElementById(button(name).getAttribute("aria-describedby")!)!.textContent).toBe(reason);
      fireEvent.click(button(name));
    }
    expect(screen.queryByRole("button", { name: "Copied" })).toBeNull();
  });

  it("are not there where they would do nothing: a rule, a calendar, a web page, a call without its sound", () => {
    const spoken = { kind: "call", recording_id: "r", at: "2026-12-01T15:12:00+03:00", playable: false, quote: "Fine.", quote_lang: "en", start_ms: 0, end_ms: 1, said_by: "them" };
    const web = { kind: "web", url: "https://example.com/tax", title: "Tax", quote: "15%", checked_at: "2026-12-25T11:00:00+03:00" };
    draw({ call: { state, card: { ...cardOf(4), proof: [...cardOf(4).proof!, spoken, web] } as CheckCard, say: { ...say, sources: [web] } as Say }, actions: all() });
    expect(screen.queryByRole("button", { name: /^(Hear it|Open)/ })).toBeNull();
    expect(document.querySelector("a, [href]")).toBeNull();
    cleanup();
    draw({ call: { state, say: { id: "n", purpose: "reply", why: { line_id: "l" }, note: { lang: "en", text: "James agrees." } } }, actions: all() });
    expect(screen.queryByRole("button", { name: /Copy|another way/ })).toBeNull();
  });
});

it("lets the user choose a working day where that is connected, never one that is off, and only shows the days elsewhere", () => {
  const card = cardOf(4) as Extract<CheckCard, { check: 4 }>;
  const days = card.vars.days!;
  const actions = all();
  const { container, unmount } = draw({ call: { state, card }, actions });
  const choices = [...container.querySelectorAll<HTMLButtonElement>("button.mdc-day")];
  expect(choices.length).toBe(days.filter((day) => !day.off).length);
  fireEvent.click(choices[0]);
  expect(actions.onDay.mock.calls).toEqual([[card, days.find((day) => !day.off)!.date]]);
  unmount();
  expect(draw({ call: { state, card } }).container.querySelectorAll("button.mdc-day").length).toBe(0);
});

it("keeps the keyboard at its place when the card under it goes, and leaves it alone elsewhere", () => {
  const { container, rerender } = draw({ call: { state, card: cardOf(1), say } });
  button("Not important").focus();
  rerender(strip({ call: { state, card: cardOf(4), say } }));
  expect(document.activeElement).toBe(container.querySelector(".mds-place--check"));
  button("Copy").focus();
  rerender(strip({ call: { state, say } }));
  expect(document.activeElement).toBe(button("Copy"));
});

describe("a question of the user", () => {
  it("says why nobody can be asked now, and what is used up is never only for now", () => {
    const why: [Partial<CallState> | null, WordKey][] = [
      [null, "L.needCall"],
      [{ state: "after", checks: "paused", checks_why: "used_up" }, "L.needCall"],
      [{ state: "paused", checks: "paused", checks_why: "used_up" }, "window.pausedStrip"],
      [{ checks: "paused", checks_why: "used_up" }, "strip.checksUsedUp"],
      [{ checks: "paused", checks_why: "used_up", sentences: "off", sentences_why: "used_up" }, "strip.checksUsedUp"],
      [{ checks: "paused", checks_why: "language" }, "strip.language"],
      [{ checks: "paused", checks_why: "language_unknown" }, "strip.languageUnknown"],
      [{ sentences: "off", sentences_why: "used_up" }, "strip.usedUp"],
      [{ checks: "paused" }, "strip.noChecks"],
      [{ sentences: "off" }, "strip.noAnswers"],
      [{}, "strip.firstWords"],
    ];
    expect(why.map(([change]) => whyNoAsk(change ? { ...state, ...change } : undefined))).toEqual(why.map(([, key]) => key));
    draw({ call: { state: { ...state, checks: "paused", checks_why: "used_up" } } });
    expect(text()).not.toContain(word("strip.noChecks", "en"));
  });

  const field = () => screen.getByRole<HTMLInputElement>("textbox", { name: "Write in Arabic, get polite English" });

  it("goes out whole, or empty for any good answer", () => {
    const actions = all();
    draw({ actions, helps: true });
    expect(field().maxLength).toBe(ASK_LETTERS);
    fireEvent.change(field(), { target: { value: " ماذا عن الضريبة؟ " } });
    fireEvent.submit(field().form!);
    fireEvent.submit(field().form!);
    expect(actions.onAsk!.mock.calls).toEqual([["ماذا عن الضريبة؟"], [""]]);
    expect(field().value).toBe("");
  });

  it("says before anybody writes why it cannot go out now, and what is written waits under that reason", () => {
    const { rerender } = draw({ call: { state: { ...state, sentences: "off" } }, actions: { ...all(), onAsk: null } });
    const reason = document.querySelector(".mds-why")!;
    const NO_ANSWERS = "Suggested answers are off right now.";
    expect([field().placeholder, reason.getAttribute("role"), reason.textContent]).toEqual([NO_ANSWERS, "status", ""]);
    fireEvent.change(field(), { target: { value: "Tomorrow is fine" } });
    fireEvent.submit(field().form!);
    expect([field().value, reason.textContent]).toEqual(["Tomorrow is fine", NO_ANSWERS]);
    rerender(strip({ actions: all() }));
    expect([field().value, field().placeholder, reason.textContent, reason.isConnected]).toEqual(["Tomorrow is fine", "Write in Arabic, get polite English", "", true]);
  });

  it("is not lost when a sentence takes its place, nor when it cannot be sent", () => {
    const { rerender } = draw();
    fireEvent.change(field(), { target: { value: "VAT" } });
    fireEvent.submit(field().form!);
    rerender(strip({ call: { state, say } }));
    expect(screen.queryByRole("textbox")).toBeNull();
    rerender(strip());
    expect(field().value).toBe("VAT");
  });
});

describe("the button for help with an answer", () => {
  const help = (lang: WindowLang) => screen.queryByRole("button", { name: word("L.helpMe", lang) });
  const PLACES = ["cards", "row", "stack"] as const;

  it("is not there, nor its hint, and Enter without words sends nothing: words of our user still go out", () => {
    for (const lang of LANGS) for (const as of PLACES) {
      const actions = all();
      draw({ lang, as, actions });
      if (as === "row") fireEvent.click(button(word("L.whatT", lang)));
      expect([help(lang), text().includes(word("strip.sayIdle", lang))], `${lang} ${as}`).toEqual([null, false]);
      expect(button(word("phone.missed", lang)).getAttribute("aria-disabled")).not.toBe("true");
      const field = screen.getByRole<HTMLInputElement>("textbox");
      for (const said of ["", "   ", " VAT? "]) {
        fireEvent.change(field, { target: { value: said } });
        fireEvent.submit(field.form!);
      }
      expect(actions.onAsk!.mock.calls, `${lang} ${as}`).toEqual([["VAT?"]]);
      cleanup();
    }
  });

  it("takes nothing of a card with it, nor of the sentence to say at it", () => {
    for (const lang of LANGS) for (const as of PLACES) for (const card of cards) {
      const pictures = [false, true].map((helps) => {
        draw({ lang, as, helps, actions: all(), fact: open, call: { state, card, say } });
        // The numbers that a page gives its parts count on over the whole test.
        const picture = document.body.innerHTML.replace(/_r_\w+_|:r\w+:/g, "");
        cleanup();
        return picture;
      });
      expect(pictures[0], `${card.title_key} ${lang} ${as}`).toContain("mdc");
      expect(pictures[0], `${card.title_key} ${lang} ${as}`).toBe(pictures[1]);
    }
  });

  it("comes back with its switch", () => {
    for (const lang of LANGS) {
      draw({ lang, actions: all(), helps: true });
      expect([!!help(lang), text().includes(word("strip.sayIdle", lang))], lang).toEqual([true, true]);
      cleanup();
    }
  });
});

it("says what a sentence means only in other words than the sentence itself", () => {
  const means = () => document.querySelector(".mdc-meaning")?.textContent;
  const { rerender } = draw({ call: { state, say } });
  expect(means()).toBe("هل نبقيها خمسين بالمئة؟");
  rerender(strip({ call: { state, say: { ...say, meaning: { lang: "en", text: "Shall we keep fifty percent?" } } } }));
  expect(means()).toBeUndefined();
});

describe("a card that is waved away", () => {
  it("is wrong or not important, one press for both, and only a warning can be", () => {
    const actions = all();
    const { rerender } = render(<CallStrip {...base} call={{ state, card: cardOf(1), say }} actions={actions} />);
    fireEvent.click(button("Wrong"));
    fireEvent.click(button("Not important"));
    fireEvent.click(button("Wrong"));
    expect([actions.onWrong.mock.calls, actions.onNotImportant.mock.calls.length]).toEqual([[[cardOf(1)]], 0]);
    expect([button("Wrong"), button("Not important")].map((b) => b.getAttribute("aria-busy"))).toEqual(["true", "true"]);
    // Nobody took it: after a moment it can be pressed again.
    act(() => { vi.advanceTimersByTime(PRESS_AGAIN_MS); });
    fireEvent.click(button("Not important"));
    expect(actions.onNotImportant).toHaveBeenCalledTimes(1);
    rerender(<CallStrip {...base} call={{ state, card: cardOf(9), say }} actions={actions} />);
    expect(screen.queryByRole("button", { name: "Wrong" })).toBeNull();
  });
});

describe("in a low window", () => {
  const dialog = () => screen.queryByRole("dialog");

  it("is one line that opens the whole card, and closes with Esc", () => {
    const actions = all();
    draw({ as: "row", call: { state, card: cardOf(1), say }, actions });
    expect(screen.queryByRole("button", { name: "Not important" })).toBeNull();
    fireEvent.click(button(/price changed/));
    fireEvent.click(within(dialog()!).getByRole("button", { name: "Not important" }));
    expect(actions.onNotImportant).toHaveBeenCalledTimes(1);
    fireEvent.keyDown(document, { key: "Escape" });
    expect(dialog()).toBeNull();
  });

  it("stays open for another sentence, closes when it is gone, and never opens by itself", () => {
    const { rerender } = draw({ as: "row", call: { state, say } });
    const now = (call: CallView) => { rerender(strip({ as: "row", call })); act(() => { vi.advanceTimersByTime(300); }); };
    fireEvent.click(button(/keep fifty percent/));
    now({ state });
    now({ state, say: { ...say, id: "say-2" } });
    expect(dialog()).not.toBeNull();
    now({ state });
    now({ state });
    expect(dialog()).toBeNull();
    now({ state, say: { ...say, id: "say-3" } });
    expect(dialog()).toBeNull();
    // Closed by hand, the next empty place is a new one: it stays open for a question.
    fireEvent.click(button(/keep fifty percent/));
    fireEvent.keyDown(document, { key: "Escape" });
    now({ state });
    fireEvent.click(button("What to say"));
    now({ state });
    now({ state });
    expect(within(dialog()!).getByRole("textbox")).toBeTruthy();
  });
});

// A window of 418 x 672 beside the meeting on a laptop: under a whole card only the title "Say this" was in sight.
describe("in the side view on a laptop", () => {
  const dialog = () => screen.queryByRole("dialog");
  const low = (call: CallView, more: Partial<CallStripProps> = {}) => strip({ as: "stack", low: true, call, ...more });
  const place = (what: "check" | "say") => document.querySelector<HTMLElement>(`.mds-place--${what}`)!;

  it("tells a card in two lines while something is to be said, and opens the whole of it", () => {
    const actions = all();
    const { rerender } = render(low({ state, card: cardOf(1), say }, { actions }));
    const line = within(place("check")).getByRole("button", { name: /price changed/ });
    expect([line.getAttribute("aria-expanded"), line.querySelector(".mdc")!.hasAttribute("data-row")]).toEqual(["false", true]);
    expect(place("say").querySelector(".mdc-say")!.textContent).toBe(say.text);
    expect(place("say").querySelector("[data-row]")).toBeNull();
    fireEvent.click(line);
    const away = within(dialog()!).getByRole("button", { name: "Not important" });
    fireEvent.click(away);
    expect(actions.onNotImportant).toHaveBeenCalledTimes(1);
    // The card goes with the keyboard on it: the keyboard stays at its place.
    away.focus();
    rerender(low({ state, say }, { actions }));
    expect(dialog()).toBeNull();
    expect(document.activeElement).toBe(place("check"));
  });

  it("leaves a card whole when nothing is to be said, and a question with its answers always", () => {
    const { rerender } = render(low({ state, card: cardOf(1) }));
    expect(button("Not important")).toBeTruthy();
    rerender(low({ state, card: cardOf(7), say }, { fact: open }));
    expect(document.querySelector(".mds-row")).toBeNull();
    expect(place("check").querySelector(".mds-answers")).not.toBeNull();
  });
});

// 418 x 860: the card with the day off is longer than others, and the second line of "Say this" was cut through its letters.
describe("in a high side view", () => {
  const place = (what: "check" | "say") => document.querySelector<HTMLElement>(`.mds-place--${what}`)!;
  const card = cardOf(1);
  const isWhole = () => place("check").querySelector(":scope > .mds-in") !== null;
  let size: { has: number; width: number; whole: number; short: number };
  let resized: () => void;
  const strips = (el: Element) => el.querySelector(":scope > .mds-place--check") !== null;
  beforeEach(() => {
    size = { has: 309, width: 418, whole: 406, short: 230 };
    vi.spyOn(Element.prototype, "scrollHeight", "get").mockImplementation(function (this: Element) { return !strips(this) ? 0 : this.querySelector(".mds-place--check > .mds-in") ? size.whole : size.short; });
    vi.spyOn(Element.prototype, "clientHeight", "get").mockImplementation(function (this: Element) { return strips(this) ? size.has : 0; });
    vi.spyOn(HTMLElement.prototype, "offsetWidth", "get").mockImplementation(function (this: HTMLElement) { return strips(this) ? size.width : 0; });
    const watching = new Set<() => void>();
    vi.stubGlobal("ResizeObserver", class { constructor(private look: () => void) {} observe() { watching.add(this.look); } disconnect() { watching.delete(this.look); } });
    resized = () => act(() => { [...watching].forEach((look) => look()); });
  });
  afterEach(() => { vi.restoreAllMocks(); vi.unstubAllGlobals(); });

  it("tells the card in two lines as soon as the sentence under it has no whole place, and opens the whole of it with its source", () => {
    const { rerender } = render(strip({ as: "stack", call: { state, card } }));
    expect(isWhole()).toBe(true);
    // The sentence comes under it, and both together are higher than their place.
    rerender(strip({ as: "stack", call: { state, card, say } }));
    expect(isWhole()).toBe(false);
    expect(place("say").querySelector(".mdc-say")!.textContent).toBe(say.text);
    fireEvent.click(within(place("check")).getByRole("button", { name: /price changed/ }));
    expect(screen.getByRole("dialog").querySelectorAll(".mdc-proof")).toHaveLength(card.proof!.length);
    // Another sentence closes nothing that was opened.
    rerender(strip({ as: "stack", call: { state, card, say: { ...say, id: "say-2" } } }));
    expect([isWhole(), screen.queryByRole("dialog") !== null]).toEqual([false, true]);
    // Without a sentence the card has the place for itself.
    rerender(strip({ as: "stack", call: { state, card } }));
    expect(isWhole()).toBe(true);
  });

  it("lets both stand whole where they fit, and looks again when their letters are there or the window gets another size", () => {
    size.whole = 300;
    render(strip({ as: "stack", call: { state, card, say } }));
    expect(isWhole()).toBe(true);
    size.whole = 330;
    resized();
    expect(isWhole()).toBe(false);
    resized();
    expect(isWhole()).toBe(false);
    size.has = 331;
    resized();
    expect(isWhole()).toBe(true);
    // Narrower: the same words need more lines.
    size.width = 360; size.whole = 380;
    resized();
    expect(isWhole()).toBe(false);
    size.width = 470; size.whole = 320;
    resized();
    expect(isWhole()).toBe(true);
  });

  it("keeps a question whole with its answers", () => {
    render(strip({ as: "stack", call: { state, card: cardOf(7), say }, fact: open }));
    expect(isWhole()).toBe(true);
    expect(place("check").querySelector(".mds-answers")).not.toBeNull();
  });
});

describe.each([
  ["is not open yet", "language", "strip.language", {
    en: "Translation and checks aren't ready for this language yet. Everything else goes on.",
    ar: "الترجمة والتنبيهات غير جاهزة لهذه اللغة بعد. كل شيء آخر مستمر.",
    ur: "ترجمہ اور تنبیہات ابھی اس زبان کے لیے تیار نہیں ہیں۔ باقی سب کچھ جاری ہے۔",
  }],
  ["is not known yet", "language_unknown", "strip.languageUnknown", {
    en: "No translation and no checks in this call yet. Everything else goes on.",
    ar: "لا ترجمة ولا تنبيهات في هذه المكالمة بعد. كل شيء آخر مستمر.",
    ur: "اس کال میں ابھی ترجمہ اور تنبیہات نہیں ہیں۔ باقی سب کچھ جاری ہے۔",
  }],
] as const)("when the language of the call %s", (_, checks_why, key, WORDS) => {
  const closed: CallState = { ...state, checks: "paused", checks_why };
  const other = key === "strip.language" ? "strip.languageUnknown" : "strip.language";
  const place = () => document.querySelector(".mds-place--check, .mds-over")!;

  it("says it calmly in the person's language, and never that a translation goes on", () => {
    for (const lang of LANGS) {
      for (const as of ["cards", "row", "stack"] as const) {
        draw({ lang, as, actions: all(), call: { state: closed } });
        if (as === "row") fireEvent.click(button(word("line.notChecked", lang)));
        expect(place().textContent, `${lang} ${as}`).toContain(WORDS[lang]);
        for (const not of ["strip.noChecks", "strip.captionsGoOn", "L.okQuiet", other] as const) expect(document.body.textContent, `${lang} ${as} ${not}`).not.toContain(word(not, lang));
        expect(place().querySelectorAll("section input, section button, [role=alert], a, [data-tone]").length, `${lang} ${as}`).toBe(0);
        cleanup();
      }
    }
  });

  it("is told to a screen reader once, and ends with an open language or with the call", () => {
    const { rerender } = draw({ call: { state } });
    const told = () => screen.getAllByRole("status").map((el) => el.textContent).filter((text) => text?.includes(word(key, "en")));
    expect(told()).toEqual([]);
    for (const change of [{}, { wall: "2026-12-25T11:12:00+03:00" }, { state: "paused" }] as Partial<CallState>[]) {
      rerender(strip({ call: { state: { ...closed, ...change } } }));
      expect(told()).toEqual([word(key, "en")]);
    }
    for (const over of [state, { ...closed, state: "after" }] as CallState[]) {
      rerender(strip({ call: { state: over } }));
      expect(text()).not.toContain(word(key, "en"));
    }
  });
});

describe("when the checks of the call are used up", () => {
  const used: CallState = { ...state, checks: "paused", checks_why: "used_up" };
  const WORDS = { en: "Checks are used up for this call. The captions go on.", ar: "نفدت التنبيهات لهذه المكالمة. الترجمة مستمرة.", ur: "اس کال کی تنبیہات ختم ہو گئی ہیں۔ ترجمہ جاری ہے۔" };
  const place = () => document.querySelector(".mds-place--check, .mds-over")!;

  it("says it calmly in the person's language, and never that they are off only for now", () => {
    for (const lang of LANGS) {
      for (const as of ["cards", "row", "stack"] as const) {
        draw({ lang, as, actions: all(), call: { state: used } });
        if (as === "row") fireEvent.click(button(word("line.notChecked", lang)));
        expect(place().textContent, `${lang} ${as}`).toContain(WORDS[lang]);
        expect(document.body.textContent, `${lang} ${as}`).not.toContain(word("strip.noChecks", lang));
        expect(document.body.textContent, `${lang} ${as}`).not.toContain(word("L.okQuiet", lang));
        // Nothing to press, no alarm, and nothing to buy.
        expect(place().querySelectorAll("section input, section button, [role=alert], a, [data-tone]").length, `${lang} ${as}`).toBe(0);
        cleanup();
      }
    }
  });

  it("is told to a screen reader once, also while a card still stands there", () => {
    const { rerender } = draw({ call: { state, card: cardOf(1) } });
    const told = () => screen.getAllByRole("status").map((el) => el.textContent).filter((text) => text?.includes("used up"));
    expect(told()).toEqual([]);
    rerender(strip({ call: { state: used, card: cardOf(1) } }));
    const said = word("strip.checksUsedUp", "en");
    expect(told()).toEqual([said]);
    const [node] = screen.getAllByRole("status").filter((el) => el.textContent === said);
    for (const change of [{ wall: "2026-12-25T11:12:00+03:00" }, { captions: "reconnecting" }, { state: "paused" }] as Partial<CallState>[]) {
      rerender(strip({ call: { state: { ...used, ...change } } }));
      expect(told()).toEqual([said]);
    }
    expect(node.isConnected).toBe(true);
    // A ticket that brings more ends it.
    rerender(strip({ call: { state } }));
    expect(told()).toEqual([]);
    expect(text()).toContain(word("L.okQuiet", "en"));
  });

  it("says only what is true: that captions go on while they do, another pause as before, and nothing once the call is over", () => {
    const says = (change: Partial<CallState>) => { draw({ call: { state: { ...used, ...change } } }); const is = [text().includes("used up"), text().includes("The captions go on"), text().includes("off right now")]; cleanup(); return is; };
    expect([says({}), says({ captions: "reconnecting" }), says({ captions: "off" }), says({ state: "paused" })]).toEqual([[true, true, false], [true, false, false], [true, false, false], [true, false, false]]);
    expect([says({ checks_why: undefined }), says({ checks: "off", checks_why: undefined })]).toEqual([[false, true, true], [false, true, true]]);
    expect([says({ state: "after" }), says({ state: "ended" })]).toEqual([[false, false, false], [false, false, false]]);
    // With "Captions only" nobody waits for a check.
    expect(says({ level: "captions" })).toEqual([false, false, false]);
  });

  it("stands beside answers that are used up, each in its own place", () => {
    draw({ actions: all(), call: { state: { ...used, sentences: "off", sentences_why: "used_up" } } });
    const [check, answers] = [".mds-place--check", ".mds-place--say"].map((one) => document.querySelector(one)!.textContent);
    expect(check).toContain("Checks are used up for this call. The captions go on.");
    // "Captions and checks go on" would be wrong here.
    expect(answers).toBe(word("L.whatT", "en") + "Suggested answers are used up for this call.");
  });
});

describe("when the suggested answers of the call are used up", () => {
  const used: CallState = { ...state, sentences: "off", sentences_why: "used_up" };
  const WORDS = { en: "Suggested answers are used up for this call. Captions and checks go on.", ar: "نفدت الردود المقترحة لهذه المكالمة. الترجمة والتنبيهات مستمرة.", ur: "اس کال کے تجویز کردہ جواب ختم ہو گئے ہیں۔ ترجمہ اور تنبیہات جاری ہیں۔" };
  const place = () => document.querySelector(".mds-place--say, .mds-over")!;

  it("says it calmly in the person's language, in place of the field and the button", () => {
    for (const lang of LANGS) {
      for (const as of ["cards", "row", "stack"] as const) {
        const { rerender } = draw({ lang, as, actions: all() });
        if (as === "row") fireEvent.click(button(word("L.whatT", lang)));
        expect(within(place() as HTMLElement).getByRole("textbox"), `${lang} ${as}`).toBeTruthy();
        rerender(strip({ lang, as, actions: all(), call: { state: used } }));
        expect(place().querySelector("section")!.textContent, `${lang} ${as}`).toBe(word("L.whatT", lang) + WORDS[lang]);
        // Nothing to press or to write that would wait, no alarm, and nothing to buy.
        expect(place().querySelectorAll("input, button, [role=alert], a, [data-tone]").length, `${lang} ${as}`).toBe(0);
        cleanup();
      }
    }
  });

  it("is told to a screen reader once, also while the last sentence still stands there", () => {
    const { rerender } = draw({ call: { state, say } });
    const told = () => screen.getAllByRole("status").map((el) => el.textContent).filter((text) => text?.includes("used up"));
    expect(told()).toEqual([]);
    rerender(strip({ call: { state: used, say } }));
    const said = word("strip.usedUp", "en");
    expect(told()).toEqual([said]);
    expect(text()).toContain("Shall we keep fifty percent?");
    const [node] = screen.getAllByRole("status").filter((el) => el.textContent === said);
    // Nothing that changes later says it again: another message, checks that stop for a moment, a pause.
    for (const change of [{ wall: "2026-12-25T11:12:00+03:00" }, { checks: "paused" }, { state: "paused" }] as Partial<CallState>[]) {
      rerender(strip({ call: { state: { ...used, ...change } } }));
      expect(told()).toEqual([said]);
    }
    expect(node.isConnected).toBe(true);
  });

  it("gives the reason on the button for another sentence", () => {
    draw({ call: { state: used, say }, actions: { ...all(), onAnother: null } });
    const again = button("Say it another way");
    expect([again.getAttribute("aria-disabled"), document.getElementById(again.getAttribute("aria-describedby")!)!.textContent]).toEqual(["true", "Suggested answers are used up for this call."]);
  });

  it("says that captions and checks go on only while they do, and nothing of it once the call is over", () => {
    const says = (change: Partial<CallState>) => { draw({ call: { state: { ...used, ...change }, say: change.state ? say : undefined } }); const is = [text().includes("used up"), text().includes("Captions and checks go on")]; cleanup(); return is; };
    expect([says({}), says({ checks: "paused" }), says({ captions: "off" }), says({ captions: "reconnecting" }), says({ state: "paused" })]).toEqual([[true, true], [true, false], [true, false], [true, false], [true, false]]);
    expect([says({ state: "after" }), says({ state: "ended" })]).toEqual([[false, false], [false, false]]);
    // Off for another reason: these words would be wrong.
    expect(says({ sentences_why: undefined })).toEqual([false, false]);
    expect(says({ sentences: "on" })).toEqual([false, false]);
  });

  it("keeps the keyboard at its place when the field goes", () => {
    const { rerender } = draw({ actions: all() });
    screen.getByRole("textbox").focus();
    rerender(strip({ actions: all(), call: { state: used } }));
    expect(document.activeElement).toBe(place());
  });
});

it("tells a screen reader the card and the sentence, each once, without the buttons", () => {
  const { rerender } = draw({ call: { state, card: cardOf(1) } });
  const told = () => screen.getAllByRole("status").map((el) => el.textContent).filter(Boolean);
  expect(told()).toEqual([expect.stringMatching(/^Careful: the price changed/)]);
  rerender(strip({ call: { state, card: cardOf(1), say } }));
  expect(told()).toHaveLength(2);
  expect(told()).toContain(say.text);
  expect(told().join(" ")).not.toMatch(/Not important|Copy/);
});

it("knows the readings of the story's open question", () => {
  const line = sample("fact.ask").line as FinishedLine;
  const fact = line.facts.find((f) => f.id === sample("fact.ask").fact_id)!;
  expect(answersOf(fact, "en").length).toBeGreaterThan(1);
});
