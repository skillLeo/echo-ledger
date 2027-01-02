// What must be true of a call that went the whole way. Each check is one row of the table: `ok` or `wrong`.

import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { checkCall } from '../madad-pretend-call/check.mjs';
import { readCall as readMessages } from '../madad-pretend-call/state.mjs';
import { keptOf, noYesOf } from './agreed.mjs';
import { EVERY_LINE, isEveryLine, lineOf, MODEL, translatorsOf } from './call.mjs';

/** The contract's 1.5 s from a line's end to `line.settled`, and what a busy machine may add to a timer. */
const SETTLED_WITHIN_MS = 1500 + 150;
/** The first words of a line: 0.8 s after they are said, and the first word itself takes a moment to say. */
const FIRST_WORDS_WITHIN_MS = 1500;
/** The end of a line behind the end of its words. */
const ENDS_WITHIN_MS = 600;

/** The sound of the call around a line that is heard again, and around a doubt that is listened to again, with room for a cut. */
const MOST_AROUND_MS = 700;
const MOST_AROUND_A_DOUBT_MS = 3700;

/** From the moment a number is clear until its card: the 1.2 s in which the checking model has to answer, and a busy machine. */
const CARD_WITHIN_MS = 1_200 + 300;
/** From the end of a line until the text of the model for every line stands there, when the server says nothing else, and a busy machine. */
const TRANSLATED_WITHIN_MS = 2_000;
const BUSY_MS = 100;
const GROQ = 'groq-whisper';
/** So long after the last word of a line the first of two models may still take it back from the one that stood in for it (docs/MADAD_API.md). */
const TAKEN_BACK_WITHIN_MS = 6_000;
/** The number of the green card. */
const BOTH_SAID_YES = 9;

/** Millionths of a dollar for an hour of sound, at a company that takes each clip as long as it is. */
const AN_HOUR = { 'gpt-transcribe': 270_000, 'assemblyai-sync': 300_000 };

/**
 * What a company takes for a clip, in millionths of a dollar. Groq: 0.111 USD an hour, and at least 10 s
 * (console.groq.com/docs/model/whisper-large-v3). OpenAI: 0.27 USD an hour (developers.openai.com/api/docs/models/gpt-transcribe).
 * AssemblyAI: 0.30 USD an hour (www.assemblyai.com/pricing).
 */
export const priceOf = ({ engine, ms }) => (AN_HOUR[engine] ? ms * AN_HOUR[engine] : Math.max(ms, 10_000) * 111_000) / 3_600_000;

const sumOf = (rows, name) => rows.reduce((sum, row) => sum + Number(row[name]), 0);
const seconds = (ms) => (ms === undefined ? '-' : (ms / 1000).toFixed(2));

/** The words of a line that is there again come behind the message that takes the first one away. */
const AT_ONCE_MS = 50;

/** What happened to each line, by the call's own clock. */
export function timesOf(call, bytes) {
  const messages = readMessages(bytes).map(({ text }) => JSON.parse(text));
  const rows = new Map();
  for (const { type, at_ms, data } of messages) {
    const id = data.line?.id ?? data.line_id;
    if (!id) continue;
    if (!rows.has(id)) rows.set(id, { id, count: {}, reds: [] });
    const row = rows.get(id);
    row.count[type] = (row.count[type] ?? 0) + 1;
    if (data.line) row.line = data.line;
    if (type === 'line.words') row.words_at ??= at_ms;
    if (type === 'line.gone') row.gone_at = at_ms;
    if (type === 'line.final') Object.assign(row, { final_at: at_ms, final: data.line });
    if (type === 'line.settled' && row.settled_at === undefined) Object.assign(row, { settled_at: at_ms, changed: data.changed });
    // The translation stands since the last time it stopped moving.
    if (data.line) row.translated_at = data.line.translation?.state === 'settled' ? row.translated_at ?? at_ms : undefined;
    const red = Boolean(data.line?.facts?.some(({ state }) => ['checking', 'ask', 'unsure'].includes(state)));
    if (red !== Boolean(row.red)) {
      row.reds.push({ on: red, at: at_ms, type });
      row.red = red;
    }
  }
  const all = [...rows.values()].sort((a, b) => (a.line?.start_ms ?? 0) - (b.line?.start_ms ?? 0));
  // A line that a stream left behind when it broke goes in the moment in which the next stream, which hears the same sound, has it whole.
  // Its first words stood on the screen then, so they count for the line that takes its place.
  const nextOf = (row) => row.gone_at && row.line?.cut && all.find((other) => other !== row && !other.gone_at && other.line?.side === row.line.side
    && other.line.start_ms === row.line.start_ms && Math.abs(other.words_at - row.gone_at) <= AT_ONCE_MS);
  const heardAgain = all.map((row) => [row, nextOf(row)]).filter(([, next]) => next);
  for (const [row, next] of heardAgain) next.words_at = row.words_at ?? next.words_at;
  const inOrder = all.filter((row) => !heardAgain.some(([gone]) => gone === row));
  const rowOf = (line) => inOrder.find(({ line: row }) => row?.side === line.side && row.start_ms < line.end_ms && (row.end_ms ?? Infinity) > line.start_ms);
  // What stood there of such a line until then: the second ear was asked for that piece too.
  const pieces = heardAgain.map(([{ line }]) => ({ start_ms: line.start_ms, ms: line.end_ms - line.start_ms }));
  return { messages, rows: inOrder, pieces, said: call.lines.map((line) => ({ line, row: rowOf(line) })) };
}

