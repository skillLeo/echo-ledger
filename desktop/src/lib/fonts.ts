// The Urdu (Nastaliq) and Arabic (Naskh) faces load on the first Arabic-script letter drawn (styles.css, font-display:
// swap), so a card that opens in Urdu, or explains a question in Urdu, would show a fallback face first and then jump.
// The card's window fetches them as it opens; the pictures' screens do too, and their scripts wait for
// document.fonts.ready.

/** The faces styles.css gives Arabic-script letters, by their family names there. */
export const ARABIC_SCRIPT_FACES = ["EchoLedger Nastaliq", "Noto Naskh Arabic"] as const;

/** Fetches both faces (an Arabic-script letter is in their unicode-range); one that can't load is left to the fallback. */
export async function preloadArabicScriptFonts(fonts: Pick<FontFaceSet, "load"> | undefined = globalThis.document?.fonts): Promise<void> {
  if (!fonts) return;
  await Promise.allSettled(ARABIC_SCRIPT_FACES.map((face) => fonts.load(`400 16px "${face}"`, "ا")));
}
