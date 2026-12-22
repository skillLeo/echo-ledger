// The "Record?" prompt's words and choices (CA-A6): the site or the app as people know it, never a bundle id, a file
// name, a page's title or more of its address than the host.
import { describe, expect, it } from "vitest";
import { makeAskPayload } from "../test/fixtures";
import type { AskPayload } from "./ipc";
import { chipChoices, chipIcon, chipSeconds, chipSecondLine, chipTitle, neverLine } from "./micChip";

const ask = (o: Partial<AskPayload> = {}) => makeAskPayload({ v2: true, assist: true, seconds: 12, ...o });
const labels = (a: AskPayload) => ({ buttons: chipChoices(a).buttons.map((c) => c.label), menu: chipChoices(a).menu.map((c) => c.label) });

/** Anything that looks like a bundle id (com.x.y) or a file name (name.exe). */
const IDENTITY = /\b[a-z][\w-]*\.[\w-]+\.[\w.-]*[a-z][\w-]*\b|\b[\w-]+\.exe\b/i;

describe("the prompt's title and second line", () => {
  it("names a calling site by its product, any other site by its host, with the browser under it", () => {
    const meet = ask({ name: "com.google.Chrome", site: "meet.google.com", product: "Google Meet", mark: "google_meet" });
    expect(chipTitle(meet)).toBe("Google Meet is using your microphone");
    expect(chipSecondLine(meet)).toBe("in Google Chrome · Record this call?");
    expect(chipIcon(meet)).toEqual({ kind: "mark", mark: "google_meet" });
    const claude = ask({ site: "claude.ai", ai: true });
    expect(chipTitle(claude)).toBe("claude.ai is using your microphone");
    expect(chipIcon(claude)).toEqual({ kind: "site" });
  });

  it("says a website in the browser when its site can't be told", () => {
    const tab = ask({ name: "com.google.Chrome", app: null, site: null, canRule: false });
    expect(chipTitle(tab)).toBe("A website in Google Chrome is using your microphone");
    expect(chipSecondLine(tab)).toBe("Record this call?");
    expect(chipTitle(ask({ name: "", app: null, site: null }))).toBe("A website is using your microphone");
  });

  it("names an app by its name; an app nobody names is an app", () => {
    expect(chipTitle(ask({ name: "net.whatsapp.WhatsApp", app: "WhatsApp", browser: false, site: null }))).toBe("WhatsApp is using your microphone");
    expect(chipTitle(ask({ name: "a protected process", app: null, browser: false, site: null }))).toBe("An app is using your microphone");
    // A name that is itself an identity is never shown.
    expect(chipTitle(ask({ name: "com.zoiper.zoiper5", app: "com.zoiper.zoiper5", browser: false, site: null }))).toBe("Zoiper5 is using your microphone");
  });

  it("says the prep that is ready, only when the Assistant can start", () => {
    const prep = { id: "p1", title: "Kestrel Foods call" };
    expect(chipSecondLine(ask({ prep }))).toBe("Your prep “Kestrel Foods call” is ready.");
    expect(chipSecondLine(ask({ prep, assist: false }))).toBe("in Google Chrome · Record this call?");
  });

  it("never shows a bundle id or a file name, whatever the core sends", () => {
    for (const name of ["com.google.Chrome", "chrome.exe", "Softphone.exe", "com.tinyspeck.slackmacgap", "C:\\Apps\\MicroSIP.exe", "com.apple.WebKit.GPU"]) {
      for (const browser of [true, false]) {
        for (const app of [null, name]) {
          const a = ask({ name, app, browser, site: null, canRule: !browser });
          const words = [chipTitle(a), chipSecondLine(a) ?? "", ...chipChoices(a).buttons.map((c) => c.label), ...chipChoices(a).menu.map((c) => c.label)].join(" | ");
          expect(words, `${name} ${browser} ${app}`).not.toMatch(IDENTITY);
        }
      }
    }
  });
});

describe("the prompt's choices", () => {
  it("Record first, then Record + Assistant and Not now; its rules in ⌄", () => {
    expect(labels(ask({ site: "meet.google.com", product: "Google Meet" }))).toEqual({
      buttons: ["Record", "Record + Assistant", "Not now"],
      menu: ["Always record meet.google.com", "Never for meet.google.com", "Settings…"],
    });
  });

  it("an AI site puts Never for it first", () => {
    expect(labels(ask({ site: "claude.ai", ai: true }))).toEqual({
      buttons: ["Never for claude.ai", "Record", "Not now"],
      menu: ["Record + Assistant", "Always record claude.ai", "Settings…"],
    });
  });

  it("a prep that is ready starts the Assistant with it", () => {
    const choices = chipChoices(ask({ prep: { id: "p1", title: "Kestrel Foods call" } }));
    expect(choices.buttons.map((c) => c.answer)).toEqual(["assist", "record", "ignore"]);
  });

  it("no rule for a site that can't be told; an app's rules by its name", () => {
    expect(labels(ask({ site: null, canRule: false }))).toEqual({ buttons: ["Record", "Record + Assistant", "Not now"], menu: ["Settings…"] });
    expect(labels(ask({ name: "net.whatsapp.WhatsApp", app: "WhatsApp", browser: false, site: null, assist: false })).menu).toEqual(["Always record WhatsApp", "Never for WhatsApp", "Settings…"]);
  });

  it("stays 12 s in its second look, 8 in its first, unless the core says", () => {
    expect(chipSeconds({ seconds: 12, v2: true })).toBe(12);
    expect(chipSeconds({ seconds: 0, v2: true })).toBe(12);
    expect(chipSeconds({ seconds: Number.NaN, v2: false })).toBe(8);
  });
});

describe("V23-13", () => {
  it("a test or exam page offers recording only", () => {
    const exam = ask({ site: "codility.com", assessment: true, prep: { id: "p1", title: "Interview" } });
    expect(labels(exam)).toEqual({ buttons: ["Record", "Not now"], menu: ["Always record codility.com", "Never for codility.com", "Settings…"] });
    expect(chipSecondLine(exam)).toBe("in Google Chrome · Record this call?");
  });

  it("says what Never for kept, by the site's host or the app's name", () => {
    expect(neverLine(ask({ site: "claude.ai" }))).toBe("claude.ai won't be asked about again.");
    expect(neverLine(ask({ site: "meet.google.com", product: "Google Meet" }))).toBe("meet.google.com won't be asked about again.");
    expect(neverLine(ask({ name: "net.whatsapp.WhatsApp", app: "WhatsApp", browser: false, site: null }))).toBe("WhatsApp won't be asked about again.");
  });
});