/** The table of the times: when each line's first word, end and check came, and when it was red. */
export function timeTable({ said }) {
  const head = ['line', 'side', 'said at', 'first word', 'line ended', 'settled', 'red', 'ears', 'words'];
  const body = said.map(({ line, row }) => [
    line.n, line.side, seconds(line.start_ms), seconds(row?.words_at), seconds(row?.final_at), seconds(row?.settled_at),
    row?.reds.map(({ on, at }) => `${on ? 'on' : 'off'} ${seconds(at)}`).join(', ') || '-', row?.line?.ears ?? '-', row?.line?.shown.text ?? '-',
  ].map(String));
  return table([head, ...body]);
}

export function table(rows) {
  const widths = rows[0].map((_, i) => Math.max(...rows.map((row) => row[i].length)));
  return rows.map((row) => row.map((cell, i) => (i === row.length - 1 ? cell : cell.padEnd(widths[i]))).join('  ').trimEnd()).join('\n');
}

/** Every clear fact of these lines, in every message it stood in. */
const whiteFacts = ({ messages }, lines) => messages.filter(({ data }) => lines.has(data.line?.id))
  .flatMap(({ at_ms, data }) => data.line.facts.filter(({ state }) => state === 'clear').map((fact) => ({ at_ms, fact, line: lines.get(data.line.id) })));

/** Whether a fact was white because of what `id`, the line that says it again, said by then: the same value, and two ears heard it. */
const isAnswered = ({ messages }, fact, id, until_ms) => {
  const by_answer = messages.some(({ type, at_ms, data }) => type === 'fact.clear' && data.by === 'answer' && data.fact_id === fact.id && at_ms <= until_ms);
  const answer = messages.filter(({ at_ms, data }) => at_ms <= until_ms && data.line?.id === id).at(-1)?.data.line;
  return by_answer && !!answer?.facts.some(({ state, value, ears }) => state === 'clear' && value === fact.value && ears >= 2);
};

/** The names of the list in each line: only those that it had when the line was said, and no line is written anew. */
export const knownOf = ({ said }) => said.flatMap(({ line, row }) => {
  const known = (row?.line?.facts ?? []).filter(({ kind, ref, state }) => kind === 'name' && ref && state === 'clear').map(({ value }) => value);
  return [
    known.join() !== (line.known ?? []).join() && `line ${line.n} knows ${known.join() || 'no name'}, and not ${line.known?.join() ?? 'none'}`,
    row?.line?.shown.text !== line.text && `line ${line.n} says ${JSON.stringify(row?.line?.shown.text)} at the end`,
  ].filter(Boolean);
});

const filesIn = (folder) => (existsSync(folder) ? readdirSync(folder, { recursive: true }).map((name) => join(folder, name)).filter((path) => statSync(path).isFile()) : []);

/** What the app's way to the relay says in its log when it ends (desktop/src-tauri/src/madad/call.rs), in ms and in messages. */
export function wayOf(log) {
  const pair = (name) => String.raw`${name}: \[(\d+), (\d+)\]`;
  const said = log.match(new RegExp(`${pair('sent')}, ${pair('thrown')}, ${pair('missed')} \\}.*?results: (\\d+), unheard: (\\d+), untranslated: (\\d+)`));
  if (!said) return undefined;
  const [sent_me, sent_them, thrown_me, thrown_them, missed_me, missed_them, results, unheard, untranslated] = said.slice(1).map(Number);
  return { me: { sent: sent_me, thrown: thrown_me, missed: missed_me }, them: { sent: sent_them, thrown: thrown_them, missed: missed_them }, results, unheard, untranslated };
}

/** What the app's record says of the model that translates every line, when the call is over: `{ asked, taken, marked, late, refused, stood_in, after, nobody }`. */
export function everyLineOf(log) {
  const said = log.match(/every_line: EveryLine \{ ([^}]*) \}/)?.[1];
  return said && Object.fromEntries(said.split(', ').map((one) => one.split(': ')).map(([name, count]) => [name, Number(count)]));
}

/**
 * The cards of the call: those its lines ask for and no other one, each in time, with the proof from the person's file, and
 * gone when the other side says the agreed value again. `file` has the ids of the person and of the earlier call. The kinds of
 * these cards find too few problems for customers: a customer has none of them, and in our trial each one says that it is tried.
 */
function cardsOf({ call, times: { messages, said }, file }) {
  const came = messages.filter(({ type, data }) => type === 'check.card' && data.card.check !== BOTH_SAID_YES).map(({ at_ms, data }) => ({ at_ms, ...data.card }));
  const wanted = said.filter(({ line }) => line.card && !call.customer);
  const rowOf = (n) => said.find(({ line }) => line.n === n)?.row;
  const strange = came.filter((card) => !wanted.some(({ row }) => row?.id === card.why?.line_id)).map((card) => `a card "${card.title_key}" for ${card.why?.line_id}, which should have none`);
  const faults = wanted.flatMap(({ line: { n, card: want }, row }) => {
    const card = came.find((one) => one.why?.line_id === row?.id);
    if (!card) return [`line ${n} has no card`];
    const clear_at = messages.find(({ data }) => data.line?.id === row.id && data.line.facts.some(({ state, value }) => state === 'clear' && value === want.now))?.at_ms;
    const [proof] = card.proof ?? [];
    const gone = messages.find(({ type, data }) => type === 'check.gone' && data.card_id === card.id);
    const closes = rowOf(want.closed_by);
    return [
      (card.check !== want.check || card.title_key !== want.title_key) && `line ${n} has the card ${card.check} "${card.title_key}"`,
      (card.vars?.agreed?.value !== want.agreed || card.vars?.now?.value !== want.now) && `the card of line ${n} says ${JSON.stringify(card.vars)}`,
      !(card.at_ms - clear_at <= CARD_WITHIN_MS) && `the card of line ${n} came ${seconds(card.at_ms - clear_at)} s after its number was clear`,
      card.at_ms < clear_at && `the card of line ${n} came before its number was clear`,
      card.trial !== true && `the card of line ${n} does not say that it is only tried`,
      card.file_id !== file.project && `the card of line ${n} is from the file ${card.file_id}`,
      (proof?.kind !== 'call' || proof.recording_id !== file.before || proof.quote !== call.file.agreed.quote || proof.start_ms !== call.file.agreed.at_ms) && `the card of line ${n} has the proof ${JSON.stringify(proof)}`,
      !(gone?.data.reason === 'answered' && gone.at_ms >= closes?.final_at) && `the card of line ${n} went with ${JSON.stringify(gone?.data ?? null)}`,
    ].filter(Boolean);
  });
  const [first] = wanted.map(({ row }) => came.find((one) => one.why?.line_id === row?.id)).filter(Boolean);
  const not_all = messages.some(({ type, data }) => type === 'call.state' && data.state === 'live' && data.looks === 'off');
  if (call.customer) return { faults: [...strange, ...(not_all ? [] : ['the window may say "Nothing to fix"'])], good: 'none, as for every customer: this kind is off by its number, and the window says that not all is checked' };
  return { faults: [...strange, ...faults], good: first ? `${came.length} card with the word of our trial, at ${seconds(first.at_ms)} s, from the earlier call, and gone when they said the agreed price` : 'none was asked for' };
}

