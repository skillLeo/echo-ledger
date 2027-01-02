// The step before a call and its sign during the call: what they say, what a press reports, and that nothing here promises
// more than what was pressed.
import { readdirSync, readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import file from "../../../../tokens/words/call.json";
import { timeText } from "../cards/valueText";
import { word, type WindowLang, type WordKey } from "../words";
import { startWhy, TheirYes, YesStep, type YesStepProps, type YesStepState } from "./index";
import { pressedAt } from "./said";

const LANGS: WindowLang[] = ["en", "ar", "ur"];
const one: YesStepState = { kind: "recording", answers: [{ question: "record_and_translate", yes: false }], refused: false };
const two: YesStepState = { kind: "recording", answers: [{ question: "record", yes: true }, { question: "translate", yes: false }], refused: false };

function step(state: YesStepState, more: Partial<YesStepProps> = {}) {
  const calls = { onYes: vi.fn(), onNo: vi.fn(), onNotYet: vi.fn(), onAskAgain: vi.fn() };
  const draw = (s: YesStepState) => <YesStep lang="en" step={s} {...calls} {...more} />;
  const view = render(draw(state));
  return { ...calls, again: (s: YesStepState) => view.rerender(draw(s)) };
}
const press = (name: string | RegExp) => fireEvent.click(screen.getByRole("button", { name }));

afterEach(() => { cleanup(); vi.unstubAllGlobals(); });

describe("the step before a call", () => {
  it("says that nothing is recorded yet, and one press says that everybody agreed", () => {
    const { onYes, onNo } = step(one);
    expect(screen.getByRole("heading", { name: "Nothing is recorded yet" }).closest("[role=status]")).not.toBeNull();
    press("Everybody said yes");
    expect(onYes).toHaveBeenCalledExactlyOnceWith("record_and_translate");
    press("Someone said no");
    expect(onNo).toHaveBeenCalledOnce();
  });

  it("asks two questions when recording and translating each need a yes, and shows which one is answered", () => {
    const { onYes } = step(two);
    const [record, translate] = screen.getAllByRole("button", { name: /Everybody said yes$/ });
    expect([record, translate].map((b) => b.getAttribute("aria-pressed"))).toEqual(["true", "false"]);
    expect(record.getAttribute("aria-label")).toContain("recording");
    fireEvent.click(translate);
    expect(onYes).toHaveBeenCalledExactlyOnceWith("translate");
  });

  it("after a no there is no yes to press, only asking again, and the keyboard stays in the step", () => {
    const { again, onAskAgain } = step(one);
    screen.getByRole("button", { name: "Someone said no" }).focus();
    again({ ...one, refused: true });
    expect(document.activeElement?.textContent).toBe("This call is not recorded");
    expect(screen.queryByRole("button", { name: /yes/i })).toBeNull();
    press("Ask again");
    expect(onAskAgain).toHaveBeenCalledOnce();
  });

  describe("a start that failed", () => {
    const ROOT = join(dirname(fileURLToPath(import.meta.url)), "../../../..");
    const reason = (lang: WindowLang, why: string) => {
      const { unmount } = render(<YesStep lang={lang} step={{ ...one, why }} onYes={vi.fn()} onNo={vi.fn()} onNotYet={vi.fn()} onAskAgain={vi.fn()} />);
      const text = screen.getByRole("alert").querySelector("p")!.textContent!;
      unmount();
      return text;
    };
    /** What a start can say (actions.rs, start_call_recording_with), as the core writes it in English. */
    const SAID: [string, string, WordKey][] = [
      ["error.rs", "Audio error: {0}", "readOnly.why.no_sound"],
      ["error.rs", "I/O error: {0}", "yes.why.notKept"],
      ["error.rs", "This computer is not signed in to an EchoLedger server yet.", "yes.why.signedOut"],
      ["permissions.rs", "The microphone and system audio are both off for EchoLedger, so there is nothing to record. Allow them in System Settings.", "yes.why.notAllowed"],
      ["storage.rs", "Not recorded: your storage is full. Free up space to record calls again.", "yes.why.storageFull"],
      ["updates.rs", "EchoLedger is installing an update and restarts in a moment.", "yes.why.updating"],
      ["account.rs", "You are a viewer in this workspace: you can open what is shared with you, not record.", "yes.why.viewer"],
      ["account.rs", "You are a viewer in :name: you can open what is shared with you, not record.", "yes.why.viewer"],
    ];

    it("says why in the window's language, and in English in the core's own words", () => {
      for (const [file, sentence, key] of SAID) {
        expect(readFileSync(join(ROOT, "desktop/src-tauri/src", file), "utf8"), `the core says it otherwise now: ${sentence}`).toContain(sentence);
        const why = sentence.replace("{0}", "The device is in use (os error 35)").replace(":name", "مكتب جدة");
        expect(reason("en", why)).toBe(why);
        for (const lang of ["ar", "ur"] as const) expect(reason(lang, why), sentence).toBe(word(key, lang));
      }
    });

    it("never shows a sentence nobody has words for as it came, but in English", () => {
      for (const lang of ["ar", "ur"] as const) expect(reason(lang, "Tauri error: window not found")).toBe(word("yes.why.other", lang));
      // The core says some of them in the app's Urdu by itself.
      expect(reason("ur", "آپ کی اسٹوریج بھر گئی ہے۔")).toBe("آپ کی اسٹوریج بھر گئی ہے۔");
    });
  });

  it("takes no focus by itself when it opens: somebody may be typing", () => {
    step(one);
    expect(document.activeElement).toBe(document.body);
  });

  it("gives the sentence in their language and copies exactly that", async () => {
    const writeText = vi.fn().mockResolvedValue(undefined);
    vi.stubGlobal("navigator", { ...navigator, clipboard: { writeText } });
    step(one, { theirLanguage: "ar-SA" });
    const theirs = screen.getByText(/هل توافق؟/);
    expect([theirs.lang, theirs.dir]).toEqual(["ar", "rtl"]);
    expect(screen.getByText("I use an assistant that records and translates this call. Is that okay?").lang, "and what it means").toBe("en");
    await act(async () => press("Copy"));
    expect(writeText).toHaveBeenCalledExactlyOnceWith(theirs.textContent);
    expect(screen.getByText("Copied. Paste it into the chat.")).toBeTruthy();
    press("اردو");
    expect(screen.queryByText("Copied. Paste it into the chat."), "another sentence is not copied yet").toBeNull();
  });

  it("says so when it could not copy", async () => {
    vi.stubGlobal("navigator", { ...navigator, clipboard: undefined });
    step(one);
    await act(async () => press("Copy"));
    expect(screen.getByText(/Couldn’t copy/)).toBeTruthy();
  });

  it("never speaks of recording in Read only, but to say that it does not", () => {
    for (const lang of LANGS) {
      const view = render(<YesStep lang={lang} step={{ kind: "read_only", answers: [{ question: "translate", yes: false }], refused: false }} onYes={() => {}} onNo={() => {}} onNotYet={() => {}} onAskAgain={() => {}} />);
      const says = view.container.textContent ?? "";
      if (lang === "en") expect(says.match(/record\w*/gi)).toEqual(["record"]);
      expect(says).toContain(word("yes.notice.read_only", "en"));
      expect(says).not.toContain("records and translates");
      view.unmount();
    }
  });

  it("gives Start its reason as long as the step stands there", () => {
    expect(startWhy(one, "en")).toBe("Works when everybody said yes");
    expect(startWhy(null, "en")).toBeNull();
  });
});

describe("the sign during the call", () => {
  const at = new Date(2026, 11, 28, 16, 5);
  const open = (kind: "recording" | "read_only", lang: WindowLang = "en") => {
    const onNo = vi.fn();
    render(<TheirYes lang={lang} kind={kind} pressed={at} onNo={onNo} />);
    fireEvent.click(screen.getByRole("button", { name: word("yes.sign", lang) }));
    return { onNo, box: within(screen.getByRole("dialog")) };
  };

  it("says what was pressed and when, with the clock the whole window uses", () => {
    for (const lang of LANGS) {
      const { box } = open("recording", lang);
      const time = timeText("16:05", lang)!;
      expect(time).toContain("4:05");
      expect(box.getByText(word("yes.pressed", lang, { time })), lang).toBeTruthy();
      cleanup();
    }
    expect(pressedAt(new Date(2026, 11, 28, 0, 7), "en")).toBe(timeText("00:07", "en"));
  });

  it("asks once before it stops and deletes, and the keyboard lands on the choice that deletes nothing", () => {
    const { onNo, box } = open("recording");
    fireEvent.click(box.getByRole("button", { name: "Someone said no" }));
    expect(onNo).not.toHaveBeenCalled();
    expect(box.getByText(/You cannot bring them back/)).toBeTruthy();
    expect(document.activeElement?.textContent).toBe("Go on with the call");
    fireEvent.click(box.getByRole("button", { name: "Stop and delete" }));
    expect(onNo).toHaveBeenCalledOnce();
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("goes on with the call without a trace, and asks again the next time", () => {
    const { onNo, box } = open("recording");
    fireEvent.click(box.getByRole("button", { name: "Someone said no" }));
    fireEvent.click(box.getByRole("button", { name: "Go on with the call" }));
    expect(onNo).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "They said yes" }));
    expect(screen.getByRole("dialog").textContent).toContain("Somebody new joined?");
  });

  it("has nothing to delete in Read only, and says so", () => {
    const { box } = open("read_only");
    fireEvent.click(box.getByRole("button", { name: "Someone said no" }));
    expect(box.getByText("Nothing of this call was kept.")).toBeTruthy();
    expect(box.queryByText(/delete/i)).toBeNull();
  });
});

