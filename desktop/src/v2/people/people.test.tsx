// People & projects (MC-10, flag md_people) on the design's invented people: the list with its filters and search, one
// person's page with the proof of each fact, Teach Madad's three steps, the first time, and what stands there while it
// loads, when it fails and when the computer is offline.
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { onDay } from "../../test/day";
import { People, type PeopleProps } from "./People";
import { CHECK_AT_ONCE, firstLetter, matches, PeopleError, shortName, shownTopics, type PersonRow, type RuleMeaning, type Proof, type Topic, type TryAnswer } from "./data";
import { WriteRule } from "./dialogs";
import { SAMPLE_NOW, sampleSource, type SampleOptions } from "./sample";
import { inOrder, proofsWords } from "./parts";
import { clockThere, dayShort, lastWhen, nextWhen } from "./when";
import { ALL_COUNTS, ALL_LINES, wordsOf, type PeopleLang } from "./words";

afterEach(cleanup);

const plain = (text: string | null) => (text ?? "").replace(/[\u200f\u2068\u2069]/g, "").replace(/\s+/g, " ").trim();
function open(props: Partial<PeopleProps> = {}, options: SampleOptions = {}) {
  const lang: PeopleLang = props.lang ?? "en";
  const source = props.source ?? sampleSource(lang, options);
  const view = render(<People lang={lang} source={source} now={() => SAMPLE_NOW} {...props} />);
  return { source: source as ReturnType<typeof sampleSource>, ...view };
}
const james = { page: "person", id: "james" } as const;
const teach = { page: "teach", id: "james" } as const;
/** A choice says its name and then what is chosen. */
const pick = (label: string | RegExp, option: string | RegExp) => { fireEvent.click(screen.getByRole("combobox", { name: (name) => (typeof label === "string" ? name.startsWith(label) : label.test(name)) })); fireEvent.click(screen.getByRole("option", { name: option })); };
const press = (name: string | RegExp, inside: HTMLElement = document.body) => fireEvent.click(within(inside).getByRole("button", { name }));
const cards = () => within(screen.getByRole("list", { name: "People & projects" })).getAllByRole("heading").map((h) => plain(h.textContent));

describe("the list", () => {
  it("shows every card with its call, what was agreed and what is open", async () => {
    open();
    const card = (await screen.findByRole("button", { name: "James · Harbor Foods" })).closest("li")!;
    expect(plain(card.textContent)).toBe("JJames · Harbor FoodsClient · 7 calls · 3 documentsNext call today, 11:00 AMLast agreedWebsite 5,000 SAR, 8 pagesTo settleFirst payment and date3 agreed1 still open");
    expect(card.dataset.soon).toBe("true");
    expect(cards()).toHaveLength(6);
    expect(plain(screen.getByRole("button", { name: "Ahmed · Falcon Trading" }).closest("li")!.textContent)).toContain("To settleNothing5 agreedNothing open");
    expect(plain(screen.getByRole("button", { name: "Job interviews" }).closest("li")!.textContent)).toContain("My CV and 6 storiesReady");
  });

  it("filters by label with the number of each, and a second press shows all again", async () => {
    open();
    const group = await screen.findByRole("group", { name: "Show" });
    expect(within(group).getAllByRole("button").map((b) => plain(b.textContent))).toEqual(["All 6", "Clients 2", "Suppliers 1", "Developers 1", "Projects 1", "Interviews 1"]);
    press(/Clients/, group);
    expect(cards()).toEqual(["James · Harbor Foods", "Sara · Noor Clinic"]);
    press(/Clients/, group);
    expect(cards()).toHaveLength(6);
  });

  it("finds a name, a price with or without its comma, and says when nothing is found", async () => {
    open();
    const search = await screen.findByRole("searchbox", { name: "Search a name, a price or a word" });
    for (const [typed, found] of [["harbor", "James · Harbor Foods"], ["2400", "Ahmed · Falcon Trading"], ["3,200", "Sara · Noor Clinic"]]) {
      fireEvent.change(search, { target: { value: typed } });
      expect(cards(), typed).toEqual([found]);
    }
    fireEvent.change(search, { target: { value: "zzz" } });
    expect(screen.getAllByText("Nothing found").length).toBeGreaterThan(0);
  });

  it("files the suggested call only when asked, and Undo takes it out again", async () => {
    const { source } = open();
    expect(await screen.findByText("2 calls are not in a file yet")).toBeTruthy();
    expect(screen.getByText(/One came from Ahmed’s number/)).toBeTruthy();
    press("Put in Ahmed’s file");
    expect(await screen.findByText("Now in Ahmed’s file")).toBeTruthy();
    expect(await screen.findByText("1 call is not in a file yet")).toBeTruthy();
    expect((await source.person("ahmed")).row.calls).toBe(12);
    press(/Undo/);
    expect(await screen.findByText("2 calls are not in a file yet")).toBeTruthy();
    expect((await source.person("ahmed")).row.calls).toBe(11);
  });

  it("lets the person choose the calls and the file", async () => {
    const { source } = open();
    fireEvent.click(await screen.findByRole("button", { name: "Choose myself" }));
    const dialog = await screen.findByRole("dialog");
    const put = within(dialog).getByRole("button", { name: "Put in the file" });
    expect(put).toHaveProperty("disabled", true);
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /A short question/ }));
    press("Put in the file", dialog);
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect((await source.person("james")).calls[0].id).toBe("loose-2");
  });
});

