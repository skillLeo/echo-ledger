// The name of the place that holds the projects, behind `md_people`: "Projects" while the flag is off, "People & projects"
// while it is on. Only the words on the screen change; the place's id, its addresses and the API keep "projects".
// Every screen asks here (placeNames.test.ts finds one that writes the name itself). The main window sets the flag from
// the ui flags it already reads, before its page draws (setPeopleNames), as i18n/names.ts does for the Call Assistant.
//
// Off, a line is the catalogue's as before. The new lines' Urdu stands here until the language file takes it over
// (i18n/ur.json); a text that is a line of its own there already ("New project") is not this place's name and stays.
import { fill, language, t, type Values } from "../i18n";

type PlaceLine = { off: string; on: string; ur: string };

/** Every line that says the place's name: today's, the new one, and the new one's Urdu. */
export const PLACE_LINES = {
  name: { off: "Projects", on: "People & projects", ur: "لوگ اور پروجیکٹ" },
  /** Under its icon in the narrow rail, where the whole name does not fit; its tooltip and its spoken name say it whole. */
  rail: { off: "Projects", on: "People", ur: "لوگ" },
  open: { off: "Open Projects", on: "Open People & projects", ur: "لوگ اور پروجیکٹ کھولیں" },
  column: { off: "Projects in the column", on: "People & projects in the column", ur: "کالم میں لوگ اور پروجیکٹ" },
  keys: {
    off: "Library, Projects, Live, Ask, Activity, Settings",
    on: "Library, People & projects, Live, Ask, Activity, Settings",
    ur: "لائبریری، لوگ اور پروجیکٹ، لائیو، پوچھیں، سرگرمی، ترتیبات",
  },
  restored: { off: ":name is back in Projects", on: ":name is back in People & projects", ur: ":name دوبارہ لوگ اور پروجیکٹ میں ہے" },
  restores: {
    off: "It goes back to Projects with its folders.",
    on: "It goes back to People & projects with its folders.",
    ur: "یہ اپنے فولڈرز کے ساتھ لوگ اور پروجیکٹ میں واپس چلا جائے گا۔",
  },
  archives: {
    off: "It leaves Projects with its folders, and nothing in it changes. Its recordings stay in the Library.",
    on: "It leaves People & projects with its folders, and nothing in it changes. Its recordings stay in the Library.",
    ur: "یہ اپنے فولڈرز کے ساتھ لوگ اور پروجیکٹ سے ہٹ جائے گا، اور اس میں کچھ نہیں بدلے گا۔ اس کی ریکارڈنگز لائبریری میں رہیں گی۔",
  },
} as const satisfies Readonly<Record<string, PlaceLine>>;
export type PlaceLineId = keyof typeof PLACE_LINES;

let on = false;

/** `md_people` from the window's flags: the new name from now on (each window, before its page draws). */
export function setPeopleNames(value: boolean): void {
  on = value;
}

/** The new name is on in this window. */
export function peopleNames(): boolean {
  return on;
}

/**
 * One of the place's lines in English, as the flag says: for the classic pages, which speak English in every window, and
 * for what may be typed to find the place beside its translated name.
 */
export function placeEnglish(id: PlaceLineId): string {
  return on ? PLACE_LINES[id].on : PLACE_LINES[id].off;
}

/** One of the place's lines in the window's language, as the flag says, with its values filled in. */
export function placeText(id: PlaceLineId, values?: Values): string {
  if (!on) return t(PLACE_LINES[id].off, values);
  const line = language() === "ur" ? PLACE_LINES[id].ur : PLACE_LINES[id].on;
  return values ? fill(line, values) : line;
}
