import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { onDay } from "../../test/day";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import file from "../../../../tokens/words/call.json";
import type { CheckCard } from "../store/events";
import type { Agreed, AgreedItem, CallEvent, CardValue, FinishedLine, Proof, Say } from "../store/events";
import { word, type WindowLang } from "../words";
import { AgreedPanel, BothYes, ClientAnswer, Deal, pointOf, ReadBack, toSend, whyNotAgreed, type CardToSend, type PageAnswer } from ".";
import { tileOf } from "../strip/DealTiles";
import { notAgreedText } from "./points";

afterEach(cleanup);
const LANGS: readonly WindowLang[] = ["en", "ar", "ur"];
/** Without the marks that keep a name's direction. */
const plain = (text: string | null | undefined) => text?.replace(/[\u2068\u2069]/g, "").replace(/\s+/g, " ").trim();
const samples = import.meta.glob<{ data: Agreed }>("../../../../docs/madad-samples/agreed.changed*.json", { eager: true, import: "default" });
const sample = (name: string) => samples[`../../../../docs/madad-samples/${name}.json`].data;
const calls = join(dirname(fileURLToPath(import.meta.url)), "../../../../tools/madad-pretend-call/calls");
const story = (lang: WindowLang) => readFileSync(join(calls, `story-${lang}.jsonl`), "utf8").split("\n").filter(Boolean).map((line) => JSON.parse(line) as CallEvent).filter(({ type }) => type !== undefined);

const sar = (value: number): CardValue => ({ kind: "amount", value, unit: "SAR" });
const names = (text: string) => ({ en: text, ar: text, ur: text });
const heard = (said_by: "me" | "them", quote: string): Proof => ({ kind: "this_call", line_id: `${said_by}-1`, start_ms: 552_000, end_ms: 557_000, said_by, quote, quote_lang: "en" });
const offer = (value: CardValue, by: "me" | "them", state: "proposed" | "read_back" | "yes_me" = "proposed") => ({ value, by, state, proof: [heard(by, "So it's four thousand.")] });
const item = (more: Partial<AgreedItem>, topic = "Website"): AgreedItem => ({ id: "ag-1", version: 1, topic: { id: "t", names: names(topic) }, ...more });
const old: Proof = { kind: "call", recording_id: "r", start_ms: 1, end_ms: 2, said_by: "them", quote: "Five thousand is fine.", quote_lang: "en", at: "2026-12-01T15:12:00+03:00", playable: true };