/** So many live streams a call needs when nothing goes wrong: the app asks for the next one 880 s after one has opened (`stt/handover.rs`). */
export const startsOf = (duration_ms) => 1 + Math.floor(duration_ms / 880_000);

/** When a busy computer held the app up, `[from ms of the call, for ms]` each: it explains late lines, and excuses none. */
export function stoodStill(times) {
  if (!times) return 'this program does not say whether it stood still';
  return times.length ? `the app stood still ${times.map(([at_ms, ms]) => `for ${seconds(ms)} s at second ${seconds(at_ms)}`).join(', ')}` : 'the app never stood still';
}

/** The words of a call that may stand in no log. */
export const wordsIn = (call) => [...call.lines.flatMap((line) => [line.text, line.translated, line.by_first, line.again, ...Object.values(line.hears ?? {}).flat()]), ...call.names.flatMap(({ forms }) => forms), call.project, call.title, call.file?.agreed.quote, call.file?.rule?.text].filter(Boolean);

/** What must be true of every call, with tones or with voices: `{ checks, add, ledger }`, to go on with the others. `heard` has the words that came out of it, and `own` the folder of a call that was played into a machine that stands. */
export function everywhere({ call, bytes, report, server, folder, secrets, starts = startsOf(call.duration_ms), asleep, heard = [], own = [] }) {
  const checks = [];
  const add = (name, faults, good) => checks.push({ name, state: faults.length ? 'wrong' : 'ok', says: faults.length ? faults.join('; ') : good });
  const { errors, messages } = checkCall(bytes, { asleep });
  add('the messages follow the contract', errors.slice(0, 5).map(({ line, rule, text }) => `row ${line}: ${rule}: ${text}`), `${messages} messages`);
  add('the recording is whole', Math.abs(report.recording_ms - call.duration_ms) > 100 ? [`${report.recording_ms} ms of ${call.duration_ms}`] : [], `${seconds(report.recording_ms)} s`);
  checks.push({ name: 'the computer', state: 'info', says: stoodStill(report.stood_still) });

  const ledger = (useCase) => server.usage_ledger.filter((row) => row.use_case === useCase && row.capture_session_id === report.session);
  const captions = ledger('live_captions');
  const [billed_ms, streamed_ms] = [sumOf(captions, 'billed_ms'), sumOf(report.streams, 'streamed_ms')];
  add('the money of the captions stands once', [
    report.streams.length !== starts && `the streams started ${report.streams.length} times`,
    captions.length !== report.streams.length && `${captions.length} rows for ${report.streams.length} starts`,
    ...report.streams.filter(({ duplicate }) => duplicate.join() !== 'false,true').map(({ duplicate }) => `the server called the reports ${duplicate.join()}`),
    billed_ms !== streamed_ms * 2 && `billed ${billed_ms} ms for two streams of ${streamed_ms} ms`,
    !server.stt_grants.every((grant) => grant.reported_at) && 'a grant is still open',
  ].filter(Boolean), `${billed_ms} ms, $${sumOf(captions, 'cost_usd').toFixed(4)}`);
  add('the ledger names the engine', captions.filter(({ model }) => model !== 'stt-rt-v6').map(({ model }) => `it says ${model}`), 'stt-rt-v6');

  const left = filesIn(join(folder, 'relay'));
  add('the relay leaves nothing on the disk', left.map((path) => path.slice(folder.length + 1)), 'its folder is empty');

  const words = wordsIn(call);
  const logs = [folder, ...own].flatMap((one) => [...filesIn(join(one, 'logs')), ...filesIn(join(one, 'server/logs'))]).map((path) => ({ path: path.slice(folder.length + 1), text: readFileSync(path, 'utf8') }));
  const found = logs.flatMap(({ path, text }) => [
    ...words.filter((word) => text.includes(word)).map((word) => `${path} has the words ${JSON.stringify(word)}`),
    ...Object.entries(secrets).filter(([, secret]) => text.includes(secret)).map(([name]) => `${path} has the ${name} key`),
  ]);
  add('no word and no key in any log', found, `${logs.length} files, ${logs.reduce((sum, { text }) => sum + text.length, 0)} characters`);
  return { checks, add, ledger };
}

/**
 * An agreement of the call, from their offer to the server: our user reads it back, they say yes, the green card comes, and
 * one version is saved with this call. `deal` says which lines did what.
 */
