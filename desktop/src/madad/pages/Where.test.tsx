import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { before, places } from "../../../scripts/screens/madadPagesData";
import { word, type WindowLang } from "../words";
import { Before, type BeforeProps } from "./Before";
import type { Where } from "./data";
import { clockIn } from "./Where";

const find = (typed: string) => places("en").filter(({ name }) => name.toLowerCase().includes(typed.toLowerCase()));
const page = (where: Where | undefined, props: Partial<BeforeProps> = {}, lang: WindowLang = "en") =>
  render(<Before lang={lang} assistant="Madad" data={{ ...before(lang, "ready"), where }} goal="" onGoal={() => {}} onCheck={() => {}} onPick={() => {}} onHear={null} onWhere={() => {}} findPlaces={find} {...props} />);
const button = (name: string) => screen.getByRole("button", { name });
const question = () => screen.queryByRole("region", { name: "Is James in London, United Kingdom?" });
const ask: Where = { state: "ask", guess: places("en")[0] };

afterEach(() => vi.useRealTimers());

describe("where the other side is", () => {
  it("says the place and the time there, and goes on with the clock", () => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date("2026-12-25T11:19:30Z"));
    page({ state: "known", place: "Karachi", tz: "Asia/Karachi" });
    const there = () => document.querySelector(".mdp-there")!.textContent;
    expect(there()).toBe("Karachi, 4:19 PM there");
    act(() => vi.advanceTimersByTime(30_000));
    expect(there()).toBe("Karachi, 4:20 PM there");
    act(() => vi.advanceTimersByTime(60_000));
    expect(there()).toBe("Karachi, 4:21 PM there");
  });

  it("says only the place where this computer does not know the time zone", () => {
    page({ state: "known", place: "Atlantis", tz: "Atlantic/Atlantis" });
    expect(document.querySelector(".mdp-there")!.textContent).toBe("Atlantis");
    expect([clockIn("Atlantic/Atlantis", 0), clockIn("Asia/Karachi", Date.UTC(2026, 11, 25, 19, 0))]).toEqual([undefined, "00:00"]);
  });

  it("takes nothing as true before our user says so, and says nothing when nobody knows or nobody may be asked", () => {
    page(ask);
    expect(question()).not.toBeNull();
    expect(document.querySelector(".mdp-there")).toBeNull();
    for (const [where, props] of [[undefined, {}], [ask, { onWhere: null }], [{ state: "ask" }, { findPlaces: null }]] as [Where | undefined, Partial<BeforeProps>][]) {
      const { container, unmount } = page(where, props);
      expect(container.querySelector(".mdp-where, .mdp-there")).toBeNull();
      unmount();
    }
  });

  it("gives Yes and Skip on, and leaves the keyboard at this side's heading", () => {
    const onWhere = vi.fn();
    page(ask, { onWhere });
    fireEvent.click(button("Yes"));
    expect(document.activeElement).toBe(screen.getByRole("heading", { name: /James/, level: 2 }));
    fireEvent.click(button("Skip"));
    expect(onWhere.mock.calls).toEqual([[{ place: "london" }], ["skip"]]);
  });

  it("looks for another place, and says when there is none", () => {
    const onWhere = vi.fn();
    page(ask, { onWhere });
    expect(screen.queryByRole("searchbox")).toBeNull();
    fireEvent.click(button("Another place"));
    const field = screen.getByRole("searchbox", { name: "Search for a city" });
    expect(document.activeElement).toBe(field);
    fireEvent.change(field, { target: { value: "Atlantis" } });
    expect(within(question()!).getByRole("status").textContent).toBe("No city found for “Atlantis”. Try a bigger one nearby.");
    fireEvent.change(field, { target: { value: " kar " } });
    fireEvent.click(button("Karachi, Pakistan"));
    expect(onWhere.mock.calls).toEqual([[{ place: "karachi" }]]);
  });

  it("asks where they are when there is no guess, and takes no keyboard for it", () => {
    page({ state: "ask" });
    expect(screen.getByRole("region", { name: "Where is James?" })).toBeTruthy();
    expect([screen.queryByRole("button", { name: "Yes" }), document.activeElement]).toEqual([null, document.body]);
    expect(screen.getByRole("searchbox")).toBeTruthy();
  });

  it("says why no other place can be looked for yet", () => {
    page(ask, { findPlaces: null });
    fireEvent.click(button("Another place"));
    expect(button("Another place").getAttribute("aria-disabled")).toBe("true");
    expect(screen.queryByRole("searchbox")).toBeNull();
  });

  it.each(["en", "ar", "ur"] as const)("has all its words in %s", (lang) => {
    const { container } = page({ state: "ask", guess: places(lang)[0] }, {}, lang);
    expect(container.querySelector(".mdp-where")!.textContent).toContain(word("before.whereIs", lang, { name: before(lang, "ready").them!.name, place: places(lang)[0].name }));
    expect(container.querySelector(".mdp-where")!.textContent).not.toMatch(/\{|before\./);
  });

  it("belongs to one file: what was typed for one James is not in the field of the other", () => {
    const of = (id: string) => ({ ...before("en", "ready"), them: { id, name: "James", initial: "J" }, where: { state: "ask" as const } });
    const at = (id: string) => <Before lang="en" assistant="Madad" data={of(id)} goal="" onGoal={() => {}} onCheck={() => {}} onPick={() => {}} onHear={null} onWhere={() => {}} findPlaces={find} />;
    const { rerender } = render(at("one"));
    fireEvent.change(screen.getByRole("searchbox"), { target: { value: "Kar" } });
    rerender(at("two"));
    expect((screen.getByRole("searchbox") as HTMLInputElement).value).toBe("");
  });
});
