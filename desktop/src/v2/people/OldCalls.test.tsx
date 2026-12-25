// Earlier calls on the Teach page (MM-15c): the price stands there first, nothing is read without a yes to that sum, what
// is read stays, and a recording with both voices on one microphone asks which one is you.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { People } from "./People";
import { PeopleError, type PeopleSource } from "./data";
import { LOOK_LATER_MS, LOOK_MS, usd, type OldCalls, type OldCallsWay } from "./useOldCalls";
import { SAMPLE_NOW, sampleSource } from "./sample";
import { ALL_LINES, type PeopleLang } from "./words";

const ZERO = { calls: 0, minutes: 0, usd: 0 };
const NONE: OldCalls = { price: ZERO, offer: null, creditsLeft: 4.1, leftOut: 0, done: 0, waiting: 0, asked: false, failed: [], waitsFor: null, ask: [], off: null };
const offered = (calls: number, minutes: number, usd: number): OldCalls => ({ ...NONE, price: { calls, minutes, usd }, offer: { calls, minutes, usd } });
const going = (done: number, waiting = 12 - done): OldCalls => ({ ...NONE, done, waiting, asked: true });
const TWELVE = offered(12, 381, 2.54);
const VOICES: OldCalls["ask"][number] = {
  callId: "c-1", name: "Visit in March", at: "2026-03-14T12:00:00Z", usd: 0,
  voices: [{ id: "A", lines: [{ text: "I send you the plan.", lang: "en" }] }, { id: "B", lines: [{ text: "پہلے قیمت بتا دیں۔", lang: "ur" }] }],
};

beforeEach(() => { vi.useFakeTimers(); });
afterEach(() => { cleanup(); vi.useRealTimers(); });

const settle = () => act(async () => { await vi.advanceTimersByTimeAsync(0); });
const pass = (ms: number) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });
const plain = (text: string | null) => (text ?? "").replace(/[\u200f\u2068\u2069]/g, "").replace(/\s+/g, " ").trim();

/** The Teach page of James with this way to his earlier calls. */
async function teach(way: Partial<OldCallsWay> | null, lang: PeopleLang = "en") {
  const fake = {
    look: vi.fn(async (): Promise<OldCalls | null> => TWELVE), read: vi.fn(async () => ({ dearer: false, calls: going(0) })),
    stop: vi.fn(async () => TWELVE), iAm: vi.fn(async () => NONE), ...way,
  } satisfies OldCallsWay;
  const base = sampleSource(lang);
  const teaching = vi.fn(base.teaching);
  const source: PeopleSource = { ...base, teaching, ...(way && { oldCalls: () => fake }) };
  render(<People lang={lang} source={source} start={{ page: "teach", id: "james" }} now={() => SAMPLE_NOW} />);
  await settle();
  await settle();
  return { fake, teaching };
}
const box = () => screen.getByRole("region", { name: "Earlier calls" });
const READ = /^Read .* for /;
const press = async (name: string | RegExp) => { fireEvent.click(screen.getByRole("button", { name })); await settle(); };

