// The words the store pictures carry: the product's name, in this one place, so a new name is one change and a re-run
// (node scripts/storeKit.mjs). The feature graphic shows the name and the tagline; the Microsoft Store screenshots'
// captions (200 characters at most, checked) go into docs/store/ASSETS.md for the listing.
export const PRODUCT_NAME = "EchoLedger";

export const TAGLINE = "Calls and voice notes, written down in Urdu and English.";

/** One caption for each Microsoft Store desktop screenshot, by scene (storeKit.mjs DESKTOP_SCENES). */
export const DESKTOP_CAPTIONS = {
  library: "Every call, meeting and voice note in one library, the same on your computer, your phone and the web.",
  transcript: `${PRODUCT_NAME} turns each recording into a transcript you can read, search, correct and play back from any line.`,
  assistant: "Call Assistant helps you get ready for an interview or a client call, and suggests answers while you talk.",
  project: "Keep a client's or a project's recordings, files and notes together, and share them with your team.",
  calls: `Choose which call apps ${PRODUCT_NAME} records by itself, and change it for each app at any time.`,
};
