// Who the call is with, the page before it from the file our user picked, and the page after it, as the real window has them.
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { callsOf, resetTauriMock, respondWith } from "../../test/tauri";
import type { Agreed, CallState } from "../store/events";
import { LineStoreProvider, useCall } from "../store/hooks";
import { createLineStore } from "../store/lineStore";
import { callState } from "../store/testCall";
import { word, type WindowLang } from "../words";
import { seenBy } from "./After";
import { AfterOf } from "./afterLive";
import { LiveBefore, NO_CALL_MS } from "./live";
import { NAMES_AGAIN_MS, FileOf, peopleFrom, WHO_MS } from "./pickLive";
import { AFTER_EVERY_MS } from "./useAfter";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);

const PEOPLE = [
  { id: "p-james", name: "James · Harbor Foods", kind: "client" },
  { id: "p-sara", name: "Sara", kind: null },
  { id: "p-site", name: "Website", kind: "team" },
];
const topic = (en: string) => ({ id: en, kind: "price", names: { en, ar: en, ur: en } });
const proof = [{ kind: "call", recording_id: "r-1", start_ms: 1000, end_ms: 2000, at: "2026-12-01T10:00:00+03:00", quote: "Yes", quote_lang: "en", said_by: "them", playable: true }];
const BEFORE = {
  file: { id: "p-james", name: "James · Harbor Foods", kind: "client" }, where: null, where_guess: null, where_ask: true, read: { done: 2, of: 2 }, counts: { calls: 6, voice_notes: 1, documents: 3 },
  last_agreed: { id: "f-1", topic: topic("Website"), by: "them", value: { kind: "amount", value: 5000, unit: "SAR" }, proof },
  open: [{ what: "yes_waits", id: "f-2", topic: topic("Logo"), by: "me", yes_by: "them", value: { kind: "amount", value: 900, unit: "SAR" }, proof }],
};
const AFTER = {
  kept: true, state: "ready", file: null as { id: string; name: string; kind: string | null } | null, steps: [], open: [],
  learned: [{ id: "f-3", topic: topic("Website"), kind: "price", by: "me", yes_by: "them", value: { kind: "amount", value: 5000, unit: "SAR" }, status: "accepted", proof }],
};
/** What the core answers; a function sees what it was asked. */
const respondAll = (answers: Record<string, unknown>) => { for (const [command, answer] of Object.entries(answers)) respondWith(command, typeof answer === "function" ? (answer as (args: unknown) => unknown) : () => answer); };
const refusal = (code: string, status?: number) => { throw Object.assign(new Error(code), { code, status }); };

beforeEach(() => {
  vi.useFakeTimers({ now: new Date(2026, 11, 18, 12) });
  resetTauriMock();
  respondAll({
    call_goal: "", call_goal_set: undefined, madad_picked: null, madad_pick: undefined, madad_people: PEOPLE, madad_who: { files: [], more: false },
    madad_before: BEFORE, madad_where: { choices: { cities: [{ id: "karachi", country: "PK", names: { en: "Karachi", ar: "كراتشي", ur: "کراچی" } }], countries: [{ id: "PK", names: { en: "Pakistan", ar: "باكستان", ur: "پاکستان" } }] } },
    madad_where_set: undefined, madad_answer: undefined, madad_after: AFTER, madad_filing: null, madad_file_now: true,
  });
});
afterEach(() => { cleanup(); vi.useRealTimers(); });

const text = () => document.body.textContent ?? "";
const pass = (ms = 0) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });
const press = async (name: string | RegExp) => { fireEvent.click(screen.getByRole("button", { name })); await pass(); };
const options = () => screen.queryAllByRole("option").map((one) => one.textContent);