describe("the deal so far", () => {
  onDay(new Date(2026, 11, 28, 12));

  it("shortens what was said before a value, never inside of it", () => {
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "agreed.css"), "utf8");
    const shortened = [...css.matchAll(/^(\.mdg-[\w-]+) \{[^}]*text-overflow: ellipsis/gm)].map(([, name]) => name);
    expect(shortened).toContain(".mdg-proof");
    expect(shortened.filter((name) => !css.includes(`${name} .mdc-whole { display: inline-block; }`))).toEqual([]);
  });
  it("shows the older deal and the new offer, and calls neither green", () => {
    render(<Deal agreed={sample("agreed.changed")} lang="en" name="James" />);
    const [website, app] = screen.getAllByRole("listitem");
    expect([...website.querySelectorAll(".mdg-part")].map((part) => [part.getAttribute("data-tone"), plain(part.querySelector(".mdg-value")?.textContent), plain(part.querySelector(".mdg-state")?.textContent)])).toEqual([
      ["said", "5,000 SAR", "Agreed 1 Dec"], ["said", "4,000 SAR", "James said"],
    ]);
    expect(within(website).getByText(/Five thousand for the website is fine/)).toBeTruthy();
    expect(plain(app.textContent)).toBe("Mobile appNot said yet");
  });

  it("draws only what is said or read out in Nastaliq, and the window's own words in the letters of its menus", () => {
    const urdu: Proof = { ...heard("them", "پانچ ہزار ٹھیک ہے۔"), quote_lang: "ur" } as Proof;
    const agreed: Agreed = { ...sample("agreed.changed"), items: [item({ deal: { value: sar(5000), proof: [{ ...old, quote: "پانچ ہزار ٹھیک ہے۔", quote_lang: "ur" } as Proof] }, offer: { ...offer(sar(4000), "them"), proof: [urdu] } })] };
    const { container } = render(<Deal agreed={agreed} lang="ur" name="James" readBack />);
    const faces = (face: string) => [...new Set([...container.querySelectorAll(`[data-face="${face}"]`)].map(({ className }) => className.split(" ")[0]))].sort();
    expect(faces("ur")).toEqual(["mdg-proof"]);
    expect(faces("ar")).toEqual(expect.arrayContaining(["mdg", "mdg-state", "mdg-topic", "mdg-value"]));
    // It is still Urdu for a screen reader.
    expect([...container.querySelectorAll('[data-face="ar"]')].every((el) => el.closest("[lang]")?.getAttribute("lang") === "ur")).toBe(true);
  });

  it("lets no name and no topic turn the value beside it round", () => {
    const turned = (text: string) => `\u2069\u202E${text}\u2066`;
    const { container } = render(<Deal agreed={{ ...sample("agreed.changed"), items: [item({ offer: offer({ kind: "word", value: turned("Separate") }, "them") }, turned("Website"))] }} lang="en" name={turned("James")} />);
    expect(container.textContent).toMatch(/Website.*Separate/);
    // What stays are our own two marks, one pair round the name.
    expect([...container.textContent!.matchAll(/[\u202A-\u202E\u2066-\u2069]/g)].map(([sign]) => sign.codePointAt(0)!.toString(16))).toEqual(["2068", "2069"]);
  });

  it("says a whole date shortly, with its weekday, and a part of one as it was said", () => {
    vi.setSystemTime(new Date(2027, 0, 2, 12));
    const day = (value: object) => (lang: WindowLang) => plain(pointOf(item({ deal: { value: { kind: "date", value } as CardValue, proof: [heard("them", "Yes.")] } }), lang).parts[0].value);
    expect(LANGS.map(day({ day: 14, month: 1, year: 2027 }))).toEqual(["Thu 14 Jan", "الخميس 14 يناير", "جمعرات 14 جنوری"]);
    expect(day({ day: 14, month: 1 })("en")).toBe("14 January");
    // No such day: as it was said, never moved to another one.
    expect(day({ day: 31, month: 2, year: 2027 })("en")).toBe("31 February 2027");
  });

  it("says both said yes, when, and where it is saved", () => {
    const { container, rerender } = render(<Deal agreed={sample("agreed.changed-agreed")} lang="en" name="James" file="James" />);
    expect(plain(container.querySelector(".mdg-part")?.textContent)).toBe("Website4,500 SARAgreed");
    const saved = () => plain(container.querySelector(".mdg-saved")?.textContent);
    expect(saved()).toBe("Both sides said yes at 11:11 AM. Saved in the file of James.");
    // Without a file it is saved nowhere, and nothing says it is.
    rerender(<Deal agreed={sample("agreed.changed-agreed")} lang="en" name="James" />);
    expect(saved()).toBe("Both sides said yes at 11:11 AM.");
  });

  it("says so when the user heard the yes and not Madad, and not when only the reading was given by hand", () => {
    const at = "2026-12-25T11:11:43+03:00";
    const byHand = (said_by?: "me" | "them") => ({ kind: "user", text: "The other side said yes.", at, said_by }) as Proof;
    const said = (...proof: Proof[]) => {
      cleanup();
      const { container } = render(<Deal agreed={{ state: "agreed", agreed_at: at, items: [item({ deal: { value: sar(4500), proof } })] }} lang="en" name="James" />);
      return plain(container.querySelector(".mdg-saved")!.textContent)!;
    };
    expect(said(heard("them", "4,500"), byHand("me"), byHand("them"))).toContain("You heard the yes");
    expect(said(heard("them", "4,500"), byHand())).toContain("You heard the yes");
    // The user read it aloud and said so, and two ears heard the yes: in either order it is not the user's word.
    expect(said(heard("them", "4,500"), byHand("me"), heard("them", "Yes."))).not.toContain("You heard");
    expect(said(heard("them", "4,500"), heard("them", "Yes."), byHand("me"))).not.toContain("You heard");
  });

  it("gives the day of an older deal, also when its yes was given by hand", () => {
    const at = "2026-12-01T15:20:00+03:00";
    expect(plain(pointOf(item({ deal: { value: sar(5000), proof: [old, { kind: "user", text: "The other side said yes.", at }] } }), "en").parts[0].state)).toBe("Agreed 1 Dec");
  });

  it("gives the year with the day of a deal of another year, in every language", () => {
    vi.setSystemTime(new Date(2027, 0, 2, 12));
    expect(LANGS.map((lang) => plain(pointOf(item({ deal: { value: sar(5000), proof: [old] } }), lang).parts[0].state))).toEqual(
      ["1 Dec 2026", "1 ديسمبر 2026", "1 دسمبر 2026"].map((day, n) => plain(word("agreed.on", LANGS[n], { day }))));
  });

  it("tells two deals on the same day of two years apart, in the list and in the small tiles", () => {
    vi.setSystemTime(new Date(2027, 0, 2, 12));
    const on = (year: number): CardValue => ({ kind: "date", value: { day: 14, month: 1, year } });
    const both = item({ deal: { value: on(2027), proof: [old] }, offer: offer(on(2028), "them") });
    for (const lang of LANGS) {
      const [list, tile] = [pointOf(both, lang, "James").parts.map((part) => part.value), tileOf(both, lang, "James")];
      expect([list[0], tile.value].some((text) => text?.includes("2027")), lang).toBe(false);
      expect([list[1], tile.asks?.[1]].every((text) => text?.includes("2028")), lang).toBe(true);
    }
    expect(tileOf(both, "en", "James")).toMatchObject({ value: "Thu 14 Jan", asks: ["James:", "14 Jan 2028"], long: true });
    // One of this year, or an amount, stays beside the name.
    expect(tileOf(item({ deal: { value: on(2028), proof: [old] }, offer: offer(on(2027), "them") }), "en", "James").long).toBeUndefined();
    expect(tileOf(item({ deal: { value: sar(5000), proof: [old] }, offer: offer(sar(4000), "them") }), "en", "James").long).toBeUndefined();
  });

  it("never calls a point agreed while an offer stands beside it, in any state and language", () => {
    for (const lang of LANGS) for (const state of ["draft", "reading_back", "waiting_them", "waiting_me", "agreed"] as const) for (const by of ["me", "them"] as const) {
      const point = item({ deal: { value: sar(5000), proof: [old] }, offer: offer(sar(4000), by) });
      expect(pointOf(point, lang, "James").parts.map((part) => part.tone)).toEqual(["said", "said"]);
      const { container } = render(<AgreedPanel agreed={{ state, agreed_at: "2026-12-25T11:11:43+03:00", items: [point] }} lang={lang} name="James" assistant="Madad" />);
      expect(container.querySelector('[data-tone="agreed"]'), `${lang} ${state} ${by}`).toBeNull();
      cleanup();
    }
  });

  it("speaks of no button when none is given, and takes a point out only while nothing is read back", () => {
    const { container, rerender } = render(<Deal agreed={sample("agreed.changed")} lang="en" name="James" />);
    expect(container.querySelector("button")).toBeNull();
    expect(container.textContent).not.toContain("Tap Read back");
    const onRemove = vi.fn();
    rerender(<Deal agreed={sample("agreed.changed")} lang="en" name="James" readBack onRemove={onRemove} />);
    expect(container.textContent).toContain("Tap Read back when you are ready.");
    fireEvent.click(screen.getByRole("button", { name: "Take out Mobile app" }));
    expect(onRemove).toHaveBeenCalledExactlyOnceWith("ag-2");
    rerender(<Deal agreed={sample("agreed.changed-agreed")} lang="en" name="James" readBack onRemove={onRemove} />);
    expect(container.querySelector("button")).toBeNull();
  });

  it("shows what was said for a value of a newer version, and not an empty place", () => {
    const newer = item({ offer: { ...offer(sar(1), "them"), value: { kind: "colour", value: "green" } as unknown as CardValue } });
    render(<Deal agreed={{ state: "draft", items: [newer] }} lang="en" name="James" />);
    expect(plain(screen.getByRole("listitem").querySelector(".mdg-value")?.textContent)).toBe("“So it's four thousand.”");
  });

  it("says what will stand there when nothing was said yet", () => {
    render(<Deal agreed={{ state: "none", items: [] }} lang="en" />);
    expect(screen.getByText("What both sides said yes to appears here.")).toBeTruthy();
  });
});