describe("the words", () => {
  const words = Object.entries(file.words as Record<string, { en: string; ar: string; ur: string; note?: string }>).filter(([key]) => key.startsWith("yes."));

  it("are all drafts until the owner and the lawyer have decided", () => {
    expect(words.length).toBeGreaterThan(25);
    for (const [key, w] of words) expect(w.note, key).toMatch(/^Draft for/);
  });

  it("never sound like legal advice and never say that anybody agreed on their own word", () => {
    for (const [key, w] of words) expect(w.en, key).not.toMatch(/\b(?:legal|lawful|law|safe|safely|allowed|permitted|permission|consent|you (?:may|can) record)\b/i);
  });

  it("fit the mark a recording keeps: at most 40 letters", () => {
    for (const lang of LANGS) expect(word("yes.mark", lang).length, lang).toBeLessThanOrEqual(40);
  });
});

describe("the styles", () => {
  const here = dirname(fileURLToPath(import.meta.url));
  const css = readFileSync(join(here, "yes.css"), "utf8").replace(/\/\*[\s\S]*?\*\//g, "");

  it("have no raw colour and no raw size, and name only tokens that exist", () => {
    expect(css.match(/#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(|(?<![\w.-])\d*\.?\d+(?:px|r?em|ch|d?vh|vmin|vmax|pt|m?s)\b/gi) ?? []).toEqual([]);
    const known = ["../../tokens.css", "../captions.css", "../frame/frame.css"].map((f) => readFileSync(join(here, f), "utf8")).join("\n");
    const used = [...new Set([...css.matchAll(/var\((--[\w-]+)/g)].map((m) => m[1]))];
    expect(used.filter((name) => !new RegExp(`${name}\\s*:`).test(known))).toEqual([]);
  });

  it("are the only styles, and no tip of the system shows in a screen share", () => {
    for (const f of readdirSync(here).filter((n) => n.endsWith(".tsx") && !n.includes(".test."))) expect(readFileSync(join(here, f), "utf8"), f).not.toMatch(/style=\{|\btitle=/);
  });
});
