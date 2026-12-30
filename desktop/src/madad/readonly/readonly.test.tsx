// "Read only" in the call window: what the choice says it keeps, what stands there during the call, and that no word in the whole
// window says "recorded" while nothing is.
import { readdirSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { before } from "../../../scripts/screens/madadPagesData";
import file from "../../../../tokens/words/call.json";
import { FrameView, type FrameViewProps } from "../frame/FrameView";
import type { FrameSize } from "../frame/size";
import { Before } from "../pages";
import { word, type WindowLang } from "../words";
import { KeepChoice, ReadOnlyStrip, ReadOnlyWaits, sayIt, type KeepChoiceProps, type ReadOnlySays, type ReadOnlyWhy } from "./index";

const LANGS: WindowLang[] = ["en", "ar", "ur"];
/** Every word for a recording, in the three languages. */
const RECORD = /record|تسجيل|سجّل|تُسجَّل|ریکارڈ/i;
const here = dirname(fileURLToPath(import.meta.url));

beforeEach(() => {
  Object.defineProperty(window, "innerWidth", { value: 1440, configurable: true });
  Object.defineProperty(window, "innerHeight", { value: 900, configurable: true });
});
afterEach(cleanup);

function choice(more: Partial<KeepChoiceProps> = {}) {
  const [onKeep, onStop] = [vi.fn(), vi.fn()];
  const draw = (m: Partial<KeepChoiceProps>) => <KeepChoice lang="en" keep="recording" onKeep={onKeep} onStop={onStop} {...m} />;
  const view = render(draw(more));
  return { onKeep, onStop, again: (m: Partial<KeepChoiceProps>) => view.rerender(draw({ ...more, ...m })) };
}

describe("the choice before a call", () => {
  it("is a recording until the person picks the other one, and each says what it keeps", () => {
    const { onKeep, again } = choice();
    expect(screen.getAllByRole("radio").map((r) => [r.textContent, r.getAttribute("aria-checked")])).toEqual([["Record", "true"], ["Read only", "false"]]);
    expect(screen.getByText(/are saved\.$/)).toBeTruthy();
    fireEvent.click(screen.getByRole("radio", { name: "Read only" }));
    expect(onKeep).toHaveBeenCalledExactlyOnceWith("nothing");
    again({ keep: "nothing" });
    expect(screen.getByText(/The sound and the text are not saved, only how many minutes it was\./)).toBeTruthy();
    expect(screen.queryByText(/are saved\.$/)).toBeNull();
  });

  it("goes with the arrow keys", () => {
    const { onKeep } = choice();
    fireEvent.keyDown(screen.getByRole("radio", { name: "Record" }), { key: "ArrowRight" });
    expect(onKeep).toHaveBeenCalledExactlyOnceWith("nothing");
  });

  it("cannot be changed while it starts, and says that nothing is heard yet", () => {
    const { onKeep } = choice({ keep: "nothing", says: "opening" });
    expect(screen.getByRole("radiogroup").getAttribute("aria-disabled")).toBe("true");
    fireEvent.click(screen.getByRole("radio", { name: "Record" }));
    expect(onKeep).not.toHaveBeenCalled();
    expect(screen.getByText("It starts in a moment. Nothing is heard yet.").getAttribute("role")).toBe("status");
  });

  it("keeps what is said about the last call apart from what the next one keeps", () => {
    const { again } = choice({ says: "over" });
    const over = screen.getByText("The call is over. Its sound and its text were not saved.");
    const next = screen.getByRole("region", { name: "What should stay of this call?" });
    expect([over.getAttribute("role"), next.contains(over)]).toEqual(["status", false]);
    expect(over.compareDocumentPosition(next) & Node.DOCUMENT_POSITION_FOLLOWING, "it is the first thing to read").toBeTruthy();
    // Chosen, and it cannot start: that is about the call that comes.
    again({ keep: "nothing", says: "no_connection" });
    expect(next.contains(screen.getByText("No internet. The translation needs it."))).toBe(true);
    again({ says: null });
    expect(screen.getAllByRole("status").map((e) => e.textContent).filter(Boolean)).toHaveLength(1);
  });

  it("asks for no second yes while it starts, and Stop takes the start back", () => {
    const { onStop, again } = choice({ keep: "nothing", says: "opening", children: <button type="button">Everybody said yes</button> });
    expect(screen.getAllByRole("button").map((b) => b.textContent)).toEqual(["Stop"]);
    fireEvent.click(screen.getByRole("button", { name: "Stop" }));
    expect(onStop).toHaveBeenCalledOnce();
    again({ says: "no_connection" });
    expect(screen.getAllByRole("button").map((b) => b.textContent), "it did not start: the step is back").toEqual(["Everybody said yes"]);
  });

  it("has a sentence of its own for every reason, in the three languages", () => {
    const why: Record<ReadOnlyWhy, true> = { recording: true, assistant_on: true, turned_off: true, server_too_old: true, no_connection: true, refused: true, no_captions: true, no_sound: true };
    const all: ReadOnlySays[] = ["opening", "over", ...(Object.keys(why) as ReadOnlyWhy[])];
    for (const lang of LANGS) expect(new Set(all.map((says) => sayIt(says, lang))).size, lang).toBe(all.length);
    const { again } = choice({ keep: "nothing" });
    again({ says: "no_connection" });
    expect(screen.getByText("No internet. The translation needs it.").getAttribute("role"), "read aloud when it comes").toBe("status");
  });
});

describe("the page before the call", () => {
  const page = (keepsNothing: boolean) => <Before lang="en" assistant="Madad" data={before("en", "ready")} goal="" onGoal={() => {}} onCheck={() => {}} onPick={() => {}} onHear={() => {}} keepsNothing={keepsNothing} />;

  it("offers no sentence that says the call is recorded, and asks for no goal nobody will use", () => {
    const { container, rerender } = render(page(false));
    const said = () => [...container.querySelectorAll(".mdp-say")].map((s) => s.textContent);
    const all = said();
    expect(all[0]).toMatch(/records and translates/);
    expect(screen.getByRole("textbox", { name: word("L.goalQ", "en") })).toBeTruthy();
    rerender(page(true));
    expect(said()).toEqual(all.slice(1));
    expect(container.textContent).not.toMatch(/record/i);
    expect(screen.queryByRole("textbox")).toBeNull();
  });
});

describe("the strip before the call", () => {
  it("promises no check and no answer in any language", () => {
    for (const lang of LANGS) {
      for (const as of ["cards", "row", "stack"] as const) {
        const { container, unmount } = render(<ReadOnlyWaits lang={lang} as={as} />);
        container.querySelector(".mdf-tip")?.remove();
        expect(container.textContent).toBe(word("readOnly.name", lang) + word("readOnly.off", lang));
        unmount();
      }
    }
  });
});

describe("the strip during the call", () => {
  const strip = (as: FrameSize["strip"], asks: boolean, lang: WindowLang = "en", untranslated = false) => {
    const [onGoOn, onRecord] = [vi.fn(), vi.fn()];
    render(<ReadOnlyStrip lang={lang} as={as} asks={asks} untranslated={untranslated} onGoOn={onGoOn} onRecord={onRecord} />);
    return { onGoOn, onRecord };
  };

  it("says that the call is not saved, when the text goes and what is off", () => {
    strip("cards", false);
    expect(screen.getByText("This call is not saved")).toBeTruthy();
    expect(screen.getByText(/the text is gone\.$/)).toBeTruthy();
    for (const name of ["checks", "answers to say", word("tab.1", "en"), word("tab.2", "en"), "marks", word("bar.5", "en"), word("bar.7", "en")]) expect(screen.getByText(/^Off in this call/).textContent).toContain(name);
    expect(screen.queryByRole("button"), "no “save after all”").toBeNull();
  });

  it("says when the captions have no translation, also in a low window, and never while they have one", () => {
    for (const lang of LANGS) for (const as of ["cards", "row"] as const) for (const untranslated of [true, false]) {
      strip(as, false, lang, untranslated);
      const said = document.querySelector(".mdk-words")!.textContent!;
      expect(said.includes(word("readOnly.untranslated", lang)), `${lang} ${as} ${untranslated}`).toBe(untranslated);
      expect(said, `${lang} ${as}`).toContain(word("readOnly.live.more", lang));
      cleanup();
    }
    strip("cards", true, "en", true);
    expect(screen.queryByText(word("readOnly.untranslated", "en")), "one question at a time").toBeNull();
  });

  it("never cuts the line about the translation: in a low window it stands outside the text that may end in “…”, and the window grows for it", () => {
    for (const lang of LANGS) {
      strip("row", false, lang, true);
      const said = screen.getByText(word("readOnly.untranslated", lang));
      expect([said.closest("button"), said.closest(".mdf-tip"), said.closest(".mdk-strip")!.hasAttribute("data-grows")], lang).toEqual([null, null, true]);
      expect(screen.getByRole("button").textContent, `${lang}: only what follows may be cut`).toBe(word("readOnly.live.more", lang));
      cleanup();
      strip("row", false, lang, false);
      expect(document.querySelector(".mdk-strip")!.hasAttribute("data-grows"), `${lang}: with a translation it stays one line`).toBe(false);
      cleanup();
      strip("row", true, lang);
      expect(document.querySelector(".mdk-strip")!.hasAttribute("data-grows"), `${lang}: and it grows for the question`).toBe(true);
      cleanup();
    }
  });

  it("names the parts that are off as the window names them", () => {
    for (const lang of LANGS) for (const key of ["tab.1", "tab.2", "bar.5"] as const) expect(word("readOnly.off", lang), `${lang} ${key}`).toContain(word(key, lang));
  });

  it("shows the whole line of a low window when it is pressed, and lets it go again", () => {
    strip("row", false);
    const line = screen.getByRole("button", { name: word("readOnly.live.more", "en") });
    const whole = () => line.nextElementSibling?.hasAttribute("data-whole");
    expect([line.getAttribute("aria-expanded"), whole()]).toEqual(["false", false]);
    fireEvent.click(line);
    expect([line.getAttribute("aria-expanded"), whole()]).toEqual(["true", true]);
    fireEvent.keyDown(line, { key: "Escape" });
    expect(whole()).toBe(false);
    fireEvent.click(line);
    fireEvent.blur(line);
    expect(whole()).toBe(false);
  });

  it("keeps the first two sentences in a low window", () => {
    strip("row", false);
    expect(screen.getByText("This call is not saved")).toBeTruthy();
    expect(screen.queryByText(/^Off in this call/)).toBeNull();
  });

  it("asks once before it becomes a recording, and the keyboard lands on the choice that changes nothing", () => {
    const { onGoOn, onRecord } = strip("cards", true);
    expect(document.activeElement?.textContent).toBe("Go on reading");
    expect(screen.getByText(/Everybody has to say yes to the recording first\.$/)).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Go on reading" }));
    expect([onGoOn.mock.calls.length, onRecord.mock.calls.length]).toEqual([1, 0]);
    fireEvent.click(screen.getByRole("button", { name: "Stop and ask them" }));
    expect(onRecord).toHaveBeenCalledOnce();
  });

  it("gives the keyboard back to where it was before the question", () => {
    const page = (asks: boolean) => <><button type="button">Pause</button><ReadOnlyStrip lang="en" as="cards" asks={asks} untranslated={false} onGoOn={() => {}} onRecord={() => {}} /></>;
    const { rerender } = render(page(false));
    const pause = screen.getByRole("button", { name: "Pause" });
    pause.focus();
    rerender(page(true));
    expect(document.activeElement?.textContent).toBe("Go on reading");
    rerender(page(false));
    expect(document.activeElement).toBe(pause);
  });
});

describe("the window while a call is read only", () => {
  const frame = (more: Partial<FrameViewProps>) => {
    const props: FrameViewProps = {
      lang: "en", moment: "live", time: { ms: 256_000, running: false }, assistant: "Madad", file: { name: "James" }, them: "James", app: "Google Meet", privacy: "private", layout: "split",
      onLayout: () => {}, onAction: vi.fn(), captionsOn: true, ownButtons: true, keepsNothing: true, panel: () => null,
      strip: (as) => <ReadOnlyStrip lang={more.lang ?? "en"} as={as} asks={false} untranslated={false} onGoOn={() => {}} onRecord={() => {}} />, children: <div />, ...more,
    };
    return render(<FrameView {...props} />);
  };
  /** Everything that can be seen or heard: the words, the names of buttons and the tips. */
  const says = (view: ReturnType<typeof frame>) => [view.container.textContent, ...[...view.container.querySelectorAll("[aria-label]")].map((e) => e.getAttribute("aria-label"))].join("\n");

  it("never says that it is recorded: running, paused, after a crash, in the side view, in three languages", () => {
    for (const lang of LANGS) for (const moment of ["live", "paused"] as const) for (const sideView of [false, true]) for (const catchingUp of [false, true]) {
      const view = frame({ lang, moment, sideView, catchingUp });
      expect(says(view), `${lang} ${moment} ${sideView ? "side" : ""} ${catchingUp ? "catching up" : ""}`).not.toMatch(RECORD);
      view.unmount();
      // The same window with a recording does say it, so the words above are looked for in the right places.
      const recorded = frame({ lang, moment, sideView, catchingUp, keepsNothing: false });
      if (moment === "live") expect(says(recorded), lang).toMatch(RECORD);
      recorded.unmount();
    }
  });

  it("stands as “Read only” where a recording says “Recording”, and closing it says that the translation stops", () => {
    frame({});
    expect(screen.getAllByText("Read only").some((e) => e.classList.contains("mdf-state-word"))).toBe(true);
    expect(screen.getByRole("button", { name: "Close this window. The translation stops." })).toBeTruthy();
  });

  it("has no small bar while it runs or is paused, as the text would go with the window and nothing would say so", () => {
    const small = () => screen.queryByRole("button", { name: word("L.mini", "en") });
    for (const [moment, keepsNothing, stands] of [["live", true, false], ["paused", true, false], ["before", true, true], ["live", false, true], ["paused", false, true]] as const) {
      const view = frame({ moment, keepsNothing });
      expect(small() !== null, `${moment} ${keepsNothing ? "keeps nothing" : "recorded"}`).toBe(stands);
      view.unmount();
    }
  });

  it("has nothing that needs a saved call, and says why, also before the call", () => {
    for (const moment of ["before", "live"] as const) {
      const onAction = vi.fn();
      frame({ moment, onAction, sideView: false });
      for (const name of ["Look at screen", "Mark", "Read back"]) {
        const button = screen.getByRole("button", { name });
        expect(button.getAttribute("aria-disabled"), name).toBe("true");
        expect(document.getElementById(button.getAttribute("aria-describedby")!)?.textContent, name).toBe("Off in a call that is not saved");
        fireEvent.click(button);
      }
      expect(onAction).not.toHaveBeenCalled();
      cleanup();
    }
  });

  it("says on the pages Agreed and Ask why they are empty, whatever they are given", () => {
    frame({ panel: (tab) => <p>something of {tab}</p> });
    expect(screen.getByText("something of file")).toBeTruthy();
    fireEvent.click(screen.getByRole("button", { name: "Agreed" }));
    expect([screen.queryByText("something of agreed"), !!screen.getByText(word("readOnly.tab.agreed", "en"))]).toEqual([null, true]);
    fireEvent.click(screen.getByRole("button", { name: "Ask" }));
    expect([screen.queryByText("something of ask"), !!screen.getByText(word("readOnly.tab.ask", "en"))]).toEqual([null, true]);
  });
});

describe("the words", () => {
  const words = Object.entries(file.words as Record<string, { en: string; ar: string; ur: string; note?: string }>).filter(([key]) => key.startsWith("readOnly."));

  it("are all drafts until the owner and the lawyer have decided", () => {
    expect(words.length).toBeGreaterThan(25);
    for (const [key, w] of words) expect(w.note, key).toMatch(/^Draft for/);
  });

  it("promise no more than is true: the sound goes to a speech company", () => {
    for (const [key, w] of words) expect(w.en, key).not.toMatch(/leaves? (?:your|this) (?:computer|device|Mac)|nobody (?:else )?hears|private|secret|anonymous|safe|legal|never stored|no trace/i);
  });
});

describe("the styles", () => {
  const css = readFileSync(join(here, "readonly.css"), "utf8").replace(/\/\*[\s\S]*?\*\//g, "");

  it("have no raw colour and no raw size, and name only tokens that exist", () => {
    expect(css.match(/#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(|(?<![\w.-])\d*\.?\d+(?:px|r?em|ch|d?vh|vmin|vmax|pt|m?s)\b/gi) ?? []).toEqual([]);
    const known = ["../../tokens.css", "../captions.css", "../frame/frame.css"].map((f) => readFileSync(join(here, f), "utf8")).join("\n");
    const used = [...new Set([...css.matchAll(/var\((--[\w-]+)/g)].map((m) => m[1]))];
    expect(used.filter((name) => !new RegExp(`${name}\\s*:`).test(known))).toEqual([]);
  });

  it("make only the name of the state bold, so the line under it does not compete with it", () => {
    expect([...css.matchAll(/([^{}]+)\{[^{}]*font-weight: 600/g)].map((m) => m[1].trim())).toEqual([".mdk-row > h3", ".mdk-words > strong"]);
  });

  it("are the only styles, and no tip of the system shows in a screen share", () => {
    for (const f of readdirSync(here).filter((n) => n.endsWith(".tsx") && !n.includes(".test."))) expect(readFileSync(join(here, f), "utf8"), f).not.toMatch(/style=\{|\btitle=/);
  });
});