function dealOf({ call: { deal }, times: { messages, said }, file, server, report }) {
  const id = (n) => said.find(({ line }) => line.n === n)?.row?.id;
  const news = messages.filter(({ type }) => type === 'agreed.changed');
  const states = news.map(({ data }) => data.state).filter((state, i, all) => state !== all[i - 1]);
  const last = news.at(-1)?.data;
  const item = last?.items.find(({ topic }) => topic.names.en === deal.topic);
  const cards = messages.filter(({ type, data }) => type === 'check.card' && data.card.check === BOTH_SAID_YES);
  const [green] = cards;
  const yes_at = said.find(({ line }) => line.n === deal.yes)?.row?.settled_at;
  const rows = server.client_agreements;
  return [
    states.join() !== 'draft,reading_back,waiting_them,agreed' && `the agreement went ${states.join() || 'nowhere'}`,
    (item?.deal?.value.value !== deal.value || item.deal.value.unit !== deal.unit || item.offer) && `it ends with ${JSON.stringify(item?.deal?.value ?? item ?? null)}`,
    item && item.deal?.proof.map(({ said_by, line_id }) => `${said_by} ${line_id}`).join() !== [`them ${id(deal.offer)}`, `me ${id(deal.read)}`, `them ${id(deal.yes)}`].join() && `its proof is ${JSON.stringify(item.deal?.proof.map(({ said_by, line_id }) => [said_by, line_id]))}`,
    cards.length !== 1 && `${cards.length} green cards`,
    green?.data.card.trial && 'the green card says that it is only tried',
    green && (green.data.card.level !== 'green' || green.data.card.title_key !== 'check.both_yes' || green.data.card.file_id !== file.project) && `the green card is ${JSON.stringify({ level: green.data.card.level, title_key: green.data.card.title_key })}`,
    green && !(green.at_ms >= yes_at && green.at_ms - yes_at <= CARD_WITHIN_MS) && `the green card came ${seconds(green.at_ms - yes_at)} s after their yes`,
    rows.length !== 1 && `the server has ${rows.length} versions`,
    rows.some((row) => row.capture_session_id !== report.session || row.client_id !== file.project || !row.agreed_at) && 'the saved version is not of this call and person',
  ].filter(Boolean);
}

/** What the client sees: the point both said yes to, never our user's rule, and their own yes is kept. */
function pageOf({ call: { deal, file: { rule } }, page, server }) {
  if (!page) return ['nothing was saved, so there is no page'];
  if (page.page !== 200) return [`the link was made with ${page.made} (${JSON.stringify(page.says ?? null)}), and the page said ${page.page}`];
  const secret = [rule.text, String(rule.value), rule.value.toLocaleString('en')].filter((text) => page.shown.includes(text));
  return [
    ...[deal.topic, deal.shown].filter((text) => !page.shown.includes(text)).map((text) => `the page does not say ${text}`),
    secret.length && 'the page says the private rule',
    !/no-store/.test(page.headers['cache-control'] ?? '') && 'a browser may keep the page',
    page.answer !== 200 && `the yes of the client was answered with ${page.answer}`,
    server.client_agreements[0]?.client_answer !== 'yes' && `the server has the answer ${server.client_agreements[0]?.client_answer}`,
  ].filter(Boolean);
}

/**
 * How the doubt of a line has to end: `changed` and `clear` are red for a while and then white, with the number the other
 * engines heard or with the first one; `ask` stays red with both readings; `not_checked` was never red, as no other engine
 * could be asked. The words follow the number, also the translated ones.
 */
function endOf({ line: { n, ends }, row }) {
  const facts = row?.line?.facts ?? [];
  const [fact] = facts;
  if (facts.length !== 1) return [`line ${n} has ${facts.length} numbers`];
  const state = { changed: 'clear', clear: 'clear' }[ends.as] ?? ends.as;
  const reds = { changed: 'true,false', clear: 'true,false', ask: 'true', not_checked: '' }[ends.as];
  const { shown, translation } = row.line;
  return [
    fact.state !== state && `line ${n} ends as ${fact.state} and not as ${state}`,
    row.reds.map(({ on }) => on).join() !== reds && `line ${n} was red: ${JSON.stringify(row.reds)}`,
    ends.value !== undefined && fact.value !== ends.value && `line ${n} says ${JSON.stringify(fact.value)} and not ${ends.value}`,
    ends.readings && fact.readings.map(({ value }) => value).join() !== ends.readings.join() && `line ${n} has the readings ${JSON.stringify(fact.readings.map(({ value }) => value))}`,
    // A question may stand in the caption itself; every other line changes its words only with its number.
    ends.as !== 'ask' && (shown.text !== row.final.shown.text) !== (ends.as === 'changed') && `line ${n} shows ${JSON.stringify(shown.text)}`,
    ends.not && [shown.text, translation?.text].some((text) => text?.includes(ends.not)) && `line ${n} still says ${ends.not}: ${JSON.stringify([shown.text, translation?.text])}`,
  ].filter(Boolean);
}

/**
 * What is wrong when the second ear says how long to wait, so that only the lines `asked` may go out: `{ clips, numbers }`. The
 * others are counted as tries that the limit held back (`held`), so that Admin shows them, with no sound and no price.
 * `clips` are the ones that went out, each with its line.
 */
export function waitOf({ asked, clips, lines, tries, held, sound_ms }) {
  const out_ms = clips.reduce((sum, { ms }) => sum + ms, 0);
  return {
    clips: [
      ...asked.filter((n) => !clips.some(({ line }) => line?.n === n)).map((n) => `nobody asked about line ${n}`),
      ...clips.filter(({ line }) => line && !asked.includes(line.n)).map(({ line }) => `line ${line.n} went out while the second ear says to wait`),
    ],
    numbers: [
      tries !== clips.length + held && `${tries} tries for ${clips.length} clips and ${held} lines that were held back`,
      tries !== lines && `${tries} tries for ${lines} lines`,
      Math.abs(sound_ms - out_ms) > clips.length * 20 && `${sound_ms} ms of sound were counted, and ${out_ms} ms went out`,
    ].filter(Boolean),
  };
}