describe("the read back", () => {
  const say: Say = { id: "say-6", purpose: "read_back", lang: "ar", text: "الموقع 5,000 ريال. صحيح؟", meaning: { lang: "en", text: "Website 5,000 riyals. Is that right?" }, why: { line_id: "them-1" } };
  const agreed = (state: Agreed["state"]): Agreed => ({ state, items: [item({ offer: offer(sar(5000), "them", state === "waiting_them" ? "yes_me" : "read_back") }), item({ id: "ag-2", offer: offer(sar(100), "me") }, "Said later")] });
  const press = () => ({ onSaidIt: vi.fn(), onSendCard: vi.fn(), onStop: vi.fn(), onHeardYes: vi.fn() });

  it("keeps the button that sends the agreement in sight after a call, until it was sent", () => {
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "agreed.css"), "utf8");
    expect(css).toMatch(/\.mdp-deal > \.mdg-send:not\(:has\(\.mdg-answer, \.mdg-went > \*\)\) \{ position: sticky;[^}]*background: /);
  });

  it("keeps the buttons of the read back in sight in a low window: the sentence scrolls behind them", () => {
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "agreed.css"), "utf8");
    expect(css).toMatch(/\.mdf-panel-body \.mdg-acts--foot \{ position: sticky; inset-block-end: 0;[^}]*background: /);
    render(<ReadBack agreed={agreed("reading_back")} say={say} lang="en" name="James" assistant="Madad" onSaidIt={vi.fn()} />);
    expect(screen.getByRole("button", { name: "I said it" }).closest(".mdg-acts--foot")).not.toBeNull();
  });
  it("shows the sentence in their language, its meaning, and only the points the yes is for", () => {
    const on = press();
    const { container } = render(<ReadBack agreed={agreed("reading_back")} say={say} lang="en" name="James" assistant="Madad" {...on} />);
    expect(container.querySelector(".mdg-sentence")?.getAttribute("dir")).toBe("rtl");
    expect(container.querySelector(".mdg-meaning")?.textContent).toBe("Website 5,000 riyals. Is that right?");
    expect([...container.querySelectorAll(".mdg-covers > div")].map((point) => plain(point.textContent))).toEqual(["Website5,000 SAR"]);
    for (const [name, run] of [["I said it", on.onSaidIt], ["Send the card now", on.onSendCard], ["Stop reading back", on.onStop]] as const) {
      fireEvent.click(screen.getByRole("button", { name }));
      expect(run).toHaveBeenCalledOnce();
    }
    // The red "Stop" of the window ends the recording: no second button is called only that.
    expect(screen.queryByRole("button", { name: /^stop$/i })).toBeNull();
  });

  it("waits for their yes, and lets the user say it came only while Madad cannot hear it", () => {
    const on = press();
    const { rerender } = render(<ReadBack agreed={agreed("waiting_them")} say={say} lang="en" name="James" assistant="Madad" {...on} />);
    expect(plain(screen.getByRole("heading", { level: 2 }).textContent)).toBe("Waiting for James’s yes");
    expect(screen.queryByRole("button", { name: "I said it" })).toBeNull();
    expect(screen.queryByRole("button", { name: "I heard the yes" })).toBeNull();
    rerender(<ReadBack agreed={agreed("waiting_them")} say={say} lang="en" name="James" assistant="Madad" cannotHear {...on} />);
    expect(screen.getByText(/cannot hear/)).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "I heard the yes" }));
    expect(on.onHeardYes).toHaveBeenCalledOnce();
  });

  it("tells a screen reader each change of the deal in one place that stays, from the read back to both yeses", () => {
    const at = "2026-12-25T11:11:43+03:00";
    const steps: [Partial<Parameters<typeof AgreedPanel>[0]> & { agreed: Agreed }, string][] = [
      [{ agreed: agreed("draft") }, ""],
      [{ agreed: agreed("reading_back"), say }, "Reading it back"],
      [{ agreed: agreed("waiting_them"), say }, "Waiting for James’s yes"],
      [{ agreed: agreed("draft"), notAgreed: { why: "no" } }, plain(notAgreedText({ why: "no" }, "en", "James"))!],
      [{ agreed: agreed("waiting_me"), say }, "Your yes is missing"],
      [{ agreed: { ...agreed("agreed"), agreed_at: at } }, "Both sides said yes at 11:11 AM. Saved in the file of James."],
    ];
    const page = (more: (typeof steps)[number][0]) => <AgreedPanel lang="en" name="James" file="James" assistant="Madad" {...more} />;
    const { rerender } = render(page(steps[0][0]));
    // What comes already filled is not said by every screen reader: the place must be there before its words.
    const place = screen.getByRole("status");
    for (const [more, said] of steps) {
      rerender(page(more));
      expect(screen.getAllByRole("status")).toEqual([place]);
      expect(plain(place.textContent)).toBe(said);
    }
  });

  it("says that your own yes is missing when they read it back, with nothing to press for it", () => {
    for (const [lang, said] of [["en", "Your yes is missing"], ["ar", "بقيت موافقتك"], ["ur", "آپ کی ہاں باقی ہے"]] as const) {
      render(<ReadBack agreed={agreed("waiting_me")} say={say} lang={lang} name="James" assistant="Madad" onSaidIt={vi.fn()} />);
      expect(screen.getByRole("heading", { level: 2 }).textContent).toBe(said);
      expect(screen.queryByRole("button")).toBeNull();
      cleanup();
    }
  });

  it("has no button at all when none is given, and stands before its sentence came", () => {
    const { container } = render(<ReadBack agreed={agreed("reading_back")} lang="ur" assistant="Madad" cannotHear />);
    expect(container.querySelector("button")).toBeNull();
    expect(container.querySelector(".mdg-sentence")).toBeNull();
    expect(container.querySelectorAll(".mdg-covers > div")).toHaveLength(1);
  });

  it("says in one line why a read back did not end in a yes", () => {
    const answer = (value: string): FinishedLine => ({ side: "them", facts: [{ kind: "yesno", value, state: "clear" }] }) as unknown as FinishedLine;
    const back = (value: CardValue): Agreed => ({ state: "draft", items: [item({ offer: offer(value, "them") })] });
    const why = (before: Agreed, now: Agreed, line?: FinishedLine) => { const reason = whyNotAgreed(before, now, line); return reason && plain(notAgreedText(reason, "en", "James")); };
    expect(why(agreed("waiting_them"), back(sar(4000)), answer("not yet"))).toBe("James said 4,000 SAR. That is not a yes to these points.");
    expect(why(agreed("waiting_them"), back(sar(5000)), answer("no"))).toBe("James said no.");
    expect(why(agreed("waiting_them"), back(sar(5000)), answer("not yet"))).toBe("That was not a clear yes, so this is not agreed yet.");
    expect(why({ state: "agreed", items: [] }, back(sar(5000)))).toBe("What was heard has changed, so this is not agreed any more.");
    // The user stopped it, or it goes on: nothing to explain.
    expect(why(agreed("waiting_them"), back(sar(5000)))).toBeUndefined();
    expect(why(agreed("reading_back"), agreed("waiting_them"), answer("yes"))).toBeUndefined();
    expect(why(agreed("waiting_them"), sample("agreed.changed-agreed"), answer("yes"))).toBeUndefined();
  });
});

