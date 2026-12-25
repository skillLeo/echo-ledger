// People & projects (MC-10, flag md_people) on the design's invented people: the list with its filters and search, one
// person's page with the proof of each fact, Teach Madad's three steps, the first time, and what stands there while it
// loads, when it fails and when the computer is offline.
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { People, type PeopleProps } from "./People";
import { CHECK_AT_ONCE, firstLetter, matches, PeopleError, shortName, shownTopics, type PersonRow, type Topic } from "./data";
import { SAMPLE_NOW, sampleSource, type SampleOptions } from "./sample";
import { CLOCKS, COUNTRIES, countryName, findCountries } from "./places";
import { clockThere, lastWhen, nextWhen } from "./when";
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
    const added = vi.spyOn(source, "addSource");
    fireEvent.change(screen.getByTestId("people-files"), { target: { files: [new File(["x"], "plan.pdf")] } });
    await waitFor(() => expect(added).toHaveBeenCalledWith("james", { kind: "files", files: [expect.any(File)] }));
  });

  it("keeps a private rule behind Show, adds one, and brings a deleted one back", async () => {
    open({ start: james, startTab: "rules" });
    const list = await screen.findByRole("list", { name: "Your rules" });
    expect(screen.queryByText("Do not go below 4,500 SAR for the website.")).toBeNull();
    press("Show rule 1");
    expect(screen.getByText("Do not go below 4,500 SAR for the website.")).toBeTruthy();
    const field = screen.getByRole("textbox", { name: "Write a rule in your own words" }) as HTMLInputElement;
    fireEvent.change(field, { target: { value: "Never call before nine." } });
    fireEvent.submit(field.closest("form")!);
    expect(await within(list).findByText("Never call before nine.")).toBeTruthy();
    expect(field.value).toBe("");
    fireEvent.click(within(within(list).getAllByRole("listitem")[1]).getByRole("button", { name: "More" }));
    fireEvent.click(await screen.findByRole("menuitem", { name: "Delete" }));
    expect(await screen.findByText("Rule deleted")).toBeTruthy();
    await waitFor(() => expect(within(list).queryByText("50% must be paid before the work starts.")).toBeNull());
    press(/Undo/);
    expect(await within(list).findByText("50% must be paid before the work starts.")).toBeTruthy();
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

describe("where the person is", () => {
  const evening = () => new Date("2027-01-07T22:30:00Z");
  const ahmed = { page: "person", id: "ahmed" } as const;
  const country = () => screen.getByRole("combobox", { name: "Country" });
  const askAgain = async () => { press("Another place"); await screen.findByRole("dialog", { name: "Where is James?" }); };

  it("asks, and counts nothing before the one press that says yes", async () => {
    const { source } = open({ start: james, now: evening });
    expect(plain((await screen.findByText(/United Kingdom/)).textContent)).toBe("London, United Kingdom?");
    expect(screen.getByText("So Madad knows the days off and the clock there.")).toBeTruthy();
    expect(screen.queryByText(/there now/)).toBeNull();
    expect((await source.person("james")).where).toBeUndefined();
    fireEvent.click(screen.getByRole("button", { name: /^Yes: / }));
    expect(plain((await screen.findByText(/there now/)).textContent)).toMatch(/10:30 PM there now$/);
    expect((await source.person("james"))).toMatchObject({ where: { country: "GB", city: "London", tz: "Europe/London" }, where_guess: undefined });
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

  it("finds a country by its first letters, with the keyboard alone, and a city only when it is written", async () => {
    const { source } = open({ start: james });
    await screen.findByText(/United Kingdom/);
    await askAgain();
    expect((country() as HTMLInputElement).value).toBe("United Kingdom");
    fireEvent.change(country(), { target: { value: "pa" } });
    expect(screen.getAllByRole("option").map((o) => o.textContent)).toEqual(["Pakistan", "Palau", "Palestinian Territories", "Panama", "Papua New Guinea", "Paraguay"]);
    fireEvent.keyDown(country(), { key: "ArrowDown" });
    fireEvent.keyDown(country(), { key: "ArrowUp" });
    fireEvent.keyDown(country(), { key: "Enter" });
    expect((country() as HTMLInputElement).value).toBe("Pakistan");
    expect(screen.queryByRole("option")).toBeNull();
    fireEvent.change(screen.getByRole("textbox", { name: "City" }), { target: { value: " Karachi " } });
    press("Save");
    expect(await screen.findByText(/Pakistan/)).toBeTruthy();
    expect((await source.person("james")).where).toEqual({ country: "PK", city: "Karachi", tz: "Asia/Karachi" });
  });

  it("asks which clock when a country has several, and never picks one by itself", async () => {
    const { source } = open({ start: james });
    await screen.findByText(/United Kingdom/);
    await askAgain();
    fireEvent.change(country(), { target: { value: "usa" } });
    fireEvent.keyDown(country(), { key: "Enter" });
    expect((screen.getByRole("button", { name: "Save" }) as HTMLButtonElement).disabled).toBe(true);
    fireEvent.click(screen.getByRole("combobox", { name: /Same time as in/ }));
    fireEvent.click(screen.getByRole("option", { name: /Chicago/ }));
    press("Save");
    await waitFor(async () => expect((await source.person("james")).where).toEqual({ country: "US", tz: "America/Chicago" }));
  });

  it("saves no country that is only half written", async () => {
    const { source } = open({ start: james });
    await screen.findByText(/United Kingdom/);
    await askAgain();
    fireEvent.change(country(), { target: { value: "Pakist" } });
    fireEvent.blur(country());
    press("Save");
    expect(await screen.findByText("Choose a country from the list.")).toBeTruthy();
    fireEvent.change(country(), { target: { value: "Atlantis" } });
    expect(screen.getByText("No country with this name")).toBeTruthy();
    expect((await source.person("james")).where).toBeUndefined();
  });

  it("changes a place without its old city, takes it away, and Undo brings it back", async () => {
    const { source } = open({ start: ahmed });
    const line = () => screen.findByRole("button", { name: /^Where is Ahmed\? / });
    fireEvent.click(await line());
    fireEvent.click(await screen.findByRole("menuitem", { name: "Change" }));
    await screen.findByRole("dialog", { name: "Where is Ahmed?" });
    expect((screen.getByRole("textbox", { name: "City" }) as HTMLInputElement).value).toBe("Riyadh");
    fireEvent.change(country(), { target: { value: "uae" } });
    fireEvent.click(screen.getByRole("option", { name: "United Arab Emirates" }));
    expect((screen.getByRole("textbox", { name: "City" }) as HTMLInputElement).value).toBe("");
    press("Save");
    await waitFor(async () => expect((await source.person("ahmed")).where).toEqual({ country: "AE", tz: "Asia/Dubai" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    fireEvent.click(await line());
    fireEvent.click(await screen.findByRole("menuitem", { name: "Take away" }));
    expect(await screen.findByText("The place is taken away")).toBeTruthy();
    expect((await source.person("ahmed")).where).toBeUndefined();
    press(/Undo/);
    await waitFor(async () => expect((await source.person("ahmed")).where).toEqual({ country: "AE", tz: "Asia/Dubai" }));
  });

  it("knows a clock and a name in every language for each country", () => {
    const now = new Date("2027-01-07T10:30:00Z");
    expect(Object.keys(COUNTRIES)).toHaveLength(242);
    for (const [country, tz] of Object.entries(COUNTRIES)) {
      expect(clockThere(tz, wordsOf("en"), now), `${country} ${tz}`).toMatch(/\d:\d\d [AP]M$/);
      for (const lang of ["en", "ar", "ur"] as const) expect(countryName(country, lang), country).not.toBe(country);
    }
    for (const [country, cities] of Object.entries(CLOCKS)) {
      expect(cities.map((c) => c[0]), country).toContain(COUNTRIES[country]);
      expect(new Set(cities.map((c) => c[0])).size, country).toBe(cities.length);
      for (const [tz] of cities) expect(clockThere(tz, wordsOf("en"), now), tz).not.toBeNull();
    }
  });

  it("names the day when it is another one there, and stays silent about a clock it does not know", () => {
    const now = new Date("2027-01-07T10:30:00Z");
    expect(plain(clockThere("Pacific/Kiritimati", wordsOf("en"), now))).toBe("Friday, 12:30 AM");
    expect(plain(clockThere("Pacific/Pago_Pago", wordsOf("en"), now))).toBe("Wednesday, 11:30 PM");
    expect(clockThere("Moon/Base", wordsOf("en"), now)).toBeNull();
  });

  it("finds a country by its short form, and in Urdu also by its English name", () => {
    const first = (typed: string, lang: PeopleLang = "en") => findCountries(typed, lang)[0]?.country;
    expect([first("uk"), first("USA"), first("uae"), first("ksa"), first("emirates"), first("arabia"), first("turk")]).toEqual(["GB", "US", "AE", "SA", "AE", "SA", "TR"]);
    expect([first("پاک", "ur"), first("Pakistan", "ur"), first("السعودية", "ar")]).toEqual(["PK", "PK", "SA"]);
    expect(findCountries("  ", "en")).toEqual([]);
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

  it("asks which of two prices is right, then takes Right, Fix and Not important", async () => {
    const { source } = open({ start: teach });
    const verdict = vi.spyOn(source, "verdict");
    const choose = vi.spyOn(source, "choose");
    press(/^5,000 SAR/, await screen.findByRole("group", { name: "Two prices. Which one is right?" }));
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

  it("answers a sentence, and keeps a correction with its words", async () => {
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
    fireEvent.change(within(dialog).getByRole("textbox"), { target: { value: "After the first half, yes." } });
    press("Save", dialog);
    expect(await screen.findByText("Thank you. Madad keeps this.")).toBeTruthy();
    expect(rate).toHaveBeenCalledWith("james", "Can you start before I pay?", { good: false, text: "After the first half, yes." });
  });
});

describe("the first time, waiting and failing", () => {
  it("explains the place when nobody is there", async () => {
    open({}, { empty: true });
    expect(await screen.findByText("Everything about one person or project, in one place.")).toBeTruthy();
    expect(screen.queryByRole("searchbox")).toBeNull();
  });

  it("says that it loads", () => {
    open({}, { wait: true });
    expect(screen.getByText("Loading")).toBeTruthy();
  });

  it.each([["offline", "You are offline"], ["failed", "This could not be opened"]] as const)("says %s in plain words, and Try again opens it", async (fail, title) => {
    const { source } = open({}, { fail });
    expect(await screen.findByText(title)).toBeTruthy();
    source.fail = null;
    press("Try again");
    expect(await screen.findByRole("button", { name: "James · Harbor Foods" })).toBeTruthy();
  });

  it("keeps what is on the screen when a change cannot be saved", async () => {
    const { source } = open();
    await screen.findByRole("button", { name: "James · Harbor Foods" });
    source.fail = "offline";
    press("Put in Ahmed’s file");
    expect(await screen.findByText("You are offline")).toBeTruthy();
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

  it("keeps a minute and a page on one line with their numbers", () => {
    for (const lang of ["en", "ar", "ur"] as const) {
      const { w } = wordsOf(lang);
      expect(w("minute", { time: "14:32" })).toMatch(/\S\u00a0\S/);
      expect(w("page", { n: 2 })).toMatch(/\S\u00a0\S/);
    }
  });

  it("uses no em dash and no word that promises a perfect result", () => {
    for (const text of [...Object.values(ALL_LINES).flat(), ...Object.values(ALL_COUNTS).flatMap((c) => c.flatMap((f) => Object.values(f)))]) {
      expect(text).not.toMatch(/—|100%|99%|\bAI\b/);
    }
  });
});

describe("small rules", () => {
  it("names, letters and days", () => {
    expect([shortName("James · Harbor Foods"), shortName("Website team"), firstLetter("“jo”"), firstLetter("…")]).toEqual(["James", "Website team", "J", ""]);
    const words = wordsOf("en");
    expect(nextWhen(new Date(2027, 0, 8, 10).toISOString(), words, SAMPLE_NOW)).toBe("tomorrow, 10:00 AM");
    expect(nextWhen(new Date(2027, 0, 13, 16).toISOString(), words, SAMPLE_NOW)).toBe("Wednesday, 4:00 PM");
    expect(lastWhen(new Date(2027, 0, 6, 15).toISOString(), words, SAMPLE_NOW)).toBe("yesterday");
    expect(lastWhen(new Date(2027, 0, 3, 10).toISOString(), words, SAMPLE_NOW)).toBe("Sunday 3 January");
  });

  it("searches without capitals, accents or commas, every word somewhere", () => {
    const row = { name: "Zoë · Harbor", agreedLine: "Website 5,000 SAR", openLine: null } as PersonRow;
    expect([matches(row, "ZOE 5000"), matches(row, "website zoe"), matches(row, "zoe 6000"), matches(row, "  ")]).toEqual([true, true, false, true]);
  });

  it("puts a proof that opens before one that is gone", () => {
    const proof = (opens: boolean, ms: number) => ({ kind: "call" as const, opens, ms, at: null, page: null, name: null });
    const topic = { id: "t", proofs: [proof(false, 1), proof(true, 2)] } as Topic;
    expect(shownTopics([topic])[0].proofs[0].ms).toBe(2);
    expect(shownTopics([{ ...topic, proofs: [proof(false, 1)] }])).toEqual([]);
  });
});
