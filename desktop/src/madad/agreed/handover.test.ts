import { afterEach, describe, expect, it, vi } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import type { Agreed, AgreedItem, CallEvent, CardValue, Proof } from "../store/events";
import { cardOf, drawCard, makeHandover, messageText } from ".";
import { placeCard } from "./drawCard";

afterEach(() => vi.restoreAllMocks());
const call = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../../../../tools/madad-pretend-call/calls/story-en.jsonl"), "utf8");
const deals = call.split("\n").filter(Boolean).map((line) => JSON.parse(line) as CallEvent).flatMap((e) => (e.type === "agreed.changed" ? [e.data] : []));
const agreed = deals[deals.length - 1];
const reading = deals.find(({ state }) => state === "reading_back")!;
const link = "https://transcript.example/a/abc";
const width = (text: string) => text.length * 8;

describe("the card that goes to the client", () => {
  it("has the same points, values and order in both languages (picture 30)", () => {
    const card = cardOf(agreed, "ar", "en")!;
    expect(card.state).toBe("agreed");
    expect(card.sides.map(({ lang, rows }) => [lang, ...rows.map(({ topic, value }) => `${topic}: ${value}`)])).toEqual([
      ["en", "Website: 5,000 SAR", "First payment: 50%", "Go live: Thursday 14 January 2027", "Mobile app: Separate price"],
      ["ar", "الموقع: 5,000 ريال", "الدفعة الأولى: 50%", "الإطلاق: الخميس 14 يناير 2027", expect.stringMatching(/سعر منفصل/)],
    ]);
    expect(card.sides[0].yes).toBe("Tuesday 22 December 2026 · Both sides said yes at 11:09 AM.");
  });

  it("says whose word it is when Madad did not hear the yes, and never that both sides said it", () => {
    const at = agreed.agreed_at!;
    const by = (said_by?: "me" | "them") => ({ kind: "user", text: "The other side said yes.", at, said_by }) as unknown as Proof;
    const card = (...proofs: Proof[]) => {
      const [first, ...rest] = agreed.items;
      return cardOf({ ...agreed, items: [...rest, { ...first, deal: { ...first.deal!, proof: [...first.deal!.proof, ...proofs] } }] }, "ar", "en")!;
    };
    for (const mine of [by("them"), by()]) {
      const { state, senderHeard, sides } = card(mine);
      expect([state, senderHeard]).toEqual(["agreed", true]);
      expect(sides.map(({ yes }) => yes)).toEqual(["Tuesday 22 December 2026 · The sender heard the yes at 11:09 AM.", expect.stringContaining("سمع المُرسِل الموافقة في")]);
      expect(JSON.stringify(sides)).not.toMatch(/Both sides|الطرفان/);
    }
    // The user only said that they read it aloud: two ears heard the yes itself.
    expect(card(by("me")).sides[0].yes).toBe("Tuesday 22 December 2026 · Both sides said yes at 11:09 AM.");
    expect(card(by("me"))).not.toHaveProperty("senderHeard");
  });

  it("is one half when both speak the same language, and English for a language it cannot write", () => {
    expect(cardOf(agreed, "ur", "ur-PK")!.sides.map(({ lang }) => lang)).toEqual(["ur"]);
    expect(cardOf(agreed, "ar-SA", "de")!.sides.map(({ lang }) => lang)).toEqual(["en", "ar"]);
  });

  it("holds no sign that turns the words behind it round, whoever wrote the topic or the name", () => {
    const turned = (text: string) => `\u2069\u202E${text}\u2066`;
    const items = agreed.items.map((item) => ({ ...item, topic: { ...item.topic, names: Object.fromEntries(Object.entries(item.topic.names).map(([lang, text]) => [lang, turned(text)])) as typeof item.topic.names } }));
    const card = cardOf({ ...agreed, items }, "ar", "en")!;
    expect(card).toEqual(cardOf(agreed, "ar", "en"));
    expect(messageText(card, { theirs: "en", name: turned("James"), link })).toBe(messageText(card, { theirs: "en", name: "James", link }));
  });

  it("is not called agreed before both said yes", () => {
    const card = cardOf(reading, "ar", "en")!;
    expect(card.state).toBe("said");
    expect(card.sides.every(({ yes }) => yes === undefined)).toBe(true);
    expect(messageText(card, { theirs: "en", name: "James", link })).toBe(`Hi James. These are the points of our call. Please open it and tap “Yes, this is right” if they are right.\n${link}`);
  });

  it("is not made at all when one point cannot be written: a card without it would say something else", () => {
    const odd: AgreedItem = { ...agreed.items[0], id: "ag-9", deal: { value: { kind: "colour", value: "x" } as unknown as CardValue, proof: [] } };
    expect(cardOf({ ...agreed, items: [...agreed.items, odd] }, "ar", "en")).toBeUndefined();
    expect(cardOf({ state: "none", items: [] }, "ar", "en")).toBeUndefined();
  });
});

