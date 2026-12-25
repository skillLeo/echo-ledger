// A saved pretend call (docs/MADAD_CONTRACT.md) at one moment, as the caption lines paint it: for pictures only. The picture script gives
// it the newest record of each line; nothing here adds a word of its own.
import type { Look, PaintedLine, Row, Segment } from "../../src/madad/CaptionLine";
import type { WindowLang } from "../../src/madad/words";

type Place = [number, number];
interface Fact { state: string; in_shown?: Place; in_translation?: Place; question?: { lang: string; text: string } }
interface SavedLine { id: string; side: "me" | "them"; state: string; start_ms: number; lang: string; shown: { text: string }; translation?: { lang: string; text: string; state: string }; facts: Fact[] }
export interface Story {
  at_ms: number;
  state: { app: string; level: string; sides: { me: { lang: string }; them: { lang: string; name: string } } };
  /** The user's name as the other side says it in the call. */
  me: string;
  lines: SavedLine[];
}

/** What a fact in doubt looks like; a settled one is plain text. */
const LOOKS: Record<string, Look | undefined> = { checking: "checking", ask: "ask", unsure: "unsure", not_checked: "not_checked" };

function row(lang: string, text: string, facts: Fact[], where: "in_shown" | "in_translation"): Row {
  const marks = facts.flatMap((f) => (f[where] && LOOKS[f.state] ? [{ at: f[where], look: LOOKS[f.state] }] : [])).sort((a, b) => a.at[0] - b.at[0]);
  const segments: Segment[] = [];
  let done = 0;
  for (const { at: [from, to], look } of marks) {
    if (from > done) segments.push({ text: text.slice(done, from) });
    segments.push({ text: text.slice(from, to), look });
    done = to;
  }
  if (done < text.length) segments.push({ text: text.slice(done) });
  return { lang, segments };
}

export function storyLines(story: Story, lang: WindowLang): PaintedLine[] {
  const newest = new Map(story.lines.map((l) => [l.side, l.id]));
  return story.lines.map((l) => {
    const said = row(l.lang, l.shown.text, l.facts, "in_shown");
    const other = l.translation ? row(l.translation.lang, l.translation.text, l.facts, "in_translation") : undefined;
    const asked = l.facts.find((f) => f.state === "ask" && f.question)?.question;
    const old = newest.get(l.side) !== l.id;
    return {
      side: l.side, old, uiLang: lang, big: l.side === "me" ? said : (other ?? said), small: l.side === "me" ? other : said, hearsName: l.side === "me" ? story.state.sides.them.name : undefined,
      note: asked ? { kind: "ask", question: asked.text } : l.facts.some((f) => f.state === "checking") ? { kind: "listening" } : undefined,
    };
  });
}