describe("the price first", () => {
  it("says how many calls, how many minutes, the sum and who pays it, and reads nothing by itself", async () => {
    const { fake } = await teach({});
    expect(plain(box().textContent)).toBe("12 earlier calls are not read yetMadad finds the prices, dates and promises in them, and reminds you in your next call."
      + "381 min · $2.54Read 12 calls for $2.54Paid from your AI credits: $4.10 left this month.");
    await pass(LOOK_LATER_MS * 3);
    expect(fake.read).not.toHaveBeenCalled();
    expect(fake.look).toHaveBeenCalledTimes(1);
  });

  it("sends what stood on the button, once for two quick presses", async () => {
    const { fake } = await teach({});
    const button = screen.getByRole("button", { name: "Read 12 calls for $2.54" });
    fireEvent.click(button);
    fireEvent.click(button);
    await settle();
    expect(fake.read.mock.calls).toEqual([[{ calls: 12, minutes: 381, usd: 2.54 }]]);
    expect(plain(box().textContent)).toContain("0 read, 12 waiting");
  });

  it("asks again with the new sum when the price changed, and never sends it by itself", async () => {
    const read = vi.fn<OldCallsWay["read"]>().mockResolvedValueOnce({ dearer: true, calls: offered(13, 420, 2.8) }).mockResolvedValueOnce({ dearer: false, calls: going(0, 13) });
    await teach({ read });
    await press(READ);
    expect(screen.getByText("The price changed, so nothing was read. This is the new one.")).toBeTruthy();
    await pass(LOOK_LATER_MS);
    expect(read).toHaveBeenCalledTimes(1);
    await press("Read 13 calls for $2.80");
    expect(read.mock.calls.map(([offer]) => offer.usd)).toEqual([2.54, 2.8]);
    expect(screen.queryByText(/^The price changed/)).toBeNull();
  });

  it("the button names only what the credits still pay, and says that the others follow", async () => {
    await teach({ look: async () => ({ ...TWELVE, offer: { calls: 8, minutes: 250, usd: 1.67 }, creditsLeft: 1.7, leftOut: 2 }) });
    expect(screen.getByRole("button", { name: "Read 8 calls for $1.67" })).toBeTruthy();
    expect(plain(box().textContent)).toContain("The newest ones first. The others can follow later. Paid from your AI credits: $1.70 left this month.2 uploaded recordings are left out");
  });

  it("offers nothing when not even one fits, or when nothing can be read, and says why", async () => {
    await teach({ look: async () => ({ ...TWELVE, offer: null, creditsLeft: 0.04 }) });
    expect(plain(box().textContent)).toContain("You have $0.04 of AI credits left this month. That is not enough for the newest call.");
    expect(within(box()).queryByRole("button")).toBeNull();
    cleanup();
    await teach({ look: async () => ({ ...TWELVE, offer: null, off: "ai_notes_off" }) });
    expect(plain(box().textContent)).toContain("AI notes are off for this project.");
    expect(within(box()).queryByRole("button")).toBeNull();
  });

  it("says that it did not work, and shows what is true then", async () => {
    const look = vi.fn<OldCallsWay["look"]>().mockResolvedValueOnce(TWELVE).mockResolvedValue(going(1));
    await teach({ look, read: async () => { throw new PeopleError("offline"); } });
    await press(READ);
    expect(screen.getByText(ALL_LINES.offlineNotSaved[0])).toBeTruthy();
    expect(plain(box().textContent)).toContain("1 read, 11 waiting");
  });

  it("draws nothing when there is nothing to read, no way to them, or no right to them", async () => {
    const nothing = () => expect(screen.queryByRole("region", { name: "Earlier calls" })).toBeNull();
    await teach({ look: async () => ({ ...NONE, done: 4, leftOut: 1 }) });
    nothing();
    cleanup();
    await teach(null);
    nothing();
    for (const look of [vi.fn(async (): Promise<OldCalls | null> => { throw new PeopleError("feature_not_in_plan"); }), vi.fn(async (): Promise<OldCalls | null> => null)]) {
      cleanup();
      await teach({ look });
      await pass(LOOK_LATER_MS * 3);
      expect(look).toHaveBeenCalledTimes(1);
      nothing();
    }
  });

  it("looks once more when the first look did not get through", async () => {
    const look = vi.fn<OldCallsWay["look"]>().mockRejectedValueOnce(new PeopleError("offline")).mockResolvedValue(TWELVE);
    await teach({ look });
    expect(screen.queryByRole("region", { name: "Earlier calls" })).toBeNull();
    await pass(LOOK_MS);
    expect(box()).toBeTruthy();
  });
});

