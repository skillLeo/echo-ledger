// The server's answers about people and projects as the pages show them (answers.ts), and what each press sends (server.ts).
import { beforeEach, describe, expect, it, vi } from "vitest";
import { callsOf, resetTauriMock, respondAll, respondWith } from "../../test/tauri";
import { listFrom, personFrom, proofOf, teachingFrom, topicOf, type ListAnswer, type PageAnswer, type TopicRow } from "./answers";
import { PeopleError, WHYS } from "./data";
import { serverSource } from "./server";
import { wordsOf } from "./words";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const words = wordsOf("en");
const names = (en: string) => ({ en, ar: `${en} ar`, ur: `${en} ur` });
const sar = (value: number) => ({ kind: "amount" as const, value, unit: "SAR" });
const call = (quote: string, start_ms = 872_000) => ({ kind: "call" as const, recording_id: "rec_1", at: "2026-12-01T10:12:00Z", playable: true, start_ms, end_ms: start_ms + 3_000, said_by: "them" as const, quote, quote_lang: "en" });
const price = (more: Partial<TopicRow> = {}): TopicRow => ({ state: "agreed", id: "t1", topic: { names: names("Website price") }, by: "me", value: sar(5000), at: "2026-12-01T10:12:00Z", proof: [call("Okay, five thousand.")], ...more });
const waits = { id: "f9", what: "yes_waits", yes_by: "them" as const, by: "me" as const, topic: { names: names("Delivery") }, value: { kind: "duration" as const, value: 3, unit: "week" as const }, proof: [call("Three weeks is fine.", 90_000)] };
const page = (more: Partial<PageAnswer> = {}): PageAnswer => ({
  project: { id: "p1", name: "James · Harbor Foods", kind: "client" }, next_call_at: null, last_call_at: "2026-12-01T10:12:00Z", read: { done: 1, of: 2 },
  counts: { calls: 1, voice_notes: 1, documents: 1, agreed: 1, open: 1 }, topics: [price()],
  calls: [{ id: "rec_1", title: "Price call", source_app: "zoom", started_at: "2026-12-01T10:12:00Z", duration_ms: 1_800_000, facts: 2 }, { id: "rec_2", title: null, source_app: "voice_note", started_at: "2026-12-03T10:00:00Z", duration_ms: 42_000 }],
  documents: [{ id: "file_1", name: "Quotation-v2.pdf", pages: 4, status: "extracting", added_at: "2026-12-02T09:00:00Z", facts: 0 }], ...more,
});
const list = (more: Partial<ListAnswer> = {}): ListAnswer => ({
  projects: [
    { id: "p1", parent_id: null, name: "James · Harbor Foods", kind: "client", calls: 7, voice_notes: 0, documents: 3, agreed: 3, open: 1, last_call_at: null, next_call_at: null, last_agreed: [{ id: "f1", what: "agreed", topic: { names: names("Website price") }, value: sar(5000) }], to_settle: [waits] },
    { id: "p2", parent_id: "p1", name: "Harbor app", kind: null, calls: 0, voice_notes: 0, documents: 0, agreed: 0, open: 0, last_call_at: null, next_call_at: null, last_agreed: [], to_settle: [] },
  ],
  loose: { count: 24, calls: [{ id: "rec_7", title: " ", source_app: "phone_call", started_at: "2026-12-04T10:00:00Z", duration_ms: null }] }, suggestion: { project_id: "p1", reason: "number", call_ids: ["rec_7"] }, ...more,
});
const code = (value: string) => () => Promise.reject({ code: value, message: "Do not go below 4,500 SAR" });

