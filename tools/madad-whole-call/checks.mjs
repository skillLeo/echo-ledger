// What must be true of a call that went the whole way. Each check is one row of the table: `ok`, `wrong`, or `missing` when
// the part that does it is not built or not joined yet; then the row says which one.

import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { checkCall } from '../madad-pretend-call/check.mjs';
import { readCall as readMessages } from '../madad-pretend-call/state.mjs';
import { lineOf } from './call.mjs';

/** The contract's 1.5 s from a line's end to `line.settled`, and what a busy machine may add to a timer. */
const SETTLED_WITHIN_MS = 1500 + 150;
/** The first words of a line: 0.8 s after they are said, and the first word itself takes a moment to say. */
const FIRST_WORDS_WITHIN_MS = 1500;

/** What is known to be missing today, and where it belongs. Anything else that is not true is wrong. */
export const MISSING = {
  'a line the relay could not hear again': 'the record of a call takes no "not heard, and why" from the relay yet (services/madad-record)',
  'the money of the checks': 'the relay sends no cost of a call to the server yet (services/assist-relay)',
  'the numbers of the engines': 'the relay sends no counts of a call to the server yet (services/assist-relay)',
  'the ledger names the engine': 'the server writes stt-rt-v5 for a stream of stt-rt-v6 (web/app/Stt/SonioxFallback.php)',
};

const seconds = (ms) => (ms === undefined ? '-' : (ms / 1000).toFixed(2));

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
    if (type === 'line.final') Object.assign(row, { final_at: at_ms, final: data.line });
    if (type === 'line.settled') row.settled_at ??= at_ms;
    const red = Boolean(data.line?.facts?.some(({ state }) => ['checking', 'ask', 'unsure'].includes(state)));
    if (red !== Boolean(row.red)) {
      row.reds.push({ on: red, at: at_ms, type });
      row.red = red;
    }
  }
  const inOrder = [...rows.values()].sort((a, b) => (a.line?.start_ms ?? 0) - (b.line?.start_ms ?? 0));
  return { messages, rows: inOrder, said: call.lines.map((line, i) => ({ line, row: inOrder[i] })) };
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

const filesIn = (folder) => (existsSync(folder) ? readdirSync(folder, { recursive: true }).map((name) => join(folder, name)).filter((path) => statSync(path).isFile()) : []);

