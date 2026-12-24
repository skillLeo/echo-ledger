// D-251: one initials rule on the desktop, the phone's and the web's. The vectors are the phone's
// (mobile/app/src/test/java/com/echoledger/mobile/core/PersonInitialsTest.kt), case for case, so a person shows the same
// letters on every platform.
import { describe, expect, it, vi } from "vitest";
import { personInitial, personInitials, ZWNJ } from "./personInitials";
import { speakerInitial } from "../v2/components/media";
import { initials } from "../v2/settings/initials";
import { initials as classicInitials } from "./shell";
import { initialsOf } from "../v2/library/model";

describe("a person's initials (the phone's PersonInitialsTest vectors)", () => {
  it("the first and the last word's first letter, in upper case", () => {
    expect(personInitials("Farah Khan")).toBe("FK");
    expect(personInitials("Saif Ali Raza")).toBe("SR");
    expect(personInitials("ali")).toBe("A");
    expect(personInitials("  Asad   Shah  ")).toBe("AS");
    // Any space between words, also a no-break space and a tab.
    expect(personInitials("Asad Shah")).toBe("AS");
    expect(personInitials("Asad\tShah")).toBe("AS");
  });

  it("leading punctuation is skipped, and a word without a letter gives none", () => {
    expect(personInitials("[Ops] Farah")).toBe("OF");
    expect(personInitials("[] Farah")).toBe("F");
    expect(personInitials("\"Bilal\" (Traders)")).toBe("BT");
    expect(personInitials("1st Avenue")).toBe("1A");
  });

  it("no name gives none, and the caller shows the person icon", () => {
    expect(personInitials(null)).toBe("");
    expect(personInitials(undefined)).toBe("");
    expect(personInitials("")).toBe("");
    expect(personInitials("   ")).toBe("");
    expect(personInitials("— ·")).toBe("");
  });

  it("two Urdu or Arabic letters are kept apart by a zero-width non-joiner", () => {
    expect(personInitials("عائشہ خان")).toBe("ع‌خ");
    expect(personInitials("علی رضا")).toBe("ع‌ر");
    expect(personInitials("محمد احمد علی")).toBe("م‌ع");
    expect(personInitials("عائشہ")).toBe("ع");
    // A name in both scripts keeps them apart too, as the web does whenever one of the two is Arabic script.
    expect(personInitials("Ayesha خان")).toBe("A‌خ");
    expect(ZWNJ).toBe("‌");
  });

  it("upper case is the same on every computer: a Turkish one still gives II, never İİ", () => {
    // A runtime whose own language is Turkish: toLocaleUpperCase() turns "i" into "İ" there.
    const own = String.prototype.toLocaleUpperCase;
    const turkish = vi.spyOn(String.prototype, "toLocaleUpperCase").mockImplementation(function (this: string) {
      return own.call(this, "tr");
    });
    try {
      expect("i".toLocaleUpperCase()).toBe("İ");
      expect(personInitials("istanbul ilk")).toBe("II");
    } finally {
      turkish.mockRestore();
    }
  });

  it("a letter outside the basic plane is kept whole", () => {
    // U+1D400 MATHEMATICAL BOLD CAPITAL A: two UTF-16 units, one letter.
    expect(personInitials("𝐀lpha Bravo")).toBe("𝐀B");
  });

  it("the account, an Activity person, the classic avatar and a Library caller use the same rule", () => {
    for (const name of ["Farah Khan", "Saif Ali Raza", "[Ops] Farah", "عائشہ خان", ""]) {
      expect(initials(name, null), name).toBe(personInitials(name));
      expect(classicInitials(name), name).toBe(personInitials(name));
      expect(initialsOf(name), name).toBe(personInitials(name) || null);
    }
    // Without a name, the account shows the email's first letter; with neither, nothing (the person icon).
    expect(initials("", "bilal@qureshitextiles.pk")).toBe("B");
    expect(initials(null, null)).toBe("");
    // A Library row titled with a phone number shows a person, never two digits.
    expect(initialsOf("+92 300 1234567")).toBeNull();
  });
});

describe("a transcript speaker's one initial (the same rule, one letter)", () => {
  it("the first word's first letter or number, after any leading punctuation, in upper case", () => {
    expect(personInitial("Farah Khan")).toBe("F");
    expect(personInitial("[Ops] Farah")).toBe("O");
    expect(personInitial("[] Farah")).toBe("F");
    expect(personInitial("\"Bilal\" (Traders)")).toBe("B");
    expect(personInitial("— Sara")).toBe("S");
    expect(personInitial("1st Avenue")).toBe("1");
    expect(personInitial("ali")).toBe("A");
  });

  it("no name, or nothing but punctuation, gives none, and the avatar shows the person icon (never a ? or a [)", () => {
    for (const name of [null, undefined, "", "   ", "— ·", "[]", "?"]) expect(personInitial(name), String(name)).toBe("");
  });

  it("an Urdu or Arabic name gives its first letter alone, with no joiner", () => {
    expect(personInitial("عائشہ خان")).toBe("ع");
    expect(personInitial("«سارہ» (ایکمی)")).toBe("س");
    expect(personInitial("عائشہ خان")).not.toContain(ZWNJ);
  });

  it("is the same on every computer and keeps a letter outside the basic plane whole", () => {
    const own = String.prototype.toLocaleUpperCase;
    const turkish = vi.spyOn(String.prototype, "toLocaleUpperCase").mockImplementation(function (this: string) {
      return own.call(this, "tr");
    });
    try {
      expect(personInitial("istanbul")).toBe("I");
    } finally {
      turkish.mockRestore();
    }
    expect(personInitial("𝐀lpha Bravo")).toBe("𝐀");
  });

  it("is always the first of the person's initials, and both transcripts' avatars use it", () => {
    for (const name of ["Farah Khan", "Saif Ali Raza", "[Ops] Farah", "\"Bilal\" (Traders)", "عائشہ خان", "Ayesha خان", "1st Avenue", "", "— ·"]) {
      expect(personInitials(name).startsWith(personInitial(name)), name).toBe(true);
      expect([...personInitial(name)].length, name).toBeLessThanOrEqual(1);
      expect(speakerInitial(name), name).toBe(personInitial(name));
    }
  });
});