describe("adding", () => {
  it("needs only a name and Enter, and goes on to Teach Madad", async () => {
    const { source } = open({}, { empty: true });
    fireEvent.click(await screen.findByRole("button", { name: "Add a person or project" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.change(within(dialog).getByRole("textbox", { name: /Name/ }), { target: { value: "  Lina · Blue Port " } });
    fireEvent.submit(dialog.querySelector("form")!);
    expect(await screen.findByRole("heading", { name: "Teach Madad about Lina" })).toBeTruthy();
    expect((await source.list()).people.map((p) => [p.name, p.label])).toEqual([["Lina · Blue Port", "client"]]);
    expect(screen.getByText("Add something first. Then Madad shows here what it found.")).toBeTruthy();
    expect(screen.queryByText(/is ready for/)).toBeNull();
  });

  it("says when the name is missing or taken, and keeps the words when it could not be saved", async () => {
    const { source } = open();
    fireEvent.click(await screen.findByRole("button", { name: "Add a person or project" }));
    const dialog = await screen.findByRole("dialog");
    press("Add", dialog);
    expect(await within(dialog).findByText("Write a name first.")).toBeTruthy();
    const field = within(dialog).getByRole("textbox", { name: /Name/ }) as HTMLInputElement;
    fireEvent.change(field, { target: { value: "website TEAM" } });
    press("Add", dialog);
    expect(await within(dialog).findByText("You already have website TEAM.")).toBeTruthy();
    fireEvent.change(field, { target: { value: "Lina" } });
    source.fail = "failed";
    press("Add", dialog);
    expect((await within(dialog).findByRole("alert")).textContent).toBe("This was not saved. Try again.");
    expect(screen.getAllByText("This was not saved. Try again."), "said once, in the window").toHaveLength(1);
    expect(field.value).toBe("Lina");
  });
});

describe("one person", () => {
  it("shows each fact with its words, its proof and its state, and opens the proof at its moment", async () => {
    const onOpenRecording = vi.fn();
    const onOpenFile = vi.fn();
    open({ start: james, onOpenRecording, onOpenFile });
    const facts = within(await screen.findByRole("list", { name: "What Madad knows" })).getAllByRole("listitem");
    expect(facts).toHaveLength(6);
    expect(plain(facts[0].textContent)).toBe("Website price5,000 SAR“Five thousand for the website is fine.”Call · Tue 1 Dec 2026, 3:12 PM · minute 14:32Both agreedHear it");
    expect(plain(facts[1].textContent)).toContain("Before: 6 pages, on 24 Nov");
    expect(plain(facts[3].textContent)).toContain("Promised 2 times");
    press("Hear it: Website price");
    expect(onOpenRecording).toHaveBeenCalledWith("rec-12-1", 872_000);
    press("Open: Mobile app");
    expect(onOpenFile).toHaveBeenCalledWith("Quotation-v2.pdf", 2);
  });

  it("opens a paper at its page, and keeps nothing of it once it is closed", async () => {
    const onOpenFile = vi.fn();
    const source = sampleSource("en");
    source.pagePicture = vi.fn(async () => "data:image/png;base64,iVBORw0KGgo=");
    open({ start: james, source, onOpenFile });
    await screen.findByRole("list", { name: "What Madad knows" });
    press("Open: Mobile app");
    const paper = within(await screen.findByRole("dialog"));
    expect(plain(paper.getByRole("heading").textContent)).toBe("Quotation-v2.pdf · page 2");
    expect(plain((await paper.findByRole("img")).getAttribute("alt"))).toBe("Quotation-v2.pdf · page 2");
    expect(paper.getByRole("img")).toHaveAttribute("src", "data:image/png;base64,iVBORw0KGgo=");
    expect(source.pagePicture).toHaveBeenCalledExactlyOnceWith("james", "Quotation-v2.pdf", 2);
    expect(onOpenFile).not.toHaveBeenCalled();
    fireEvent.click(paper.getByRole("button", { name: "Close" }));
    expect(screen.queryByRole("img", { name: /page/ })).toBeNull();
  });

  it("leads to the files when the page cannot be shown, and asks again when told to", async () => {
    const onOpenFile = vi.fn();
    const source = sampleSource("en");
    source.pagePicture = vi.fn().mockRejectedValueOnce(new PeopleError("offline")).mockRejectedValue(new PeopleError("failed"));
    open({ start: james, source, onOpenFile });
    await screen.findByRole("list", { name: "What Madad knows" });
    press("Open: Mobile app");
    const paper = within(await screen.findByRole("dialog"));
    expect(await paper.findByText("You are offline")).toBeInTheDocument();
    fireEvent.click(paper.getByRole("button", { name: "Try again" }));
    expect(await paper.findByText("This could not be opened")).toBeInTheDocument();
    expect(source.pagePicture).toHaveBeenCalledTimes(2);
    fireEvent.click(paper.getByRole("button", { name: "See all files" }));
    expect(onOpenFile).toHaveBeenCalledWith("Quotation-v2.pdf", 2);
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("never shows a fact whose proof is gone, and counts only the shown ones", async () => {
    const source = sampleSource("en");
    const real = source.person;
    source.person = async (id) => {
      const person = await real(id);
      person.topics[0].proofs[0].opens = false;
      return person;
    };
    open({ source, start: james });
    expect(within(await screen.findByRole("list", { name: "What Madad knows" })).getAllByRole("listitem")).toHaveLength(5);
    expect(screen.queryByText("Website price")).toBeNull();
    expect(plain(screen.getByRole("tab", { name: /What Madad knows/ }).textContent)).toContain("5");
  });

  it("shows the calls and the documents, and a new file is sent on", async () => {
    const { source } = open({ start: james });
    fireEvent.click(await screen.findByRole("tab", { name: /Calls and voice notes/ }));
    expect(within(screen.getByRole("list", { name: "Calls and voice notes" })).getAllByRole("listitem")).toHaveLength(7);
    expect(plain(screen.getByText("Helen also decides").closest("li")!.textContent)).toContain("Voice note · Thu 17 Dec 2026 · 0:58");
    fireEvent.click(screen.getByRole("tab", { name: /Documents/ }));
    expect(plain(screen.getByText("Quotation-v2.pdf").closest("li")!.textContent)).toContain("3 pages · added 30 Nov 2026 · Madad used it in 2 answers");
    const added = vi.spyOn(source, "addFiles");
    fireEvent.change(screen.getByTestId("people-files"), { target: { files: [new File(["x"], "plan.pdf")] } });
    await waitFor(() => expect(added).toHaveBeenCalledWith("james", [expect.any(File)]));
  });

  it("keeps a private rule behind Show, adds one, and brings a deleted one back", async () => {
    open({ start: james, startTab: "rules" });
    const list = await screen.findByRole("list", { name: "Your rules" });
    expect(screen.queryByText("Do not go below 4,500 SAR for the website.")).toBeNull();
    press("Show rule 1");
    expect(screen.getByText("Do not go below 4,500 SAR for the website.")).toBeTruthy();
    const field = screen.getByRole("textbox", { name: "Write a rule in your own words" }) as HTMLInputElement;
    fireEvent.change(field, { target: { value: "Not below 4,000 SAR for the app." } });
    fireEvent.submit(field.closest("form")!);
    expect(await within(list).findByText("Not below 4,000 SAR for the app.")).toBeTruthy();
    expect(field.value).toBe("");
    fireEvent.click(within(within(list).getAllByRole("listitem")[1]).getByRole("button", { name: "More" }));
    fireEvent.click(await screen.findByRole("menuitem", { name: "Delete" }));
    expect(await screen.findByText("Rule deleted")).toBeTruthy();
    await waitFor(() => expect(within(list).queryByText("50% must be paid before the work starts.")).toBeNull());
    press(/Undo/);
    expect(await within(list).findByText("50% must be paid before the work starts.")).toBeTruthy();
  });

  it("asks for what a rule's words do not say, and fills nothing in", async () => {
    const { source } = open({ start: james, startTab: "rules" });
    const added = vi.spyOn(source, "addRule");
    const field = await screen.findByRole("textbox", { name: "Write a rule in your own words" }) as HTMLInputElement;
    fireEvent.change(field, { target: { value: "Never call before nine." } });
    fireEvent.submit(field.closest("form")!);
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByRole("textbox")).toHaveProperty("value", "Never call before nine.");
    const save = () => within(dialog).getByRole("button", { name: "Save" }) as HTMLButtonElement;
    expect([save().disabled, added.mock.calls.length]).toEqual([true, 0]);
    pick(ALL_LINES.ruleAbout[0], ALL_LINES["kind.promise"][0]);
    expect(save().disabled).toBe(false);
    fireEvent.click(save());
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(added).toHaveBeenCalledWith("james", { text: "Never call before nine.", op: "never", kind: "promise", topicId: undefined, language: "en" });
  });

  it.each([
    ["the same words", "Not below 4,500 SAR.", "price", "price"],
    ["another price", "Not below 4,800 SAR.", "price", "price"],
    ["another kind of thing", "Never deliver before Friday.", "date", undefined],
  ] as const)("a corrected rule and what it was about: %s", async (_, text, kind, topicId) => {
    const meaning: RuleMeaning = { op: "at_least", kind: "price", value: "4,500 SAR", whichMoney: false, watched: true };
    const saved = vi.fn(async () => undefined);
    render(<WriteRule title="Fix" start="Not below 4,500 SAR." topic={{ id: "price", kind: "price" }} onRead={async () => ({ ...meaning, kind })} onSave={saved} onClose={() => undefined} />);
    const dialog = screen.getByRole("dialog");
    fireEvent.change(within(dialog).getByRole("textbox"), { target: { value: text } });
    press("Save", dialog);
    await waitFor(() => expect(saved).toHaveBeenCalledWith(expect.objectContaining({ text, kind, topicId })));
  });

  it("says under the field why a rule was not taken, and keeps its words", async () => {
    const { source } = open({ start: james, startTab: "rules" });
    source.addRule = async () => { throw new PeopleError("rules_full"); };
    const field = await screen.findByRole("textbox", { name: "Write a rule in your own words" }) as HTMLInputElement;
    fireEvent.change(field, { target: { value: "Not below 4,000 SAR." } });
    fireEvent.submit(field.closest("form")!);
    expect((await screen.findByRole("alert")).textContent).toBe(ALL_LINES["why.rules_full"][0]);
    expect(field.value).toBe("Not below 4,000 SAR.");
    fireEvent.change(field, { target: { value: "Not below 4,100 SAR." } });
    expect(screen.queryByRole("alert")).toBeNull();
  });

  it.each([["en", "Not heard clearly", "minute 5:10"], ["ar", "لم أسمع هذه الكلمة بوضوح", "الدقيقة 5:10"], ["ur", "یہ لفظ صاف سنائی نہیں دیا", "منٹ 5:10"]] as const)("shows in %s, below all that is known, the way to a line that was not heard clearly, and no word of it", async (lang, mark, minute) => {
    const source = sampleSource(lang);
    const read = source.person;
    const [said] = (await read("james")).topics.flatMap(({ proofs }) => proofs).filter(({ recordingId }) => recordingId);
    source.person = async (id) => ({ ...(await read(id)), notHeard: [{ ...said, ms: 310_000 }, { ...said, ms: 320_000, plays: false }] });
    const onOpenRecording = vi.fn();
    open({ start: james, lang, source, onOpenRecording });
    const rows = (await screen.findAllByText(mark)).map((one) => one.closest("li")!);
    expect(rows.map((row) => row.nextElementSibling)).toEqual([rows[1], null]);
    expect(plain(rows[0].textContent)).toContain(minute);
    for (const row of rows) fireEvent.click(within(row).getByRole("button"));
    expect(onOpenRecording.mock.calls).toEqual([[said.recordingId, 310_000], [said.recordingId, 320_000]]);
    expect(within(rows[0]).getByRole("button").textContent).not.toBe(within(rows[1]).getByRole("button").textContent);
  });

  it("shows such a line also where nothing else is known", async () => {
    const source = sampleSource("en");
    const read = source.person;
    const known = await read("james");
    const [said] = known.topics.flatMap(({ proofs }) => proofs).filter(({ recordingId }) => recordingId);
    source.person = async () => ({ ...known, topics: [], notHeard: [said] });
    open({ start: james, source });
    expect(await screen.findByText("Not heard clearly")).toBeTruthy();
    expect(screen.queryByText("Madad knows nothing here yet")).toBeNull();
  });

  it("corrects a fact, or takes it off the list, from its own menu", async () => {
    const { source } = open({ start: james });
    const verdict = vi.spyOn(source, "verdict");
    const menu = async (what: string, item: string) => { fireEvent.click(await screen.findByRole("button", { name: `More: ${what}` })); fireEvent.click(await screen.findByRole("menuitem", { name: item })); };
    await menu("Website price", "Fix");
    const dialog = await screen.findByRole("dialog", { name: "Website price" });
    const field = within(dialog).getByRole("textbox", { name: "What is right?" }) as HTMLInputElement;
    expect(field.value).toBe("5,000 SAR");
    fireEvent.change(field, { target: { value: "5,500 SAR" } });
    press("Save", dialog);
    expect(await screen.findByText("5,500 SAR")).toBeTruthy();
    await menu("Mobile app", "Not important");
    await waitFor(() => expect(screen.queryByText("Mobile app")).toBeNull());
    expect(verdict.mock.calls).toEqual([["james", "price", { say: "fixed", value: "5,500 SAR" }], ["james", "app", { say: "not_important" }]]);
    // What our user typed is a proof, and nothing opens for it.
    const row = screen.getByText("5,500 SAR").closest("li")!;
    expect(within(row).queryByRole("button", { name: /Hear it|Open/ })).toBeNull();
  });

  it("has no button for a proof that nothing here can open", async () => {
    open({ start: james, onOpenRecording: vi.fn() });
    await screen.findByRole("button", { name: "Hear it: Website price" });
    expect(screen.queryByRole("button", { name: "Open: Mobile app" })).toBeNull();
    cleanup();
    open({ start: james });
    await screen.findByText("Website price");
    expect(screen.queryByRole("button", { name: /^(Hear it|Open): / })).toBeNull();
  });

  it("takes one choice of files at a time, says that it adds them, and looks again while they are read", async () => {
    const { source } = open({ start: james, startTab: "documents" });
    let done: () => void = () => undefined;
    const added = vi.spyOn(source, "addFiles").mockImplementation(() => new Promise((ok) => { done = ok; }));
    const input = await screen.findByTestId("people-files");
    const choose = () => fireEvent.change(input, { target: { files: [new File(["x"], "plan.pdf")] } });
    choose();
    expect(await screen.findByText("Adding")).toBeTruthy();
    choose();
    expect(added).toHaveBeenCalledTimes(1);
    await act(async () => { done(); });
    await waitFor(() => expect(screen.queryByText("Adding")).toBeNull());
  });

  it("keeps an answer that comes from a private rule behind Show", async () => {
    const source = sampleSource("en");
    source.tryIt = async (): Promise<TryAnswer> => ({ kind: "rule", title: "This is against your rule", text: "Not below 4,500.", proof: null, ruleNumber: 1, private: true, say: [] });
    open({ source, start: james });
    const panel = await screen.findByRole("complementary", { name: "Try it before the call" });
    expect(await within(panel).findByText("Private rule")).toBeTruthy();
    expect(within(panel).queryByText("Not below 4,500.")).toBeNull();
    press("Show", panel);
    expect(within(panel).getByText("Not below 4,500.")).toBeTruthy();
    press("“Okay.”", panel);
    expect(await within(panel).findByText("Private rule")).toBeTruthy();
    expect(within(panel).queryByText("Not below 4,500.")).toBeNull();
  });

  it("says why a sentence could not be tried, in place of an answer", async () => {
    const source = sampleSource("en");
    const says = { rate_limited: ALL_LINES["why.rate_limited"][0], failed: "Nothing is lost. Try again in a moment." } as const;
    let why: keyof typeof says = "rate_limited";
    source.tryIt = () => Promise.reject(new PeopleError(why));
    open({ source, start: james });
    const panel = await screen.findByRole("complementary", { name: "Try it before the call" });
    expect(await within(panel).findByText(says.rate_limited)).toBeTruthy();
    expect(within(panel).queryByText(says.failed)).toBeNull();
    why = "failed";
    press("“Okay.”", panel);
    expect(await within(panel).findByText(says.failed)).toBeTruthy();
    expect(within(panel).queryByText("Nothing to fix")).toBeNull();
  });

  it("tries the first sentence by itself, and a slow older answer never replaces a newer one", async () => {
    const source = sampleSource("en");
    const real = source.tryIt;
    let late: () => void = () => undefined;
    source.tryIt = (id, words) => (words.includes("six pages") ? new Promise((done) => { late = () => void real(id, words).then(done); }) : real(id, words));
    open({ source, start: james });
    const panel = await screen.findByRole("complementary", { name: "Try it before the call" });
    expect(await within(panel).findByText("Careful: the price changed")).toBeTruthy();
    expect(within(panel).getByText("We agreed 5,000 riyals for the website on 1 December.")).toBeTruthy();
    press(/six pages/, panel);
    press("“Okay.”", panel);
    expect(await within(panel).findByText("Nothing to fix")).toBeTruthy();
    expect(panel.querySelector(".el-people-answer__text")!.textContent!.replace(/[\u2066-\u2069\u200e\u200f]/g, ""), "quoted once").toContain(" “Okay.” needs no check.");
    await act(async () => { late(); await Promise.resolve(); await Promise.resolve(); await Promise.resolve(); });
    expect(within(panel).queryByText("This changed on 1 December")).toBeNull();
    expect(within(panel).getByText("Nothing to fix")).toBeTruthy();
  });

  it("changes the label, the name and the switch, and has no button for what the app cannot do yet", async () => {
    const { source } = open({ start: james });
    expect(screen.queryByRole("button", { name: "Open call window" })).toBeNull();
    fireEvent.click(await screen.findByRole("button", { name: /What is it\?|Client/ }));
    fireEvent.click(await screen.findByRole("menuitemradio", { name: "Supplier" }));
    await waitFor(async () => expect((await source.person("james")).row.label).toBe("supplier"));
    fireEvent.click(screen.getByRole("switch", { name: "New calls with James are added here" }));
    await waitFor(async () => expect((await source.person("james")).auto).toBe(false));
    press("Rename");
    const dialog = await screen.findByRole("dialog");
    fireEvent.change(within(dialog).getByRole("textbox", { name: "Name" }), { target: { value: "James · Harbor" } });
    press("Save", dialog);
    expect(await screen.findByRole("heading", { name: "James · Harbor" })).toBeTruthy();
  });
});

describe("whether the person is a man or a woman", () => {
  const button = (name: string | RegExp) => screen.findByRole("button", { name });
  const pick = (name: string) => fireEvent.click(screen.getByRole("menuitemradio", { name }));

  it("starts with not said, takes each answer and takes it back", async () => {
    const { source } = open({ start: james });
    fireEvent.click(await button("Is James a man or a woman? Not said"));
    expect(screen.getAllByRole("menuitemradio").map((item) => [item.textContent, item.getAttribute("aria-checked")])).toEqual([["Man", "false"], ["Woman", "false"], ["Not said", "true"]]);
    expect(screen.getByText("Arabic and Urdu have different words for each.")).toBeTruthy();
    pick("Man");
    expect(plain((await button("Is James a man or a woman? Man")).textContent)).toBe("James: Man");
    expect(screen.queryByText("Arabic and Urdu have different words for each.")).toBeNull();
    expect((await source.person("james")).forms).toEqual([{ name: "James", form: "him" }]);
    fireEvent.click(await button("Is James a man or a woman? Man"));
    pick("Not said");
    await button("Is James a man or a woman? Not said");
    expect((await source.person("james")).forms).toEqual([{ name: "James", form: null }]);
  });

  it("asks it of each person of a company, and of nobody in a project", async () => {
    const source = sampleSource("en");
    const person = source.person;
    source.person = async (id) => ({ ...(await person(id)), forms: id === "james" ? [{ name: "Sara", form: "her" }, { name: "Omar", form: null }] : [] });
    open({ start: james, source });
    expect(plain((await button("Is Sara a man or a woman? Woman")).textContent)).toBe("Sara: Woman");
    expect(plain((await button("Is Omar a man or a woman? Not said")).textContent)).toBe("Omar: Not said");
    cleanup();
    open({ start: { page: "person", id: "web" }, source });
    await screen.findByRole("heading", { level: 1 });
    expect(screen.queryByText(/man or a woman|Man or woman/)).toBeNull();
  });

  it("stays as it was when it could not be saved", async () => {
    const source = sampleSource("en");
    source.setForm = () => Promise.reject(new PeopleError("offline"));
    open({ start: james, source });
    fireEvent.click(await button("Is James a man or a woman? Not said"));
    pick("Woman");
    expect(await screen.findByText(/offline/i)).toBeTruthy();
    await button("Is James a man or a woman? Not said");
  });
});

describe("where the person is", () => {
  const evening = () => new Date("2027-01-07T22:30:00Z");
  const ahmed = { page: "person", id: "ahmed" } as const;
  const place = () => screen.getByRole("combobox", { name: "City or country" }) as HTMLInputElement;
  const london = { id: "GB/london", name: "London, United Kingdom", tz: "Europe/London" };
  const askAgain = async () => { press("Another place"); await screen.findByRole("dialog", { name: "Where is James?" }); };

  it("asks, and counts nothing before the one press that says yes", async () => {
    const { source } = open({ start: james, now: evening });
    expect(plain((await screen.findByText(/United Kingdom/)).textContent)).toBe("London, United Kingdom?");
    expect(screen.getByText("So Madad knows the days off and the clock there.")).toBeTruthy();
    expect(screen.queryByText(/there now/)).toBeNull();
    expect((await source.person("james")).where).toBeUndefined();
    fireEvent.click(screen.getByRole("button", { name: /^Yes: / }));
    expect(plain((await screen.findByText(/there now/)).textContent)).toMatch(/10:30 PM there now$/);
    expect((await source.person("james"))).toMatchObject({ where: london, where_guess: undefined });
    await waitFor(() => expect(document.activeElement).toBe(screen.getByRole("button", { name: "Where is James? London, United Kingdom" })));
  });

  it("takes No as no: the question is gone and nothing is known", async () => {
    const { source } = open({ start: james });
    fireEvent.click(await screen.findByRole("button", { name: /^No: / }));
    expect(await screen.findByRole("button", { name: "Where is James?" })).toBeTruthy();
    expect(screen.queryByText(/United Kingdom/)).toBeNull();
    expect(await source.person("james")).toMatchObject({ where: undefined, where_guess: undefined });
  });

  it("keeps the question when the answer could not be saved", async () => {
    const { source } = open({ start: james });
    await screen.findByText(/United Kingdom/);
    source.fail = "failed";
    fireEvent.click(screen.getByRole("button", { name: /^Yes: / }));
    expect(await screen.findByText("This was not saved. Try again.")).toBeTruthy();
    expect(screen.getByRole("button", { name: /^Yes: / })).toBeTruthy();
    expect(screen.queryByText(/there now/)).toBeNull();
  });

  it("finds a place by its first letters, with the keyboard alone, and the field of another place is empty", async () => {
    const { source } = open({ start: james, now: evening });
    await screen.findByText(/United Kingdom/);
    await askAgain();
    expect(place().value).toBe("");
    fireEvent.change(place(), { target: { value: "pak" } });
    expect(screen.getAllByRole("option").map((o) => o.textContent)).toEqual(["Pakistan", "Karachi, Pakistan", "Lahore, Pakistan"]);
    fireEvent.keyDown(place(), { key: "ArrowDown" });
    fireEvent.keyDown(place(), { key: "Enter" });
    expect(place().value).toBe("Karachi, Pakistan");
    expect(screen.queryByRole("option")).toBeNull();
    press("Save");
    expect(await screen.findByText(/there now/)).toBeTruthy();
    expect((await source.person("james")).where).toEqual({ id: "PK/karachi", name: "Karachi, Pakistan", tz: "Asia/Karachi" });
  });

  it("shows no time for a country with several clocks, and asks for the city instead of picking one", async () => {
    const { source } = open({ start: { page: "person", id: "sara" }, now: evening });
    fireEvent.click(await screen.findByRole("button", { name: "Yes: United States" }));
    const city = await screen.findByRole("button", { name: "Which city?" });
    expect(screen.queryByText(/there now/)).toBeNull();
    expect((await source.person("sara")).where).toEqual({ id: "US", name: "United States", tz: undefined });
    fireEvent.click(city);
    await screen.findByRole("dialog", { name: "Where is Sara?" });
    fireEvent.change(place(), { target: { value: "chi" } });
    fireEvent.click(screen.getByRole("option", { name: "Chicago, United States" }));
    press("Save");
    expect(plain((await screen.findByText(/there now/)).textContent)).toMatch(/4:30 PM there now$/);
    expect(screen.queryByRole("button", { name: "Which city?" })).toBeNull();
  });

  it("saves no place that is only half written, and takes one that is written out", async () => {
    const { source } = open({ start: james });
    await screen.findByText(/United Kingdom/);
    await askAgain();
    fireEvent.change(place(), { target: { value: "Pakist" } });
    fireEvent.blur(place());
    press("Save");
    expect(await screen.findByText("Choose a place from the list.")).toBeTruthy();
    fireEvent.change(place(), { target: { value: "Atlantis" } });
    expect(screen.getByText("No place with this name")).toBeTruthy();
    expect((await source.person("james")).where).toBeUndefined();
    fireEvent.change(place(), { target: { value: "saudi arabia" } });
    fireEvent.blur(place());
    press("Save");
    await waitFor(async () => expect((await source.person("james")).where?.id).toBe("SA"));
  });

  it("changes a place, takes it away, and Undo brings it back", async () => {
    const { source } = open({ start: ahmed });
    const line = () => screen.findByRole("button", { name: /^Where is Ahmed\? / });
    fireEvent.click(await line());
    fireEvent.click(await screen.findByRole("menuitem", { name: "Change" }));
    await screen.findByRole("dialog", { name: "Where is Ahmed?" });
    expect(place().value).toBe("Riyadh, Saudi Arabia");
    fireEvent.change(place(), { target: { value: "dub" } });
    fireEvent.click(screen.getByRole("option", { name: "Dubai, United Arab Emirates" }));
    press("Save");
    const dubai = { id: "AE/dubai", name: "Dubai, United Arab Emirates", tz: "Asia/Dubai" };
    await waitFor(async () => expect((await source.person("ahmed")).where).toEqual(dubai));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    fireEvent.click(await line());
    fireEvent.click(await screen.findByRole("menuitem", { name: "Take away" }));
    expect(await screen.findByText("The place is taken away")).toBeTruthy();
    expect((await source.person("ahmed")).where).toBeUndefined();
    press(/Undo/);
    await waitFor(async () => expect((await source.person("ahmed")).where).toEqual(dubai));
  });

  it("draws nothing about places when the source knows none, and asks nobody where a project is", async () => {
    const source = sampleSource("en");
    const real = source.person;
    source.person = async (id) => ({ ...await real(id), places: undefined });
    open({ source, start: james });
    await screen.findByText("Website price");
    expect(screen.queryByText(/United Kingdom|Where is/)).toBeNull();
    cleanup();
    open({ start: { page: "person", id: "warehouse" } });
    await screen.findByRole("heading", { name: "New warehouse" });
    expect(screen.queryByRole("button", { name: /Where is/ })).toBeNull();
  });

  it("names the day when it is another one there, and stays silent about a clock it does not know", () => {
    const now = new Date("2027-01-07T10:30:00Z");
    expect(plain(clockThere("Pacific/Kiritimati", wordsOf("en"), now))).toBe("Friday, 12:30 AM");
    expect(plain(clockThere("Pacific/Pago_Pago", wordsOf("en"), now))).toBe("Wednesday, 11:30 PM");
    expect(clockThere("Moon/Base", wordsOf("en"), now)).toBeNull();
  });
});

describe("Teach Madad", () => {
  it("shows the three steps with what was read, and never more than five facts at a time", async () => {
    const source = sampleSource("en");
    const real = source.teaching;
    source.teaching = async (id) => {
      const t = await real(id);
      return { ...t, toCheck: Array.from({ length: 9 }, (_, i) => ({ ...t.toCheck[0], id: `f${i}`, topic: `Topic ${i}` })) };
    };
    open({ source, start: teach });
    expect(await screen.findByRole("heading", { name: "Teach Madad about James" })).toBeTruthy();
    expect(within(screen.getByRole("list", { name: "Add" })).getAllByRole("listitem").map((li) => plain(li.textContent))).toEqual([
      "Quotation-v2.pdf3 pagesRead", "Call with JamesTue 1 Dec 2026 · 31 minRead", "You, about JamesYour voice · 0:52Read", "WhatsApp chat with JamesPasted text · 46 messagesRead",
    ]);
    expect(within(screen.getByRole("list", { name: "Madad found these. Are they right?" })).getAllByRole("listitem")).toHaveLength(CHECK_AT_ONCE);
    expect(screen.getByText("Madad is ready for James")).toBeTruthy();
    expect(screen.queryByRole("button", { name: "Just talk about it" })).toBeNull();
  });

  it("has the call window's own look for Hear it and for the soft buttons", async () => {
    open({ start: teach, onOpenRecording: vi.fn() });
    const hear = await screen.findAllByRole("button", { name: /^Hear it: / });
    expect(hear.map((b) => b.querySelector("svg")!.dataset.icon)).toEqual(hear.map(() => "play"));
    const css = (file: string) => readFileSync(join(__dirname, file), "utf8");
    const tint = /--mdf-tint: ([^;]+);/.exec(css("../../madad/frame/frame.css"))![1];
    expect(/\.el-people-soft\.el-button[^{]*\{ background: ([^;]+);/.exec(css("people.css"))![1]).toBe(tint);
  });

  it("asks which of two prices is right, then takes Right, Fix and Not important", async () => {
    const { source } = open({ start: teach });
    const verdict = vi.spyOn(source, "verdict");
    const real = source.choose.bind(source);
    let save = () => {};
    const choose = vi.spyOn(source, "choose").mockImplementation((...asked) => new Promise<void>((done) => { save = done; }).then(() => real(...asked)));
    const prices = await screen.findByRole("group", { name: "Two prices. Which one is right?" });
    const marked = () => within(prices).getAllByRole("button").filter((b) => b.dataset.picked !== undefined).map((b) => plain(b.querySelector("b")!.textContent));
    // Nobody but our user says which one is right: none is marked before a press, and then the one that was pressed.
    expect(marked()).toEqual([]);
    press(/^5,000\sSAR/, prices);
    await waitFor(() => expect(marked()).toEqual(["5,000 SAR"]));
    save();
    await waitFor(() => expect(screen.queryByText("Two prices. Which one is right?")).toBeNull());
    expect(choose).toHaveBeenCalledWith("james", "price", "f-5000");
    press("Right: Mobile app");
    await waitFor(() => expect(screen.queryByRole("button", { name: "Right: Mobile app" })).toBeNull());
    press("Fix: First payment");
    const dialog = await screen.findByRole("dialog");
    fireEvent.change(within(dialog).getByRole("textbox", { name: "What is right?" }), { target: { value: "40% first" } });
    press("Save", dialog);
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    press("Not important: Who decides");
    expect(await screen.findByText("All checked")).toBeTruthy();
    expect(verdict.mock.calls).toEqual([
      ["james", "c1", { say: "right" }], ["james", "c2", { say: "fixed", value: "40% first" }], ["james", "c3", { say: "not_important" }],
    ]);
  });

  it("sends one answer for two quick presses", async () => {
    const { source } = open({ start: teach });
    let done: () => void = () => undefined;
    const verdict = vi.spyOn(source, "verdict").mockImplementation(() => new Promise((ok) => { done = ok; }));
    const right = await screen.findByRole("button", { name: "Right: Mobile app" });
    fireEvent.click(right);
    fireEvent.click(right);
    press("Not important: Mobile app");
    expect(verdict).toHaveBeenCalledTimes(1);
    await act(async () => { done(); });
  });

  it("asks the sentence that stands there again when something was confirmed, so its answer is never the old one", async () => {
    const { source } = open({ start: teach });
    const asked = vi.spyOn(source, "tryIt");
    await screen.findByText("Careful: the price changed");
    const before = asked.mock.calls.length;
    press("Right: Mobile app");
    await waitFor(() => expect(asked.mock.calls.slice(before)).toEqual([["james", "So it’s four thousand, right?"]]));
  });

  it("has two steps while a sentence cannot be tried, and offers only what works", async () => {
    const source = sampleSource("en");
    delete source.tryIt;
    delete source.addText;
    open({ source, start: teach });
    await screen.findByRole("heading", { name: "Teach Madad about James" });
    expect(screen.getAllByRole("heading", { level: 2 })).toHaveLength(2);
    expect(screen.queryByRole("button", { name: "Paste text" })).toBeNull();
    expect(screen.queryByRole("textbox", { name: "What could James say?" })).toBeNull();
    expect(screen.getByText("Madad is ready for James")).toBeTruthy();
  });

  it("adds a call and pasted text, and says it is reading instead of ready", async () => {
    open({ start: teach });
    fireEvent.click(await screen.findByRole("button", { name: "Choose calls" }));
    let dialog = await screen.findByRole("dialog");
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /Storage and delivery/ }));
    press("Add 1 call", dialog);
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    press("Paste text");
    dialog = await screen.findByRole("dialog");
    fireEvent.change(within(dialog).getByRole("textbox", { name: "Your text" }), { target: { value: "Hello" } });
    press("Add", dialog);
    await waitFor(() => expect(within(screen.getByRole("list", { name: "Add" })).getAllByRole("listitem")).toHaveLength(6));
    expect(screen.getByText("Madad is reading")).toBeTruthy();
    expect(screen.queryByText("Madad is ready for James")).toBeNull();
  });

  it("answers a sentence, and reads what is right instead", async () => {
    const { source } = open({ start: teach });
    const rate = vi.spyOn(source, "rateTry");
    const field = await screen.findByRole("textbox", { name: "What could James say?" }) as HTMLInputElement;
    expect(field.value).toBe("So it’s four thousand, right?");
    fireEvent.change(field, { target: { value: "Can you start before I pay?" } });
    fireEvent.submit(field.closest("form")!);
    expect(await screen.findByText("This is against your rule")).toBeTruthy();
    expect(screen.getByText("Your rules · number 2")).toBeTruthy();
    press("Correct it");
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText("Madad reads it. What it finds then waits under “Check”.")).toBeTruthy();
    fireEvent.change(within(dialog).getByRole("textbox", { name: "What is right?" }), { target: { value: "After the first half, yes." } });
    press("Save", dialog);
    expect(await screen.findByText("Thank you. Madad reads it now.")).toBeTruthy();
    expect(rate).toHaveBeenCalledWith("james", expect.objectContaining({ kind: "rule" }), { good: false, text: "After the first half, yes." });
    expect(within(screen.getByRole("list", { name: "Add" })).getByText("After the first half, yes.")).toBeTruthy();
    // Another sentence can be rated again, and "Good answer" says no more than it does.
    fireEvent.change(field, { target: { value: "Okay." } });
    fireEvent.submit(field.closest("form")!);
    fireEvent.click(await screen.findByRole("button", { name: "Good answer" }));
    expect(await screen.findByText("Thank you.")).toBeTruthy();
    expect(rate).toHaveBeenLastCalledWith("james", expect.objectContaining({ kind: "quiet" }), { good: true });
  });

  it("does not say thank you for a correction that was not saved", async () => {
    const { source } = open({ start: teach });
    fireEvent.click(await screen.findByRole("button", { name: "Correct it" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.change(within(dialog).getByRole("textbox"), { target: { value: "Yes, after half." } });
    source.fail = "failed";
    press("Save", dialog);
    expect(await screen.findByText("This was not saved. Try again.")).toBeTruthy();
    expect(screen.queryByText(/^Thank you/)).toBeNull();
    expect((within(dialog).getByRole("textbox") as HTMLTextAreaElement).value).toBe("Yes, after half.");
  });
});

describe("the first time, waiting and failing", () => {
  it("explains the place when nobody is there", async () => {
    open({}, { empty: true });
    expect(await screen.findByText("Everything about one person or project, in one place.")).toBeTruthy();
    expect(screen.queryByRole("searchbox")).toBeNull();
    // The kinds are words of one line, not six frames that look like buttons and do nothing.
    expect(plain(document.querySelector(".el-people-first__kinds")?.textContent)).toBe("For example: Client · Supplier · Developer · Team · Project · Interview");
    // What there is to do stands above the three lines that explain it: in a small window it was below the edge.
    const add = screen.getByRole("button", { name: "Add a person or project" });
    expect(add.compareDocumentPosition(screen.getByText("Put calls, voice notes and files inside.")) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.getByText("You agreed 5,000").parentElement, "nobody looks for that call").toHaveTextContent(/^Example/);
  });

  it("shows somebody who has calls and nobody yet the calls too, and puts them in the file of a new person", async () => {
    const source = sampleSource("en", { empty: true });
    const loose = (await sampleSource("en").list()).loose;
    source.list = async () => ({ people: [], loose, suggestion: null });
    const added = vi.spyOn(source, "add");
    const filed = vi.spyOn(source, "file");
    open({ source });
    expect(await screen.findByText("Everything about one person or project, in one place.")).toBeTruthy();
    expect(screen.getByText("2 calls are not in a file yet")).toBeTruthy();
    expect(screen.queryByText("Nothing found")).toBeNull();
    expect([...document.querySelectorAll(".el-button--primary")].map((b) => b.textContent), "one main button").toEqual(["Add a person or project"]);
    press("Choose myself");
    const dialog = await screen.findByRole("dialog");
    fireEvent.click(within(dialog).getByRole("checkbox", { name: /A short question/ }));
    press("Put in the file", dialog);
    expect(await within(dialog).findByText("Write a name first.")).toBeTruthy();
    expect(added).not.toHaveBeenCalled();
    fireEvent.change(within(dialog).getByRole("textbox", { name: /Name/ }), { target: { value: "Lina" } });
    press("Put in the file", dialog);
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect([added.mock.calls, filed.mock.calls]).toEqual([[["Lina", "client"]], [[["loose-2"], "new-1"]]]);
  });

  it("says that it loads, under the page's own heading", () => {
    open({}, { wait: true });
    expect(screen.getByText("Loading")).toBeTruthy();
    expect(screen.getByRole("heading", { level: 1 }).textContent).toBe("People & projects");
  });

  it.each([["offline", "You are offline"], ["failed", "This could not be opened"]] as const)("says %s in plain words, and Try again opens it", async (fail, title) => {
    const { source } = open({}, { fail });
    expect(await screen.findByText(title)).toBeTruthy();
    expect(screen.getAllByRole("heading", { level: 1 })).toHaveLength(1);
    source.fail = null;
    press("Try again");
    expect(await screen.findByRole("button", { name: "James · Harbor Foods" })).toBeTruthy();
  });

  // The menu leads to what the app had before, which does not need the answer that failed.
  it.each([["list", undefined, "The place"], ["person", james, "The person"], ["teach", teach, "The person"]] as const)("keeps the app's own menu when the page of the %s fails", async (_, start, menu) => {
    open({ start, listMenu: <button>The place</button>, personMenu: <button>The person</button> }, { fail: "failed" });
    const failure = (await screen.findByText("This could not be opened")).closest("section")!;
    expect(within(failure).getAllByRole("button").map((b) => b.textContent)).toEqual(["Try again", menu]);
  });

  it("keeps what is on the screen when a change cannot be saved", async () => {
    const { source } = open();
    await screen.findByRole("button", { name: "James · Harbor Foods" });
    source.fail = "offline";
    press("Put in Ahmed’s file");
    expect(await screen.findByText("You are offline. This was not saved.")).toBeTruthy();
    expect(cards()).toHaveLength(6);
    expect(screen.getByText("2 calls are not in a file yet")).toBeTruthy();
  });

  it("keeps an open page when a later answer fails, and says why it may be old", async () => {
    const source = sampleSource("en");
    const real = source.list;
    let answers = 0;
    source.list = () => (++answers === 1 ? real() : Promise.reject(new PeopleError("offline")));
    open({ source });
    fireEvent.click(await screen.findByRole("button", { name: "Put in Ahmed’s file" }));
    expect(await screen.findByText("You are offline. This is what was saved last.")).toBeTruthy();
    expect(cards()).toHaveLength(6);
  });

  it("never puts a person's words in an error", () => {
    expect(new PeopleError("failed").message).toBe("people: failed");
  });
});

describe("the three languages", () => {
  it.each(["ar", "ur"] as const)("draws the page in %s from right to left, with a quote in its own direction", async (lang) => {
    const { container } = open({ lang, start: james });
    const { w } = wordsOf(lang);
    expect(await screen.findByRole("list", { name: w("knows") })).toBeTruthy();
    expect(container.querySelector(".el-people")!.getAttribute("dir")).toBe("rtl");
    const quote = screen.getByText("“Five thousand for the website is fine.”");
    expect([quote.getAttribute("lang"), quote.getAttribute("dir")]).toEqual(["en", "ltr"]);
    // The whole quote stands in a title: it is read in the quote's own voice, and cut at the quote's own end.
    const line = quote.closest("[title]")!;
    expect([line.getAttribute("lang"), line.getAttribute("dir")]).toEqual(["en", "ltr"]);
  });

  it.each(["ar", "ur"] as const)("keeps a number in a %s line the way it is written", async (lang) => {
    const { container } = open({ lang, start: james, startTab: "rules" });
    await screen.findByRole("list", { name: wordsOf(lang).w("rules") });
    expect([...container.querySelectorAll(".el-people-row__rule bdi")].map((b) => b.textContent)).toEqual(["50%"]);
    const shown = (text: string) => render(<p>{inOrder(text)}</p>).container.querySelectorAll("bdi").length;
    expect([shown("50% must be paid"), shown("Homepage کا متن"), shown("قیمت 5,000 ہے")]).toEqual([0, 0, 1]);
  });

  it("has every line and every number form in English, Arabic and Urdu, with the same values to fill", () => {
    const holes = (text: string) => [...text.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort().join();
    for (const [key, line] of Object.entries(ALL_LINES)) {
      expect(line, key).toHaveLength(3);
      for (const text of line) {
        expect(text.trim(), key).not.toBe("");
        expect(new Set(holes(text).split(",")), key).toEqual(new Set(holes(line[0]).split(",")));
      }
      expect(line[1], key).toMatch(/[\u0600-\u06ff]/);
      expect(line[2], key).toMatch(/[\u0600-\u06ff]/);
    }
    for (const [key, forms] of Object.entries(ALL_COUNTS)) for (const form of forms) expect(form.other, key).toBeTruthy();
    // Arabic says one and two without the digit, and has its own form from 3 to 10.
    const { n } = wordsOf("ar");
    expect([1, 2, 7, 11].map((x) => plain(n("calls", x)))).toEqual(["مكالمة واحدة", "مكالمتان", "7 مكالمات", "11 مكالمة"]);
  });

  it("keeps right to left where a filled-in line has no letter of its own, so a day stands before its time", () => {
    // A value stands in an isolate, and an isolate takes its direction from the first letter outside the ones in it.
    const own = (text: string) => text.replace(/\{\w+\}/g, "");
    for (const [key, line] of Object.entries(ALL_LINES)) for (const text of line.slice(1)) expect(own(text), key).toMatch(/\p{L}|\u200f/u);
    for (const [key, count] of Object.entries(ALL_COUNTS)) for (const forms of count.slice(1)) for (const text of Object.values(forms)) expect(own(text), key).toMatch(/\p{L}|\u200f/u);
    for (const lang of ["ar", "ur"] as const) {
      const when = nextWhen(new Date(2027, 0, 8, 10).toISOString(), wordsOf(lang), SAMPLE_NOW);
      expect(when.replace(/\u2068[^\u2068\u2069]*\u2069/g, ""), lang).toBe("\u200f، ");
    }
  });

  it("keeps a price and its currency on one line", () => {
    const drawn = (text: string) => render(<p>{inOrder(text)}</p>).container.textContent;
    expect(drawn("3,200 SAR a month")).toBe("3,200\u00a0SAR a month");
    expect(drawn("السعر 4,000 ريال لكل موقع")).toBe("السعر 4,000\u00a0ريال لكل موقع");
    expect(drawn("50 responsibilities")).toBe("50 responsibilities");
  });

  it("keeps a minute and a page on one line with their numbers", () => {
    for (const lang of ["en", "ar", "ur"] as const) {
      const { w } = wordsOf(lang);
      expect(w("minute", { time: "14:32" })).toMatch(/\S\u00a0\S/);
      expect(w("page", { n: 2 })).toMatch(/\S\u00a0\S/);
    }
  });

  it("uses no em dash and no word that promises a perfect result", () => {
    for (const text of [...Object.values(ALL_LINES).flat(), ...Object.values(ALL_COUNTS).flatMap((c) => c.flatMap((f) => Object.values(f)))]) {
      // "AI notes" and "AI credits" are names of the app itself (a switch, what a plan holds): a sentence about them calls them so.
      expect(text.replace(/AI (notes|credits|کریڈٹس)/g, "")).not.toMatch(/—|100%|99%|\bAI\b/);
    }
  });
});

describe("small rules", () => {
  onDay(SAMPLE_NOW);

  it("names, letters and days", () => {
    expect([shortName("James · Harbor Foods"), shortName("Website team"), firstLetter("“jo”"), firstLetter("…")]).toEqual(["James", "Website team", "J", ""]);
    const words = wordsOf("en");
    // The time itself never breaks in two.
    expect(nextWhen(new Date(2027, 0, 8, 10).toISOString(), words, SAMPLE_NOW)).toBe("tomorrow, 10:00\u00a0AM");
    expect(nextWhen(new Date(2027, 0, 13, 16).toISOString(), words, SAMPLE_NOW)).toBe("Wednesday, 4:00\u00a0PM");
    expect(lastWhen(new Date(2027, 0, 6, 15).toISOString(), words, SAMPLE_NOW)).toBe("yesterday");
    expect(lastWhen(new Date(2027, 0, 3, 10).toISOString(), words, SAMPLE_NOW)).toBe("Sunday 3 January");
    // A day of another year always has it.
    expect(lastWhen(new Date(2026, 11, 29, 10).toISOString(), words, SAMPLE_NOW)).toBe("Tuesday 29 December 2026");
    expect(nextWhen(new Date(2027, 1, 14, 16).toISOString(), words, SAMPLE_NOW)).toBe("14 February, 4:00\u00a0PM");
    expect(nextWhen(new Date(2028, 0, 14, 16).toISOString(), words, SAMPLE_NOW)).toBe("14 January 2028, 4:00\u00a0PM");
    const day = (year: number) => new Date(year, 10, 24, 10).toISOString();
    expect([dayShort(day(2027), "en"), dayShort(day(2026), "en"), dayShort(day(2026), "ar"), dayShort(day(2026), "ur")]).toEqual(["24 Nov", "24 Nov 2026", "24 نوفمبر 2026", "24 نومبر 2026"]);
  });

  it("searches without capitals, accents or commas, every word somewhere", () => {
    const row = { name: "Zoë · Harbor", agreedLine: "Website 5,000 SAR", openLine: null } as PersonRow;
    expect([matches(row, "ZOE 5000"), matches(row, "website zoe"), matches(row, "zoe 6000"), matches(row, "  ")]).toEqual([true, true, false, true]);
  });

  it("names each proof by its own kind, and says Calls only when all are calls", () => {
    const words = wordsOf("en");
    const call = (d: number, ms: number | null): Proof => ({ kind: "call", opens: true, at: new Date(2026, 11, d, 15, 12).toISOString(), ms, page: null, name: null });
    const paper: Proof = { kind: "document", opens: true, at: null, ms: null, page: 2, name: "Quotation-v2.pdf" };
    const mail: Proof = { kind: "email", opens: true, at: new Date(2026, 10, 20, 9).toISOString(), ms: null, page: null, name: null };
    const said = (...proofs: Proof[]) => plain(proofsWords(proofs, words));
    expect(said(paper, call(1, 872_000))).toBe("Quotation-v2.pdf · page 2 · Call · 1 Dec 2026 · minute 14:32");
    expect(said(call(15, 224_000), call(8, null))).toBe("Calls · 8 Dec 2026 · 15 Dec 2026, minute 3:44");
    vi.setSystemTime(new Date(2026, 11, 28));
    expect(said(call(15, 224_000), call(8, null))).toBe("Calls · 8 Dec · 15 Dec, minute 3:44");
    expect(said(mail, call(1, null))).toBe("Old email · 20 Nov 2026 · Call · 1 Dec 2026");
    expect(said({ ...call(1, 1), opens: false })).toBe("");
  });

  it("puts a proof that opens before one that is gone", () => {
    const proof = (opens: boolean, ms: number) => ({ kind: "call" as const, opens, ms, at: null, page: null, name: null });
    const topic = { id: "t", proofs: [proof(false, 1), proof(true, 2)] } as Topic;
    expect(shownTopics([topic])[0].proofs[0].ms).toBe(2);
    expect(shownTopics([{ ...topic, proofs: [proof(false, 1)] }])).toEqual([]);
  });
});
