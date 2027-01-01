import { act, cleanup, fireEvent, render, renderHook, screen, within } from "@testing-library/react";
import { readdirSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { useState } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { onDay } from "../../test/day";
import { FrameView, type FrameViewProps } from "../frame";
import { PRIVACY, type PrivacyKind } from "../frame/privacy";
import type { AgreedItem, CallEvent, Proof, Say } from "../store/events";
import { LineStoreProvider } from "../store/hooks";
import { createLineStore } from "../store/lineStore";
import { fastCall } from "../store/testCall";
import { word, type WindowLang } from "../words";
import { AskPanel, FilePanel, proofId, ProofPanel, proofTitle, useAround, useOpenProof, useQuestions, type ProofPanelProps, type ProofSound, type Question } from ".";
import { ANSWER_MS } from "./questions";

const here = dirname(fileURLToPath(import.meta.url));
const SAMPLES = join(here, "../../../../docs/madad-samples");
const LANGS: WindowLang[] = ["en", "ar", "ur"];
const KINDS = Object.keys(PRIVACY) as PrivacyKind[];
const ALL_KINDS = ["calendar", "call", "document", "rule", "this_call", "user", "voice_note", "web"];

/** Every proof that stands anywhere in the contract's samples. */
function proofsIn(value: unknown): Proof[] {
  if (Array.isArray(value)) return value.flatMap(proofsIn);
  if (!value || typeof value !== "object") return [];
  const own = value as { kind?: string };
  return ALL_KINDS.includes(own.kind ?? "") && !("value" in own) ? [value as Proof] : Object.values(value).flatMap(proofsIn);
}
const files = readdirSync(SAMPLES, { recursive: true, encoding: "utf8" }).filter((file) => file.endsWith(".json") && !file.startsWith("bad"));
const samples = files.flatMap((file) => proofsIn(JSON.parse(readFileSync(join(SAMPLES, file), "utf8"))));
const of = <K extends Proof["kind"]>(kind: K) => samples.find((proof) => proof.kind === kind) as Extract<Proof, { kind: K }>;
const call: Extract<Proof, { kind: "call" }> = { kind: "call", recording_id: "r_1dec", start_ms: 872_000, end_ms: 878_000, said_by: "them", quote: "Five thousand for the website is fine.", quote_lang: "en", at: "2026-12-01T15:12:00+03:00", playable: true };
const web: Proof = { kind: "web", url: "https://zatca.gov.sa/en/vat", title: "VAT guide", quote: "The standard rate is 15%.", checked_at: "2026-12-25T11:09:41+03:00" };
const rule: Proof = { kind: "rule", rule_id: "r", text: "Never under 4,500 riyals" };

const still = (more: Partial<ProofSound> = {}): ProofSound => ({ onPlay: vi.fn(), onStop: vi.fn(), playing: null, cannot: null, ...more });
const base: Omit<ProofPanelProps, "proof"> = { lang: "en", name: "James", privacy: "private", onClose: () => {}, sound: still(), now: Date.parse("2026-12-25T09:00:00Z") };
const open = (proof: Proof, props: Partial<ProofPanelProps> = {}) => render(<ProofPanel {...base} proof={proof} {...props} />);
const button = (name: string | RegExp) => screen.getByRole<HTMLButtonElement>("button", { name });
const text = () => document.body.textContent ?? "";

afterEach(() => vi.useRealTimers());

describe("an opened proof", () => {
  it("opens for every kind of the contract, in every language, with no word missing", () => {
    expect([...new Set(samples.map((proof) => proof.kind))].sort()).toEqual(ALL_KINDS);
    for (const proof of samples) {
      for (const lang of LANGS) {
        open(proof, { lang });
        expect(text().length, `${proof.kind} ${lang}`).toBeGreaterThan(3);
        expect(text(), `${proof.kind} ${lang}`).not.toMatch(/\{\w+\}|undefined|NaN|null/);
        cleanup();
      }
    }
  });

  it("says where the other side said it, with the lines around it, and marks the quote", () => {
    open(call, { around: { before: { said_by: "me", start_ms: 860_000, text: "Is that okay?", lang: "en" }, after: { said_by: "them", start_ms: 881_000, text: "The app we can price later.", lang: "en", unsure: true } } });
    expect(screen.getByRole("heading").textContent).toBe("Where James said it");
    expect(text()).toContain("Call · Tue 1 Dec 2026, 3:12 PM · minute 14:32");
    expect([...document.querySelectorAll(".mdx-line")].map((el) => el.textContent)).toEqual(["You14:20Is that okay?", "James14:32Five thousand for the website is fine.", "James14:41Not sure I heard thisThe app we can price later."]);
    expect(document.querySelector("[aria-current]")!.textContent).toContain(call.quote);
    expect(text()).toContain("0:06");
    expect(text()).toContain("James cannot hear it.");
    cleanup();
    open({ ...call, said_by: "me" });
    expect(screen.getByRole("heading").textContent).toBe("Where you said it");
    cleanup();
    open(call, { name: undefined });
    expect(screen.getByRole("heading").textContent).toBe("Where it was said");
    expect(text()).toContain("The other side cannot hear it.");
  });

  it("only asks for its sound, stops it with a second press, and with the panel", () => {
    const sound = still();
    const { rerender, unmount } = open(call, { sound });
    fireEvent.click(button(/^Hear it: /));
    expect(sound.onPlay).toHaveBeenCalledTimes(1);
    const playing = { ...sound, playing: 3000 };
    rerender(<ProofPanel {...base} proof={call} sound={playing} />);
    fireEvent.click(button("Stop the sound"));
    expect(sound.onStop).toHaveBeenCalledTimes(1);
    unmount();
    expect(sound.onStop).toHaveBeenCalledTimes(2);
  });

  it("draws how loud it is and marks what was played, and one flat line while nobody knows how loud it is", () => {
    const drawn = () => [...document.querySelectorAll(".mdx-wave > line")].map((line) => line.hasAttribute("data-played"));
    const { rerender } = open(call, { sound: still({ levels: [0.3, 1, 0.5, 0], playing: 3000 }) });
    expect(drawn()).toEqual([true, true, false, false]);
    rerender(<ProofPanel {...base} proof={call} sound={still()} />);
    expect(drawn()).toEqual([false]);
    rerender(<ProofPanel {...base} proof={call} sound={still({ playing: 3000 })} />);
    expect(drawn()).toEqual([false, true]);
  });

  it("is read when it cannot be played, says why, and then promises nothing about headphones", () => {
    const why = { headphones: "Put on headphones", computer: "This computer cannot play it", no_sound: "There is no sound for this" } as const;
    for (const [cannot, says] of Object.entries(why)) {
      const sound = still({ cannot: cannot as keyof typeof why });
      open(call, { sound });
      expect(text()).toContain(says);
      // Without a sound there is nothing to press at all.
      const play = screen.queryByRole("button", { name: /^Hear it: / });
      expect(play === null).toBe(cannot === "no_sound");
      if (play) {
        fireEvent.click(play);
        expect(document.getElementById(play.getAttribute("aria-describedby")!)!.textContent).toContain(says);
      }
      expect(sound.onPlay).not.toHaveBeenCalled();
      expect(text()).toContain(call.quote);
      expect(text()).not.toContain("Plays only in your headphones");
      cleanup();
    }
    // Only its words were kept: nothing there looks as if it could play.
    open({ ...call, playable: false });
    expect(text()).toContain("There is no sound for this");
    expect(document.querySelector(".mdx-play, .mdx-wave")).toBeNull();
    cleanup();
    open(call, { sound: null });
    expect(button(/^Hear it: /).getAttribute("aria-disabled")).toBe("true");
  });

  it.each(LANGS)("asks once whether an unknown device is a headset, with two answers of the same weight: %s", (lang) => {
    const onAnswer = vi.fn();
    open(call, { lang, sound: still({ cannot: "headphones", ask: { device: "External Headphones", onAnswer } }) });
    const question = screen.getByRole("group", { name: word("side.isHeadset", lang) });
    expect(question.textContent).toContain("External Headphones");
    // A wrong answer would let the other side hear it, so it says why it asks.
    expect(document.getElementById(question.getAttribute("aria-describedby")!)!.textContent).toBe(word("side.headsetWhy", lang));
    // The question stands in place of the reason.
    expect(screen.queryByText(word("side.noHeadphones", lang))).toBeNull();
    const [headset, speakers, ...more] = within(question).getAllByRole("button");
    expect([headset.textContent, speakers.textContent, more.length]).toEqual([word("side.headset", lang), word("side.speakers", lang), 0]);
    expect(headset.className).toBe(speakers.className);
    fireEvent.click(speakers);
    fireEvent.click(headset);
    expect(onAnswer.mock.calls).toEqual([[false], [true]]);
    expect(screen.getByRole("button", { name: new RegExp(word("L.hear", lang)) }).getAttribute("aria-disabled")).toBe("true");
  });

  it("says when the answer could not be saved, and still asks", () => {
    const asks = (unkept?: boolean) => still({ cannot: "headphones", ask: { device: "External Headphones", unkept, onAnswer: () => {} } });
    const { rerender } = open(call, { sound: asks() });
    expect(screen.queryByRole("alert")).toBeNull();
    rerender(<ProofPanel {...base} proof={call} sound={asks(true)} />);
    expect(screen.getByRole("alert").textContent).toBe(word("after.notSaved", "en"));
    expect(button("Headset")).toBeTruthy();
  });

  it("puts the keyboard on the play button after the answer, and leaves one that stands somewhere else", () => {
    const asks = still({ cannot: "headphones", ask: { device: "External Headphones", onAnswer: () => {} } });
    const { rerender } = open(call, { sound: asks });
    const answer = () => { const headset = button("Headset"); headset.focus(); fireEvent.click(headset); };
    answer();
    rerender(<ProofPanel {...base} proof={call} sound={still()} />);
    expect(document.activeElement).toBe(button(/^Hear it: /));
    rerender(<ProofPanel {...base} proof={call} sound={asks} />);
    answer();
    button("Close the proof").focus();
    rerender(<ProofPanel {...base} proof={call} sound={still()} />);
    expect(document.activeElement).toBe(button("Close the proof"));
  });

  it("names a website and when it was looked at, and leads nowhere", () => {
    open(web);
    expect(text()).toContain("checked today at 11:09 AM");
    expect(text()).toContain("zatca.gov.sa");
    expect(text()).not.toContain("/en/vat");
    expect(document.querySelectorAll("a, [href], [src]").length).toBe(0);
    expect(screen.getAllByRole("button").length).toBe(1);
    cleanup();
    open(web, { now: Date.parse("2026-12-26T09:00:00Z") });
    expect(text()).toContain("checked Fri 25 Dec 2026");
    cleanup();
    // Still the 25th there, already the 26th here.
    open({ ...web, checked_at: "2026-12-25T23:30:00-05:00" } as Proof, { now: Date.parse("2026-12-26T04:40:00Z") });
    expect(text()).toContain("checked today at 11:30 PM");
  });

  it("never shows a word of a rule, and that there is one only where nobody else can see the window", () => {
    for (const privacy of KINDS) {
      open(rule, { privacy });
      expect(text().includes("Your rule"), privacy).toBe(privacy === "private");
      expect(text(), privacy).not.toMatch(/4,?500|Never/);
      cleanup();
    }
  });
});

describe("words from outside", () => {
  // As somebody could say, write or name them: they are shown as they were typed and do nothing.
  const inside = ["alert(1)", "fetch('//x.example')", "document.title='x'", "top.location='//x.example'"];
  const HOSTILE = [
    ...inside.flatMap((run) => [`<script>${run}</script>`, `<img src=x onerror="${run}">`, `<svg/onload=${run}>`, `<a href="javascript:${run}">open</a>`, `"><script>${run}</script>`, `<iframe srcdoc="<script>${run}</script>">`, `\${${run}}`, `{{${run}}}`]),
    "<b>5,000</b> riyals", "</p></li></ol><h1>Agreed</h1>", "&lt;script&gt;", "<!-- hidden -->", "<style>*{display:none}</style>", "[open](https://x.example)", "<input autofocus onfocus=alert(1)>", "{value} {name}",
  ];

  it("stand as they were typed, as quote, name, file name and answer", () => {
    expect(HOSTILE.length).toBe(40);
    const before = document.title;
    for (const bad of HOSTILE) {
      const seen = () => text().replace(/[\u2068\u2069]/g, "");
      open({ ...call, quote: bad }, { name: bad });
      expect(document.querySelector(".mdx-line p")!.textContent).toBe(bad);
      expect(seen()).toContain(`Where ${bad} said it`);
      cleanup();
      open({ ...of("document"), name: bad, quote: bad });
      expect(seen()).toContain(bad);
      cleanup();
      render(<AskPanel lang="en" assistant="Madad" privacy="private" why="" text="" onText={() => {}} onAsk={() => true} onHear={() => {}} onOpen={() => {}} questions={[{ id: "q", text: bad, state: "answered", say: { id: "s", purpose: "answer", why: { line_id: "l" }, lang: "en", text: bad, meaning: { lang: "ar", text: `${bad}!` }, note: { lang: "en", text: bad } } }]} />);
      expect([...document.querySelectorAll(".mdx-asked > span:last-child, .mdx-hint > p, .mdx-say > p")].map((el) => el.textContent)).toEqual([bad, bad, bad, `${bad}!`]);
      expect(document.querySelectorAll("script, img, iframe, a, h1, style, svg[onload]").length).toBe(0);
      cleanup();
    }
    expect(document.title).toBe(before);
  });

  it("are never fetched, played or opened by this folder", () => {
    const code = readdirSync(here).filter((file) => /\.tsx?$/.test(file) && !file.includes(".test.")).map((file) => readFileSync(join(here, file), "utf8")).join("\n");
    expect(code).not.toMatch(/<audio|new Audio|AudioContext|fetch\(|XMLHttpRequest|WebSocket|<a\b|href=|src=|window\.open|openUrl|dangerouslySetInnerHTML/);
  });
});

describe("in the window", () => {
  const sizeTo = (width: number, height: number) => {
    Object.defineProperty(window, "innerWidth", { value: width, configurable: true });
    Object.defineProperty(window, "innerHeight", { value: height, configurable: true });
  };
  beforeEach(() => sizeTo(1440, 900));
  const frame: FrameViewProps = {
    lang: "en", moment: "live", time: { ms: 0, running: false }, assistant: "Madad", file: { name: "James" }, them: "James", privacy: "private", layout: "split", onLayout: () => {}, onAction: () => {}, captionsOn: true, ownButtons: true, children: <p>lines</p>, panel: (tab) => <p>page {tab}</p>,
  };
  function Window({ card = true, privacy = "private", ...more }: Partial<FrameViewProps> & { card?: boolean }) {
    const { proof, open: show, close } = useOpenProof(privacy, "p_james");
    const hear = (which: Proof, name: string) => <span><button type="button" onClick={() => show(which)}>{name}</button></span>;
    return (
      <FrameView {...frame} {...more} privacy={privacy} panel={(tab) => <div>page {tab}{tab === "ask" && hear(call, "Hear the source")}</div>} strip={() => <div tabIndex={-1} data-testid="place">{card && hear(call, "Hear the card")}{hear(rule, "The rule")}</div>}
        proof={proof && { id: proofId(proof), label: proofTitle(proof, "en", "James"), onClose: close, body: <ProofPanel {...base} privacy={privacy} proof={proof} onClose={close} /> }} />
    );
  }
  /** As the keyboard does it: the button has the focus when it is pressed. */
  const press = (name: string) => { const own = button(name); own.focus(); fireEvent.click(own); };
  const panel = () => screen.queryByRole("region", { name: "Where James said it" });

  it("takes the place of the page, gets the keyboard, and gives it back with Esc and with Close", () => {
    render(<Window />);
    for (const close of [() => fireEvent.keyDown(document.activeElement!, { key: "Escape" }), () => press("Close the proof")]) {
      press("Hear the card");
      expect(document.activeElement).toBe(panel());
      expect(screen.getByText("page file").closest("[hidden]")).not.toBeNull();
      expect(button("File").getAttribute("aria-pressed")).toBe("false");
      close();
      expect(panel()).toBeNull();
      expect(document.activeElement).toBe(button("Hear the card"));
      expect(button("File").getAttribute("aria-pressed")).toBe("true");
    }
  });

  it("comes back to the page it was opened from, and any page closes it", () => {
    render(<Window />);
    fireEvent.click(button("Ask"));
    press("Hear the source");
    press("Close the proof");
    expect(document.activeElement).toBe(button("Hear the source"));
    press("Hear the source");
    fireEvent.click(button("Agreed"));
    expect(panel()).toBeNull();
    expect(text()).toContain("page agreed");
  });

  it("leaves the keyboard at the card's place when the card has gone meanwhile", () => {
    const { rerender } = render(<Window />);
    press("Hear the card");
    rerender(<Window card={false} />);
    press("Close the proof");
    expect(document.activeElement).toBe(screen.getByTestId("place"));
  });

  it("opens over the page where no panel stands beside it", () => {
    for (const [width, height] of [[1024, 700], [418, 860]]) {
      sizeTo(width, height);
      render(<Window />);
      if (width === 1024) expect(panel()).toBeNull();
      press("Hear the card");
      expect(screen.getByRole("dialog", { name: "Where James said it" }).contains(document.activeElement)).toBe(true);
      expect(text()).not.toContain("page file");
      fireEvent.keyDown(document.activeElement!, { key: "Escape" });
      expect(screen.queryByRole("dialog")).toBeNull();
      expect(document.activeElement).toBe(button("Hear the card"));
      cleanup();
    }
  });

  it("closes an open rule at once when others may see the window, and does not bring it back", () => {
    const { rerender } = render(<Window />);
    press("The rule");
    expect(screen.getByRole("region", { name: "Your rule" })).toBeTruthy();
    rerender(<Window privacy="visible" />);
    expect(screen.queryByRole("region", { name: "Your rule" })).toBeNull();
    rerender(<Window privacy="private" />);
    expect(screen.queryByRole("region", { name: "Your rule" })).toBeNull();
    rerender(<Window privacy="not_checked" />);
    press("The rule");
    expect(screen.queryByRole("region", { name: "Your rule" })).toBeNull();
  });
});

describe("the lines around a proof of this call", () => {
  // A minute of a call in which lines are asked about, taken back and still moving when it is read.
  const events = fastCall({ minutes: 1, facts: true });
  let next: ((now: number) => void) | undefined;
  const store = createLineStore({ clock: { now: () => 0, later: () => {}, frame: (run) => { next = run; } } });
  for (const event of events.slice(0, Math.floor(events.length * 0.9)) as CallEvent[]) store.push(event);
  for (let ms = 0; next && ms < 60_000; ms += 20) { const paint = next; next = undefined; paint(ms); }
  const lines = store.lists.all.ids().map((id) => store.line(id)!);
  const finished = lines.filter(({ record, gone }) => record.state !== "moving" && !gone).map(({ record }) => record);
  const around = (line_id: string, kind: "this_call" | "call" = "this_call") => renderHook(() => useAround({ ...of("this_call"), ...(kind === "call" ? call : {}), kind, line_id } as Proof), { wrapper: ({ children }) => <LineStoreProvider value={store}>{children}</LineStoreProvider> }).result.current;

  it("are the finished ones right before and after it, each with its side, its time and whether it was heard clearly", () => {
    expect(finished.length).toBeGreaterThan(20);
    const said = (record: (typeof finished)[number] | undefined) => record && { said_by: record.side, start_ms: record.start_ms, text: record.shown.text, lang: record.lang ?? "", unsure: record.facts.some(({ state }) => ["checking", "ask", "unsure"].includes(state)) || undefined };
    finished.forEach((record, n) => expect(around(record.id), record.id).toEqual({ before: said(finished[n - 1]), after: said(finished[n + 1]) }));
    expect(finished.some((record) => said(record)!.unsure)).toBe(true);
  });

  it("are none for a line that is not here, and for another call", () => {
    expect(around("them-9999")).toBeUndefined();
    expect(around(finished[3].id, "call")).toBeUndefined();
  });
});

describe("File", () => {
  onDay(new Date(2026, 11, 18, 12));

  const topic = (en: string) => ({ id: en, names: { en, ar: en, ur: en } });
  const deal = { value: { kind: "amount", value: 5000, unit: "SAR" }, proof: [call] } as AgreedItem["deal"];
  const items: AgreedItem[] = [
    { id: "1", version: 1, topic: topic("Website"), deal, offer: { value: { kind: "amount", value: 4000, unit: "SAR" }, by: "them", state: "proposed", proof: [] } as AgreedItem["offer"] },
    { id: "2", version: 1, topic: topic("First payment"), offer: { value: { kind: "percent", value: 50 }, by: "them", state: "proposed", proof: [] } as AgreedItem["offer"] },
    { id: "3", version: 1, topic: topic("Colour") },
  ];
  const draw = (more: Partial<Parameters<typeof FilePanel>[0]> = {}) => render(<FilePanel lang="en" assistant="Madad" name="James" live privacy="private" counts={{ calls: 7, documents: 3, rules: 2 }} items={items} open={[{ id: "o", about: topic("Logo payment").names, value: topic("Promised 2 times").names }]} onOpenFile={() => {}} {...more} />);
  const rows = (list: string) => [...document.querySelectorAll(`${list} > li`)].map((el) => el.textContent!.replace(/[\u2068\u2069]/g, ""));

  it("says what is read in which order, and each value with where it is from", () => {
    draw();
    expect(rows(".mdx-reads")).toEqual(["1This calllive", "2Earlier calls and voice notes7", "3Documents3", "4Your rules2"]);
    expect(rows(".mdx-facts")).toEqual(["WebsiteAgreed 1 Dec5,000 SAR", "First paymentJames said50%", "Logo paymentStill openPromised 2 times"]);
  });

  it("shows what the file knew before, and the call's own value of a topic in its place", () => {
    const fact = (id: string, value: string, topic?: string) => ({ id, topic, about: id, value, state: "Agreed 1 Dec", icon: "check" as const, tone: "good" as const });
    draw({ open: [], facts: [fact("Website", "4,500 SAR", "Website"), fact("Hosting", "900 SAR", "Hosting"), fact("Colour", "Blue", "Colour")] });
    // Nobody has said a value for the colour in this call.
    expect(rows(".mdx-facts")).toEqual(["WebsiteAgreed 1 Dec5,000 SAR", "First paymentJames said50%", "HostingAgreed 1 Dec900 SAR", "ColourAgreed 1 DecBlue"]);
  });

  it("before a call it says that this call still waits", () => {
    draw({ live: false, waits: true, items: [], open: [] });
    expect(rows(".mdx-reads")[0]).toBe("1This callwaiting");
  });

  it("says paused, not live, while the call is paused", () => {
    draw({ paused: true });
    expect([document.querySelector(".mdx-live"), document.querySelector(".mdx-paused")!.textContent]).toEqual([null, "Paused"]);
  });

  it("tells how many rules there are only where nobody else can see it", () => {
    for (const privacy of KINDS) {
      draw({ privacy });
      expect(rows(".mdx-reads")[3], privacy).toBe(privacy === "private" ? "4Your rules2" : "4Your rules");
      cleanup();
    }
  });

  it("says how much is read while it is being read, and nothing it was not told", () => {
    draw({ pack: { state: "reading", read: 4, of: 7 }, counts: undefined, items: [], open: [] });
    expect(screen.getByRole("status").textContent).toBe("Madad has read 4 of 7 calls");
    expect(rows(".mdx-reads").slice(1)).toEqual(["2Earlier calls and voice notes", "3Documents", "4Your rules"]);
    expect(text()).toContain("What Madad knows from earlier calls and documents appears here.");
  });
});

describe("Ask", () => {
  const answer = (id: string, more: object = {}): Say => ({ id, purpose: "answer", why: { line_id: "l" }, lang: "en", text: `Answer ${id}`, meaning: { lang: "ar", text: "جواب" }, file_id: "p1", ...more }) as Say;
  const start = () => {
    let sent = 0;
    const onAsk = vi.fn((_question: string) => `k-${(sent += 1)}`);
    const hook = renderHook((props: Partial<Parameters<typeof useQuestions>[0]>) => useQuestions({ say: undefined, file_id: "p1", onAsk, ...props }), { initialProps: {} });
    const list = () => hook.result.current.questions.map(({ text: asked, state, say }) => [asked, state, say?.id]);
    return { ...hook, onAsk, list, ask: (question: string) => { let sent = false; act(() => { sent = hook.result.current.ask!(question); }); return sent; } };
  };

  const to = (command_id: string) => ({ command_id });

  it("has one question on its way at a time, and its answer under it", () => {
    const { ask, onAsk, list, rerender } = start();
    expect([ask("First?"), ask("Second?")]).toEqual([true, false]);
    expect(onAsk.mock.calls).toEqual([["First?"]]);
    expect(list()).toEqual([["First?", "looking", undefined]]);
    rerender({ say: { ...answer("r"), purpose: "reply" } as Say });
    expect(list()[0][1]).toBe("looking");
    rerender({ say: answer("a", to("k-1")) });
    expect(list()).toEqual([["First?", "answered", "a"]]);
    rerender({ say: answer("b") });
    expect(list()).toEqual([["First?", "answered", "a"], [undefined, "answered", "b"]]);
  });

  it("puts no answer under a question it is not for", () => {
    vi.useFakeTimers();
    const { ask, list, rerender } = start();
    ask("First?");
    rerender({ say: answer("to-them") });
    expect(list()).toEqual([["First?", "looking", undefined], [undefined, "answered", "to-them"]]);
    act(() => { vi.advanceTimersByTime(ANSWER_MS); });
    ask("Second?");
    rerender({ say: answer("late", to("k-1")) });
    rerender({ say: answer("from-the-strip", to("k-9")) });
    expect(list()).toEqual([["First?", "answered", "late"], [undefined, "answered", "to-them"], ["Second?", "looking", undefined], [undefined, "answered", "from-the-strip"]]);
    rerender({ say: answer("now", to("k-2")) });
    expect(list()[2]).toEqual(["Second?", "answered", "now"]);
  });

  it("lets a question from the strip go off beside another one, and each waits its own time", () => {
    vi.useFakeTimers();
    const { ask, onAsk, list, result } = start();
    ask("First?");
    act(() => { vi.advanceTimersByTime(ANSWER_MS / 2); });
    act(() => { result.current.add!("From the strip?"); });
    expect(onAsk.mock.calls).toEqual([["First?"], ["From the strip?"]]);
    act(() => { vi.advanceTimersByTime(ANSWER_MS / 2); });
    expect(list()).toEqual([["First?", "unsure", undefined], ["From the strip?", "looking", undefined]]);
    act(() => { vi.advanceTimersByTime(ANSWER_MS / 2 - 1); });
    expect(list()[1][1]).toBe("looking");
    act(() => { vi.advanceTimersByTime(1); });
    expect(list()[1][1]).toBe("unsure");
  });

  it("keeps of its answers only the one that stands in a new whole call: another may have been taken back in between", () => {
    const { ask, list, rerender } = start();
    ask("First?");
    rerender({ say: answer("a", to("k-1")) });
    rerender({ say: answer("b") });
    ask("Second?");
    const all = [["First?", "answered", "a"], [undefined, "answered", "b"], ["Second?", "looking", undefined]];
    expect(list()).toEqual(all);
    rerender({ say: answer("b"), whole: 90 });
    expect(list()).toEqual(all.slice(1));
    rerender({ say: undefined, whole: 90 });
    expect(list()).toEqual(all.slice(1));
    rerender({ say: undefined, whole: 200 });
    expect(list()).toEqual(all.slice(2));
    rerender({ say: answer("c", to("k-2")), whole: 200 });
    expect(list()).toEqual([["Second?", "answered", "c"]]);
  });

  it("keeps the answers that came after a new whole call when an older question gets none", () => {
    vi.useFakeTimers();
    const { ask, list, rerender, result } = start();
    rerender({ whole: 1 });
    ask("First?");
    rerender({ whole: 2 });
    act(() => { result.current.add!("From the strip?"); });
    rerender({ say: answer("a", to("k-2")), whole: 2 });
    rerender({ say: answer("b"), whole: 2 });
    act(() => { vi.advanceTimersByTime(ANSWER_MS); });
    expect(list()).toEqual([["First?", "unsure", undefined], ["From the strip?", "answered", "a"], [undefined, "answered", "b"]]);
  });

  it("says that it is not sure when nothing comes, and still takes a late answer", () => {
    vi.useFakeTimers();
    const { ask, list, rerender } = start();
    ask("First?");
    act(() => { vi.advanceTimersByTime(ANSWER_MS - 1); });
    expect(list()[0][1]).toBe("looking");
    act(() => { vi.advanceTimersByTime(1); });
    expect(list()).toEqual([["First?", "unsure", undefined]]);
    rerender({ say: answer("late", to("k-1")) });
    expect(list()).toEqual([["First?", "answered", "late"]]);
  });

  it("takes back an answer that is not true any more, and keeps one that only made room", () => {
    const { ask, list, rerender } = start();
    ask("First?");
    rerender({ say: answer("a", to("k-1")) });
    rerender({ say: undefined, gone: { id: "a", reason: "replaced" } });
    expect(list()).toEqual([["First?", "answered", "a"]]);
    rerender({ say: undefined, gone: { id: "a", reason: "fact_changed" } });
    expect(list()).toEqual([["First?", "unsure", undefined]]);
    rerender({ say: answer("b", to("k-1")) });
    rerender({ say: answer("c") });
    rerender({ say: undefined, gone: { id: "c", reason: "wrong" } });
    expect(list()).toEqual([["First?", "answered", "b"]]);
  });

  it("shows nothing of one person beside another", () => {
    const { ask, list, rerender } = start();
    ask("First?");
    rerender({ say: answer("a", to("k-1")) });
    rerender({ say: answer("a", to("k-1")), file_id: "p2" });
    expect(list()).toEqual([]);
    rerender({ say: answer("b", { file_id: "p2" }), file_id: "p2" });
    expect(list()).toEqual([[undefined, "answered", "b"]]);
  });

  const Panel = ({ questions = [], onAsk = () => true, ...more }: Partial<Parameters<typeof AskPanel>[0]>) => {
    const [words, setWords] = useState("");
    return <AskPanel lang="en" assistant="Madad" privacy="private" why="" questions={questions} text={words} onText={setWords} onAsk={onAsk} onHear={() => {}} onOpen={() => {}} {...more} />;
  };
  const field = () => screen.getByRole<HTMLInputElement>("textbox", { name: "Ask Madad. Only you see it." });
  const write = (words: string) => { fireEvent.change(field(), { target: { value: words } }); fireEvent.submit(field()); };

  it("says at once that the suggested answers are used up, also under a question that still waits, and takes an answer that was on its way", () => {
    vi.useFakeTimers();
    const { ask, list, rerender, result } = start();
    expect(ask("First?")).toBe(true);
    rerender({ used: true, onAsk: null });
    expect([list(), result.current.ask]).toEqual([[["First?", "used_up", undefined]], null]);
    // Not "I am not sure" after a while: nobody looked it up.
    act(() => { vi.advanceTimersByTime(60_000); });
    expect(list()).toEqual([["First?", "used_up", undefined]]);
    render(<Panel questions={result.current.questions} onAsk={null} why="Suggested answers are used up for this call. Captions and checks go on." />);
    expect(document.querySelector(".mdx-question")!.textContent).toBe("You asked: First?Suggested answers are used up for this call.");
    expect(document.querySelector("form")!.textContent).toBe("Suggested answers are used up for this call. Captions and checks go on.");
    expect([field().disabled, document.querySelector(".mdx-looking")]).toEqual([true, null]);
    rerender({ used: true, onAsk: null, say: answer("late", { command_id: "k-1" }) });
    expect(list()).toEqual([["First?", "answered", "late"]]);
  });

  it("sends what was written, never nothing, and keeps the words while they cannot go", () => {
    const onAsk = vi.fn(() => true);
    const { unmount } = render(<Panel onAsk={onAsk} />);
    write("   ");
    write(" When? ");
    expect(onAsk.mock.calls).toEqual([["When?"]]);
    expect(field().value).toBe("");
    unmount();
    const waiting = render(<Panel onAsk={() => false} />);
    write("And then?");
    expect(field().value).toBe("And then?");
    waiting.unmount();
    render(<Panel onAsk={null} why="Recording is paused." />);
    expect(field().disabled).toBe(true);
    expect(document.getElementById(field().getAttribute("aria-describedby")!)!.textContent).toBe("Recording is paused.");
  });

  it("keeps what to say apart from what is only for the user, shows every source, and never a rule", () => {
    const onHear = vi.fn();
    const questions: Question[] = [
      { id: "1", text: "VAT?", state: "answered", say: answer("a", { note: { lang: "en", text: "Only a hint" }, sources: [web, of("document"), call, rule] }) },
      { id: "2", text: "And late payment?", state: "unsure" },
      { id: "3", text: "When?", state: "looking" },
    ];
    render(<Panel questions={questions} onHear={onHear} />);
    expect(document.querySelector(".mdx-say")!.textContent).not.toContain("Only a hint");
    expect([...document.querySelectorAll(".mdx-hint")].map((el) => el.textContent)).toEqual(["Only for youOnly a hint", "Only for youI am not sure. Say you will confirm it in writing."]);
    expect(document.querySelectorAll(".mdc-proof").length).toBe(3);
    expect(text()).not.toMatch(/4,?500|Your rule/);
    expect(screen.getByRole("status").textContent).toBe("Looking it up");
    expect(document.querySelector("[role=alert]")).toBeNull();
    fireEvent.click(button(/^Hear it: /));
    expect(onHear).toHaveBeenCalledExactlyOnceWith(call);
  });

  it("has neither an answer that leans on a rule nor its question where somebody else may see the window: both may say the rule", () => {
    const [plain, leaning] = [answer("a", { sources: [web] }), answer("b", { note: { lang: "en", text: "Only a hint" }, sources: [web, rule] })];
    for (const privacy of KINDS) {
      render(<Panel privacy={privacy} questions={[{ id: "1", text: "VAT?", state: "answered", say: plain }, { id: "2", text: "Is 4,500 too low?", state: "answered", say: leaning }]} />);
      const isMine = privacy === "private";
      expect([document.querySelectorAll(".mdx-asked").length, document.querySelectorAll(".mdx-say").length, text().includes("Only a hint")], privacy).toEqual([isMine ? 2 : 1, isMine ? 2 : 1, isMine]);
      expect([text().includes("4,500"), text().includes("Shown only in a private window")], privacy).toEqual([isMine, !isMine]);
      cleanup();
    }
  });
});