function open(lang: WindowLang = "en") {
  let paint = () => {};
  let seq = 0;
  const store = createLineStore({ clock: { now: () => 0, later: () => {}, frame: (run) => { paint = run; } } });
  const Page = () => {
    const call = useCall();
    const over = call.state?.state === "after";
    return (
      <FileOf lang={lang} assistant="Madad" state={call.state} runs={call.state?.state === "live"}>{(who) => (
        <AfterOf lang={lang} assistant="Madad" call={call} them={who.file?.called ?? ""} over={over} privacy="private">{(after) => (
          <>
            <header>{who.file?.name ?? "No file"}</header>
            <output>{who.facts && [who.facts.about, ...who.facts.facts.map(({ about, value, state }) => `${about} · ${value} · ${state}`)].join(" | ")}</output>
            <aside>{who.picker(() => {})}</aside>
            <main>{after ? after.page("row", <b>The way to the client</b>) : over ? "the lines of the call" : <LiveBefore lang={lang} assistant="Madad" file={who.file} looks={who.looks} onPick={() => {}} onGone={who.forget} privacy="private" />}</main>
          </>
        )}</AfterOf>
      )}</FileOf>
    );
  };
  render(<LineStoreProvider value={store}><Page /></LineStoreProvider>);
  const say = (state: Partial<CallState>, call = "c_1", agreed?: Agreed) => act(async () => {
    store.push({ v: 1, seq: ++seq, type: "call.state", call, at_ms: 0, data: { ...callState, ...state } });
    if (agreed) store.push({ v: 1, seq: ++seq, type: "agreed.changed", call, at_ms: 0, data: agreed });
    paint();
    await vi.advanceTimersByTimeAsync(0);
  });
  return { say, next: () => { seq = 0; } };
}
const header = () => document.querySelector("header")!.textContent;
const main = () => document.querySelector("main")!.textContent!;

describe("who the call is with", () => {
  it("is asked with at most two suggestions first, each with its reason, and everybody once", () => {
    const why = (id: string, reason: string) => ({ ...PEOPLE.find((one) => one.id === id)!, why: reason });
    const list = peopleFrom(PEOPLE, { files: [why("p-sara", "name"), why("p-site", "title"), why("p-james", "last")] }, "en");
    expect(list.map(({ id, about }) => [id, about])).toEqual([["p-sara", "Same name as in this call. Is it them?"], ["p-site", "Named in the title of the meeting"], ["p-james", undefined]]);
    // A reason of a newer server says nothing instead of something wrong.
    expect(peopleFrom(PEOPLE, { files: [why("p-sara", "face")] }, "en")[0].about).toBeUndefined();
  });

  it("shows nothing of a file before our user picked it, also when only one is suggested", async () => {
    respondAll({ madad_who: { files: [{ ...PEOPLE[1], why: "name" }], more: false } });
    open();
    await pass(NO_CALL_MS);
    expect(options()[0]).toContain("Sara");
    expect(header()).toBe("No file");
    expect(main()).not.toContain("Sara");
    expect([callsOf("madad_before"), callsOf("madad_where"), callsOf("madad_pick")]).toEqual([[], [], []]);
  });

  it("asks for the names again when they did not come", async () => {
    respondAll({ madad_picked: "p-james", madad_people: () => refusal("offline") });
    open();
    await pass(NO_CALL_MS);
    expect(header()).toBe("No file");
    respondAll({ madad_people: PEOPLE });
    await pass(NAMES_AGAIN_MS);
    expect(header()).toBe("James · Harbor Foods");
  });

  it("waits in the core before a call, goes to the call that runs, and stays in its place in between", async () => {
    const { say } = open();
    await pass(NO_CALL_MS);
    fireEvent.click(screen.getAllByRole("option")[0]);
    await pass();
    expect(callsOf("madad_pick")).toEqual([{ call: null, file: "p-james" }]);
    expect(header()).toBe("James · Harbor Foods");
    await say({ state: "live" });
    expect(header(), "the core has not said it yet").toBe("James · Harbor Foods");
    await say({ state: "live", file_id: "p-james" });
    fireEvent.click(screen.getAllByRole("option").find((one) => one.textContent!.includes("Sara"))!);
    await pass();
    expect(callsOf("madad_pick").at(-1)).toEqual({ call: "c_1", file: "p-sara" });
    expect(header(), "only the core's answer changes it").toBe("James · Harbor Foods");
    await say({ state: "live", file_id: "p-sara" });
    expect(header()).toBe("Sara");
    // Nobody: the pick that waited before does not come back.
    await press("No file");
    await say({ state: "live", file_id: undefined });
    expect(header()).toBe("No file");
  });

  it("has its facts for the head and the side panel, before the call and during it, from one question", async () => {
    const { say } = open();
    const facts = () => document.querySelector("output")!.textContent;
    await pass(NO_CALL_MS);
    expect(facts()).toBe("");
    fireEvent.click(screen.getAllByRole("option")[0]);
    await pass();
    const all = "Client · 6 calls · 1 voice note · 3 documents | Website · 5,000 SAR · Agreed 1 Dec | Logo · 900 SAR · Waiting";
    expect(facts()).toBe(all);
    await say({ state: "live", file_id: "p-james" });
    expect(facts()).toBe(all);
    expect(callsOf("madad_before")).toHaveLength(1);
    await say({ state: "live", file_id: undefined });
    expect(facts()).toBe("");
  });

  it("is still there when the window is opened again", async () => {
    respondAll({ madad_picked: "p-sara" });
    open();
    await pass(NO_CALL_MS);
    expect(header()).toBe("Sara");
  });

  it("says that the list is coming, that it did not come, and that a choice did not arrive", async () => {
    respondAll({ madad_people: () => refusal("offline") });
    open();
    expect(text()).toContain("The list is coming");
    await pass();
    expect(screen.getByRole("alert").textContent).toBe("The list did not come.");
    expect(text()).not.toContain("No people or projects yet");
    respondAll({ madad_people: PEOPLE, madad_pick: () => refusal("call_over") });
    await press("Try again");
    expect(options()).toHaveLength(3);
    fireEvent.click(screen.getAllByRole("option")[0]);
    await pass();
    expect(screen.getByRole("alert").textContent).toBe("Not saved. Please try again.");
    expect(header()).toBe("No file");
  });

  it("adds somebody new and picks them, once for each press, and says why it could not", async () => {
    respondAll({ madad_people: [], madad_person_new: () => refusal("offline") });
    open();
    await pass(NO_CALL_MS);
    expect(text()).toContain("No people or projects yet");
    const type = (value: string) => fireEvent.change(screen.getByRole("combobox"), { target: { value } });
    type(" Omar ");
    await press("Add “Omar”");
    expect(screen.getByRole("alert").textContent).toBe("Not saved. Please try again.");
    // An archived one is not in the list, but the server knows it.
    respondAll({ madad_person_new: () => refusal("validation_failed", 422) });
    await press("Add “Omar”");
    expect(screen.getByRole("alert").textContent).toBe("You already have “Omar”.");
    let made = (_: unknown) => {};
    respondAll({ madad_person_new: () => new Promise((done) => { made = done; }) });
    await press("Add “Omar”");
    await press("Add “Omar”");
    made({ id: "p-omar", name: "Omar", kind: null });
    await pass();
    expect(callsOf("madad_person_new")).toEqual([{ name: "Omar" }, { name: "Omar" }, { name: "Omar" }]);
    expect(callsOf("madad_pick")).toEqual([{ call: null, file: "p-omar" }]);
    expect(header()).toBe("Omar");
  });

  it("does not wait long for the suggestions, and one that comes late moves nothing", async () => {
    let answer = (_: unknown) => {};
    respondAll({ madad_who: () => new Promise((done) => { answer = done; }) });
    open();
    await pass(WHO_MS - 1);
    expect(options()).toEqual([]);
    await pass(1);
    const list = options();
    expect(list).toHaveLength(3);
    answer({ files: [{ ...PEOPLE[2], why: "title" }] });
    await pass();
    expect(options()).toEqual(list);
  });
});

