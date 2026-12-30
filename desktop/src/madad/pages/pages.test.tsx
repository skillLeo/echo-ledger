import { cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { after, before, goal, people } from "../../../scripts/screens/madadPagesData";
import { FrameView } from "../frame/FrameView";
import { word, type WindowLang } from "../words";
import { After, AfterGone, type AfterProps } from "./After";
import { Before, GOAL_LETTERS, type BeforeProps } from "./Before";
import type { AfterData } from "./data";
import { FilePicker, plain, type FilePickerProps } from "./FilePicker";
import { LearnedCards } from "./LearnedCards";
import { AfterStrip, AfterStripHead, BeforeStrip } from "./strips";
import { Words } from "./Words";

const LANGS: WindowLang[] = ["en", "ar", "ur"];
const button = (name: string | RegExp) => screen.getByRole<HTMLButtonElement>("button", { name });
const beforePage = (props: Partial<BeforeProps> = {}) => render(<Before lang="en" assistant="Madad" data={before("en", "ready")} goal="" onGoal={() => {}} onCheck={() => {}} onPick={() => {}} onHear={() => {}} {...props} />);
const afterPage = (props: Partial<AfterProps> = {}) => render(<After lang="en" assistant="Madad" data={after("en", "agreed")} goal="" onStep={() => {}} onRemind={() => {}} onWhatsApp={() => {}} onCopy={() => {}} onEdit={null} learned={null} {...props} />);
const picker = (props: Partial<FilePickerProps> = {}) => render(<FilePicker lang="en" assistant="Madad" people={people("en")} picked="p0" onPick={() => {}} onAdd={() => {}} {...props} />);

it("draws every state in every language, with no word and no place in it missing", () => {
  for (const lang of LANGS) {
    for (const state of ["ready", "reading", "nobody", "no-sound", "where", "where-none", "which", "confirm", "writing", "no-sentences"] as const) beforePage({ lang, onWhere: () => {}, findPlaces: () => [], onWhich: () => {}, onConfirm: () => {}, data: before(lang, state), goal: goal(lang) }).unmount();
    for (const state of ["agreed", "reading", "said", "nothing", "kept-nothing"] as const) {
      const data = after(lang, state);
      afterPage({ lang, data, goal: goal(lang), learned: { onAnswer: () => {} } }).unmount();
      render(<><AfterStripHead lang={lang} assistant="Madad" data={data} /><AfterStrip lang={lang} assistant="Madad" as="cards" data={data} onAnswer={() => {}} /></>).unmount();
    }
    for (const as of ["cards", "row"] as const) render(<BeforeStrip lang={lang} as={as} onPractice={null} />).unmount();
    picker({ lang, people: people(lang) }).unmount();
    const { container, unmount } = picker({ lang, people: [] });
    expect(container.textContent).not.toMatch(/[{}]/);
    unmount();
  }
});

describe("before the call", () => {
  it("makes the practice call a quiet button while a question comes first, and leaves the room to it where there is little", () => {
    const strip = (as: "cards" | "row" | "stack", asks?: boolean) => {
      const { container, unmount } = render(<BeforeStrip lang="en" as={as} onPractice={() => {}} asks={asks} />);
      const seen = [container.querySelectorAll(".mdf-hold").length, container.querySelector(".mdp-act")!.className.split("--")[1], container.querySelectorAll("p").length];
      unmount();
      return seen;
    };
    expect([strip("cards"), strip("stack"), strip("row")]).toEqual([[2, "main", 1], [2, "main", 1], [1, "main", 0]]);
    expect([strip("cards", true), strip("stack", true), strip("row", true)]).toEqual([[2, "outlined", 1], [0, "outlined", 0], [0, "outlined", 0]]);
  });

  it("says ready only while every check is good", () => {
    const says = (props: Partial<BeforeProps>) => {
      const { container, unmount } = beforePage(props);
      const text = container.querySelector(".mdp-ready")!.textContent;
      unmount();
      return text;
    };
    const ready = before("en", "ready");
    expect(says({})).toBe(word("L.ready", "en"));
    expect(says({ data: { ...ready, checks: ready.checks.map((c, n) => (n === 2 ? { ...c, state: "checking" } : c)) } })).toBe(word("before.checking", "en"));
    expect(says({ data: before("en", "no-sound") })).toBe(word("before.fixFirst", "en"));
    // Nothing looked at, or not all of it, is not ready.
    expect(says({ data: { ...ready, checks: [] } })).toBe(word("before.checking", "en"));
    expect(says({ data: { ...ready, checks: ready.checks.slice(1) } })).toBe(word("before.checking", "en"));
  });

  it("puts what has to be done with the other side first above all that is known about them, and leaves nothing where there is nothing", () => {
    const side = (props: Partial<BeforeProps>) => {
      const { container, unmount } = beforePage(props);
      const parts = [...container.querySelectorAll(".mdp-side:not(.mdp-side--me) > *")].map((el) => el.className || el.textContent);
      unmount();
      return parts;
    };
    const today = side({});
    expect(side({ first: null })).toEqual(today);
    expect(side({ first: <p>Ask everybody</p> })).toEqual([today[0], "Ask everybody", ...today.slice(1)]);
    // Also before the person is chosen.
    expect(side({ first: <p>Ask everybody</p>, data: { ...before("en", "ready"), them: null } })[1]).toBe("Ask everybody");
  });

  it("in one column the other side comes first only while something has to be done with it, and what is typed stays", () => {
    const step = <button type="button">Ask everybody</button>;
    const order = () => [...document.querySelectorAll(".mdp > .mdp-side")].map((side) => (side.classList.contains("mdp-side--me") ? "me" : "them"));
    const page = (more: Partial<BeforeProps>) => <Before lang="en" assistant="Madad" data={before("en", "ready")} goal="Agree on the price" onGoal={() => {}} onCheck={() => {}} onPick={() => {}} onHear={null} {...more} />;
    const { rerender } = render(page({ oneColumn: true, first: step }));
    expect(order()).toEqual(["them", "me"]);
    const goalField = screen.getByRole("textbox", { name: word("L.goalQ", "en") });
    rerender(page({ oneColumn: true, first: null }));
    expect([order(), screen.getByRole("textbox", { name: word("L.goalQ", "en") }) === goalField]).toEqual([["me", "them"], true]);
    // Side by side both are seen, so nobody changes places.
    rerender(page({ first: step }));
    expect(order()).toEqual(["me", "them"]);
  });

  it("says beside the check that fails what to do, and a press opens that check", () => {
    const onCheck = vi.fn();
    beforePage({ data: before("en", "no-sound"), onCheck });
    fireEvent.click(button(/No sound from this microphone/));
    fireEvent.click(button(/^James speaks/));
    expect(onCheck.mock.calls).toEqual([["my_voice"], ["their_language"]]);
  });

  it("keeps the goal at one sentence and reports each letter", () => {
    const onGoal = vi.fn();
    beforePage({ onGoal });
    const field = screen.getByRole<HTMLInputElement>("textbox", { name: word("L.goalQ", "en") });
    expect(field.maxLength).toBe(GOAL_LETTERS);
    fireEvent.change(field, { target: { value: "Agree on the price" } });
    expect(onGoal).toHaveBeenCalledWith("Agree on the price");
  });

  it("writes a sentence and its meaning each in its own language and direction", () => {
    beforePage({ lang: "ur", data: before("ur", "ready") });
    const said = screen.getByText("How much would you like to pay first?").closest("[lang]")!;
    const meaning = screen.getByText("آپ پہلے کتنی ادائیگی کرنا چاہیں گے؟").closest("[lang]")!;
    expect([said.getAttribute("lang"), said.getAttribute("dir"), meaning.getAttribute("lang"), meaning.getAttribute("dir")]).toEqual(["en", "ltr", "ur", "rtl"]);
  });

  it.each(LANGS)("says that sentences are on their way, that there is none, or nothing at all when nobody writes any, in %s", (lang) => {
    const says = (sentences: BeforeProps["data"]["sentences"]) => {
      const { container, unmount } = beforePage({ lang, data: { ...before(lang, "ready"), sentences } });
      const seen = [word("L.lines", lang), word("before.sentencesLater", lang, { assistant: "Madad" }), word("before.noSentences", lang, { assistant: "Madad" })].map((text) => container.textContent!.includes(text));
      const list = container.querySelectorAll(".mdp-sentences").length;
      unmount();
      return [...seen, list];
    };
    expect(says("writing")).toEqual([true, true, false, 0]);
    expect(says([])).toEqual([true, false, true, 0]);
    expect(says(null)).toEqual([false, false, false, 0]);
    expect(says(before(lang, "ready").sentences)).toEqual([true, false, false, 1]);
  });

  it("shows nothing about anybody until somebody is picked", () => {
    const onPick = vi.fn();
    beforePage({ data: before("en", "nobody"), onPick });
    expect(screen.queryByText(word("L.lines", "en"))).toBeNull();
    expect(screen.queryByText(word("before.lastAgreed", "en"))).toBeNull();
    fireEvent.click(button(word("before.pick", "en")));
    expect(onPick).toHaveBeenCalledOnce();
  });

  it("does not say that nothing is open while the file is still being read", () => {
    beforePage({ data: before("en", "reading") });
    expect(screen.queryByText(word("before.nothingOpen", "en"))).toBeNull();
    expect(screen.getByText(word("before.notReadYet", "en"))).toBeTruthy();
  });

  it("without a voice no sentence has a button to hear it, and no empty place for one; with a voice each has its own", () => {
    for (const lang of ["en", "ar", "ur"] as const) {
      const props = { lang, assistant: "Madad", data: before(lang, "ready"), goal: "", onGoal: () => {}, onCheck: () => {}, onPick: () => {} };
      const heard = vi.fn();
      const { container, rerender, unmount } = render(<Before {...props} onHear={null} />);
      const rows = () => [...container.querySelectorAll(".mdp-sentence")];
      expect(rows().length, lang).toBeGreaterThan(1);
      expect(rows().map((row) => [row.children.length, row.querySelectorAll("button, .mdf-holder").length]), `${lang}: only the words`).toEqual(rows().map(() => [1, 0]));
      rerender(<Before {...props} onHear={heard} />);
      expect(rows().map((row) => row.querySelectorAll("button").length)).toEqual(rows().map(() => 1));
      fireEvent.click(rows()[0].querySelector("button")!);
      expect(heard).toHaveBeenCalledOnce();
      unmount();
    }
  });
});

describe("after the call", () => {
  it("calls nothing agreed, and sends nothing, before both sides said yes", () => {
    const [onWhatsApp, onCopy] = [vi.fn(), vi.fn()];
    const { container } = afterPage({ data: after("en", "said"), onWhatsApp, onCopy });
    const heads = [...container.querySelectorAll(".mdp-card h3")].map((h) => h.textContent);
    expect(heads).toEqual([word("after.cardSaid", "en"), word("after.cardSaid", "ar")]);
    expect(container.querySelector("[data-agreed]")).toBeNull();
    for (const name of ["L.wa", "L.copy"] as const) {
      expect(button(word(name, "en")).getAttribute("aria-disabled")).toBe("true");
      fireEvent.click(button(word(name, "en")));
    }
    expect([onWhatsApp, onCopy].map((f) => f.mock.calls.length)).toEqual([0, 0]);
  });

  it("says why nothing can be sent where everybody sees it, once, and has no button for what the app cannot do yet", () => {
    const { rerender } = afterPage({ data: after("en", "said"), onWhatsApp: null, onCopy: null });
    const why = screen.getByText(word("after.needsYes", "en"));
    expect(why.closest("[role=tooltip]")).toBeNull();
    expect(button(word("L.wa", "en")).getAttribute("aria-describedby")).toBe(why.id);
    for (const name of ["L.copy", "L.edit"] as const) expect(screen.queryByRole("button", { name: word(name, "en") })).toBeNull();
    // Agreed, and on its way to the server: the button of the real call stands there, and the page does not call the card ready.
    const page = (isReady: boolean) => <After lang="en" assistant="Madad" data={after("en", "agreed")} goal="" onStep={null} onRemind={null} onWhatsApp={null} onCopy={null} onEdit={null} learned={null} send={<b>the button</b>} isReady={isReady} />;
    rerender(page(false));
    expect(screen.getByText("the button")).toBeTruthy();
    expect(screen.queryByText(word("L.cardS", "en"))).toBeNull();
    rerender(page(true));
    expect(screen.getByText(word("L.cardS", "en"))).toBeTruthy();
  });

  it("ticks a step of the card off only when it is surely done, and shows the one that comes next", () => {
    const steps = (cardIs: AfterProps["cardIs"]) => {
      const { container, unmount } = afterPage({ cardIs });
      const found = [...container.querySelectorAll(".mdp-three > li")].map((li) => (li.querySelector("svg") && li.textContent!.endsWith(word("bar.13", "en")) ? "done" : li.getAttribute("aria-current") ? "next" : "later"));
      const ready = screen.queryByText(word("L.cardS", "en")) !== null;
      unmount();
      return [...found, ready];
    };
    // A link that was only made is no sending yet, and "ready to send" goes when it went.
    expect([undefined, "ready", "taken_back"].map((state) => steps(state as AfterProps["cardIs"]))).toEqual(Array(3).fill(["next", "later", "later", true]));
    expect(steps("sent")).toEqual(["done", "next", "later", false]);
    expect(steps("different")).toEqual(["done", "next", "later", true]);
    expect(steps("yes")).toEqual(["done", "done", "done", false]);
  });

  it("keeps two goods with the same name apart when a value changes", () => {
    const data = after("en", "agreed");
    const wrong = vi.spyOn(console, "error").mockImplementation(() => {});
    const card = (second: string) => ({ ...data, card: { ...data.card, sides: [0, 1].map(() => ({ lang: "en", rows: [{ topic: "Price", value: "5,000 SAR" }, { topic: "Price", value: second }] })) } });
    const page = (second: string) => <After lang="en" assistant="Madad" data={card(second)} goal="" onStep={() => {}} onRemind={null} onWhatsApp={null} onCopy={null} onEdit={null} learned={null} />;
    const { container, rerender } = render(page("700 SAR"));
    rerender(page("900 SAR"));
    expect([...container.querySelectorAll(".mdp-card dd")].map((el) => el.textContent)).toEqual(["5,000 SAR", "900 SAR", "5,000 SAR", "900 SAR"]);
    expect(wrong).not.toHaveBeenCalled();
    wrong.mockRestore();
  });

  it("keeps the parts of a phone number and of a price in their order in Arabic and Urdu", () => {
    for (const lang of ["ar", "ur"] as const) {
      const data = after(lang, "agreed");
      const { container, unmount } = afterPage({ lang, data: { ...data, open: [{ id: "o", text: "+971 50 123 4567", from: "3:12" }] } });
      const own = [...container.querySelectorAll(".mdp-open bdi")].map((el) => el.textContent);
      expect(own).toEqual(["+971 50 123 4567", "3:12"]);
      unmount();
    }
  });

  it("opens the message only when the person presses", () => {
    const onWhatsApp = vi.fn();
    afterPage({ onWhatsApp });
    expect(onWhatsApp).not.toHaveBeenCalled();
    fireEvent.click(button(word("L.wa", "en")));
    expect(onWhatsApp).toHaveBeenCalledOnce();
  });

  it.each(["en", "ar", "ur"] as const)("says what was learned in a sentence of its own, so a low window can leave the question to the ear: %s", (lang) => {
    const { container } = render(<AfterStripHead lang={lang} assistant="Madad" data={after(lang, "agreed")} />);
    const note = container.querySelector(".mdf-strip-note")!;
    expect(note.querySelector(".mdp-asks")?.textContent).toMatch(/[?؟]$/);
    expect(note.firstChild!.textContent).toMatch(/[.۔]$/);
    expect(note.textContent).toBe(word("X.learned", lang, { assistant: "Madad", count: after(lang, "agreed").learned.length }));
    // "Madad: 3" in one piece runs from left to right: in an Arabic line the number then came before the name.
    if (lang !== "en") expect([...note.querySelectorAll("bdi")].map((one) => one.textContent).sort()).toEqual(["3", "Madad"]);
  });

  it.each([
    ["en", "Website: 5,000 SAR", ["5,000 SAR"]],
    ["en", "Contract: you promised it by 20 December", ["20 December"]],
    ["ar", "الموقع: 5,000 ريال", ["5,000 ريال"]],
    ["ur", "ویب سائٹ: 5,000 ریال، 20 دسمبر تک", ["5,000 ریال", "20 دسمبر"]],
    ["ur", "Website: 5,000 SAR", ["5,000 SAR"]],
  ])("keeps a number with its word in a headline, and changes no letter of it: %s, %s", (lang, text, together) => {
    const { container } = render(<Words lang={lang} whole>{text}</Words>);
    expect(container.textContent).toBe(text);
    expect([...container.querySelectorAll(".mdp-whole")].map((one) => one.textContent)).toEqual(together);
  });

  it.each([
    ["en", "Call · Tue 22 Dec 2026, 11:00 AM · minute 9:00", "minute 9:00"],
    ["ar", "مكالمة · الثلاثاء 22 ديسمبر 2026، 11:00 ص · الدقيقة 9:00", "الدقيقة 9:00"],
    ["ur", "کال · منگل 22 دسمبر 2026، 11:00 AM · منٹ 9:00", "منٹ 9:00"],
  ])("keeps the minute and its number together, also where the rest may break: %s", (lang, text, minute) => {
    const { container } = render(<Words lang={lang}>{text}</Words>);
    expect(container.textContent).toBe(text);
    expect([...container.querySelectorAll(".mdp-whole")].map((one) => one.textContent)).toEqual([minute]);
  });

  it("has no button for a reminder that nobody sends", () => {
    afterPage({ onRemind: null });
    expect(screen.queryByRole("button", { name: /^Remind me/ })).toBeNull();
  });

  it("ticks a step off and on, and says when a reminder is set", () => {
    const [onStep, onRemind] = [vi.fn(), vi.fn()];
    const data = after("en", "agreed");
    const { rerender } = afterPage({ data, onStep, onRemind });
    fireEvent.click(screen.getByRole("checkbox", { name: /Confirm VAT in writing/ }));
    expect(onStep).toHaveBeenCalledWith("t1", true);
    fireEvent.click(button(/^Remind me/));
    expect(onRemind).toHaveBeenCalledWith("o1");
    rerender(<After lang="en" assistant="Madad" data={{ ...data, open: data.open.map((o) => ({ ...o, reminded: true })) }} goal="" onStep={onStep} onRemind={onRemind} onWhatsApp={null} onCopy={null} onEdit={null} learned={null} />);
    expect(button(/^Reminder set/).getAttribute("aria-pressed")).toBe("true");
  });

  it("while the call is still being read it says so, and never that there was nothing", () => {
    const { container } = afterPage({ data: after("en", "reading") });
    expect(container.textContent).toContain(word("after.reading", "en", { assistant: "Madad" }));
    expect(container.textContent).not.toContain(word("after.noSteps", "en"));
    expect(container.textContent).not.toContain(word("after.nothingAgreed", "en"));
  });

  it.each(["en", "ar", "ur"] as const)("says of a call in a language that is not open that nobody read it, and never that there was nothing, in %s", (lang) => {
    const { container } = render(<After lang={lang} assistant="Madad" data={after(lang, "language")} goal="" onStep={null} onRemind={null} onWhatsApp={null} onCopy={null} onEdit={null} learned={null} />);
    expect(screen.getByRole("status").textContent).toBe(word("after.language", lang, { assistant: "Madad" }));
    for (const guess of ["after.noSteps", "after.nothingAgreed", "after.noCard", "after.reading", "before.notReadYet"] as const) expect(container.textContent).not.toContain(word(guess, lang, { assistant: "Madad" }));
    // What was promised before this call is still there.
    expect(container.textContent).toContain(after(lang, "language").open[0].text);
  });

  it.each(["en", "ar", "ur"] as const)("does not say of such a call that there is nothing to check either, beside the name, in %s", (lang) => {
    const data = after(lang, "language");
    const head = (more: Partial<AfterData>) => { cleanup(); return render(<AfterStripHead lang={lang} assistant="Madad" data={{ ...data, ...more }} />).container.textContent; };
    expect(data.learned).toEqual([]);
    expect(head({})).toBe(word("after.notRead", lang));
    // A question from before is still one, and with its answer nobody has read the call.
    const [asked] = after(lang, "agreed").learned.filter((l) => !l.answer);
    expect(head({ learned: [asked] })).toBe(word("after.learnedOne", lang, { assistant: "Madad" }));
    expect(head({ learned: [{ ...asked, answer: "yes" }] })).toBe(word("after.notRead", lang));
    expect(head({ notReady: undefined })).toBe(word("after.nothingToCheck", lang));
  });

  it("says once that a call which was only read left nothing, and offers nothing beside it", () => {
    const { container } = afterPage({ data: after("en", "kept-nothing"), goal: "Agree on the price" });
    expect(container.textContent).toBe(word("after.keptNothing", "en", { assistant: "Madad" }));
    expect(screen.queryAllByRole("button")).toEqual([]);
  });

  it.each(["en", "ar", "ur"] as const)("says in one sentence that a call is gone, in %s", (lang) => {
    const { container } = render(<AfterGone lang={lang} />);
    expect([container.textContent, screen.getByRole("status").textContent]).toEqual([word("after.gone", lang), word("after.gone", lang)]);
  });

  it("shows what the person wanted from the call, and no empty place when nothing was typed", () => {
    const { container, unmount } = afterPage();
    expect(container.querySelector(".mdp-wanted")).toBeNull();
    unmount();
    afterPage({ goal: "Agree on the price" });
    expect(screen.getByText("Agree on the price")).toBeTruthy();
  });
});

describe("what was learned", () => {
  const five = Array.from({ length: 7 }, (_, n) => ({ id: `l${n}`, topic: `Topic ${n}`, text: `Text ${n}`, from: "Call" }));

  it("shows at most five, and each answer names its point", () => {
    const onAnswer = vi.fn();
    render(<LearnedCards lang="en" learned={five} onAnswer={onAnswer} />);
    expect(screen.getAllByRole("region")).toHaveLength(5);
    fireEvent.click(button("Right: Topic 1: Text 1"));
    fireEvent.click(button("Not important: Topic 2: Text 2"));
    expect(onAnswer.mock.calls).toEqual([["l1", { answer: "right" }], ["l2", { answer: "not_important" }]]);
  });

  it("Fix takes what is right, never nothing, and Escape closes only the field", () => {
    const [onAnswer, outside] = [vi.fn(), vi.fn()];
    render(<div onKeyDown={outside}><LearnedCards lang="en" learned={five.slice(0, 1)} onAnswer={onAnswer} /></div>);
    fireEvent.click(button(/^Fix: Topic 0/));
    const field = () => screen.getByRole<HTMLInputElement>("textbox", { name: /Topic 0/ });
    expect([field().value, document.activeElement]).toEqual(["Text 0", field()]);
    fireEvent.keyDown(field(), { key: "Escape" });
    expect([screen.queryByRole("textbox"), outside.mock.calls.length]).toEqual([null, 0]);
    fireEvent.click(button(/^Fix: Topic 0/));
    fireEvent.change(field(), { target: { value: "  " } });
    fireEvent.click(button("Save: Topic 0"));
    fireEvent.submit(field().form!);
    expect(onAnswer).not.toHaveBeenCalled();
    fireEvent.change(field(), { target: { value: " 60% before " } });
    fireEvent.submit(field().form!);
    expect(onAnswer).toHaveBeenCalledWith("l0", { answer: "fix", text: "60% before" });
  });

  it("the keyboard stays at the point whose buttons went", () => {
    const [one] = five;
    const { rerender } = render(<LearnedCards lang="en" learned={[one]} onAnswer={() => {}} />);
    const press = (name: string | RegExp) => { button(name).focus(); fireEvent.click(button(name)); };
    const card = screen.getByRole("region", { name: "Topic 0" });
    press(/^Fix: /);
    press("Cancel");
    expect(document.activeElement).toBe(card);
    press(/^Fix: /);
    fireEvent.keyDown(screen.getByRole("textbox"), { key: "Escape" });
    expect(document.activeElement).toBe(card);
    press(/^Right: /);
    rerender(<LearnedCards lang="en" learned={[{ ...one, answer: "right" }]} onAnswer={() => {}} />);
    expect([document.activeElement, within(card).queryAllByRole("button").length]).toEqual([card, 0]);
  });

  it("asks the question above the cards where the strip has no head", () => {
    const data = after("en", "agreed");
    render(<AfterStrip lang="en" assistant="Madad" as="stack" data={data} onAnswer={() => {}} />);
    expect(screen.getByRole("status").textContent).toBe(word("X.learned", "en", { assistant: "Madad", count: 3 }));
  });

  // 418 x 860: the cards took the lower half of the window, and of the agreement only its heading was left in sight.
  it.each(LANGS)("waits in one line over an agreement in the side view, opens there, and loses nothing that was typed: %s", (lang) => {
    const data = after(lang, "agreed");
    const says = word("X.learned", lang, { assistant: "Madad", count: 3 });
    const strip = (now: typeof data) => <AfterStrip lang={lang} assistant="Madad" as="stack" data={now} onAnswer={() => {}} />;
    const { rerender } = render(strip(data));
    expect([button(says).getAttribute("aria-expanded"), screen.queryAllByRole("region").length]).toEqual(["false", 0]);
    fireEvent.click(button(says));
    expect([button(says).getAttribute("aria-expanded"), screen.getAllByRole("region").length]).toEqual(["true", 3]);
    fireEvent.click(screen.getAllByRole("button", { name: new RegExp(`^${word("L.fix", lang)}: `) })[0]);
    fireEvent.change(screen.getByRole("textbox"), { target: { value: "4,750" } });
    fireEvent.click(button(says));
    expect(screen.queryByRole("textbox")).toBeNull();
    fireEvent.click(button(says));
    expect(screen.getByRole<HTMLInputElement>("textbox").value).toBe("4,750");
    // Without an agreement nothing else needs the place: the question and its cards stand there as they are.
    rerender(strip({ ...data, card: { state: "none", sides: [] } }));
    expect([screen.queryByRole("button", { name: says }), screen.getByRole("status").textContent, screen.getAllByRole("region").length]).toEqual([null, says, 3]);
  });

  // The cards stood at another place in the tree in each window, so what was typed went with them.
  const SIDE = [418, 860] as const, BIG = [1440, 900] as const;
  it.each([["the side view becomes the big window", SIDE, BIG, "agreed"], ["the big window becomes the side view", BIG, SIDE, "agreed"], ["the agreement arrives", SIDE, SIDE, "none"]] as const)(
    "keeps what is being typed, and its card in sight, when %s", (_, from, to, before) => {
      const data = after("en", "agreed");
      const page = ([width, height]: typeof SIDE | typeof BIG, now: AfterData) => {
        vi.stubGlobal("innerWidth", width);
        vi.stubGlobal("innerHeight", height);
        return (
          <FrameView lang="en" moment="after" time={{ ms: 0, running: false }} assistant="Madad" file={{ name: "James", about: "Client" }} them="James" app="Google Meet" privacy="private" layout="split" onLayout={() => {}}
            onAction={() => {}} captionsOn ownButtons sideView={width < 480} strip={(as) => <AfterStrip lang="en" assistant="Madad" as={as} data={now} onAnswer={() => {}} />}>
            <p>the agreement</p>
          </FrameView>
        );
      };
      const { container, rerender } = render(page(from, before === "none" ? { ...data, card: { state: "none", sides: [] } } : data));
      const line = () => container.querySelector(".mdp-fold");
      if (line()) fireEvent.click(line()!);
      fireEvent.click(screen.getAllByRole("button", { name: /^Fix: / })[0]);
      const field = screen.getByRole<HTMLInputElement>("textbox");
      fireEvent.change(field, { target: { value: "4,750" } });
      rerender(page(to, data));
      expect(container.querySelector<HTMLElement>(".mdf")!.dataset.strip).toBe(to === SIDE ? "stack" : "cards");
      // The very same field, so the pointer in it stays as well.
      expect([screen.getByRole("textbox") === field, field.value, document.activeElement === field]).toEqual([true, "4,750", true]);
      expect(line()?.getAttribute("aria-expanded")).toBe(to === SIDE ? "true" : undefined);
      vi.unstubAllGlobals();
    });

  it("opens by itself when an answer could not be saved, and a press still puts it away", () => {
    const data = after("en", "agreed");
    const strip = (failed: boolean) => <AfterStrip lang="en" assistant="Madad" as="stack" data={{ ...data, learned: data.learned.map((l, n) => (failed && n === 0 ? { ...l, failed: { typed: "40%" } } : l)) }} onAnswer={() => {}} />;
    const { container, rerender } = render(strip(false));
    const line = container.querySelector(".mdp-fold")!;
    expect(line.getAttribute("aria-expanded")).toBe("false");
    rerender(strip(true));
    expect([line.getAttribute("aria-expanded"), screen.getByRole("alert").textContent]).toEqual(["true", word("after.notSaved", "en")]);
    fireEvent.click(line);
    rerender(strip(true));
    expect([line.getAttribute("aria-expanded"), screen.queryByRole("alert")]).toEqual(["false", null]);
  });

  it("an answer that was not saved is asked again, and Fix begins with what was typed", () => {
    const [first] = after("en", "agreed").learned;
    render(<LearnedCards lang="en" learned={[{ ...first, failed: { typed: "40%" } }]} onAnswer={() => {}} />);
    expect(screen.getByRole("alert").textContent).toBe(word("after.notSaved", "en"));
    fireEvent.click(button(/^Fix: /));
    expect(screen.getByRole<HTMLInputElement>("textbox").value).toBe("40%");
  });

  it("an answered card says so and stays where it is; the head counts only what is left", () => {
    const data = after("en", "agreed");
    const answered = { ...data, learned: data.learned.map((l, n) => (n === 0 ? { ...l, answer: "right" as const } : l)) };
    render(<><AfterStripHead lang="en" assistant="Madad" data={answered} /><AfterStrip lang="en" assistant="Madad" as="cards" data={answered} onAnswer={() => {}} /></>);
    expect(document.querySelector(".mdf-strip-note")!.textContent).toBe(word("X.learned", "en", { assistant: "Madad", count: 2 }));
    const cards = screen.getAllByRole("region");
    expect([cards.length, within(cards[0]).queryAllByRole("button").length, within(cards[0]).getByRole("status").textContent]).toEqual([3, 0, word("after.savedRight", "en")]);
  });
});

describe("the choice of the person or project", () => {
  const field = () => screen.getByRole<HTMLInputElement>("combobox");
  const names = () => screen.queryAllByRole("option").map((o) => o.querySelector("strong")!.textContent);

  it("finds by a part of the name or of what they are, however it is typed", () => {
    picker();
    fireEvent.change(field(), { target: { value: "FALCON ah" } });
    expect(names()).toEqual(["Ahmed · Falcon Trading"]);
    expect([plain("أَحْمَد"), plain("علی"), plain("سارة")]).toEqual([plain("احمد"), plain("علي"), plain("ساره")]);
  });

  it("works with the arrow keys and Enter while the search keeps the focus", () => {
    const onPick = vi.fn();
    picker({ onPick });
    expect(document.activeElement).toBe(field());
    fireEvent.keyDown(field(), { key: "Enter" });
    expect(onPick).not.toHaveBeenCalled();
    fireEvent.keyDown(field(), { key: "ArrowDown" });
    fireEvent.keyDown(field(), { key: "ArrowDown" });
    expect(document.getElementById(field().getAttribute("aria-activedescendant")!)?.textContent).toContain("Ahmed");
    fireEvent.keyDown(field(), { key: "Enter" });
    fireEvent.keyDown(field(), { key: "ArrowUp" });
    fireEvent.keyDown(field(), { key: "ArrowUp" });
    fireEvent.keyDown(field(), { key: "Enter" });
    expect(onPick.mock.calls).toEqual([["p1"], ["p3"]]);
  });

  it("offers to add a name nobody has, and a call without a file", () => {
    const [onAdd, onPick] = [vi.fn(), vi.fn()];
    picker({ onAdd, onPick });
    fireEvent.change(field(), { target: { value: " Omar " } });
    expect(names()).toEqual([]);
    fireEvent.click(button(word("pick.add", "en", { name: "Omar" })));
    fireEvent.click(button(word("L.noFile", "en")));
    expect([onAdd.mock.calls, onPick.mock.calls]).toEqual([[["Omar"]], [[null]]]);
  });

  it("adds what was typed also when somebody else is found, asks for a name first, and adds nobody twice", () => {
    const onAdd = vi.fn();
    picker({ onAdd });
    fireEvent.click(button(word("L.newFile", "en")));
    expect([screen.getByRole("alert").textContent, document.activeElement]).toEqual([word("pick.typeName", "en"), field()]);
    const [there] = people("en");
    fireEvent.change(field(), { target: { value: there.name.toUpperCase() } });
    expect(screen.queryByRole("alert")).toBeNull();
    fireEvent.click(button(word("L.newFile", "en")));
    expect([screen.getByRole("alert").textContent, document.activeElement]).toEqual([word("pick.taken", "en", { name: there.name.toUpperCase() }), field()]);
    expect(onAdd).not.toHaveBeenCalled();
    fireEvent.change(field(), { target: { value: there.name.slice(0, 3) } });
    expect(names().length).toBeGreaterThan(0);
    fireEvent.click(button(word("pick.add", "en", { name: there.name.slice(0, 3) })));
    expect(onAdd.mock.calls).toEqual([[there.name.slice(0, 3)]]);
  });
});
