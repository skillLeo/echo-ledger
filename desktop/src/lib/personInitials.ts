// A person's initials: one rule on the desktop, the phone's (core/PersonInitials.kt, P-126) and the web's
// (InitialsAvatarProvider::initials and PersonAvatar.php), for the account, the members, a Library caller and an Activity
// item's person (contract 2.0.0-aa). The first letter or number of the first and the last word, after any leading
// punctuation ("[Ops] Farah" gives OF, never a "["), in upper case; one word gives one letter; no letter or number at all
// gives none, and the caller shows the person icon. Urdu and Arabic letters join in their script, so two of them get a
// ZERO WIDTH NON-JOINER between them ("عائشہ خان" gives ع‌خ) and read as two initials, not as a word.

/** U+200C, which keeps two Arabic-script letters from joining. */
export const ZWNJ = "‌";

/**
 * The word's first letter or number (the web's `\p{L}` and `\p{N}`), whole (a letter outside the basic plane too), in
 * upper case whatever the computer's language: toUpperCase, never toLocaleUpperCase (a Turkish computer would make "i"
 * "İ"), as the phone's uppercase() and the web's mb_strtoupper.
 */
function firstLetter(word: string): string | null {
  for (const ch of word) {
    if (/[\p{L}\p{N}]/u.test(ch)) return ch.toUpperCase();
  }
  return null;
}

/** "FK" for Farah Khan, "SH" for Saif Ali Hassam, "" for no name (the person icon). */
export function personInitials(name: string | null | undefined): string {
  // Any kind of space between words, a no-break space and a tab too (the web's `\s+`).
  const letters = (name ?? "").split(/[\s\p{Zs}]+/u).filter(Boolean).map(firstLetter).filter((l): l is string => l !== null);
  const picked = letters.length > 2 ? [letters[0], letters[letters.length - 1]] : letters;
  const arabic = picked.length > 1 && picked.some((l) => /\p{Script=Arabic}/u.test(l));
  return picked.join(arabic ? ZWNJ : "");
}