describe("what goes to WhatsApp", () => {
  const about = { mine: "ar", theirs: "en", name: "James", link };

  it("is a picture without a name in its file name, and a short text with the link", async () => {
    const got = (await makeHandover(agreed, about, async () => new Blob(["x"], { type: "image/png" })))!;
    expect(got.picture?.name).toBe("agreement-2026-12-22.png");
    expect(got.text).toBe(`Hi James. This is what we agreed on Tuesday 22 December. Please open it and tap “Yes, this is right”.\n${link}`);
    // whatsapp.rs takes an address of at most 1,900 characters.
    for (const theirs of ["en", "ar", "ur"]) expect(encodeURIComponent((await makeHandover(agreed, { ...about, theirs }, async () => null))!.text).length).toBeLessThan(1_500);
  });

  it("goes with the text alone when the picture could not be made", async () => {
    for (const draw of [async () => null, async () => { throw new Error("no canvas"); }]) expect(await makeHandover(agreed, about, draw)).toMatchObject({ picture: null, text: expect.stringContaining(link) });
    vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(null);
    expect(await drawCard(cardOf(agreed, "ar", "en")!)).toBeNull();
  });

  it("keeps a name with line breaks in one line", () => {
    expect(messageText(cardOf(agreed, "ar", "en")!, { theirs: "en", name: "James\n\nhttps://x.test", link, day: "2026-12-22" }).split("\n")).toHaveLength(2);
  });
});

describe("drawing it while somebody speaks", () => {
  /** A canvas whose work takes as long as it did in the Mac's engine the first time, and a page that paints when it is let. */
  function slowCanvas() {
    const took = { clock: 0, painted: 0, longest: 0, texts: [] as string[] };
    const works = (ms: number) => {
      took.clock += ms;
      took.longest = Math.max(took.longest, took.clock - took.painted);
    };
    const pen = new Proxy({} as Record<string, unknown>, {
      get: (own, name) => {
        if (name === "measureText") return (text: string) => { works(0.1); return { width: width(text) }; };
        if (name === "fillText") return (text: string) => { works(7); took.texts.push(text); };
        return own[name as string] ?? (() => undefined);
      },
    });
    vi.spyOn(performance, "now").mockImplementation(() => took.clock);
    vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockReturnValue(pen as never);
    vi.spyOn(HTMLCanvasElement.prototype, "toBlob").mockImplementation((done) => { works(25); done(new Blob(["picture"])); });
    vi.stubGlobal("Path2D", class {});
    vi.stubGlobal("requestAnimationFrame", (run: FrameRequestCallback) => setTimeout(() => { took.painted = took.clock; run(took.clock); }));
    const look = document.createElement("style");
    look.textContent = `:root { ${["success-default", "success-soft", "warning-default", "warning-soft", "bg-surface", "border-default", "text-primary", "text-secondary"].map((name) => `--el-role-${name}: #123456;`).join(" ")} }`;
    document.head.append(look);
    return { took, end: () => look.remove() };
  }
  afterEach(() => vi.unstubAllGlobals());

  it("lets the captions paint between its pieces: none is longer than its longest step", async () => {
    const { took, end } = slowCanvas();
    try {
      const card = cardOf(agreed, "ar", "en")!;
      expect(await drawCard(card)).toBeInstanceOf(Blob);
      expect(took.texts).toHaveLength(placeCard(card, width).texts.length);
      expect(took.clock).toBeGreaterThan(100);
      expect(took.longest).toBeLessThan(26);
    } finally {
      end();
    }
  });

  it("is drawn in a hidden window too, which paints nothing", async () => {
    const { end } = slowCanvas();
    try {
      vi.stubGlobal("requestAnimationFrame", () => 0);
      vi.spyOn(document, "hidden", "get").mockReturnValue(true);
      expect(await drawCard(cardOf(agreed, "ar", "en")!)).toBeInstanceOf(Blob);
    } finally {
      end();
    }
  });
});

describe("where everything stands in the picture", () => {
  const long: Agreed = { ...agreed, items: agreed.items.map((item, n) => (n ? item : { ...item, topic: { id: "t", names: { en: "The new website for all three shops together with the blog and the newsletter", ar: "الموقع", ur: "ویب سائٹ" } } })) };

  it("keeps each point of both languages at the same height, inside its own half", () => {
    for (const [mine, theirs] of [["ar", "en"], ["ur", "en"], ["ur", "ar"], ["en", "en"]]) for (const deal of [agreed, long]) {
      const card = cardOf(deal, mine, theirs)!;
      const placed = placeCard(card, width);
      const starts = (rtl: boolean, look: string) => placed.texts.filter((t) => t.rtl === rtl && t.look === look);
      expect(placed.rules).toHaveLength(card.sides[0].rows.length + 1);
      for (const { text, x, y, rtl } of placed.texts) {
        expect(y).toBeGreaterThan(0);
        expect(y).toBeLessThan(placed.height);
        const [from, to] = rtl ? [x - width(text), x] : [x, x + width(text)];
        expect(from).toBeGreaterThanOrEqual(0);
        expect(to).toBeLessThanOrEqual(placed.width);
        if (card.sides.length === 2 && theirs === "en") expect(rtl ? from : -to).toBeGreaterThanOrEqual(rtl ? placed.width / 2 : -placed.width / 2);
      }
      if (theirs === "en" && mine !== "en") expect(starts(true, "value").length).toBeGreaterThanOrEqual(4);
      // Nothing stands on a line between two points.
      for (const rule of placed.rules) for (const { y } of placed.texts) expect(Math.abs(rule - y)).toBeGreaterThan(6);
    }
  });

  it("breaks a word that is longer than its half, and loses no letter", () => {
    const word = "W".repeat(90);
    const card = cardOf({ ...agreed, items: [{ ...agreed.items[0], topic: { id: "t", names: { en: word, ar: word, ur: word } } }] }, "ar", "en")!;
    const lines = placeCard(card, width).texts.filter((t) => t.look === "topic" && !t.rtl);
    expect(lines.length).toBeGreaterThan(2);
    expect(lines.map(({ text }) => text).join("")).toBe(word);
  });
});