/**
 * The clips that are no part of a line that a break cut. Of such a line the piece that stood there is asked for, and what is said behind it,
 * which is something new for the relay: each of the two once, and with its own length. (A long call says its lines again and again: a clip is
 * known by how loud its line is, see `lineOf`.)
 */
export function withoutPieces(clips, pieces, lines) {
  const open = pieces.flatMap(({ start_ms, ms }) => {
    const line = lines.find((one) => one.start_ms <= start_ms && start_ms < one.end_ms);
    return line ? [{ line, ms }, { line, ms: line.end_ms - start_ms - ms }].filter((piece) => piece.ms > 0) : [];
  });
  return clips.filter((clip) => {
    const at = open.findIndex(({ line, ms }) => line.loudness === clip.line?.loudness && ms <= clip.ms && clip.ms <= ms + MOST_AROUND_MS);
    if (at >= 0) open.splice(at, 1);
    return at < 0;
  });
}

/** What anybody could read of a line as finished: `{ at_ms, text, is_marked, was }`, each time that its text or its mark was another one. */
export const finishedOf = (messages, id) => messages.filter(({ data }) => data.line?.id === id && data.line.translation?.state === 'settled')
  .map(({ at_ms, data: { line: { translation } } }) => ({ at_ms, text: translation.text, is_marked: Boolean(translation.doubt?.length), was: translation.was }))
  .filter((one, i, all) => one.text !== all[i - 1]?.text || one.is_marked !== all[i - 1].is_marked);

/**
 * What is wrong when the first of two models is late. `reads` are the texts that a line has to have as finished ones, letter by letter and
 * in this order, none of them with a mark and no other one: first the text of the model that stands in, in the time the server gives, and
 * where there are two, then that of the first model, at most 6 s after the last word. `tells` is what the line then has to say of the text
 * before it, because that said something else, which into Arabic and Urdu is every other word; without it the line says nothing of it.
 */
export function readsOf({ lines, messages, within_ms }) {
  return lines.flatMap(({ line: { n }, row, reads, tells }) => {
    const finished = finishedOf(messages, row?.id);
    const [stood_in_ms, back_ms] = finished.map(({ at_ms }) => at_ms - row.line.end_ms);
    return [
      finished.length !== reads.length && `line ${n} had ${finished.length} finished translations, and not ${reads.length}`,
      ...finished.slice(0, reads.length).flatMap(({ text, is_marked, was }, i) => [
        text !== reads[i] && `line ${n} says as number ${i + 1} ${JSON.stringify(text)}`,
        is_marked && `line ${n} has a mark on number ${i + 1}`,
        was !== (i === 1 ? tells : undefined) && `line ${n} tells on number ${i + 1} that ${JSON.stringify(was)} stood there before`,
      ]),
      !(stood_in_ms <= within_ms + BUSY_MS) && `line ${n}: its translation came after ${seconds(stood_in_ms)} s`,
      reads.length > 1 && !(back_ms <= TAKEN_BACK_WITHIN_MS) && `line ${n} was taken back ${seconds(back_ms)} s after its last word`,
    ].filter(Boolean);
  });
}

/** What is wrong with what a call says of its translator's money: `is_told` once, from one moment on until its end, or never. */
export function usedUpOf(messages, is_told) {
  const states = messages.filter(({ type }) => type === 'call.state').map(({ at_ms, data }) => ({ at_ms, from: data.translator_used_up_ms }));
  const [first, all] = [states.findIndex(({ from }) => from !== undefined), new Set(states.map(({ from }) => from).filter((from) => from !== undefined))];
  if (!is_told) return first < 0 ? [] : [`it is used up at ${seconds(states[first].from)} s`];
  if (first < 0) return ['nobody is told'];
  return [
    all.size > 1 && `it is used up ${all.size} times: ${[...all].join()}`,
    states.slice(first).some(({ from }) => from === undefined) && 'it is taken back',
    states[first].from > states[first].at_ms && 'it is used up later than it is told',
  ].filter(Boolean);
}