describe("the page before a call, from the picked file", () => {
  const picked = async (lang: WindowLang = "en") => {
    respondAll({ madad_picked: "p-james" });
    const page = open(lang);
    await pass(NO_CALL_MS);
    await pass();
    return page;
  };

  it("says what was agreed last and what is still open, and asks about a yes that waits", async () => {
    await picked();
    expect(main()).toContain("Before you talk to James");
    expect(main()).toContain("Website: 5,000 SAR");
    expect(main()).toContain("James said yes");
    expect(main()).not.toMatch(/\bagreed to\b|preparing/i);
    await press(/^Right: /);
    expect(callsOf("madad_answer")).toEqual([{ fact: "f-2", answer: { answer: "right" } }]);
    expect(callsOf("madad_before"), "and looks again").toHaveLength(2);
  });

  it.each(["en", "ar", "ur"] as const)("leads from the question about something that nobody has looked at to the person's page, where it was said, in %s", async (lang) => {
    const unseen = { ...BEFORE.open[0], id: "f-9", what: "offer", by: "them", checked: false };
    respondAll({ madad_before: { ...BEFORE, open: [unseen] }, madad_open_file: undefined });
    open(lang);
    await pass(NO_CALL_MS);
    fireEvent.click(screen.getByRole("option", { name: /James/ }));
    await pass();
    await press(new RegExp(`^${word("fact.notChecked", lang)}`));
    expect(callsOf("madad_open_file")).toEqual([]);
    await press(new RegExp(`^${word("L.openFile", lang)}: .+`));
    expect(callsOf("madad_open_file")).toEqual([{ file: "p-james" }]);
  });

  it("looks again while the sentences are being written, and then no more", async () => {
    const items = [{ id: "s0", lang: "en", text: "Will the logo payment come by 27 December?", meaning: { ar: "x", ur: "x" } }];
    respondAll({ madad_before: { ...BEFORE, sentences: { state: "writing", items: [] } } });
    await picked();
    expect(main()).toContain("Madad is preparing sentences for this call.");
    const looks = callsOf("madad_before").length;
    respondAll({ madad_before: { ...BEFORE, sentences: { state: "ready", items } } });
    await pass(AFTER_EVERY_MS);
    expect(main()).toContain(items[0].text);
    expect(main()).not.toContain("preparing");
    await pass(5 * AFTER_EVERY_MS);
    expect(callsOf("madad_before")).toHaveLength(looks + 1);
  });

  it("asks which of two prices is right before anything else, and it goes with the answer; it comes back when that was not kept", async () => {
    const price = (id: string, value: number) => ({ id, topic: topic("Website"), value: { kind: "amount", value, unit: "SAR" }, proof });
    const which = { topic_id: "t-1", topic: topic("Website"), facts: [price("f-9", 4500), price("f-1", 5000)] };
    const asks = () => main().includes("Two prices. Which one is right?");
    respondAll({ madad_before: { ...BEFORE, which }, madad_which: () => refusal("offline") });
    await picked();
    expect([asks(), screen.queryByRole("button", { name: /^Right: / })]).toEqual([true, null]);
    await pass(1000);
    await press(/^4,500 SAR/);
    expect(callsOf("madad_which")).toEqual([{ topic: "t-1", fact: "f-9" }]);
    expect(asks(), "it was not kept").toBe(true);
    respondAll({ madad_which: undefined });
    await pass(1000);
    await press("Later");
    expect(callsOf("madad_which")[1]).toEqual({ topic: "t-1", fact: null });
    expect(asks(), "also while the page still has the look from before").toBe(false);
    expect(screen.getByRole("button", { name: /^Right: / })).toBeTruthy();
    const other = { ...which, facts: [price("f-8", 4000), which.facts[1]] };
    respondAll({ madad_before: { ...BEFORE, which: other } });
    await pass(1000);
    await press(/^Right: /);
    expect(asks(), "two other values are another question").toBe(true);
  });

  it("asks where the person is, and the question goes with the answer; it comes back when that was not kept", async () => {
    respondAll({ madad_before: { ...BEFORE, open: [], where_guess: { country: "PK", city: "karachi", country_names: { en: "Pakistan", ar: "باكستان", ur: "پاکستان" }, city_names: { en: "Karachi", ar: "كراتشي", ur: "کراچی" } } } });
    await picked();
    expect(main()).toContain("Karachi, Pakistan");
    respondAll({ madad_where_set: () => refusal("offline") });
    await press("Yes");
    expect(callsOf("madad_where_set")).toEqual([{ file: "p-james", country: "PK", city: "karachi" }]);
    expect(main()).toContain("Karachi, Pakistan");
    respondAll({ madad_where_set: undefined, madad_before: { ...BEFORE, open: [], where_ask: false, where: { country: "PK", city: "karachi", tz: "Asia/Karachi", country_names: { en: "Pakistan", ar: "باكستان", ur: "پاکستان" }, city_names: { en: "Karachi", ar: "كراتشي", ur: "کراچی" } } } });
    await press("Yes");
    expect(main()).not.toContain("Karachi, Pakistan");
    expect(document.querySelector(".mdp-there")!.textContent).toContain("Karachi");
  });

  it("forgets a file that is gone, and never shows the answer about another one", async () => {
    respondAll({ madad_before: () => refusal("not_found", 404) });
    await picked();
    expect(callsOf("madad_pick")).toEqual([{ call: null, file: null }]);
    expect(header()).toBe("No file");
    cleanup();
    // The answer about James comes after Sara was picked.
    let james = (_: unknown) => {};
    respondAll({ madad_before: (args: unknown) => ((args as { file: string }).file === "p-james" ? new Promise((done) => { james = done; }) : { ...BEFORE, file: PEOPLE[1], last_agreed: null, open: [], where_ask: false }) });
    await picked();
    fireEvent.click(screen.getAllByRole("option").find((one) => one.textContent!.includes("Sara"))!);
    await pass();
    james(BEFORE);
    await pass();
    expect(main()).toContain("Before you talk to Sara");
    expect(main()).not.toMatch(/James|5,000/);
  });
});