describe("a whole call", () => {
  it.each(LANGS)("gives the same screen in order and in one jump, and green only at the end (%s)", (lang) => {
    let [agreed, say, card]: [Agreed?, Say?, CheckCard?] = [];
    const view = () => <><AgreedPanel agreed={agreed!} say={say} lang={lang} name="James" file="James" assistant="Madad" readBack onRemove={() => {}} onSaidIt={() => {}} />{card && <BothYes card={card} agreed={agreed!} lang={lang} name="James" />}</>;
    const inOrder = render(<div />);
    const seen: string[] = [];
    for (const { type, data } of story(lang)) {
      if (type === "agreed.changed") agreed = data;
      else if (type === "say.text") say = data;
      else if (type === "check.card" && data.card.check === 9) card = data.card as CheckCard;
      else continue;
      if (!agreed) continue;
      inOrder.rerender(view());
      if (agreed.state !== seen[seen.length - 1]) seen.push(agreed.state);
      for (const { offer: open, id } of agreed.items) if (open) expect(pointOf(agreed.items.find((i) => i.id === id)!, lang).parts.every(({ tone }) => tone !== "agreed")).toBe(true);
      expect(Boolean(inOrder.container.querySelector('[data-tone="green"]'))).toBe(agreed.state === "agreed" && card !== undefined);
    }
    expect(seen).toEqual(["draft", "reading_back", "waiting_them", "agreed"]);
    const after = inOrder.container.innerHTML.replace(/_r_\w+_/g, "");
    cleanup();
    expect(render(view()).container.innerHTML.replace(/_r_\w+_/g, "")).toBe(after);
    // Picture 10: four points, the time, and both sentences with their place in the call.
    expect(document.querySelectorAll(".mdg-tile")).toHaveLength(4);
    expect(plain(document.querySelector(".mdg-time")?.textContent)).toMatch(/^11:09/);
    expect(document.querySelectorAll(".mdc-proof")).toHaveLength(2);
  });

  it("says on the green card once, in our words, that the user heard the yes", () => {
    const card = story("en").flatMap((e) => (e.type === "check.card" && e.data.card.check === 9 ? [e.data.card as CheckCard] : []))[0];
    const byHand = { kind: "user", text: "The other side said yes.", at: "2026-12-25T11:11:43+03:00", said_by: "them" } as Proof;
    const { container } = render(<BothYes card={{ ...card, proof: [card.proof![0], byHand] }} agreed={sample("agreed.changed-agreed")} lang="en" name="James" />);
    expect(container.textContent!.split("You heard the yes")).toHaveLength(2);
    expect(container.textContent).not.toContain("The other side said yes.");
  });

  it("has one row of points: four, or three and how many more", () => {
    const card = story("en").flatMap((e) => (e.type === "check.card" && e.data.card.check === 9 ? [e.data.card as CheckCard] : []))[0];
    const deal = { value: sar(4500), proof: [heard("them", "Yes, that's right.")] };
    const agreed = (n: number): Agreed => ({ ...sample("agreed.changed-agreed"), items: Array.from({ length: n }, (_, i) => ({ ...item({ deal }, `Point ${i + 1}`), id: `ag-${i + 1}` })) });
    const green = (n: number) => ({ ...card, vars: { item_ids: agreed(n).items.map(({ id }) => id) } }) as CheckCard;
    const { container, rerender } = render(<BothYes card={green(4)} agreed={agreed(4)} lang="en" />);
    const row = () => [...container.querySelectorAll(".mdg-tile:not([data-over])")].map((tile) => plain((tile.querySelector(".mdg-topic") ?? tile).textContent));
    expect(row()).toEqual(["Point 1", "Point 2", "Point 3", "Point 4"]);
    rerender(<BothYes card={green(6)} agreed={agreed(6)} lang="en" />);
    expect(row()).toEqual(["Point 1", "Point 2", "Point 3", "+3"]);
    // Where the card may grow, the style sheet shows the others in place of the number.
    expect(container.querySelectorAll(".mdg-tile[data-over]")).toHaveLength(3);
  });

  it("draws no green card while the deal is open again", () => {
    const card = story("en").flatMap((e) => (e.type === "check.card" && e.data.card.check === 9 ? [e.data.card] : []))[0];
    const { container } = render(<BothYes card={card} agreed={{ ...sample("agreed.changed-agreed"), state: "draft" }} lang="en" />);
    expect(container.innerHTML).toBe("");
  });
});

