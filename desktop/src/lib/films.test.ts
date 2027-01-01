import { beforeEach, describe, expect, it } from "vitest";
import { isFilm, isFilmOf, keepFilms, kindOfUpload, rememberFiles, resetFilms } from "./films";
import { makeUploadItem } from "../test/fixtures";

const file = (title: string | null, more = {}) => makeUploadItem("u", { imported: true, title, ...more });

beforeEach(() => {
  window.localStorage.clear();
  resetFilms();
});

describe("which imported files are films", () => {
  it("knows a film from a sound by what the import sheet imported", () => {
    rememberFiles(["/Users/a/Site_visit.mp4", "C:\\Notes\\Standup.WEBM", "/Users/a/Price list.opus", "/Users/a/plan.pdf"]);
    expect(kindOfUpload(file("Site visit"))).toBe("film");
    expect(kindOfUpload(file("Standup"))).toBe("film");
    expect(kindOfUpload(file("Price list"))).toBe("sound");
    expect(kindOfUpload(file("plan"))).toBeNull();
    expect(kindOfUpload(file("Site visit", { imported: false })), "a recording made here is no file").toBeNull();
  });

  it("knows a film by a name that says it: WhatsApp's own, a phone's, or one with its ending", () => {
    for (const name of ["WhatsApp Video 2027-01-01 at 09.14.22 (1)", "VID-20270101-WA0003", "VID_20270101_091422", "Site visit.mp4", "Standup.WEBM", "Talk.mov"]) {
      expect(kindOfUpload(file(name)), name).toBe("film");
      expect(isFilmOf({ id: "s1", file_name: name }), name).toBe(true);
    }
    for (const name of ["WhatsApp Ptt 2027-01-01 at 09.14.22", "PTT-20270101-WA0003", "WhatsApp Audio 2027-01-01 at 09.14.22", "Video of the site, block C", "Interview.m4a", null]) {
      expect(kindOfUpload(file(name)), `${name}`).toBeNull();
      expect(isFilmOf({ id: "s1", file_name: name }), `${name}`).toBe(false);
    }
  });

  it("says nothing where it can't know: an import from elsewhere, or a film and a sound of one name", () => {
    expect(kindOfUpload(file("Opened with EchoLedger"))).toBeNull();
    expect(kindOfUpload(file(null))).toBeNull();
    rememberFiles(["/a/Interview.mp4", "/b/Interview.m4a"]);
    expect(kindOfUpload(file("Interview"))).toBeNull();
  });

  it("keeps a film's id on this computer, never a name, so its row keeps the sign after a restart", () => {
    rememberFiles(["/a/Interview.mp4", "/a/Price list.opus"]);
    keepFilms([file("Interview", { sessionId: "s1" }), file("Price list", { sessionId: "s2" }), file("Interview", { sessionId: null })]);
    expect(window.localStorage.getItem("echoledger-films")).toBe('["s1"]');
    resetFilms();
    expect(isFilm("s1")).toBe(true);
    expect(isFilm("s2")).toBe(false);
    expect(isFilm(null)).toBe(false);
    expect(kindOfUpload(file("Interview", { sessionId: "s1" }))).toBe("film");
  });

  it("keeps the newest 300, and lives with a broken store", () => {
    rememberFiles(["/a/Interview.mp4"]);
    keepFilms(Array.from({ length: 310 }, (_, i) => file("Interview", { sessionId: `s${i}` })));
    expect((JSON.parse(window.localStorage.getItem("echoledger-films")!) as string[]).length).toBe(300);
    expect(isFilm("s309")).toBe(true);
    expect(isFilm("s0")).toBe(false);
    window.localStorage.setItem("echoledger-films", "not json");
    resetFilms();
    expect(isFilm("s309")).toBe(false);
  });
});