describe("the page after a call", () => {
  const over = async (lang: WindowLang = "en") => {
    const page = open(lang);
    await page.say({ state: "after", file_id: "p-james" });
    await pass();
    return page;
  };

  it("keeps the lines until the server said something, and asks again for as long as the recording is on its way", async () => {
    respondAll({ madad_after: () => refusal("not_yet") });
    await over();
    expect(main()).toBe("the lines of the call");
    await pass(AFTER_EVERY_MS);
    expect(callsOf("madad_after")).toEqual([{ call: "c_1" }, { call: "c_1" }]);
    respondAll({ madad_after: AFTER });
    await pass(AFTER_EVERY_MS);
    expect(main()).toContain("James said yes");
    await pass(AFTER_EVERY_MS * 6);
    expect(callsOf("madad_after"), "all is read: nobody asks any more").toHaveLength(3);
  });

  it.each(["en", "ar", "ur"] as const)("leads from everything that nobody has looked at to the person's page, and never to the recording of another call, in %s", async (lang) => {
    const promise = { what: "promise", topic: topic("Contract"), by: "them", checked: false };
    const paper = [{ kind: "document", file_id: "d-1", name: "Quotation-v2.pdf", page: 2, quote: "Hosting 1,200", quote_lang: "en" }];
    const page = {
      ...AFTER, file: PEOPLE[0], learned: [{ ...AFTER.learned[0], checked: false }], steps: [{ ...promise, id: "s-1", proof }],
      // Promised in an earlier call, and offered in a paper: neither is in the recording of this one.
      open: [{ ...promise, id: "o-1", topic: topic("Invoice"), proof: [{ ...proof[0], recording_id: "r-0", at: "2026-11-01T10:00:00+03:00" }] }, { what: "offer", id: "o-2", topic: topic("Hosting"), value: { kind: "amount", value: 1200, unit: "SAR" }, checked: false, proof: paper }],
    };
    respondAll({ madad_after: page, madad_open_recording: undefined, madad_open_file: undefined });
    await over(lang);
    for (const name of ["Contract", "Invoice", "Hosting"]) await press(new RegExp(`^${word("fact.notChecked", lang)}: .*${name}`));
    const ways = screen.getAllByRole("button", { name: new RegExp(`^${word("L.openFile", lang)}: .+`) });
    expect(ways, "one at each question").toHaveLength(4);
    for (const way of ways) fireEvent.click(way);
    await pass();
    expect([callsOf("madad_open_file"), callsOf("madad_open_recording")]).toEqual([ways.map(() => ({ file: "p-james" })), []]);
    // What stands there after the answer is what our user said.
    fireEvent.click(screen.getAllByRole("button", { name: new RegExp(`^${word("L.right", lang)}: `) })[0]);
    await pass();
    expect(screen.getAllByRole("button", { name: new RegExp(`^${word("L.openFile", lang)}: .+`) })).toHaveLength(3);
  });

  it("never says that nothing was agreed beside a yes, and has a card only from a read back of this call", async () => {
    await over();
    expect(main()).not.toContain("Nothing was agreed");
    expect(main()).toContain("The deal was not read back in this call, so there is no card.");
    cleanup();
    const items = [{ id: "a-1", topic: topic("Website"), deal: { value: { kind: "amount", value: 5000, unit: "SAR" }, proof } }] as unknown as Agreed["items"];
    const page = open();
    // The deal of an earlier call stands in the record too.
    await page.say({ state: "after" }, "c_1", { state: "none", items });
    expect(document.querySelector(".mdp-card")).toBeNull();
    // Nor does the deal with somebody else, whoever was picked meanwhile.
    await page.say({ state: "after", file_id: "p-james" }, "c_1", { state: "agreed", agreed_at: "2026-12-25T10:00:00+03:00", file_id: "p-sara", items } as Agreed);
    expect(document.querySelector(".mdp-card")).toBeNull();
    expect(main(), "nothing to send").not.toContain("The way to the client");
    await page.say({ state: "after", file_id: "p-james" }, "c_1", { state: "agreed", agreed_at: "2026-12-25T10:00:00+03:00", file_id: "p-james", items } as Agreed);
    expect(document.querySelector(".mdp-card[data-agreed]")!.textContent).toContain("5,000");
    expect(main()).toContain("The way to the client");
  });

  it("says that a call was only read, or that it is not there any more", async () => {
    respondAll({ madad_after: { ...AFTER, kept: false, learned: [] } });
    await over();
    expect(main()).toBe(word("after.keptNothing", "en", { assistant: "Madad" }));
    cleanup();
    respondAll({ madad_after: () => refusal("not_found", 404) });
    await over();
    expect(main()).toBe(word("after.gone", "en"));
  });

  it("names the other side as soon as this window knows the name, also when that comes after the call was read", async () => {
    let people = (_: unknown) => {};
    respondAll({ madad_people: () => new Promise((done) => { people = done; }) });
    await over();
    expect(main()).toContain("The other side said yes");
    people(PEOPLE);
    await pass();
    expect(main()).toContain("James said yes");
    expect(callsOf("madad_after")).toHaveLength(1);
  });

  it("shows nothing of one call on the page of the next, whenever its answer comes", async () => {
    let first = (_: unknown) => {};
    respondAll({ madad_after: (args: unknown) => ((args as { call: string }).call === "c_1" ? new Promise((done) => { first = done; }) : refusal("not_yet")) });
    const { say, next } = await over();
    next();
    await say({ state: "after" }, "c_2");
    first(AFTER);
    await pass();
    expect(main()).toBe("the lines of the call");
  });

  it("asks once whether the call goes to a file that others can see, and does it only on the press", async () => {
    const asked = { id: 1, file: "p-james", was: null, people: 3, link: false };
    respondAll({ madad_filing: asked });
    await over();
    expect(main()).toContain("Keep this call in James · Harbor Foods’s file?3 other people can see it.");
    expect(callsOf("madad_file_now")).toEqual([]);
    respondAll({ madad_file_now: () => refusal("offline") });
    await press("Keep it there");
    expect(screen.getByRole("alert").textContent).toBe("Not saved. Please try again.");
    // Somebody was let in while the question stood there: the press was not about them.
    respondAll({ madad_file_now: () => refusal("seen_changed"), madad_filing: { ...asked, id: 2, people: 4 } });
    await press("Keep it there");
    expect(screen.getByRole("alert").textContent).toBe("Who can see it has changed. Please look again.");
    expect(main()).toContain("4 other people can see it.");
    // It came through, and the page could not be asked for again: the question does not stay for a second press.
    respondAll({ madad_file_now: true, madad_filing: () => refusal("offline"), madad_after: () => refusal("offline") });
    screen.getByRole("button", { name: "Keep it there" }).focus();
    await press("Keep it there");
    expect(callsOf("madad_file_now").map(({ ask }) => ask), "each press names the question it saw").toEqual([1, 1, 2]);
    expect(document.activeElement!.textContent, "the keyboard does not stand nowhere").toBe(word("L.next", "en"));
    expect(main()).not.toContain("Keep this call");
    // Our user filed it somewhere else meanwhile, or it is there already: nothing to ask.
    for (const file of [PEOPLE[1], PEOPLE[0]]) {
      cleanup();
      respondAll({ madad_filing: asked, madad_after: { ...AFTER, file } });
      await over();
      expect(main(), file.name).not.toContain("Keep this call");
    }
  });

  it("says who can see that file, only as far as somebody knows it", () => {
    const says = (people: number | null, link: boolean, lang: WindowLang = "en") => seenBy({ people, link }, lang);
    expect(says(1, false)).toBe("1 other person can see it.");
    expect(says(2, true)).toBe("2 other people can see it. Anyone with its link can see it.");
    expect(says(0, true)).toBe("Anyone with its link can see it.");
    expect(says(null, false)).toBe("Other people may see it.");
    for (const lang of ["ar", "ur"] as const) for (const [n, link] of [[1, false], [7, true], [0, true], [null, false]] as const) expect(says(n, link, lang)).not.toMatch(/\{|false|null/);
  });

  it("has no hole in its words in any language", async () => {
    for (const lang of ["en", "ar", "ur"] as const) {
      respondAll({ madad_filing: { id: 1, file: "p-james", was: null, people: 2, link: true } });
      await over(lang);
      expect(text(), lang).not.toMatch(/\{\w+\}|undefined|NaN|null/);
      cleanup();
    }
  });
});