describe("while they are read", () => {
  it("shows how far it is, asks for the facts again when one more is read, and says when all are", async () => {
    const look = vi.fn<OldCallsWay["look"]>().mockResolvedValueOnce(going(3)).mockResolvedValueOnce(going(3)).mockResolvedValueOnce(going(4)).mockResolvedValue({ ...NONE, done: 12 });
    const { teaching } = await teach({ look });
    const bar = () => within(box()).getByRole("progressbar").getAttribute("aria-valuetext");
    expect(bar()).toBe("3 read, 9 waiting");
    const before = teaching.mock.calls.length;
    await pass(LOOK_MS);
    expect(teaching.mock.calls.length).toBe(before);
    await pass(LOOK_MS);
    expect(bar()).toBe("4 read, 8 waiting");
    expect(teaching.mock.calls.length).toBe(before + 1);
    await pass(LOOK_MS);
    expect(plain(box().textContent)).toBe("12 earlier calls are read");
    expect(teaching.mock.calls.length).toBe(before + 2);
    await pass(LOOK_LATER_MS * 3);
    expect(look).toHaveBeenCalledTimes(4);
  });

  it("a call that has just ended waits too: the offer stays, and the page still looks again", async () => {
    const look = vi.fn(async () => ({ ...TWELVE, waiting: 1 }));
    await teach({ look });
    expect(screen.getByRole("button", { name: READ })).toBeTruthy();
    await pass(LOOK_MS);
    expect(look).toHaveBeenCalledTimes(2);
    cleanup();
    // Too few credits for an offer: still nobody said yes, so nothing is "being read" that Stop could stop.
    await teach({ look: async () => ({ ...TWELVE, offer: null, waiting: 1, creditsLeft: 0.01 }) });
    expect(plain(box().textContent)).toContain("You have $0.01 of AI credits left");
    expect(within(box()).queryByRole("button", { name: "Stop" })).toBeNull();
  });

  it("follows the last one to its end without a Stop, and never calls a new call an earlier one", async () => {
    await teach({ look: vi.fn<OldCallsWay["look"]>().mockResolvedValueOnce(going(11, 1)).mockResolvedValue({ ...NONE, done: 11, waiting: 1 }) });
    await pass(LOOK_MS);
    expect(within(box()).getByRole("progressbar").getAttribute("aria-valuetext")).toBe("11 read, 1 waiting");
    expect(within(box()).queryByRole("button", { name: "Stop" })).toBeNull();
    cleanup();
    await teach({ look: async () => ({ ...NONE, done: 11, waiting: 1 }) });
    expect(screen.queryByRole("region", { name: "Earlier calls" })).toBeNull();
  });

  it("stops when the person says so: what was read stays, and the rest is offered for its own sum", async () => {
    const stop = vi.fn(async () => ({ ...offered(9, 290, 1.94), done: 3 }));
    await teach({ look: async () => going(3), stop });
    await press("Stop");
    expect(stop).toHaveBeenCalledTimes(1);
    expect(screen.getByText("Stopped. What was read stays.")).toBeTruthy();
    expect(screen.getByRole("button", { name: "Read 9 calls for $1.94" })).toBeTruthy();
  });

  it("a slow look that comes after Stop does not put the reading back", async () => {
    let late: (calls: OldCalls) => void = () => undefined;
    const look = vi.fn<OldCallsWay["look"]>().mockResolvedValueOnce(going(3)).mockImplementationOnce(() => new Promise((done) => { late = done; }));
    await teach({ look });
    await pass(LOOK_MS);
    await press("Stop");
    await act(async () => { late(going(4)); });
    expect(plain(box().textContent)).toContain("Stopped.");
  });

  it("a look that is due while a press waits for its answer does not take that answer away", async () => {
    let answer: (calls: OldCalls) => void = () => undefined;
    const look = vi.fn(async () => ({ ...going(3), ask: [VOICES] }));
    await teach({ look, iAm: () => new Promise((done) => { answer = done; }) });
    await press("Not sure");
    await pass(LOOK_MS);
    expect(look).toHaveBeenCalledTimes(1);
    await act(async () => { answer(going(3)); });
    expect(screen.queryByRole("group", { name: "Which one is you?" })).toBeNull();
    await pass(LOOK_MS);
    expect(look).toHaveBeenCalledTimes(2);
  });

  it("says what they wait for when it is not simply their turn", async () => {
    for (const [more, words] of [[{ waitsFor: "credits" }, /AI credits for this month are used up/], [{ waitsFor: "ai" }, /wait and are tried again/], [{ off: "ai_notes_off" }, /AI notes are off/]] as const) {
      await teach({ look: async () => ({ ...going(3), ...more }) });
      expect(within(box()).getByText(words)).toBeTruthy();
      expect(within(box()).getByRole("button", { name: "Stop" })).toBeTruthy();
      cleanup();
    }
  });

  it("says in plain words which were not read, also when all others are", async () => {
    await teach({ look: async () => ({ ...NONE, done: 9, failed: [{ why: "refused", calls: 2 }, { why: "try_again", calls: 1 }] }) });
    expect(plain(box().textContent)).toBe("9 earlier calls are read2 calls could not be read: the AI did not accept their words.1 call could not be read. You can try it again.");
  });
});