/** Every check of a finished run with one of FAULTS: `{ name, state, says }`. `holding` counts the requests with a text in them. */
export function checksOf({ call, bytes, late: after_call, report, server, page, kept, requests, holding, file, folder, secrets, fault = {} }) {
  const { ends_as = {}, mutes = [], stays = [], happens = [], starts = call.starts ?? 1, asked, asleep, stands = ({ translated }) => translated, ends_so, stood_in = () => false, reads, tells = () => undefined, used_up } = fault;
  const linesOf = (which = []) => (typeof which === 'function' ? which(call) : which);
  const [by_one, may_be_late, were_open] = [fault.one_ear, fault.late, fault.open].map(linesOf);
  const times = timesOf(call, bytes);
  const { checks, add, ledger } = everywhere({ call, bytes, report, server, folder, secrets, starts, asleep });
  const { said, rows } = times;
  // Where the sound moves to the next stream, the app and not ear 1 ends the line. Such a line is never clear (docs/MADAD_CONTRACT.md, `cut`), so
  // nobody has to hear it again, and what is heard of it may be a part.
  const cut = said.filter(({ row }) => row?.line?.cut).map(({ line }) => line.n);
  const one_ear = [...by_one, ...cut, ...call.lines.map(({ n }) => n).filter((n) => n >= (call.ears_away_from ?? Infinity))];

  const faultsOfLines = said.flatMap(({ line, row }) => {
    if (stays.includes(line.n)) return row ? [`line ${line.n} was heard while our user was muted`] : [];
    if (!row) return [`line ${line.n} is not there`];
    const heard = row.final?.heard?.text;
    return [
      row.final?.side !== line.side && `line ${line.n} is on the side of ${row.final?.side}`,
      heard !== line.text && `line ${line.n} was heard as ${JSON.stringify(heard)}`,
      ...['line.final', 'line.settled'].filter((type) => row.count[type] !== 1).map((type) => `line ${line.n} has ${row.count[type] ?? 0} ${type}`),
      row.count['line.gone'] && `line ${line.n} was taken back`,
    ].filter(Boolean);
  });
  add('every line is there once', [...faultsOfLines, ...(rows.length === said.filter(({ row }) => row).length ? [] : [`${rows.length} lines for ${said.length} that were said`])], `${rows.length} lines, on their sides, in their order`);

  // Kept sound is heard long after it was said, so "now" is not the end of a line.
  const places = said.filter(({ row }) => row?.line?.end_ms).map(({ line, row }) => ({ n: line.n, over: row.line.end_ms - line.end_ms }));
  add('every line ends with its words', places.filter(({ over }) => over > ENDS_WITHIN_MS).map(({ n, over }) => `line ${n} ends ${seconds(over)} s after its last word`),
    `at most ${seconds(Math.max(0, ...places.map(({ over }) => over)))} s after them`);

  const sides = ['me', 'them'].map((side) => said.filter(({ line }) => line.side === side && cut.includes(line.n)).length);
  add('a change of the streams cuts one line at most', [
    ...sides.filter((count) => count > starts - 1).map((count) => `${count} lines of one side for ${starts - 1} changes`),
    ...said.filter(({ row }) => row?.line?.cut && row.line.state === 'clear').map(({ line }) => `line ${line.n} was cut and is clear`),
  ], cut.length ? `lines ${cut.join()}, none of them clear` : 'none in this call');

  const late = said.filter(({ line, row }) => row && !may_be_late.includes(line.n)).flatMap(({ line, row }) => [
    !(row.words_at - line.start_ms <= FIRST_WORDS_WITHIN_MS) && `line ${line.n}: its first word came after ${seconds(row.words_at - line.start_ms)} s`,
    !(row.settled_at - row.final_at <= SETTLED_WITHIN_MS) && `line ${line.n}: settled ${seconds(row.settled_at - row.final_at)} s after its end`,
  ].filter(Boolean));
  const there = said.filter(({ row }) => row);
  add('every line comes in time', late, `first words within ${seconds(Math.max(...there.map(({ line, row }) => row.words_at - line.start_ms)))} s, settled within ${seconds(Math.max(...there.map(({ row }) => row.settled_at - row.final_at)))} s`);

  // The words of a line whose number may change are another check.
  const theirs = said.filter(({ line, row }) => line.translated && !line.red && !line.ends && !(ends_as[line.n] && line.needs_two));
  add('their lines are translated', theirs.filter(({ line, row }) => row?.line?.translation?.text !== stands(line) || row.line.translation.state !== 'settled' || (ends_so && Boolean(row.line.translation.doubt?.length) !== (ends_so(line) === 'marked')))
    .map(({ line, row }) => `line ${line.n}: ${JSON.stringify(row?.line?.translation)}`), `${theirs.length} lines`);

  // Without the server's word nobody asks that model for anything.
  const [every, to_it] = [everyLineOf(readFileSync(join(folder, 'logs/app.txt'), 'utf8')), requests.filter(isEveryLine)];
  if (ends_so) {
    const wanted = theirs.map(({ line }) => ends_so(line));
    const count = { asked: wanted.length, ...Object.fromEntries(['taken', 'marked', 'late', 'refused', 'nobody'].map((end) => [end, wanted.filter((one) => one === end).length])), stood_in: theirs.filter(({ line }) => stood_in(line)).length, ...(reads && { after: theirs.filter(({ line }) => reads(line).length > 1).length }) };
    const [models, asked_of] = [translatorsOf(call), Object.groupBy(to_it, ({ body }) => JSON.parse(body.toString('utf8')).model)];
    const waits = theirs.filter(({ line }) => ['taken', 'marked'].includes(ends_so(line))).map(({ row }) => row.translated_at - row.line.end_ms);
    // What anybody read as finished: one text, and it never changed again. Where the first of two models is late, `reads` says what comes.
    const read = theirs.map(({ line, row }) => ({ n: line.n, texts: [...new Set(times.messages.map(({ data }) => data.line).filter((one) => one?.id === row?.id && one.translation?.state === 'settled').map((one) => one.translation.text))] }));
    add('a model translates every line', [
      ...Object.entries(count).filter(([end, lines]) => every?.[end] !== lines).map(([end, lines]) => `${every?.[end]} ${end}, and not ${lines}`),
      ...models.filter((model) => (asked_of[model]?.length ?? 0) !== (model === used_up ? 0 : count.asked)).map((model) => `${asked_of[model]?.length ?? 0} questions to ${model} for ${count.asked} lines`),
      Object.keys(asked_of).some((model) => !models.includes(model)) && `another model than ${call.by} was asked`,
      ...waits.filter((ms) => !(ms <= (call.within_ms ?? TRANSLATED_WITHIN_MS) + BUSY_MS)).map((ms) => `a translation came after ${seconds(ms)} s`),
      ...(reads
        ? readsOf({ lines: theirs.map(({ line, row }) => ({ line, row, reads: reads(line), tells: tells(line) })), messages: times.messages, within_ms: call.within_ms ?? TRANSLATED_WITHIN_MS })
        : read.filter(({ texts }) => texts.length !== 1).map(({ n, texts }) => `line ${n} had ${texts.length} finished translations`)),
    ].filter(Boolean), `${count.asked} asked, ${count.taken} taken, ${count.marked} with a mark, ${count.stood_in} by the second model, ${reads ? `${count.after} taken back by the first, ` : ''}${count.late} late, ${count.refused} refused, ${count.nobody} without an answer${waits.length ? `, there ${seconds(Math.max(...waits))} s after the line at the latest` : ''}`);
  } else {
    add('nobody translates every line', [to_it.length && `${to_it.length} questions`, every?.asked && `${every.asked} lines were to be asked for`].filter(Boolean), 'the model for it was never asked');
  }

  add('a simpler translator goes on only when it is told, and it is told once', usedUpOf(times.messages, Boolean(used_up)), used_up ? 'told once, and it stays so' : 'never in this call');

  const doubts = said.filter(({ line }) => line.ends);
  if (doubts.length) add('every doubt ends in its own way', doubts.flatMap(endOf), doubts.map(({ line, row }) => {
    const red = row?.reds.at(-1);
    return `line ${line.n} ${line.ends.as}${red ? ` after ${seconds(red.at - row.final_at)} s` : ''}`;
  }).join(', '));

  const reds = said.flatMap(({ line, row }) => {
    if (line.ends) return [];
    const changes = row?.reds ?? [];
    if (ends_as[line.n]) {
      const states = (row?.line?.facts ?? []).map(({ state }) => state);
      return states.length && states.every((state) => ends_as[line.n].includes(state)) ? [] : [`line ${line.n} ends as ${states.join() || 'a line without a number'}`];
    }
    if (!line.red) return changes.length ? [`line ${line.n} was red: ${JSON.stringify(changes)}`] : [];
    const closes = said.find((one) => one.line.n === line.red.closed_by)?.row;
    if (changes.map(({ on }) => on).join() !== 'true,false') return [`line ${line.n} should be red once and then clear, and was: ${JSON.stringify(changes)}`];
    const value = row.line.facts.map((fact) => fact.value).join();
    return [
      changes[1].at < closes?.final_at && `line ${line.n} was clear before line ${line.red.closed_by} said it again`,
      value !== String(line.red.value) && `line ${line.n} says ${value} at the end`,
    ].filter(Boolean);
  });
  add('a doubt is red until it is said again', reds, said.filter(({ line }) => line.red || ends_as[line.n]).map(({ line, row }) => (ends_as[line.n]
    ? `line ${line.n} ends as ${row?.line?.facts.map(({ state }) => state).join()}` : `line ${line.n} from ${seconds(row?.reds[0]?.at)} to ${seconds(row?.reds[1]?.at)} s`)).join());

  const pairs = new Map(said.filter(({ line, row }) => row && line.needs_two).map(({ line, row }) => [row.id, line]));
  const white = whiteFacts(times, pairs).flatMap(({ line, fact, at_ms }) => [
    fact.ears < 2 && !isAnswered(times, fact, said.find((one) => one.line.n === line.red?.closed_by)?.row?.id, at_ms) && `line ${line.n} says ${fact.value} in white at ${seconds(at_ms)} s, and only one ear heard it`,
    fact.value !== (line.red ?? line.ends)?.value && (line.red ?? line.ends) && `line ${line.n} says the wrong ${fact.value} in white at ${seconds(at_ms)} s`,
  ].filter(Boolean));
  add('no number is white by one ear alone', [...new Set(white)].slice(0, 5), `${pairs.size} lines that sound like another number`);

  if (call.lines.some(({ adds }) => adds)) add('an added name is known from the next line on', knownOf(times), 'and the lines from before stay as they were heard');

  if (call.file) {
    const { faults, good } = cardsOf({ call, times, file });
    add('a wrong price has its card, and nothing else has one', faults, good);
    const asked = requests.filter(({ engine }) => engine === MODEL).length;
    add('the private rule stays with us', [!asked && 'the checking model was never asked', holding(call.file.rule.text) && 'it went to a company'].filter(Boolean), `in none of ${asked} questions to the checking model`);
  }

  if (call.deal?.yes) {
    add('both sides say yes, and it is saved once', dealOf({ call, times, file, server, report }), `${call.deal.topic}, ${call.deal.shown}, with the green card`);
    add('the client sees it and says yes', pageOf({ call, page, server }), 'the page has the point, and nothing private');
    add('the same price stands everywhere', keptOf({ call, times, late: after_call, kept, server, page }), 'in the call, in a window opened after it, in the saved agreement, on the page and in its copy');
  }
  if (call.deal?.no_yes) add('"I will see" is no yes', noYesOf({ call, times, late: after_call, kept, server }), 'no green card, nothing saved, and the price is still only an offer');

  // Of our user only what can hurt is heard again, a line with a fact, unless the server lets the second ear hear all of it.
  const by_two = said.filter(({ line, row }) => row && !one_ear.includes(line.n) && (line.side === 'them' || call.all_of_me || row.line?.facts.length));
  add('two ears hear every line that counts', by_two.filter(({ row }) => !(row.line?.ears >= 2)).map(({ line, row }) => `line ${line.n} was heard by ${row.line?.ears ?? 'no'} ear`),
    one_ear.length ? `${by_two.length} lines, without ${one_ear.join()}` : `${by_two.length} lines`);

  const open = rows.flatMap(({ line }) => (line?.facts ?? []).filter(({ state }) => !['clear', 'ask', 'unsure', 'not_checked'].includes(state)).map(({ id, state }) => `${id} is ${state}`));
  add('no fact is left without its mark', open, `${rows.flatMap(({ line }) => line?.facts ?? []).length} facts`);

  // A fault may close a company; else each takes what it is asked. The last question can be on its way when the call ends.
  const refused = requests.filter(({ status, hung_up }) => !hung_up && status !== null && !(status === 101 || (status >= 200 && status < 300))).map(({ engine, status }) => `${engine ?? 'an unknown address'} said ${status}`);
  if (!happens.length) add('every company answers', [...new Set(refused)], `${requests.length} requests`);

  // The server has a key of Groq in such a call too, and everything else is open: it is the relay's row that leaves it out.
  if (!call.ears.includes(GROQ)) add('Groq hears no line of a call', requests.filter(({ engine }) => engine === GROQ).map(({ engine }) => `${engine} was asked`), 'its key is there');

  const clips = requests.filter(({ engine }) => call.ears.includes(engine)).map(({ engine, clip }) => ({ ...clip, engine, line: lineOf(call, clip.loudest) }));
  // Of a line that began while the live engine was away only the rest is there, and one that was open then ends later.
  const least = (line) => may_be_late.includes(line.n) || cut.includes(line.n) ? 0 : line.ms;
  const most = (line) => line.ms + (line.again || line.ends ? MOST_AROUND_A_DOUBT_MS : MOST_AROUND_MS) + (were_open.includes(line.n) ? 1_000 : 0);
  const odd = clips.filter(({ line, ms }) => !line || ms < least(line) || ms > most(line));
  const strange = withoutPieces(odd, times.pieces, call.lines).map(({ loudest, ms }) => `a clip of ${ms} ms, as loud as ${loudest}, is no line`);
  const byModel = server.madad_numbers.filter(({ engine }) => engine.startsWith('claude-') || engine === EVERY_LINE);
  const tries = sumOf(server.madad_numbers, 'tries') - sumOf(byModel, 'tries');
  const busy = requests.filter(({ engine, status }) => call.ears.includes(engine) && status === 429).length;
  const held = asked ? sumOf(server.madad_numbers, 'no_rate_limited') - busy : 0;
  const wait = asked && waitOf({ asked, clips, lines: said.length, tries, held, sound_ms: sumOf(server.madad_numbers, 'sound_ms') });
  const unheard = wait ? wait.clips
    : ['me', 'them'].filter((side) => !clips.some(({ line }) => line?.side === side)).map((side) => `no clip of ${side} was heard again`);
  const muted = clips.filter(({ line }) => line?.side === 'me' && mutes.some(({ from_ms, until_ms }) => from_ms < line.end_ms && line.start_ms < until_ms)).map(({ line }) => `line ${line.n} was heard again while our user was muted`);
  const way = wayOf(readFileSync(join(folder, 'logs/app.txt'), 'utf8'));
  const mute_ms = { me: mutes.reduce((sum, { from_ms, until_ms }) => sum + until_ms - from_ms, 0), them: 0 };
  const short = happens.length || !way ? [] : ['me', 'them'].filter((side) => Math.abs(way[side].sent - (call.duration_ms - mute_ms[side])) > 200).map((side) => `${way[side].sent} ms of ${side} went out`);
  add('the sound of both sides is at the relay', [...strange, ...unheard, ...short, ...muted, ...(way ? [] : ['the app never said how its way to the relay ended'])], `lines ${clips.map(({ line, ms }) => `${line?.n} (${ms} ms)`).join(', ')} heard again`);

  if (!happens.length && !mutes.length) {
    add('a line the relay could not hear again', way?.unheard ? [`${way.unheard} lines`] : [], 'none in this call');
    add('a translation that no model gave', way?.untranslated ? [`${way.untranslated} lines`] : [], 'none in this call');
  }
  add('it is the same as with all switched off', report.recording_differs, 'both sides and the upload, byte for byte');
  // The relay counts what its engines heard and the server books it; here it is counted once more, from what came to the company.
  // The translator has money of its own in a call whose every line is translated, and a name of its own in the books.
  const booked = sumOf([...ledger('call_checks'), ...ledger('call_translator')], 'cost_usd') * 1_000_000;
  const counted = sumOf(server.madad_numbers, 'cost_micro_usd');
  const [own, translated] = [sumOf(ledger('call_translator'), 'cost_usd') * 1_000_000, call.every_line ? sumOf(server.madad_numbers.filter(({ job }) => job === 'translation'), 'cost_micro_usd') : 0];
  const price = clips.reduce((sum, clip) => sum + priceOf(clip), sumOf(byModel, 'cost_micro_usd'));
  add('the money of the checks', [
    !ledger('call_checks').length && 'no row',
    Math.abs(booked - counted) > 1 && `the ledger says ${Math.round(booked)} millionths of a dollar, and the table of the week ${counted}`,
    Math.abs(own - translated) > 1 && `the translator's own money says ${Math.round(own)} millionths of a dollar, and its lines cost ${translated}`,
    // Of an engine that failed nobody knows whether it takes its price, so then the highest one stays.
    !happens.length && Math.abs(booked - price) > clips.length && `${Math.round(booked)} millionths of a dollar for ${clips.length} clips that cost ${Math.round(price)}`,
    call.file && !sumOf(byModel, 'cost_micro_usd') && 'the checking model cost nothing',
  ].filter(Boolean), `$${(booked / 1_000_000).toFixed(6)} for ${clips.length} clips${call.file ? ` and ${sumOf(byModel, 'tries')} questions` : ''}`);
  const questions = requests.filter((one) => isEveryLine(one) || (one.engine === MODEL && one.method === 'POST' && JSON.parse(one.body.toString('utf8')).max_tokens > 0)).length;
  add('the numbers of the engines', [
    !server.madad_numbers.length && 'none',
    ...(wait ? wait.numbers : [tries !== clips.length && `${tries} tries for ${clips.length} clips`]),
    sumOf(byModel, 'tries') !== questions && `${sumOf(byModel, 'tries')} tries for ${questions} questions`,
  ].filter(Boolean), `${server.madad_numbers.length} rows, ${clips.length} clips${held ? ` and ${held} lines that were held back` : ''}${questions ? ` and ${questions} questions` : ''}`);

  return { checks, times };
}