describe("what the server says", () => {
  it("never calls agreed what is not sure, and tells where a promise ended", () => {
    const states = (["unsure", "cancelled", "open", "said", "noted", "document", "changed"] as const).map((state) => topicOf(price({ state }), words, "James")?.state);
    expect(states).toEqual(["unsure", "cancelled", "open", "said", "noted", "document", "changed"]);
    expect(topicOf(price({ outcome: "broken" }), words, "James")?.notes).toEqual(["Not kept"]);
    expect(topicOf(price({ outcome: "kept" }), words, "James")?.notes).toEqual(["Kept"]);
  });

  it("leaves out what has no proof, and what has nothing to say", () => {
    expect([topicOf(price({ proof: [] }), words, "James"), topicOf(price({ value: undefined, proof: [{ ...call(""), quote: "" }] }), words, "James")]).toEqual([null, null]);
    expect([proofOf({ kind: "rule", rule_id: "r1", text: "x" }), proofOf({ kind: "calendar", country: "SA", date: "2027-02-22", source: "x" })]).toEqual([null, null]);
  });

  it("shows a yes our user tells of as no quote of the other side", () => {
    const told = { kind: "user" as const, text: "James said yes on the stairs", at: "2026-12-02T09:00:00Z" };
    expect(topicOf(price({ proof: [{ ...told, said_by: "them" }] }), words, "James")).toMatchObject({ quote: null, proofs: [{ kind: "user" }] });
    expect(topicOf(price({ proof: [told] }), words, "James")?.quote?.text).toBe("“James said yes on the stairs”");
  });

  it("puts what two engines heard differently at its thing, with both readings, and among nothing that is known", () => {
    const thing = { id: "website", names: names("Website price") };
    const two = { id: "w1", topic: thing, asks: "prices", readings: [{ quote: "It is 5,000.", value: sar(5000), tax: "plus" as const }, { quote: "It is 9,000.", value: sar(9000) }], proof: [call("It is 5,000."), call("Okay, agreed.", 875_000)] };
    const person = personFrom(page({ topics: [price({ topic: thing })], two_ways: [two, { ...two, id: "w2", topic: null, asks: "news" }, { ...two, id: "w3", readings: [two.readings[0]] }, { ...two, id: "w4", proof: [] }] }), null, null, words);
    expect(person.topics).toEqual(personFrom(page({ topics: [price({ topic: thing })] }), null, null, words).topics);
    expect(person.twoWays).toMatchObject([
      { id: "w1", at: "t1", name: "Website price", asks: "prices", first: { value: "5,000 SAR plus VAT", quote: { text: "“It is 5,000.”", lang: "en" } }, second: { value: "9,000 SAR" }, yes: { text: "“Okay, agreed.”" } },
      { id: "w2", at: null, asks: "answers" },
    ]);
    // The same value twice, or none in one of them: only the words tell them apart.
    const said = (first: object, second: object) => { const [one] = personFrom(page({ two_ways: [{ ...two, readings: [{ quote: "a", ...first }, { quote: "b", ...second }] }] }), null, null, words).twoWays!; return [one.first.value, one.second.value]; };
    expect([said({ value: sar(5) }, { value: sar(5) }), said({ value: sar(5) }, {}), said({ due: "2026-12-21" }, { due: "2026-12-25" })]).toEqual([[null, null], [null, null], ["by Monday 21 December", "by Friday 25 December"]]);
    expect(personFrom(page(), null, null, words)).not.toHaveProperty("twoWays");
  });

  it("keeps the old value beside the new one, and what of it is still open", () => {
    const topic = topicOf(price({ state: "changed", before: { value: sar(4800), at: "2026-11-20T09:00:00Z" }, open: [{ ...waits, topic: { names: names("Website price") } }] }), words, "James")!;
    expect([topic.value, topic.before]).toEqual(["5,000 SAR", { value: "4,800 SAR", at: "2026-11-20T09:00:00Z" }]);
    expect(topic.notes).toHaveLength(1);
    expect(topic.notes[0]).toContain("3 weeks");
    expect(topic.notes[0]).not.toContain("Website price: ");
  });

  it("reads the list: whose it is, one line of each, and how many calls are in no file", () => {
    const { people, loose, looseCount, suggestion } = listFrom(list(), words);
    expect(people.map(({ parent, agreedLine }) => [parent, agreedLine])).toEqual([[null, "Website price: 5,000 SAR"], ["James · Harbor Foods", null]]);
    expect(people[0].openLine).toContain("Delivery");
    expect([loose[0].title, loose[0].kind, looseCount, suggestion]).toEqual(["Call", "phone", 24, { personId: "p1", callIds: ["rec_7"], reason: "number" }]);
  });

  it("calls no call read before all are, and asks about what only the other side said yes to", () => {
    const states = (done: number) => teachingFrom(page({ read: { done, of: 2 }, topics: [price({ open: [waits, { ...waits, id: "f10", yes_by: "me" }] })] }), [], words);
    expect(states(1).sources.map(({ kind, state }) => [kind, state])).toEqual([["voice_note", null], ["document", "reading"], ["call", null]]);
    expect(states(2).sources.map(({ state }) => state)).toEqual(["read", "reading", "read"]);
    expect(states(1).toCheck.map(({ id }) => id)).toEqual(["f9"]);
  });

  it("takes a rule for private unless the server says it is not", () => {
    const rule = { id: "r1", topic_id: null, text: "Not below 4,500 SAR", op: "at_least" as const, kind: "price" as const, value: sar(4500), updated_at: "2026-12-02T09:00:00Z" };
    const { rules } = personFrom(page(), null, [{ ...rule, private: undefined as unknown as boolean }, { ...rule, private: false }], words);
    expect(rules?.map((one) => one.private)).toEqual([true, false]);
  });
});