/** Every check of a finished run: `{ name, state, says }`. */
export function checksOf({ call, bytes, report, server, requests, folder, secrets }) {
  const checks = [];
  const add = (name, faults, good) => checks.push({ name, state: faults.length ? (MISSING[name] ? 'missing' : 'wrong') : 'ok', says: faults.length ? faults.join('; ') : good });
  const times = timesOf(call, bytes);
  const { said, rows } = times;

  const { errors, messages } = checkCall(bytes);
  add('the messages follow the contract', errors.slice(0, 5).map(({ line, rule, text }) => `row ${line}: ${rule}: ${text}`), `${messages} messages`);

  const faultsOfLines = said.flatMap(({ line, row }) => {
    if (!row) return [`line ${line.n} is not there`];
    const heard = row.final?.heard?.text;
    return [
      row.final?.side !== line.side && `line ${line.n} is on the side of ${row.final?.side}`,
      heard !== line.text && `line ${line.n} was heard as ${JSON.stringify(heard)}`,
      ...['line.final', 'line.settled'].filter((type) => row.count[type] !== 1).map((type) => `line ${line.n} has ${row.count[type] ?? 0} ${type}`),
      row.count['line.gone'] && `line ${line.n} was taken back`,
    ].filter(Boolean);
  });
  add('every line is there once', [...faultsOfLines, ...(rows.length === said.length ? [] : [`${rows.length} lines for ${said.length} that were said`])], `${rows.length} lines, on their sides, in their order`);

  const late = said.filter(({ row }) => row).flatMap(({ line, row }) => [
    !(row.words_at - line.start_ms <= FIRST_WORDS_WITHIN_MS) && `line ${line.n}: its first word came after ${seconds(row.words_at - line.start_ms)} s`,
    !(row.settled_at - row.final_at <= SETTLED_WITHIN_MS) && `line ${line.n}: settled ${seconds(row.settled_at - row.final_at)} s after its end`,
  ].filter(Boolean));
  add('every line comes in time', late, `first words within ${seconds(Math.max(...said.map(({ line, row }) => row?.words_at - line.start_ms)))} s, settled within ${seconds(Math.max(...said.map(({ row }) => row?.settled_at - row?.final_at)))} s`);

  const theirs = said.filter(({ line }) => line.translated && !line.red);
  add('their lines are translated', theirs.filter(({ line, row }) => row?.line?.translation?.text !== line.translated || row.line.translation.state !== 'settled')
    .map(({ line, row }) => `line ${line.n}: ${JSON.stringify(row?.line?.translation)}`), `${theirs.length} lines`);

  const reds = said.flatMap(({ line, row }) => {
    const changes = row?.reds ?? [];
    if (!line.red) return changes.length ? [`line ${line.n} was red: ${JSON.stringify(changes)}`] : [];
    const closes = said.find((one) => one.line.n === line.red.closed_by)?.row;
    if (changes.map(({ on }) => on).join() !== 'true,false') return [`line ${line.n} should be red once and then clear, and was: ${JSON.stringify(changes)}`];
    const value = row.line.facts.map((fact) => fact.value).join();
    return [
      changes[1].at < closes?.final_at && `line ${line.n} was clear before line ${line.red.closed_by} said it again`,
      value !== String(line.red.value) && `line ${line.n} says ${value} at the end`,
    ].filter(Boolean);
  });
  add('a doubt is red until it is said again', reds, said.filter(({ line }) => line.red).map(({ line, row }) => `line ${line.n} from ${seconds(row?.reds[0]?.at)} to ${seconds(row?.reds[1]?.at)} s`).join());

  const open = rows.flatMap(({ line }) => (line?.facts ?? []).filter(({ state }) => !['clear', 'ask', 'unsure', 'not_checked'].includes(state)).map(({ id, state }) => `${id} is ${state}`));
  add('no fact is left without its mark', open, `${rows.flatMap(({ line }) => line?.facts ?? []).length} facts`);

  const clips = requests.filter(({ engine }) => engine === 'groq-whisper').map(({ clip }) => ({ ...clip, line: lineOf(call, clip.loudest) }));
  const strange = clips.filter(({ line, ms }) => !line || ms < line.ms || ms > line.ms + 700).map(({ loudest, ms }) => `a clip of ${ms} ms, as loud as ${loudest}, is no line`);
  const unheard = ['me', 'them'].filter((side) => !clips.some(({ line }) => line?.side === side)).map((side) => `no clip of ${side} was heard again`);
  const short = Object.entries(report.sound_sent_ms).filter(([, ms]) => ms < call.duration_ms - 200).map(([side, ms]) => `only ${ms} ms of ${side} went out`);
  add('the sound of both sides is at the relay', [...strange, ...unheard, ...short], `lines ${clips.map(({ line }) => line.n).join(', ')} heard again`);

  add('a line the relay could not hear again', report.no_door.map(({ line_id, why }) => `${line_id}: ${why}`), 'none in this call');
  add('the recording is whole', Math.abs(report.recording_ms - call.duration_ms) > 100 ? [`${report.recording_ms} ms of ${call.duration_ms}`] : [], `${seconds(report.recording_ms)} s`);

  const ledger = (useCase) => server.usage_ledger.filter((row) => row.use_case === useCase && row.capture_session_id === report.session);
  const captions = ledger('live_captions');
  add('the money of the captions stands once', [
    captions.length !== 1 && `${captions.length} rows`,
    report.usage.duplicate.join() !== 'false,true' && `the server called the reports ${report.usage.duplicate.join()}`,
    captions[0]?.billed_ms !== report.usage.streamed_ms * 2 && `billed ${captions[0]?.billed_ms} ms for two streams of ${report.usage.streamed_ms} ms`,
    !server.stt_grants.every((grant) => grant.reported_at) && 'a grant is still open',
  ].filter(Boolean), `${captions[0]?.billed_ms} ms, $${captions[0]?.cost_usd}`);
  add('the ledger names the engine', captions.filter(({ model }) => model !== 'stt-rt-v6').map(({ model }) => `it says ${model}`), 'stt-rt-v6');
  const checked = ledger('call_checks');
  add('the money of the checks', checked.length === 1 ? [] : [`${checked.length} rows`], `$${checked[0]?.cost_usd}`);
  add('the numbers of the engines', server.madad_numbers.length ? [] : ['none'], `${server.madad_numbers.length} rows`);

  const left = filesIn(join(folder, 'relay'));
  add('the relay leaves nothing on the disk', left.map((path) => path.slice(folder.length + 1)), 'its folder is empty');

  const words = [...call.lines.flatMap((line) => [line.text, line.translated, line.again]), ...call.names.flatMap(({ forms }) => forms), call.project, call.title].filter(Boolean);
  const logs = [...filesIn(join(folder, 'logs')), ...filesIn(join(folder, 'server/logs'))].map((path) => ({ path: path.slice(folder.length + 1), text: readFileSync(path, 'utf8') }));
  const found = logs.flatMap(({ path, text }) => [
    ...words.filter((word) => text.includes(word)).map((word) => `${path} has the words ${JSON.stringify(word)}`),
    ...Object.entries(secrets).filter(([, secret]) => text.includes(secret)).map(([name]) => `${path} has the ${name} key`),
  ]);
  add('no word and no key in any log', found, `${logs.length} files, ${logs.reduce((sum, { text }) => sum + text.length, 0)} characters`);
  return { checks, times };
}