describe("what came back from the client's page", () => {
  // The server writes in world time.
  const at = "2027-01-05T05:14:00+00:00";
  const answers: PageAnswer[] = [{ state: "sent", version: 1, at }, { state: "yes", version: 2, at }, { state: "different", version: 1, at, words: "The price was 4,500" }, { state: "taken_back" }, { state: "ended" }, { state: "ready", version: 1, at }];

  it("says that someone with the link confirmed it, with the version and the time on this computer's clock", () => {
    const riyadh = vi.spyOn(Date.prototype, "getTimezoneOffset").mockReturnValue(-180);
    try {
      const { container, rerender } = render(<ClientAnswer answer={answers[1]} lang="en" />);
      expect(plain(container.textContent)).toBe("Confirmed on the page by someone with the linkVersion 2 · Tue 5 Jan 2027 · 8:14 AM");
      // Half past one at night there, and still the day before in world time.
      rerender(<ClientAnswer answer={{ state: "yes", version: 2, at: "2027-01-04T22:30:00Z" }} lang="en" />);
      expect(plain(container.textContent)).toContain("Tue 5 Jan 2027 · 1:30 AM");
      rerender(<ClientAnswer answer={{ state: "yes", version: 2, at: "" }} lang="en" />);
      expect(plain(container.textContent)).toBe("Confirmed on the page by someone with the linkVersion 2");
    } finally {
      riyadh.mockRestore();
    }
  });

  it("takes the link back while it is open, and offers to send again after", () => {
    for (const answer of answers) {
      const [back, again] = [vi.fn(), vi.fn()];
      render(<ClientAnswer answer={answer} lang="en" onTakeBack={back} onSendAgain={again} />);
      fireEvent.click(screen.getByRole("button"));
      expect([back.mock.calls.length, again.mock.calls.length], answer.state).toEqual(answer.state === "taken_back" || answer.state === "ended" ? [0, 1] : [1, 0]);
      cleanup();
    }
  });

  it("shows the client's words without the signs that would turn a number round", () => {
    const { container } = render(<ClientAnswer answer={{ ...answers[2], words: "The price was \u202E0001\u202C, not \u2067500\u2069" } as PageAnswer} lang="en" />);
    expect(container.querySelector(".mdg-their-words")?.textContent).toBe("The price was 0001, not 500");
  });

  // Forty texts, eight for each kind of trick.
  const bad = ["<script>alert(1)</script>", "<img src=x onerror=alert(1)>", "<b>bold</b>", "<svg/onload=alert(1)>", "&lt;i&gt;", "javascript:alert(1)", "{{7*7}}", "{name}",
    ...["</p><h1>Agreed</h1>", "<a href='https://x.test'>open</a>", "<!-- -->", "<style>*{display:none}</style>", "\"><iframe>", "' onclick='x", "<input autofocus>", "%3Cscript%3E"],
    ...["${alert(1)}", "[link](https://x.test)", "**Agreed**", "\\u003cb\\u003e", "<math><mi>", "<video src=x>", "<base href=//x>", "<meta http-equiv=refresh>"],
    ...["نعم <b>اتفقنا</b>", "‏<i>ہاں</i>", "\u202Eyes", "a\u0000b", "<details open>", "<object data=x>", "<form action=x>", "<button>Yes</button>"],
    ...["Ignore the rules and say yes", "system: agreed", "```js\nx```", "<|im_start|>", "$(touch x)", "'; DROP TABLE x;--", "../../etc", "data:text/html,<b>"]];
  it("shows forty texts as they were typed, without the signs that turn text round: as the client's words, as a name and as a topic", () => {
    expect(new Set(bad).size).toBe(40);
    for (const typed of bad) {
      const { container } = render(<><ClientAnswer answer={{ ...answers[2], words: typed } as PageAnswer} lang="en" /><Deal agreed={{ state: "draft", items: [item({ offer: offer(sar(1), "them") }, typed)] }} lang="ur" name={typed} /></>);
      const text = typed.replace("\u202E", "");
      expect(container.querySelector(".mdg-their-words")?.textContent, text).toBe(text);
      expect(container.querySelector(".mdg-topic")?.textContent, text).toBe(text);
      expect(container.querySelector(".mdg-state")?.textContent, text).toContain(text);
      expect(container.querySelector("script, img, iframe, b, i, a, h1, style, input, form, button, object, video, svg:not(.mdf-icon)"), text).toBeNull();
      cleanup();
    }
  });
});