describe("which one is you?", () => {
  it("shows a few words of each voice in their own language, and the answer is that voice", async () => {
    const { fake } = await teach({ look: async () => ({ ...going(3), ask: [VOICES] }) });
    const ask = screen.getByRole("group", { name: "Which one is you?" });
    expect(plain(ask.textContent)).toContain("Visit in March · Sat 14 Mar 2026");
    const urdu = within(ask).getByRole("button", { name: /پہلے قیمت/ });
    expect(urdu.querySelector("[lang=ur]")?.getAttribute("dir")).toBe("rtl");
    expect(plain(ask.textContent)).toContain("Until you say so, nothing in this call counts as agreed.Not sure");
    fireEvent.click(urdu);
    await settle();
    expect(fake.iAm.mock.calls).toEqual([[VOICES, "B"]]);
    expect(screen.queryByRole("group", { name: "Which one is you?" })).toBeNull();
  });

  it("“Not sure” is an answer, and the next recording is asked for", async () => {
    const second = { ...VOICES, callId: "c-2", name: "Visit in April" };
    const { fake } = await teach({ look: async () => ({ ...NONE, ask: [VOICES, second] }), iAm: vi.fn(async () => ({ ...NONE, ask: [second] })) });
    expect(screen.getAllByRole("group", { name: "Which one is you?" })).toHaveLength(1);
    await press("Not sure");
    expect(fake.iAm.mock.calls).toEqual([[VOICES, null]]);
    expect(screen.getByText("Visit in April")).toBeTruthy();
  });

  it("names the sum on each voice when the call is read again for it, and that sum goes with the answer", async () => {
    const paid = { ...VOICES, usd: 0.2 };
    const { fake } = await teach({ look: async () => ({ ...NONE, ask: [paid] }) });
    const ask = screen.getByRole("group", { name: "Which one is you?" });
    expect(within(ask).getAllByRole("button").map((button) => plain(button.textContent))).toEqual([
      "This is me · read again for $0.20“I send you the plan.”", "This is me · read again for $0.20“پہلے قیمت بتا دیں۔”", "Not sure",
    ]);
    expect(ask.textContent).toContain("Until you say so, nothing in this call counts as agreed. If you choose a voice, it is read once more.Not sure");
    await press(/I send you the plan/);
    expect(fake.iAm.mock.calls).toEqual([[paid, "A"]]);
  });

  it("names no sum where the answer costs nothing", async () => {
    await teach({ look: async () => ({ ...going(3), ask: [VOICES] }) });
    expect(screen.getByRole("group", { name: "Which one is you?" }).textContent).not.toMatch(/\$|read again|read once more/);
  });

  it("stays when the answer was not saved", async () => {
    await teach({ look: async () => ({ ...NONE, ask: [VOICES] }), iAm: async () => { throw new PeopleError("offline"); } });
    await press("Not sure");
    expect(screen.getByRole("group", { name: "Which one is you?" })).toBeTruthy();
    expect(screen.getByText(ALL_LINES.offlineNotSaved[0])).toBeTruthy();
  });
});

it("the sum is written the same way in every language", async () => {
  expect([usd(0.01), usd(2.5), usd(12)]).toEqual(["$0.01", "$2.50", "$12.00"]);
  for (const [lang, name] of [["ar", "المكالمات السابقة"], ["ur", "پہلے کی کالز"]] as const) {
    await teach({}, lang);
    expect(plain(screen.getByRole("region", { name }).textContent)).toContain("$2.54");
    cleanup();
  }
});