describe("what a press sends", () => {
  beforeEach(() => {
    resetTauriMock();
    respondAll({
      people_list: list(), person_get: page(), person_where: { where: null, where_guess: null, where_ask: false, choices: { cities: [], countries: [] } }, person_rules: { data: [] }, person_speak: { me: null, people: [] }, person_speak_set: null,
      sessions_bulk: 1, client_create: { data: { id: "p9" } }, client_update: { data: {} }, person_label: null, person_rule_save: null, person_rule_delete: null, person_where_set: null, fact_answer: null, client_file_upload: { data: {} },
    });
  });
  const source = (onChanged?: () => void) => serverSource("en", { onChanged });
  const failed = (answer: Promise<unknown>) => answer.then(() => null, (e: unknown) => e as PeopleError);

  it("hides the place and the rules when the server has no such part, and fails for every other reason", async () => {
    respondWith("person_where", code("not_found"));
    respondWith("person_rules", code("not_found"));
    const person = await source().person("p1");
    expect([person.places, person.where, person.rules]).toEqual([undefined, undefined, null]);
    respondWith("person_rules", code("offline"));
    expect((await failed(source().person("p1")))?.why).toBe("offline");
  });

  it("knows each refusal by its code, and keeps the person's words out of the error", async () => {
    for (const why of WHYS) {
      respondWith("person_rule_save", code(why));
      expect((await failed(source().addRule("p1", { text: "Not below 4,500 SAR" })))?.why).toBe(why);
    }
    respondWith("person_rule_save", code("something_new"));
    const error = await failed(source().addRule("p1", { text: "Not below 4,500 SAR" }));
    expect(error).toBeInstanceOf(PeopleError);
    expect([error?.why, `${error?.message} ${error?.said ?? ""}`.includes("4,500")]).toEqual(["failed", false]);
  });

  it("sends only what is known of a rule, and the version it was read with", async () => {
    await source().addRule("p1", { text: "Never call before nine.", op: "never", kind: "promise", language: "en" });
    await source().changeRule("p1", { id: "r1", version: "v7" }, { text: "Not below 4,000 SAR.", op: "at_least", kind: "price", topicId: "t1" });
    expect(callsOf("person_rule_save")).toEqual([
      { id: "p1", rule: null, fields: { text: "Never call before nine.", op: "never", kind: "promise", language: "en" } },
      { id: "p1", rule: "r1", fields: { text: "Not below 4,000 SAR.", op: "at_least", topic_id: "t1", updated_at: "v7" } },
    ]);
  });

  it("files calls, takes it back, and tells the app both times", async () => {
    const changed = vi.fn();
    const undo = await source(changed).file(["rec_7", "rec_8"], "p1");
    expect(changed).toHaveBeenCalledTimes(1);
    await undo();
    expect(callsOf("sessions_bulk").map(({ ids, action, clientId }) => [ids, action, clientId])).toEqual([[["rec_7", "rec_8"], "move", "p1"], [["rec_7", "rec_8"], "move", null]]);
    expect(changed).toHaveBeenCalledTimes(2);
  });

  it("adds the other files when one is refused, and names the one that was", async () => {
    respondWith("client_file_upload", ({ path }) => (path === "/x/Old.pdf" ? Promise.reject("This file is too big.") : { data: {} }));
    const error = await failed(source().addFiles("p1", ["/x/Old.pdf", "/x/photo.heic", "/x/Quote.docx"]));
    expect(callsOf("client_file_upload").map(({ path }) => path)).toEqual(["/x/Old.pdf", "/x/Quote.docx"]);
    expect(error?.said).toBe("Old.pdf: This file is too big.");
  });

  it.each([
    ["en", "This photo is in Apple's HEIC format. Save it as JPEG or PNG and add it again."],
    ["ur", "یہ تصویر ایپل کے HEIC فارمیٹ میں ہے۔ اسے JPEG یا PNG میں محفوظ کریں اور دوبارہ شامل کریں۔"],
    ["ar", "هذه الصورة بصيغة HEIC من آبل. احفظها بصيغة JPEG أو PNG ثم أضفها مرة أخرى."],
  ] as const)("says what to do with a photo of an iPhone, and adds the others (%s)", async (lang, says) => {
    respondWith("client_file_upload", () => ({ data: {} }));
    for (const name of ["IMG_0412.HEIC", "IMG_0412.heif"]) {
      const error = await failed(serverSource(lang).addFiles("p1", ["/x/Quote.docx", `/x/${name}`]));
      expect(error?.said).toBe(says);
    }
    expect(callsOf("client_file_upload").map(({ path }) => path)).toEqual(["/x/Quote.docx", "/x/Quote.docx"]);
  });

  it("asks for one page of a paper, and says why there is none without a word of it", async () => {
    respondWith("person_page_picture", () => "data:image/png;base64,AA==");
    expect(await source().pagePicture?.("p1", "file_1", 2)).toBe("data:image/png;base64,AA==");
    expect(callsOf("person_page_picture")).toEqual([{ id: "p1", file: "file_1", page: 2 }]);
    for (const [answer, why] of [["page_not_found", "failed"], ["rate_limited", "rate_limited"], ["offline", "offline"]]) {
      respondWith("person_page_picture", code(answer));
      expect((await failed(source().pagePicture!("p1", "file_1", 2)))?.why).toBe(why);
    }
  });

  it("does not say a new person was not saved when only the label did not arrive", async () => {
    respondWith("person_label", code("failed"));
    expect(await source().add("Sara", "client")).toBe("p9");
    respondWith("client_create", code("failed"));
    expect((await failed(source().add("Sara", "client")))?.why).toBe("failed");
  });

  it("asks once for what two parts of a page need at the same moment, and again the next time", async () => {
    const one = source();
    await Promise.all([one.person("p1"), one.teaching("p1")]);
    expect(callsOf("person_get")).toHaveLength(1);
    await one.person("p1");
    expect(callsOf("person_get")).toHaveLength(2);
  });

  it("offers to try a sentence only where the checks are on, and sends its words and no other", async () => {
    expect(source().tryIt).toBeUndefined();
    const card = { id: "card-them-1-1", check: 6, level: "amber", title_key: "check.your_rule", why: { line_id: "them-1" }, since_ms: 0, proof: [{ kind: "rule", rule_id: "r2", text: "x" }], vars: { op: "at_least", limit: sar(4500), now: sar(4000) } };
    respondWith("person_rules", () => ({ data: ["r1", "r2"].map((id) => ({ id, topic_id: null, text: "x", private: true, op: null, kind: null, value: null, updated_at: "v1" })) }));
    respondWith("person_try", () => ({ answer: "card", card }));
    const one = serverSource("en", { tries: true });
    await one.person("p1");
    expect(await one.tryIt!("p1", "Four thousand, right?")).toMatchObject({ kind: "rule", private: true, ruleNumber: 2 });
    expect(callsOf("person_try")).toEqual([{ id: "p1", text: "Four thousand, right?" }]);
  });

  it("adds a correction as a text to learn from, and sends only the check's number and a yes or a no about the answer", async () => {
    expect(source().addText).toBeUndefined();
    // Who cannot add texts gets no button whose words would go nowhere.
    expect(serverSource("en", { tries: true }).rateTry).toBeUndefined();
    respondWith("person_text_add", () => ({ data: { id: "s1" } }));
    respondWith("person_try_rate", () => null);
    const one = serverSource("en", { tries: true, texts: true });
    const quiet = { kind: "quiet" as const, title: "", text: "", proof: null, ruleNumber: null, say: [] };
    await one.rateTry!("p1", { ...quiet, kind: "changed", check: 1, title: "Careful" }, { good: true });
    expect(callsOf("person_text_add")).toEqual([]);
    await one.rateTry!("p1", quiet, { good: false, text: "We agreed on 4,000." });
    await one.addText!("p1", "A chat");
    expect(callsOf("person_text_add")).toEqual([{ id: "p1", text: "We agreed on 4,000." }, { id: "p1", text: "A chat" }]);
    expect(callsOf("person_try_rate")).toEqual([{ id: "p1", check: 1, good: true }, { id: "p1", check: 0, good: false }]);

    // The count may fail; the words may not.
    respondWith("person_try_rate", code("rate_limited"));
    await one.rateTry!("p1", quiet, { good: false, text: "Six pages." });
    respondWith("person_text_add", code("offline"));
    expect((await failed(one.rateTry!("p1", quiet, { good: false, text: "Six pages." })))?.why).toBe("offline");
    expect(callsOf("person_try_rate")).toHaveLength(3);
  });

  it("says why a sentence was not looked at, and never that there is nothing", async () => {
    const one = serverSource("en", { tries: true });
    const why = async () => (await failed(one.tryIt!("p1", "Four thousand, right?")))?.why;
    for (const [given, expected] of [["relay_unavailable", "not_checked"], ["rate_limited", "rate_limited"], ["turned_off", "turned_off"], ["feature_not_in_plan", "feature_not_in_plan"], ["budget_exhausted", "budget_exhausted"], ["offline", "offline"], ["not_found", "failed"]]) {
      respondWith("person_try", code(given));
      expect(await why(), given).toBe(expected);
    }
    respondWith("person_try", () => ({ answer: "not_checked", card: null }));
    expect(await why()).toBe("not_checked");
  });

  it("draws earlier calls from every answer, and sends the offer that was seen", async () => {
    const answer = {
      price: { calls: 14, minutes: 420, usd: 2.8 }, offer: { calls: 12, minutes: 360, usd: 2.4 }, credits_left_usd: 2.41, left_out: 1, done: 3, waiting: 0, asked: false, failed: [{ why: "try_again", calls: 1 }, { why: "new_one", calls: 0 }], waits_for: null,
      questions: [
        { recording_id: "rec_9", name: "Budget call", at: "2026-11-25T10:00:00+00:00", usd: 0.2, voices: [{ voice: "Speaker 1", lines: [{ text: "I can send the offer tomorrow.", language: "en", at_ms: 4200 }] }, { voice: "Speaker 2", lines: [{ text: "ٹھیک ہے، بھیج دیں۔", language: null, at_ms: 9100 }] }] },
        { recording_id: "rec_8", name: "No words of the second voice", at: null, usd: 0, voices: [{ voice: "Speaker 1", lines: [{ text: "Hello there, how are you?", language: "en", at_ms: 0 }] }, { voice: "Speaker 2", lines: [] }] },
      ],
      off: null,
    };
    for (const command of ["old_calls", "old_calls_read", "old_calls_stop", "old_calls_voice"]) respondWith(command, () => ({ data: answer }));
    const way = source().oldCalls!("p1");
    const seen = (await way.look())!;
    expect(seen).toMatchObject({ price: answer.price, offer: answer.offer, creditsLeft: 2.41, leftOut: 1, done: 3, waiting: 0, failed: [{ why: "try_again", calls: 1 }], waitsFor: null, off: null });
    expect(seen.ask).toEqual([{ callId: "rec_9", name: "Budget call", at: "2026-11-25T10:00:00+00:00", usd: 0.2, voices: [{ id: "Speaker 1", lines: [{ text: "I can send the offer tomorrow.", lang: "en" }] }, { id: "Speaker 2", lines: [{ text: "ٹھیک ہے، بھیج دیں۔", lang: "" }] }] }]);
    expect(await way.read(seen.offer!)).toMatchObject({ dearer: false });
    await way.iAm(seen.ask[0], "Speaker 2");
    await way.iAm(seen.ask[0], null);
    await way.stop();
    expect(callsOf("old_calls_read")).toEqual([{ id: "p1", calls: 12, usd: 2.4 }]);
    expect(callsOf("old_calls_voice")).toEqual([{ id: "p1", recording: "rec_9", voice: "Speaker 2", usd: 0.2 }, { id: "p1", recording: "rec_9", voice: null, usd: 0.2 }]);
    expect(callsOf("old_calls_stop")).toEqual([{ id: "p1" }]);
    // Another price by now: the new offer comes from the server, and nothing was sent a second time.
    respondWith("old_calls_read", code("price_changed"));
    expect(await way.read(seen.offer!)).toMatchObject({ dearer: true, calls: { offer: answer.offer } });
    expect(callsOf("old_calls_read")).toHaveLength(2);
    respondWith("old_calls_read", code("ai_budget_reached"));
    expect((await failed(way.read(seen.offer!)))?.why).toBe("ai_budget_reached");
  });

  it("says nothing about earlier calls where the server has none to speak of, and why nothing can be read", async () => {
    respondWith("old_calls", code("not_found"));
    expect(await source().oldCalls!("p1").look()).toBeNull();
    const off = (given: string) => ({ data: { price: { calls: 1, minutes: 3, usd: 0.02 }, offer: null, credits_left_usd: 1, left_out: 0, done: 0, waiting: 2, asked: true, failed: [], waits_for: "a_new_word", questions: [], off: { code: given, message: "x" } } });
    respondWith("old_calls", () => off("ai_notes_off"));
    expect(await source().oldCalls!("p1").look()).toMatchObject({ off: "ai_notes_off", waitsFor: "ai", asked: true });
    respondWith("old_calls", () => off("a_new_code"));
    expect(await source().oldCalls!("p1").look()).toMatchObject({ off: "ai_unavailable" });
  });

  it("brings whether each is a man or a woman, and sends one answer; a server without this part has nothing of it", async () => {
    respondWith("person_speak", () => ({ me: "him", people: [{ name: "Sara", spoken_to_as: "her" }, { name: "Omar", spoken_to_as: null }, { name: "Lee", spoken_to_as: "a new word" }] }));
    expect((await source().person("p1")).forms).toEqual([{ name: "Sara", form: "her" }, { name: "Omar", form: null }, { name: "Lee", form: null }]);
    await source().setForm("p1", "Omar", "him");
    await source().setForm("p1", "Sara", null);
    expect(callsOf("person_speak_set")).toEqual([{ id: "p1", name: "Omar", form: "him" }, { id: "p1", name: "Sara", form: null }]);
    respondWith("person_speak", code("not_found"));
    expect((await source().person("p1")).forms).toBeUndefined();
  });

  it("sends a place, or that nobody is to be asked again, and what is right about a fact", async () => {
    await source().setWhere("p1", "SA/riyadh");
    await source().setWhere("p1", null);
    expect(callsOf("person_where_set")).toEqual([{ id: "p1", country: "SA", city: "riyadh" }, { id: "p1", country: null, city: null }]);
    await source().verdict("p1", "f9", { say: "fixed", value: "4 weeks" });
    await source().verdict("p1", "f9", { say: "right" });
    expect(callsOf("fact_answer")).toEqual([{ fact: "f9", answer: "fix", text: "4 weeks" }, { fact: "f9", answer: "right", text: null }]);
  });
});