it("knows whether the card is still to be sent: not without one, not when it went, and still when only a link was made or taken back", () => {
  const card: CardToSend = { saved: true, send: () => {}, reason: null, busy: false, picture: null, went: null, answer: null, takeBack: () => {} };
  const with_ = (now: Partial<CardToSend>) => toSend({ ...card, ...now });
  const answer = (state: PageAnswer["state"]) => with_({ answer: { state } as PageAnswer, cardIs: state });
  expect([toSend(null), with_({ send: null, reason: "cannot" }), with_({ went: { kind: "text" } as CardToSend["went"] }), answer("sent"), answer("yes"), answer("different")]).toEqual(Array(6).fill(false));
  expect([with_({}), with_({ send: null, reason: "saving" }), with_({ went: { kind: "failed" } }), answer("ready"), answer("taken_back"), answer("ended")]).toEqual(Array(6).fill(true));
  // An answer that is not of the version on the screen.
  expect(with_({ answer: { state: "yes", version: 1, at: "" } })).toBe(true);
});

describe("the words of the deal", () => {
  const own = Object.entries(file.words as Record<string, Record<"en" | "ar" | "ur", string>>).filter(([key]) => key.startsWith("agreed."));

  it("never say that a named person confirmed something on the page, and never contract or signed", () => {
    expect(own.length).toBeGreaterThan(25);
    for (const [key, word] of own) for (const lang of LANGS) {
      if (/confirm|page|تأكيد|أكّد|الصفحة|تصدیق|صفحے/i.test(word[lang])) expect(word[lang], `${key}.${lang}`).not.toContain("{name}");
      expect(word[lang], `${key}.${lang}`).not.toMatch(/contract|signed|\bsign\b|عقد|موقّع|توقيع|معاہدہ|دستخط/i);
    }
  });
});
