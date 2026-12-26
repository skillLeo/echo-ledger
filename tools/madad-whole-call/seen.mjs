// What our user must see in the first test call (calls/harbour.json, "sees"), and at which second it came. It reads only the
// messages of the call window, so it is the same for a call that was played and for one that an app wrote down.

import { table, timesOf } from './checks.mjs';

const RED = ['checking', 'ask', 'unsure'];
const seconds = (ms) => (Number.isFinite(ms) ? `${(ms / 1000).toFixed(1)} s` : '-');
/** A card of these kinds says that something is wrong; the green one of a deal does not. */
const WARNS = ({ level }) => level !== 'green';
/** The only green card there may be, and only after the deal: it says that both said yes, and never that somebody signed. */
const BOTH_SAID_YES = 'check.both_yes';
/** The card of a red line: it asks what the red mark asks. */
const NOT_SURE = 'check.not_sure';

/** Every line of the script with what it must bring: `[{ at_ms, what, came, says }]`. `came` is undefined where nobody looks: `not_looked_at`. */
export function seenOf({ call, bytes }) {
  const { messages, said: script, rows: lines } = timesOf(call, bytes);
  /** What still stands in the window: a line that was taken back is seen by nobody. */
  const standing = lines.filter(({ count }) => !count['line.gone']);
  const all_cards = messages.filter(({ type }) => type === 'check.card').map(({ at_ms, data }) => ({ at_ms, ...data.card }));
  const cards = all_cards.filter(WARNS);
  const gone = (id) => messages.find(({ type, data }) => type === 'check.gone' && data.card_id === id);
  /** All that was written while this line was said: the live ear may cut a sentence into two lines. */
  const inTimeOf = (some, line) => some.filter(({ line: one }) => one?.side === line.side && one.start_ms < line.end_ms && (one.end_ms ?? Infinity) > line.start_ms);
  const partsOf = (line) => inTimeOf(standing, line);
  const said = script.map(({ line }) => ({ line, row: partsOf(line)[0] }));
  const rowOf = (n) => said.find(({ line }) => line.n === n)?.row;
  const wasRed = ({ reds }, at_ms) => Boolean(reds.findLast(({ at }) => at <= at_ms)?.on);
  const rows = [];
  const add = (line, what, came, says) => rows.push({ at_ms: line.start_ms, what, came: Boolean(came), says });
  for (const { line, row } of said.filter((one) => one.line.sees)) {
    const { translated, no_card, card: want, sure, words, in_translation, deal, not_looked_at } = line.sees;
    const who = line.side === 'me' ? 'our user' : call.sides.them.name;
    add(line, `the words of ${who}`, row?.words_at !== undefined || row?.final_at !== undefined, `first word ${seconds(row?.words_at - line.start_ms)} after its start, settled ${seconds(row?.settled_at - line.end_ms)} after its end`);
    if (translated || in_translation) {
      const parts = partsOf(line).map(({ line: one, translated_at }) => ({ text: one.translation?.text, translated_at }));
      const there = parts.length > 0 && parts.every(({ text }) => text);
      add(line, in_translation ? `the translation with "${in_translation}"` : 'the translation under them', there && (!in_translation || parts.some(({ text }) => text.includes(in_translation))), there ? `${seconds(Math.max(...parts.map(({ translated_at }) => translated_at)) - line.end_ms)} after its end` : 'there is none, or not of all of it');
    }
    if (words) add(line, `"${words.split('|')[0]}" is not lost`, partsOf(line).some(({ line: one }) => new RegExp(words, 'i').test(one.shown.text)), row?.line ? 'in the line' : 'there is no line');
    if (no_card) {
      const mine = cards.filter((card) => card.why?.line_id === row?.id);
      add(line, 'no card', row && !mine.length, mine.length ? mine.map(({ title_key }) => title_key).join(', ') : 'none came');
    }
    if (want) {
      const card = cards.find((one) => one.why?.line_id === row?.id && one.title_key === want.title_key);
      const right = card && card.level === 'amber' && card.vars?.agreed?.value === want.agreed && card.vars?.now?.value === want.now;
      const [proof] = card?.proof ?? [];
      add(line, `an amber card, ${want.now} now and ${want.agreed} before`, right, card ? `${seconds(card.at_ms - line.end_ms)} after its end` : 'no card');
      add(line, 'its proof: the line of the earlier call', proof?.quote === call.file.agreed.quote, proof ? `${proof.kind}, ${proof.at?.slice(0, 10) ?? 'no day'}` : 'no proof');
      const say = messages.find(({ type, data }) => type === 'say.text' && card && data.text && data.card_id === card.id);
      add(line, 'a sentence to say', say, say ? `${seconds(say.at_ms - line.end_ms)} after its end` : 'none');
      // Where a model has no answer in time, or a wrong one, the relay takes the ready-made sentence, always the same for a price.
      if (want.ready_made) add(line, 'a model wrote it', say && say.data.text !== want.ready_made, say ? (say.data.text === want.ready_made ? 'it is the ready-made one' : 'it is not the ready-made one') : 'none');
      const [went, closes] = [card && gone(card.id), rowOf(want.gone_after)];
      const again = cards.some((one) => card && one.topic?.id === card.topic?.id && one.at_ms > (went?.at_ms ?? Infinity));
      add(line, `the card goes with line ${want.gone_after}, and stays away`, went && went.at_ms >= closes?.final_at && !again, went ? `at ${seconds(went.at_ms)}, ${went.data.reason}${again ? ', and it came back' : ''}` : 'it stays');
    }
    if (sure) {
      // The dangerous one: the wrong number, white, after the line was settled.
      const factsIn = (some) => messages.filter(({ data }) => some.some((one) => one && one.id === data.line?.id)).map(({ at_ms, data }) => ({ at_ms, facts: data.line.facts ?? [] }));
      // Our user has seen it, also when its line was taken back later: here every line of that time counts.
      const [mine, ever] = [factsIn([row]), factsIn(inTimeOf(lines, line))];
      const silent = ever.find(({ facts }) => facts.some(({ state, value }) => state === 'clear' && value === sure.not));
      const last = mine.at(-1)?.facts.find(({ kind }) => kind === 'percent') ?? mine.at(-1)?.facts[0];
      const [red] = row?.reds.filter(({ on }) => on) ?? [];
      const white = row?.reds.filter(({ on }) => !on).at(-1);
      // Where only one ear heard the line nobody could have known better: that the number is right, or has a mark, is luck then.
      const ears = row?.line?.ears ?? 0;
      const heard_by = ears > 1 ? `${ears} ears heard the line` : ears ? 'only one ear heard the line' : 'nobody heard the line';
      const wrong = ever.flatMap(({ facts }) => facts).filter(({ value, readings = [] }) => value === sure.not || readings.some((reading) => reading.value === sure.not));
      const stood = wrong.findLast(({ value }) => value === sure.not);
      const heard_wrong = stood ? `${sure.not} stood there as ${stood.state}` : wrong.length ? `one of them heard ${sure.not}` : `nobody heard ${sure.not}`;
      add(line, `never ${sure.not} without a mark`, row && !silent && ears > 1, silent ? `it stood there at ${seconds(silent.at_ms)}, ${heard_by}` : ears < 2 ? heard_by : red ? `red at ${seconds(red.at)}, ${heard_by}` : `${heard_by}, and ${heard_wrong}`);
      add(line, `it ends as ${sure.value}, without a mark`, last?.state === 'clear' && last.value === sure.value, last ? `${last.state}${last.state === 'clear' ? ` ${last.value}` : ''}${white ? `, white again at ${seconds(white.at)}` : ''}` : 'no number');
      // The call is played to show this one. Where every ear heard the number at once nothing is wrong, and nothing was seen.
      const early = white && !(white.at >= rowOf(sure.until)?.final_at);
      add(line, `the red mark comes, and goes with line ${sure.until}`, red && white && !RED.includes(last?.state), !red ? 'no red mark came' : white ? `it stood ${seconds(white.at - red.at)}${early ? `, and went before line ${sure.until}` : ''}` : 'it stays');
    }
    if (deal) {
      const item = messages.findLast(({ type }) => type === 'agreed.changed')?.data.items.find(({ topic }) => topic.id === deal.topic);
      const [stands, open] = [item?.deal?.value.value, item?.offer?.value.value];
      add(line, `the deal: ${deal.value} stands for the ${deal.topic}, and no other price waits`, stands === deal.value && open === undefined, `${stands ?? 'nothing'} stands${open === undefined ? '' : `, ${JSON.stringify(open)} waits`}`);
    }
    if (not_looked_at) rows.push({ at_ms: line.start_ms, what: not_looked_at, came: undefined, says: 'the agreement has no such point yet' });
  }
  const end = messages.find(({ type, data }) => type === 'call.state' && data.state === 'ended');
  rows.push({ at_ms: call.duration_ms, what: 'the window says that the call is over', came: Boolean(end), says: end ? `at ${seconds(end.at_ms)}` : 'it does not' });
  const nameOf = (row) => { const n = said.find(({ line }) => partsOf(line).includes(row))?.line.n; return n ? `line ${n}` : 'a line that is not in the script'; };
  const still_red = standing.filter(({ red }) => red);
  rows.push({ at_ms: call.duration_ms, what: 'no line is red at the end', came: !still_red.length, says: still_red.map(nameOf).join(', ') || 'none' });
  const deal_at = call.lines.find(({ sees }) => sees?.deal)?.end_ms ?? Infinity;
  const wrong_green = all_cards.filter((card) => !WARNS(card) && !(card.title_key === BOTH_SAID_YES && card.at_ms >= deal_at));
  const strange = cards.filter((card) => !said.some(({ line, row }) => row?.id === card.why?.line_id && line.sees?.card)
    && !(card.title_key === NOT_SURE && lines.some((row) => row.id === card.why?.line_id && wasRed(row, card.at_ms)))).concat(wrong_green);
  rows.push({ at_ms: call.duration_ms, what: 'no card that nobody asked for', came: !strange.length, says: strange.map(({ title_key, at_ms }) => `${title_key} at ${seconds(at_ms)}`).join(', ') || 'none' });
  return rows;
}

export const seenTable = (rows) => table([['said at', 'what must be seen', '', ''], ...rows.map(({ at_ms, what, came, says }) => [seconds(at_ms), what, came === undefined ? 'not looked at' : came ? 'came' : 'NOT THERE', says])]);
