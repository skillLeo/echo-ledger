// tools/madad-pretend-call/: the check, the player and the reader, against docs/MADAD_CONTRACT.md.
//   node --test tools/madad-pretend-call.test.mjs

import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { once } from 'node:events';
import { readdirSync, readFileSync } from 'node:fs';
import { connect } from 'node:net';
import { networkInterfaces } from 'node:os';
import { PassThrough } from 'node:stream';
import { after, before, describe, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { App } from './madad-pretend-call/app.mjs';
import { Cards } from './madad-pretend-call/cards.mjs';
import { checkCall, RULES } from './madad-pretend-call/check.mjs';
import { main } from './madad-pretend-call/cli.mjs';
import { isTheDay } from './madad-pretend-call/dates.mjs';
import { checkRecord, checkStep } from './madad-pretend-call/line.mjs';
import { MADE, makeCall } from './madad-pretend-call/make.mjs';
import { countSaid, numbersIn, saysAnother, saysTheSame } from './madad-pretend-call/numbers.mjs';
import { acceptKey, frame, inTime, serve, toStream } from './madad-pretend-call/play.mjs';
import { checker } from './madad-pretend-call/schema.mjs';
import { FACTS, SENTENCES, the } from './madad-pretend-call/sentences.mjs';
import { answer, readCall, Reader } from './madad-pretend-call/state.mjs';

const DOCS = new URL('../docs/', import.meta.url);
const CONTRACT = readFileSync(new URL('MADAD_CONTRACT.md', DOCS), 'utf8');
const SCHEMA = JSON.parse(readFileSync(new URL('madad-contract.schema.json', DOCS), 'utf8'));
/** One of docs/madad-samples/, a new copy each time. */
const sample = (name) => JSON.parse(readFileSync(new URL(`madad-samples/${name}.json`, DOCS), 'utf8'));

describe('schema checker', () => {
  test('each keyword refuses what it should, and says where', () => {
    for (const [schema, good, bad, path, text] of [
      [{ type: 'integer' }, 3, 3.5, '', 'is not integer'],
      [{ type: ['string', 'null'] }, null, 3, '', 'is not string or null'],
      [{ type: 'object' }, {}, [], '', 'is not object'],
      [{ const: 1 }, 1, 2, '', 'is not 1'],
      [{ enum: ['me', 'them'] }, 'me', 'us', '', 'is not one of me, them'],
      [{ minimum: 1 }, 1, 0, '', 'is below 1'],
      [{ maximum: 3 }, 3, 4, '', 'is above 3'],
      [{ minLength: 2 }, '🙂🙂', '🙂', '', 'has fewer than 2 characters'],
      [{ pattern: '^[a-z]{2}$' }, 'ar', 'arabic', '', 'does not match ^[a-z]{2}$'],
      [{ minItems: 1 }, [0], [], '', 'has 0 entries and needs at least 1'],
      [{ maxItems: 2 }, [4, 8], [4, 8, 9], '', 'has 3 entries and takes at most 2'],
      [{ uniqueItems: true }, [{ a: 1 }, { a: 2 }], [{ a: 1, b: 2 }, { b: 2, a: 1 }], '', 'has the same entry twice'],
      [{ items: { type: 'string' } }, ['a'], ['a', 1], '[1]', 'is not string'],
      [{ required: ['seq'] }, { seq: 1 }, { sep: 1 }, '', 'has no "seq"'],
      [{ properties: { a: { properties: { b: false } } } }, { a: { c: 1 } }, { a: { b: 1 } }, 'a.b', 'is not allowed here'],
      [{ allOf: [{ minimum: 1 }, { maximum: 3 }] }, 2, 4, '', 'is above 3'],
      [{ contains: { const: 'rule' } }, ['call', 'rule'], ['call'], '', 'has no entry of the kind needed here'],
      [{ if: { type: 'string' }, then: { minLength: 2 }, else: { const: 0 } }, 'ab', 'a', '', 'has fewer than 2 characters'],
      [{ if: { type: 'string' }, then: { minLength: 2 }, else: { const: 0 } }, 0, 1, '', 'is not 0'],
      [{ $ref: '#/$defs/side', $defs: { side: { enum: ['me'] } } }, 'me', 'I', '', 'is not one of me'],
    ]) {
      const check = checker(schema);
      assert.deepEqual(check(good).errors, [], JSON.stringify(schema));
      assert.deepEqual(check(bad).errors.map((e) => [e.path, e.text]), [[path, text]], JSON.stringify(schema));
    }
  });

  test('a keyword it does not know stops it, so no rule of the schema is ever left out', () => {
    assert.throws(() => checker({ properties: { a: { maxLength: 3 } } }), /"maxLength" is not known/);
    assert.throws(() => checker({ additionalProperties: false }), /a reader ignores fields it does not know/);
    assert.throws(() => checker({ $ref: '#/$defs/nobody' }), /there is no #\/\$defs\/nobody/);
    assert.throws(() => checker({ $ref: 'https://example.com/other.json' }), /is not in this file/);
  });

  test('a field no part of the schema names is allowed and listed, except where any field is welcome', () => {
    const check = checker({
      properties: { data: { properties: { vars: { additionalProperties: true } } }, list: { items: { $ref: '#/$defs/fact' } } },
      allOf: [{ if: { required: ['more'] }, then: { properties: { more: true } } }],
      $defs: { fact: { properties: { id: {} } } },
    });
    const { errors, unknown } = check({ data: { vars: { price: { value: 5 } }, wrds: 1 }, list: [{ id: 1, conf: 1 }], more: 1, moer: 1 });
    assert.deepEqual(errors, []);
    assert.deepEqual(unknown.sort(), ['data.wrds', 'list[0].conf', 'moer']);
  });
});

/** The rows of the table of the contract that starts with `head`, each as its cells. */
function table(head) {
  const start = CONTRACT.indexOf(`\n${head}`) + 1;
  assert.ok(start > 0, `the contract has no table ${head}`);
  const rows = CONTRACT.slice(start).split('\n\n')[0].split('\n').slice(2);
  return rows.map((row) => row.split('|').slice(1, -1).map((cell) => cell.trim()));
}
/** What stands between backticks: `end_ms?` and `heard` → [end_ms?, heard]. */
const named = (cell) => [...cell.matchAll(/`([^`]+)`/g)].map(([, name]) => name);
const firstColumn = (head) => table(head).flatMap(([cell]) => named(cell));

/** Which part of the schema an example of the contract shows, by a field only that part has. */
const PART_WITH = {
  madad_call: 'header', command: 'command', seq: 'envelope', side: 'line', readings: 'fact', title_key: 'card', purpose: 'say.text',
  items: 'agreed.changed', contract: 'call.state', part: 'call.snapshot',
};

describe('the contract and its schema', () => {
  const { $defs } = SCHEMA;
  /** The fields a part of the schema names, the ones that may be missing with a ? as in the text. */
  const fields = ({ properties = {}, required = [] }) =>
    Object.keys(properties).filter((name) => properties[name] !== false).map((name) => (required.includes(name) ? name : `${name}?`));
  const sameNames = (names, said, what) => assert.deepEqual([...new Set(names)].sort(), [...new Set(said)].sort(), what);

  test('the text and the schema have the same version', () => {
    const [, version] = CONTRACT.match(/^# .* version ([\d.]+)$/m);
    assert.equal(SCHEMA.title, `Madad contract ${version}`);
    assert.equal(table('| Version | Date |')[0][0], version, 'the newest row of the list of changes');
  });

  test('every example in the text passes the schema', () => {
    const seen = new Set();
    for (const [block, json] of CONTRACT.matchAll(/^```json\n([^]*?)^```/gm)) {
      const example = JSON.parse(json);
      const [, part] = Object.entries(PART_WITH).find(([field]) => field in example) ?? assert.fail(`an example of no known part: ${block}`);
      assert.deepEqual(checker(SCHEMA, `#/$defs/${part}`)(example), { errors: [], unknown: [] }, block);
      seen.add(part);
    }
    sameNames(seen, Object.values(PART_WITH), 'the text has an example of each');
  });

  test('the tables of the text and the schema name the same things', () => {
    // Fields that come later than the first message about a line, or as soon as one reading has a value.
    const later = (names) => names.map((name) => ({ end_ms: 'end_ms?', heard: 'heard?', value: 'value?' })[name] ?? name);
    for (const [names, head] of [
      [SCHEMA.allOf.map((part) => part.if.properties.type.const), '| Type | When |'],
      [$defs.kind.enum, '| `kind` | `value` |'],
      [$defs.command.properties.command.enum, '| Command |'],
      [$defs.line.properties.state.enum, '| State | Meaning |'],
      [$defs.proof.properties.kind.enum, '| `kind` | Fields |'],
      [fields($defs.envelope), '| Field | Rule |\n|---|---|\n| `v`'],
      [fields($defs.line), '| Field | Rule |\n|---|---|\n| `id` | `"<side>'],
      [fields($defs.fact), '| Field | Rule |\n|---|---|\n| `id` | `"<line id>'],
    ]) sameNames(names, later(firstColumn(head)), head);

    for (const [check, titles, level, vars] of table('| `check` |')) {
      const { then: card } = $defs.card.allOf.find((part) => part.if.properties?.check?.const === Number(check));
      sameNames(JSON.stringify(card).match(/check\.\w+/g), named(titles).filter((name) => name.startsWith('check.')), `the titles of check ${check}`);
      assert.equal(card.properties.level.const, level, `the level of check ${check}`);
      sameNames(fields(card.properties.vars ?? {}), named(vars.replace(/\([^)]*\)/g, '')), `the vars of check ${check}`);
    }
  });

  test('each value and unit in the table of the kinds passes, and each name the schema lists stands in the text', () => {
    const passes = checker(SCHEMA, '#/$defs/valueByKind');
    for (const [kind, value, unit] of table('| `kind` | `value` |')) {
      const values = (value.startsWith('`"') ? named(value) : []).map((name) => ({ value: JSON.parse(name) }));
      for (const example of [...values, ...named(unit).map((name) => ({ unit: name }))]) {
        assert.deepEqual(passes({ kind: named(kind)[0], ...example }).errors, [], `${kind} ${JSON.stringify(example)}`);
      }
    }
    const listed = (part) => (part instanceof Object ? [...(Array.isArray(part.enum) ? part.enum : []), ...Object.values(part).flatMap(listed)] : []);
    const names = new Set(listed(SCHEMA).filter((name) => typeof name === 'string'));
    const stands = (name) => [`\`${name}\``, `"${name}"`, `| ${name} |`].some((form) => CONTRACT.includes(form));
    // The text says "monday" … "sunday".
    assert.deepEqual([...names].filter((name) => !stands(name)).sort(), ['friday', 'saturday', 'thursday', 'tuesday', 'wednesday']);
  });
});

describe('samples', () => {
  const files = readdirSync(new URL('madad-samples/', DOCS), { recursive: true })
    .filter((name) => name.endsWith('.json')).map((name) => name.replaceAll('\\', '/').replace('.json', ''));
  const [goodOnes, badOnes] = [files.filter((name) => !name.startsWith('bad/')), files.filter((name) => name.startsWith('bad/'))];
  const [asMessage, asCommand] = [checker(SCHEMA), checker(SCHEMA, '#/$defs/command')];
  const check = (one) => ('command' in one ? asCommand : asMessage)(one);

  test('each good one passes, names no field the contract does not know, and its lines are right', () => {
    for (const name of goodOnes) {
      const good = sample(name);
      assert.deepEqual(check(good), { errors: [], unknown: [] }, name);
      const { line, lines = line ? [line] : [] } = good.data;
      for (const record of lines) checkRecord(record, (rule, text) => assert.fail(`${name}: ${rule}: ${text}`));
    }
  });

  test('each bad one is refused, at the one place it names in "wrong"', () => {
    assert.ok(badOnes.length > 50);
    for (const name of badOnes) {
      const bad = sample(name);
      const { errors, unknown } = check(bad);
      const places = errors.map(({ path }) => path);
      if (places.length === 0) {
        // No schema can compare two numbers. What it lets through is refused by the rules of a line.
        const { facts } = bad.data.line;
        checkRecord(bad.data.line, (rule, text) => places.push(`data.line.facts[${facts.findIndex(({ id }) => text.startsWith(`${id} `))}].${rule}`));
      }
      assert.deepEqual(places, [bad.wrong.split(': ')[0]], `${name}: ${JSON.stringify(errors)}`);
      assert.deepEqual(unknown, ['wrong'], name);
    }
  });

  test('there is one for every message, command, kind and card, and for every field of the schema', () => {
    const samples = goodOnes.map(sample);
    const all = (values) => [...new Set(values)].sort();
    assert.deepEqual(all(samples.map(({ type }) => type).filter(Boolean)), firstColumn('| Type | When |').sort());
    assert.deepEqual(all(samples.map(({ command }) => command).filter(Boolean)), firstColumn('| Command |').sort());
    assert.deepEqual(all(samples.flatMap(({ data }) => data.line?.facts ?? []).map(({ kind }) => kind)), firstColumn('| `kind` | `value` |').sort());
    assert.deepEqual(all(samples.map(({ data }) => data.card?.check).filter(Boolean)).join(), table('| `check` |').map(([check]) => check).join());

    const names = (schema) => Object.entries(schema ?? {}).flatMap(([key, part]) => {
      const inside = typeof part === 'object' ? names(part) : [];
      return key === 'properties' ? [...Object.keys(part).filter((name) => part[name] !== false), ...inside] : inside;
    });
    const fields = (value) => (typeof value === 'object' && value !== null ? Object.entries(value).flatMap(([key, part]) => [key, ...fields(part)]) : []);
    const used = new Set(samples.flatMap(fields));
    const ofFiles = [...Object.keys(SCHEMA.$defs.header.properties), ...Object.keys(SCHEMA.$defs.row.properties)];
    assert.deepEqual(all(names(SCHEMA)).filter((name) => !used.has(name) && !ofFiles.includes(name)), [], 'no sample shows these fields');
  });
});

/** A saved call as bytes: its rows, one on each line. And back. */
const saved = (rows) => Buffer.from(rows.map((row) => `${typeof row === 'string' ? row : JSON.stringify(row)}\n`).join(''));
const rowsOf = (call) => call.toString().trimEnd().split('\n').map((row) => JSON.parse(row));
/** The rules that a call has broken alone, without breaking another one. */
const provenAlone = new Set();
/** The rules a call breaks, each once. */
function broken(rows, options) {
  const rules = [...new Set(checkCall(Buffer.isBuffer(rows) ? rows : saved(rows), options).errors.map(({ rule }) => rule))];
  if (rules.length === 1) provenAlone.add(rules[0]);
  return rules;
}

/** The smallest calls: nobody speaks. Each state is [state, at_ms] and what is special about it. */
const SIDES = { me: { lang: 'ar' }, them: { lang: 'en' } };
function quietCall(states = [['before', 0], ['live', 2000], ['after', 9000], ['ended', 9000]]) {
  const header = { madad_call: '1.3.0', name: 'quiet', title: 'Nobody speaks', duration_ms: 9000, sides: SIDES, invented: true };
  const wall = (ms) => `${new Date(Date.UTC(2027, 0, 11, 9) + ms).toISOString().slice(0, 19)}+00:00`;
  return [header, ...states.map(([state, at_ms, { data, ...more } = {}], i) => ({
    v: 1, seq: i + 1, type: 'call.state', call: 'c_quiet', at_ms, ...more,
    data: { contract: '1.3.0', state, captions: 'on', checks: 'on', wall: wall(at_ms), level: 'needed', sides: SIDES, ...data },
  }))];
}

describe('check of a whole call', () => {
  test('the smallest call is good', () => {
    assert.deepEqual(checkCall(saved(quietCall())), { name: 'quiet', messages: 4, errors: [], notes: [] });
  });

  test('a row is one message, written as the contract says', () => {
    const with2 = (change) => quietCall().map((row, i) => (i === 2 ? change(row) : row));
    for (const [rule, rows] of [
      ['json', with2(() => '{"v": 1, "seq": 2')],
      ['json', with2(() => '')],
      ['json', Buffer.concat([Buffer.from('\ufeff'), saved(quietCall())])],
      ['json', Buffer.concat([saved(quietCall()), Buffer.from([0x22, 0xff, 0x22, 0x0a])])],
      ['header', quietCall().slice(1).toSpliced(0, 0, { name: 'quiet' })],
      ['header', quietCall().map((row, i) => (i === 0 ? { ...row, sides: { me: { lang: 'ur' }, them: { lang: 'en' } } } : row))],
      ['writing', with2((row) => JSON.stringify({ ...row, data: { ...row.data, app: 'ش' } }).replace('ش', '\\u0634'))],
      ['writing', with2((row) => JSON.stringify(row).replace('"at_ms":2000', '"at_ms":2000.0'))],
      ['size', with2((row) => ({ ...row, data: { ...row.data, app: 'ش'.repeat(32 * 1024) } }))],
      ['schema', with2((row) => ({ ...row, data: { ...row.data, captions: 'yes' } }))],
      ['schema', with2((row) => ({ ...row, at_ms: undefined }))],
      ['seq', quietCall().map((row, i) => (i > 2 ? { ...row, seq: row.seq + 1 } : row))],
      ['seq', quietCall().map((row, i) => (i > 0 ? { ...row, seq: row.seq - 1 || 1 } : row))],
      ['call-id', with2((row) => ({ ...row, call: 'c_other' }))],
      ['snapshot', with2((row) => ({ ...row, type: 'call.snapshot', data: { part: 1, last: true, older: 0, call: row.data, agreed: { state: 'none', items: [] }, lines: [] } }))],
    ]) assert.deepEqual(broken(rows), [rule], JSON.stringify(rows.slice(2, 4)).slice(0, 300));
    assert.deepEqual(broken(with2((row) => JSON.stringify({ ...row, data: { ...row.data, app: '\\u0634 "1.0" \n' } }))), [], 'the same signs inside a text are fine');
  });

  test('a computer that slept: the recording stood still, and the time of day went on', () => {
    const at = (state, at_ms, ms) => [state, at_ms, { data: { wall: new Date(Date.UTC(2027, 0, 11, 9) + at_ms + ms).toISOString() } }];
    const call = (...slept) => quietCall([at('live', 0, 0), at('live', 2000, slept[0]), at('live', 5000, slept[1]), at('live', 6000, slept[2]), at('after', 9000, slept[2]), at('ended', 9000, slept[2])]);
    const asleep = { at_ms: 4990, ms: 60_000 };
    for (const [slept, options, rules] of [
      [[0, 60_000, 60_000], { asleep }, []],
      [[0, 60_900, 60_900], { asleep }, []],
      // A file of its own says nothing of a sleep: whoever checks it has to know.
      [[0, 60_000, 60_000], {}, ['wall']],
      // The time of day is still the one from before the sleep, it is another one, it comes in the wrong place, or two times.
      [[0, 0, 0], { asleep }, ['wall']],
      [[0, 40_000, 40_000], { asleep }, ['wall']],
      [[60_000, 60_000, 60_000], { asleep }, ['wall']],
      [[0, 60_000, 120_000], { asleep }, ['wall']],
    ]) assert.deepEqual(broken(call(...slept), options), rules, JSON.stringify([slept, options]));
  });

  test('the two clocks and the states of the call', () => {
    const paused = (wait_ms, wall = 0) => [
      ['live', 0], ['paused', 5000], ['live', 5000, { wait_ms, data: { wall: `2027-01-11T09:0${Math.floor((5000 + wait_ms + wall) / 60_000)}:05+00:00` } }],
    ];
    const end = [['after', 9000], ['ended', 9000]];
    const late = (states, ms) => states.map(([state, at_ms, more]) => [state, at_ms, { ...more, data: { wall: new Date(Date.UTC(2027, 0, 11, 9) + at_ms + ms).toISOString() } }]);
    for (const [rule, states] of [
      [undefined, [...paused(120_000), ...late(end, 120_000)]],
      ['wall', [...paused(120_000, 60_000), ...late(end, 180_000)]],
      ['clock', [['live', 5000], ['live', 4500], ...end]],
      ['clock', [['live', 0], ['paused', 5000], ['live', 5500], ...end]],
      ['clock', [['live', 0], ['live', 2000, { wait_ms: 10 }], ...end]],
      ['clock', [['live', 0], ['after', 9000], ['ended', 9500]]],
      ['call-state', [['live', 0], ['before', 2000], ...end]],
      ['call-state', [['live', 0], ['ended', 9000], ['ended', 9000]]],
      ['call-state', [['live', 0], ['after', 9000]]],
      ['call-state', []],
    ]) assert.deepEqual(broken(quietCall(states)), rule ? [rule] : [], JSON.stringify(states));
  });

  test('a line is settled 1.5 s after its end, and one that a break held up 1.5 s after its words came', () => {
    const line = { id: 'them-1', side: 'them', n: 1, start_ms: 2100, end_ms: 3000, lang: 'en', heard: { text: 'Good morning.' }, shown: { text: 'Good morning.', from: 'ear1' }, facts: [] };
    const call = (final_ms, settled_ms) => {
      const [header, before, live, ...end] = quietCall();
      const row = (type, at_ms, data) => ({ v: 1, type, call: 'c_quiet', at_ms, data });
      const rows = [before, live, row('line.final', final_ms, { line: { ...line, rev: 1, state: 'held', ears: 1 } }), row('line.settled', settled_ms, { line: { ...line, rev: 2, state: 'clear', ears: 2, ear2: { ms: 300, agrees: true } }, changed: false }), ...end];
      return [header, ...rows.map((one, i) => ({ ...one, seq: i + 1 }))];
    };
    for (const [final_ms, settled_ms, rules] of [[3400, 4500, []], [3400, 4600, ['limit']], [7000, 7000, []], [7000, 8500, []], [7000, 8600, ['limit']]]) assert.deepEqual(broken(call(final_ms, settled_ms)), rules, `${final_ms} ${settled_ms}`);
  });

  test('a field the contract does not know is refused only when asked for', () => {
    const rows = quietCall([['live', 0, { data: { mood: 'calm' } }], ['ended', 9000]]);
    assert.deepEqual(checkCall(saved(rows)).notes.map(({ text }) => text), ['1 fields are not in the contract; --strict names them']);
    assert.deepEqual(checkCall(saved(rows), { strict: true }).errors, [{ line: 2, rule: 'unknown-field', text: 'data.mood' }]);
    assert.deepEqual(broken(rows, { strict: true }), ['unknown-field']);
  });

  test('a mistake says the row and the place, and never what somebody said', () => {
    const rows = quietCall([['live', 0], ['live', 100, { data: { sides: { me: { lang: 'Khalid' }, them: { lang: 'en', name: ['James'] } } } }], ['ended', 9000]]);
    const { errors } = checkCall(saved(rows));
    assert.deepEqual(errors.map(({ line, rule }) => [line, rule]), [[3, 'schema'], [3, 'schema']]);
    assert.match(errors[1].text, /^data\.sides\.them\.name is not string: a list of 1$/);
    assert.ok(errors.every(({ rule }) => Object.hasOwn(RULES, rule)));
  });
});

/** 'We pay {percent:15%} first.' → its text and the place of each fact. */
function marked(words) {
  let text = '';
  const places = {};
  for (const [, plain, kind, said] of words.matchAll(/([^{}]+)|\{(\w+):([^{}]+)\}/g)) {
    if (kind) places[kind] = [text.length, text.length + said.length];
    text += plain ?? said;
  }
  return { text, places };
}

/** A line of two seconds that both ears heard in the same way. `values`: the kind of a fact → its value and unit. */
function heardTwice(id, start_ms, words, values = {}) {
  const [side, n] = id.split('-');
  const { text, places } = marked(words);
  const facts = Object.entries(places).map(([kind, place], i) => ({
    id: `${id}/f${i + 1}`, kind, ...values[kind], state: 'clear', ears: 2, tries: 0, in_heard: place, in_shown: place, sound: [start_ms + 100, start_ms + 900],
    readings: [{ ...values[kind], text: text.slice(...place), ears: 2 }],
  }));
  const said = { heard: { text }, shown: { text, from: 'ear1' }, facts };
  return { id, side, n: Number(n), rev: 3, state: 'clear', start_ms, end_ms: start_ms + 2000, lang: 'en', ears: 2, ...said };
}

/** The rules `check` refuses with, each once. */
function rulesOf(check) {
  const rules = new Set();
  check((rule) => rules.add(rule));
  return [...rules];
}

describe('check of a line', () => {
  const record = (line) => rulesOf((refuse) => checkRecord(line, refuse));

  test('a place may say the value of its reading in other words, and never another value', () => {
    const line = (heard, text = '15%') => {
      const one = heardTwice('them-3', 5000, `We pay {percent:${heard}} first.`, { percent: { value: 15 } });
      one.facts[0].readings[0].text = text;
      return one;
    };
    for (const heard of ['15%', 'fifteen percent', '١٥٪', 'خمسة عشر بالمئة', 'پندرہ فیصد']) assert.deepEqual(record(line(heard)), [], heard);
    for (const heard of ['50%', 'fifty percent', 'خمسون بالمئة', 'fifteen riyals', 'fifteen or fifty percent']) assert.deepEqual(record(line(heard)), ['covers'], heard);
    assert.deepEqual(record(line('fifteen percent', '50%')), ['readings'], 'a question would show another number');
    for (const [words, value, wrong] of [
      ['at 15 past 3', 195, false], ['at 15 to 8', 465, false], ['at 15 past 3', 180, true], ['at 15 to 8', 495, true], ['at 3:15', 195, false],
    ]) assert.equal(saysAnother({ kind: 'time', value: { min: value } }, words), wrong, `${words} ${value}`);
    for (const [words, values] of [['2,800 dirhams or 2000, and 800 dirhams?', [2800, 800]], ['6,000 - 7,000 ريال أو 67,000 ريال؟', [7000, 67_000]]]) {
      assert.equal(countSaid(values.map((value) => ({ kind: 'amount', value })), words), 2, words);
    }
  });

  test('while a fact is in doubt its value is the one that stands in the text', () => {
    const { line } = sample('fact.checking').data;
    const [fact] = line.facts;
    assert.deepEqual(record(line), []);
    for (const state of ['held', 'checking', 'not_checked']) {
      line.state = fact.state = state;
      fact.value = 9000;
      assert.deepEqual(record(line), ['covers'], `${state}: the text says 7,000`);
      fact.value = 7000;
      assert.deepEqual(record(line), [], state);
    }
    assert.deepEqual(record(sample('kinds/not').data.line), [], 'a "not" that no text says is named in missing');
  });

  test('an open question shows both readings, in the words and in the translation', () => {
    for (const [name, one, other] of [
      ['fact.ask', ['fifteen percent or fifty percent?', 'fifteen percent'], ['15% أو 50%؟', '15%']],
      ['fact.ask-price-or-time', ['five riyals or five AM?', 'five riyals'], ['بخمسة ريالات أو الخامسة صباحًا؟', 'بستة ريالات']],
    ]) {
      const { line } = sample(name).data;
      assert.deepEqual(record(line), [], name);
      for (const [part, field, [both, single]] of [[line.shown, 'in_shown', one], [line.translation, 'in_translation', other]]) {
        const { text } = part;
        const place = line.facts[0][field];
        part.text = text.replace(both, single);
        line.facts[0][field] = [place[0], place[0] + single.length];
        assert.ok(record(line).includes('question'), `${name}: ${field}`);
        part.text = text;
        line.facts[0][field] = place;
      }
    }
  });

  test('a fact has no more ears than engines that can have heard it', () => {
    const { line } = sample('fact.clear-after-listen-again').data;
    const [fact] = line.facts;
    const heard = (lineEars, factEars, tries, unseen) => {
      line.ears = lineEars;
      Object.assign(fact, { ears: factEars, tries, readings: [{ ...fact.readings[0], ears: factEars }] });
      return rulesOf((refuse) => checkRecord(line, refuse, unseen));
    };
    for (const good of [[1, 1, 0], [1, 2, 1], [1, 1, 3], [2, 2, 0], [2, 5, 3], [3, 3, 0]]) assert.deepEqual(heard(...good), [], String(good));
    for (const bad of [[1, 2, 0], [1, 3, 1], [2, 3, 0], [2, 6, 3]]) assert.deepEqual(heard(...bad), ['ears'], String(bad));
    assert.deepEqual(heard(2, 5, 1, new Map([[fact.id, 2]])), [], 'our user wanted it heard again');
    assert.deepEqual(heard(2, 6, 1, new Map([[fact.id, 2]])), ['ears'], 'and still too many');
    heard(1, 1, 0);
    fact.readings.push({ value: 50_000, unit: 'dirham', text: '50,000 درہم', ears: 2 });
    assert.deepEqual(record(line), ['ears'], 'the other reading counts too');
  });

  test('a fact may be written in another way than the ear wrote it when the line says so, and nothing else may', () => {
    const values = { not: { value: 'not' }, amount: { value: 4600, unit: 'dirham' }, percent: { value: 5 } };
    const line = (heard, shown, names = true) => {
      const [ear, one] = [marked(heard), heardTwice('them-3', 5000, shown, values)];
      Object.assign(one, { state: 'held', ears: 1, rev: 1, heard: { text: ear.text }, shown: { ...one.shown, ...(names && { names }) } });
      for (const fact of one.facts) Object.assign(fact, { state: 'held', ears: 1, in_heard: ear.places[fact.kind], readings: [{ ...fact.readings[0], ears: 1 }] });
      return one;
    };
    const final = (...how) => rulesOf((refuse) => {
      const one = line(...how);
      checkRecord(one, refuse);
      checkStep({ type: 'line.final', data: { line: one }, highest: 2 }, refuse);
    });
    // The engine wrote the "not" into the word beside it, and the coin as it sounds.
    const heard = 'الاجتماع {not:موكراتشي} والسعر {amount:4600 ديرهمس}.';
    assert.deepEqual(final(heard, 'الاجتماع {not:مو} كراتشي والسعر {amount:4600 درهم}.'), []);
    assert.deepEqual(final(heard, 'الاجتماع {not:مو} كراتشي والسعر {amount:4600 درهم}.', false), ['covers', 'words'], 'and the line does not say it');
    assert.deepEqual(final(heard, 'اللقاء {not:مو} كراتشي والسعر {amount:4600 درهم}.'), ['words'], 'another word');
    assert.deepEqual(final(heard, 'الاجتماع {not:مو} لاهور والسعر {amount:4600 درهم}.'), ['words'], 'another word beside the "not"');
    assert.deepEqual(final(heard, 'الاجتماع كراتشي {not:مو} والسعر {amount:4600 درهم}.'), ['words'], 'the "not" at another word');
    assert.deepEqual(final('السعر {percent:موخمسة} بالمئة', 'السعر مو {percent:خمسة} بالمئة'), ['words'], 'a "not" that is no fact');
    assert.deepEqual(final('الشقة {not:مؤامنة}.', 'الشقة {not:مو} آمنة.'), ['words'], 'a letter more');
    assert.deepEqual(final('الشقة {not:مؤامنة}.', 'الشقة {not:مو} امنة.'), []);
    // Words of numbers that are no fact alone.
    assert.deepEqual(final('کئی منتہس کے {amount:4600 ڈیرہمز}', 'کئی منتھس کے {amount:4600 درہم}'), []);
    assert.deepEqual(final('کئی منتہس کے {amount:4600 ڈیرہمز}', 'کئی دنوں کے {amount:4600 درہم}'), ['words']);
    // A name that everybody knows, on no list: as everybody writes it, and never another name.
    for (const [as, usual, other] of [['لهور', 'لاهور', 'دبي'], ['فلهور', 'فلاهور', 'لاهور'], ['ادنان', 'عدنان', 'عمران'], ['آئیشہ،', 'عائشہ،', 'عائشہ'], ['تارک', 'طارق', 'صادق']]) {
      const row = (word) => final(`${as} {amount:4600 ديرهمس}`, `${word} {amount:4600 درهم}`);
      assert.deepEqual([row(usual), row(other)], [[], ['words']], `${as}: ${usual}, not ${other}`);
    }

    // The other ear heard the coin too.
    const before = line('We pay {amount:4,600 dear hams}.', 'We pay {amount:4,600 dear hams}.', false);
    const settled = (shown) => {
      const now = line('We pay {amount:4,600 dear hams}.', shown);
      return rulesOf((refuse) => checkStep({ type: 'line.settled', data: { line: { ...now, rev: 2, ears: 2 }, changed: true }, before, highest: 2 }, refuse));
    };
    assert.deepEqual(settled('We pay {amount:4,600 dirhams}.').filter((rule) => rule === 'words'), []);
    assert.deepEqual(settled('You pay {amount:4,600 dirhams}.').filter((rule) => rule === 'words'), ['words']);
  });

  test('a name, a coin or a "not" that is found only at line.settled may be written its usual way too, once, and nothing else changes', () => {
    const values = { name: { value: 'Paper Boat' }, amount: { value: 4600, unit: 'riyal' }, not: { value: 'not' } };
    const settled = (heard, shown, known, lang = 'en') => {
      const [ear, now] = [marked(heard), heardTwice('them-3', 5000, shown, values)];
      for (const fact of now.facts) {
        const words = ear.text.slice(...ear.places[fact.kind]);
        Object.assign(fact, { state: 'checking', in_heard: ear.places[fact.kind], readings: [{ ...fact.readings[0], text: fact.kind === 'not' ? 'not' : words, ears: 1 }], ears: 1 });
      }
      Object.assign(now, { lang, state: 'checking', heard: { text: ear.text }, shown: { ...now.shown, names: true }, rev: 2 });
      const before = structuredClone({ ...now, state: 'held', ears: 1, rev: 1, shown: { from: 'ear1', text: ear.text } });
      before.facts = before.facts.filter((fact) => known.includes(fact.kind)).map((fact) => ({ ...fact, state: 'held', in_shown: fact.in_heard }));
      return rulesOf((refuse) => checkStep({ type: 'line.settled', data: { line: now, changed: true }, before, highest: before.facts.length }, refuse)).filter((rule) => rule === 'words');
    };
    // The list came late, or only ear 2 heard that it is a name.
    assert.deepEqual(settled('Ask {name:paper boat} for {amount:4,600 reals}.', 'Ask {name:Paper Boat} for {amount:4,600 riyals}.', ['amount']), []);
    assert.deepEqual(settled('Ask {name:paper boat} for {amount:4,600 reals}.', 'Ask {name:Paper Boat} for {amount:4,600 riyals}.', []), []);
    // A new "not" whose place is wider than its word, and no letter is another one.
    assert.deepEqual(settled('It is {not:not} ready for {name:paper boat}.', 'It is {not:not} ready for {name:Paper Boat}.', ['name']), []);
    assert.deepEqual(settled('Ask {name:paper boat} for {amount:4,600 reals}.', 'Tell {name:Paper Boat} for {amount:4,600 riyals}.', ['amount']), ['words'], 'another word');
    assert.deepEqual(settled('Ask {name:paper boat} for {amount:4,600 reals}.', 'Ask {name:Paper Boat} now for {amount:4,600 riyals}.', ['amount']), ['words'], 'one word more');
  });

  test('a name on the screen is the one of the list or what an ear heard, and never a third one', () => {
    const line = (shown, more = {}) => {
      const one = heardTwice('them-3', 5000, `Ask {name:${shown}} today.`, { name: { value: 'Paper Boat', ref: 'n1' } });
      Object.assign(one, { heard: { text: 'Ask paper bought today.' }, shown: { ...one.shown, names: true } });
      Object.assign(one.facts[0], { in_heard: [4, 16], readings: [{ value: 'Paper Boat', text: 'paper bought', ears: 2 }], ...more });
      return one;
    };
    assert.deepEqual(record(line('Paper Boat')), []);
    assert.deepEqual(record(line('paper bought')), []);
    assert.deepEqual(record(line('Silver Gate')), ['covers']);
    assert.deepEqual(record(line('بيبر بوت')), [], 'its form in other letters');
  });

  test('an open question about a time or a date may show it in the language of the line', () => {
    const asked = (words, readings, rule = 'covers', lang = 'ar') => {
      const one = heardTwice('me-3', 5000, `الموعد {${readings[0].kind}:${words}}.`, { [readings[0].kind]: { value: readings[0].value } });
      const heard = `الموعد ${readings[0].text}.`;
      Object.assign(one, { lang, state: 'ask', heard: { text: heard }, translation: undefined });
      Object.assign(one.facts[0], { state: 'ask', ears: 1, tries: 1, in_heard: [7, heard.length - 1], readings: readings.map(({ value, text }) => ({ value, text, ears: 1 })) });
      return record(one).filter((broken) => broken === rule);
    };
    const time = (min, text) => ({ kind: 'time', value: { min }, text });
    const date = (day, month, text) => ({ kind: 'date', value: { day, ...(month && { month }) }, text });
    assert.deepEqual(asked('10:45 أو 11:15؟', [time(645, 'quarter to 11'), time(675, '11:15')]), []);
    assert.deepEqual(asked('10:15 أو 11:15؟', [time(645, 'quarter to 11'), time(675, '11:15')]), ['covers'], 'another time than ear 1 heard');
    assert.deepEqual(asked('16 مايو أو 17 مايو؟', [date(16, 5, 'May 16'), date(17, 5, '17 مايو')]), []);
    assert.deepEqual(asked('16 يونيو أو 17 مايو؟', [date(16, 5, 'May 16'), date(17, 5, '17 مايو')]), ['covers'], 'another month');
    assert.deepEqual(asked('6 مايو أو 17 مايو؟', [date(16, 5, 'May 16'), date(17, 5, '17 مايو')]), ['covers'], 'another day');
    const month = (value, text) => ({ kind: 'month', value, text });
    const weekday = (value, text) => ({ kind: 'weekday', value, text });
    assert.deepEqual(asked('نوفمبر أو مارس؟', [month(11, 'November'), month(3, 'مارچ')]), []);
    assert.deepEqual(asked('ديسمبر أو مارس؟', [month(11, 'November'), month(3, 'مارچ')]), ['covers'], 'another month');
    assert.deepEqual(asked('الاثنين أو الأحد؟', [weekday('monday', 'Monday'), weekday('sunday', 'Sunday')]), []);
    assert.deepEqual(asked('الثلاثاء أو الأحد؟', [weekday('monday', 'Monday'), weekday('sunday', 'Sunday')]), ['covers'], 'another weekday');
    assert.deepEqual(asked('الاثنين أو الأحد؟', [weekday('monday', 'Monday'), weekday('sunday', 'Sunday')], 'question'), [], 'both stand there');
    assert.deepEqual(asked('الاثنين أو الثلاثاء؟', [weekday('monday', 'Monday'), weekday('sunday', 'Sunday')], 'question'), ['question'], 'only one of them stands there');
  });

  test('numbers as an ear writes them: a dot behind a comma, two million in one word, an hour, the second', () => {
    for (const [words, fact] of [
      ['8,000.200 riyals', { kind: 'amount', value: 8000.2, unit: 'riyal' }],
      ['مليونين ريال', { kind: 'amount', value: 2_000_000, unit: 'riyal' }],
      ['an hour', { kind: 'duration', value: 1, unit: 'hour' }],
      ['a week', { kind: 'duration', value: 1, unit: 'week' }],
      ['second', { kind: 'number', value: 2 }],
      ['ساڑھے 300', { kind: 'number', value: 350 }],
      ['ساڑھے 3 لاکھ روپے', { kind: 'amount', value: 350_000, unit: 'rupee' }],
      ['ڈھائی لاکھ ریال', { kind: 'amount', value: 250_000, unit: 'riyal' }],
      ['3 ونص', { kind: 'number', value: 3.5 }],
      ['11 دينار وربع', { kind: 'amount', value: 11.25, unit: 'dinar' }],
      ['4 سنوات ونص', { kind: 'duration', value: 4.5, unit: 'year' }],
      ['3 بجنے میں 15 منٹ', { kind: 'time', value: { min: 165 } }],
    ]) assert.ok(saysTheSame(fact, words), words);
    for (const [words, fact] of [
      ['8,000.200 riyals', { kind: 'amount', value: 8_000_200, unit: 'riyal' }],
      ['مليونين ريال', { kind: 'amount', value: 1_000_000, unit: 'riyal' }],
      ['an hour', { kind: 'duration', value: 2, unit: 'hour' }],
      ['an hour', { kind: 'duration', value: 1, unit: 'week' }],
      ['a cat', { kind: 'number', value: 1 }],
      ['third', { kind: 'number', value: 2 }],
      ['ساڑھے 300', { kind: 'number', value: 300 }],
      ['ساڑھے 300', { kind: 'number', value: 300.5 }],
      ['ڈھائی لاکھ ریال', { kind: 'amount', value: 200_000, unit: 'riyal' }],
      ['3 ونص', { kind: 'number', value: 3 }],
      ['11 دينار وربع', { kind: 'amount', value: 11.25, unit: 'riyal' }],
      ['3 بجنے میں 15 منٹ', { kind: 'time', value: { min: 195 } }],
    ]) assert.ok(!saysTheSame(fact, words), words);
    assert.deepEqual(numbersIn('8.000 riyals'), [8000], 'without a comma the dot is one');
    assert.deepEqual(numbersIn('مليونين وخمسمئة ألف'), [2_500_000]);
  });

  test('two readings that nobody can read are one only when they have the same words', () => {
    const { line } = sample('fact.ask').data;
    const [fact] = line.facts;
    const with_ = (...texts) => {
      fact.readings = [fact.readings[0], ...texts.map((text) => ({ text, ears: 1 }))];
      return rulesOf((refuse) => checkRecord(line, refuse)).includes('readings');
    };
    assert.equal(with_('eight thou'), false);
    assert.equal(with_('eight thou', 'ate thousand'), false);
    assert.equal(with_('eight thou', 'eight thou'), true);
  });

  test('the last of two pieces is a plain number on its button, and never clear while both pieces stand there', () => {
    const line = (state, readings, shown = '{amount:8 و40,000 ريال}') => {
      const one = heardTwice('me-7', 5000, `السعر ${shown}.`, { amount: { value: 40_000, unit: 'riyal' } });
      Object.assign(one, { lang: 'ar', state, ears: 2, heard: { text: 'السعر 8 و40,000 ريال.' }, translation: undefined });
      Object.assign(one.facts[0], { state, ears: readings[0].ears, tries: 0, in_heard: [6, 20], readings });
      return record(one);
    };
    const plain = { value: 40_000, unit: 'riyal', text: '40,000 ريال', ears: 1 };
    const whole = { value: 48_000, unit: 'riyal', text: '48,000 ريال', ears: 1 };
    assert.deepEqual(line('held', [plain]), []);
    assert.deepEqual(line('checking', [plain, whole]), []);
    assert.deepEqual(line('ask', [plain, whole], '{amount:40,000 أو 48,000 ريال؟}'), []);
    assert.deepEqual(line('held', [{ ...plain, text: '8 و40,000 ريال' }]), ['readings'], 'a person reads 48,000 there');
    assert.deepEqual(line('clear', [{ ...plain, ears: 2 }]), ['covers'], 'nobody has said 40,000');
    assert.deepEqual(line('held', [{ ...plain, value: 30_000, text: '30,000 ريال' }]).includes('covers'), true, 'a number that does not stand there');
  });

  test('when two ears hear two values the fact is never clear in silence', () => {
    // Ear 1 heard 15% and ear 2 heard 50%, one ear each.
    const final = heardTwice('them-3', 5000, 'We pay {percent:15%} first.', { percent: { value: 15 } });
    Object.assign(final, { state: 'held', ears: 1, rev: 1 });
    Object.assign(final.facts[0], { state: 'held', ears: 1, readings: [{ value: 15, text: '15%', ears: 1 }] });
    const next = (from, state, more = {}) => {
      const line = { ...structuredClone(from), state, ears: 2, rev: from.rev + 1 };
      Object.assign(line.facts[0], { state, readings: [{ value: 15, text: '15%', ears: 1 }, { value: 50, text: '50%', ears: 1 }], ...more });
      return line;
    };
    const step = (type, before, line, data = {}) =>
      rulesOf((refuse) => checkStep({ type, data: { line, ...(type.startsWith('fact.') && { fact_id: 'them-3/f1' }), ...data }, before, final, highest: 1 }, refuse));

    assert.deepEqual(step('line.settled', final, next(final, 'clear'), { changed: false }), ['doubt'], 'at line.settled');
    const held = { ...structuredClone(final), ears: 1, rev: 2 };
    assert.deepEqual(step('fact.clear', held, next(held, 'clear'), { changed: false, by: 'ear2' }), ['doubt'], 'when ear 2 is late');
    const clear = heardTwice('them-3', 5000, 'We pay {percent:15%} first.', { percent: { value: 15 } });
    assert.deepEqual(step('line.translation', { ...clear, translation: undefined }, next(clear, 'clear', { ears: 2, readings: [clear.facts[0].readings[0], { value: 50, text: '50%', ears: 1 }] })), ['doubt'], 'and later');

    const settled = next(final, 'checking');
    assert.deepEqual(step('line.settled', final, settled, { changed: false }), []);
    const checking = next(settled, 'checking', { tries: 1 });
    assert.deepEqual(step('fact.checking', settled, checking, { by: 'ears' }), []);
    const answer = next(checking, 'clear', { tries: 1, ears: 2, readings: [{ value: 15, text: '15%', ears: 2 }, { value: 50, text: '50%', ears: 1 }] });
    assert.deepEqual(step('fact.clear', checking, answer, { changed: false, by: 'listen_again' }), [], 'the good way');
  });

  test('when our user taps Listen again and nobody hears more, the fact is not checked again, and only then', () => {
    const [{ line: before }, { line: after }] = ['fact.not_checked', 'fact.not_checked-after-listen-again'].map((name) => sample(name).data);
    const as = (state, fact) => ({ ...after, state, facts: [{ ...after.facts[0], state, ...fact }] });
    const step = (type, from, line, by) => rulesOf((refuse) => checkStep({ type, data: { line, fact_id: 'them-31/f1', by }, before: from, highest: 1 }, refuse));
    const [heard] = after.facts[0].readings;
    assert.deepEqual(step('fact.checking', before, as('checking'), 'user'), []);
    assert.deepEqual(step('fact.not_checked', as('checking'), after), []);
    const other = { ...heard, value: 50_000, text: '50,000 درہم' };
    assert.deepEqual(step('fact.not_checked', as('checking'), as('not_checked', { readings: [heard, other] })), ['fact-state'], 'another value');
    assert.deepEqual(step('fact.not_checked', as('checking'), as('not_checked', { ears: 2, readings: [{ ...heard, ears: 2 }] })), [], 'the same value, and its quiet check did not say yes');
  });

  test('a number that ear 1 wrote in two pieces becomes one fact while both are held, and no other fact goes', () => {
    const [text, now] = ['It is 5000, and 600 dirhams, not 700.', 'It is 5,600 dirhams, not 700.'];
    const piece = (n, kind, words, value, more = {}) => {
      const place = [text.indexOf(words), text.indexOf(words) + words.length];
      return { id: `them-3/f${n}`, kind, value, state: 'held', ears: 1, tries: 0, in_heard: place, in_shown: place, sound: [5100, 5900], readings: [{ value, text: words, ears: 1 }], ...more };
    };
    const pieces = () => [piece(1, 'number', '5000', 5000), piece(2, 'amount', '600 dirhams', 600, { unit: 'dirham' }), piece(3, 'not', 'not', 'not')];
    const line = (facts, shown = { text }) => ({ ...heardTwice('them-3', 5000, 'x'), state: 'held', heard: { text }, shown: { from: 'ear1', ...shown }, facts });
    const all = [text.indexOf('5000'), text.indexOf(' dirhams') + 8];
    const whole = (more = {}) => ({
      ...piece(2, 'amount', '600 dirhams', 5600, { unit: 'dirham' }), in_heard: all, in_shown: [6, 19], ears: 2, readings: [{ value: 5600, unit: 'dirham', text: '5,600 dirhams', ears: 2 }], ...more,
    });
    const not = { ...pieces()[2], in_shown: [now.indexOf('not'), now.indexOf('not') + 3] };
    const step = (before, facts, type = 'line.settled', data = {}) => rulesOf((refuse) => checkStep({
      type, data: { line: line(facts, { text: now, names: true }), changed: true, ...data }, before: line(before), highest: 3, sure: new Set(),
    }, refuse));
    assert.deepEqual(record(line([whole(), not], { text: now, names: true })), [], 'its place in what was heard covers both pieces');
    assert.deepEqual(step(pieces(), [whole(), not]), []);
    const other = (n, more) => pieces().map((fact, i) => (i === n ? { ...fact, ...more } : fact));
    for (const [why, before, facts] of [
      ['somebody has used a piece', other(0, { state: 'clear', ears: 2, readings: [{ value: 5000, text: '5000', ears: 2 }] }), [whole(), not]],
      ['no other ear heard it whole', pieces(), [whole({ ears: 1, readings: [{ value: 5600, unit: 'dirham', text: '5,600 dirhams', ears: 1 }] }), not]],
      ['its place does not cover the piece', pieces(), [whole({ in_heard: pieces()[1].in_heard }), not]],
      ['the "not" is no piece of it', pieces(), [whole()]],
    ]) assert.ok(step(before, facts).includes('fact-list'), why);

    // Later it goes only in the message about the one that stays, and until then it is held.
    const same = (fact) => ({ ...fact, in_shown: fact.in_heard });
    const later = (fact_id) => rulesOf((refuse) => checkStep({ type: 'fact.clear', data: { line: line([same(whole({ state: 'clear' })), pieces()[2]]), fact_id, by: 'ear2' }, before: line(pieces()), highest: 3, sure: new Set() }, refuse));
    assert.deepEqual(later('them-3/f2'), []);
    assert.ok(later('them-3/f3').includes('fact-list'), 'a message about another fact');
  });

  test('in a line that was cut only a tap makes a value clear, each value by itself', () => {
    /** The line with its two facts in these states, as `ears` heard them. */
    const line = (states, more = {}, ears = 2) => {
      const one = heardTwice('them-3', 5000, 'We pay {percent:15%} of {amount:900 riyals}', { percent: { value: 15 }, amount: { value: 900, unit: 'riyal' } });
      one.facts.forEach((fact, i) => Object.assign(fact, { state: states[i], ears, readings: [{ ...fact.readings[0], ears }] }));
      return { ...one, ...more };
    };
    const cut = { cut: true };
    /** The rules that a step breaks, in a whole line and in one that was cut. `now`: the facts and what `cut` is after it. */
    const both = (type, before, now, data = {}, sure = []) => [undefined, cut].map((final) =>
      rulesOf((refuse) => checkStep({
        type, before: line(before, data.had ?? final), final: line(['held', 'held'], final, 1), highest: 2, sure: new Set(sure),
        data: { line: line(now, data.has ?? final), changed: false, ...(type.startsWith('fact.') && { fact_id: `them-3/f${data.k ?? 1}` }), by: data.by },
      }, refuse)));

    // What line.final says, line.settled says too.
    const open = ['not_checked', 'not_checked'];
    assert.deepEqual(both('line.settled', ['held', 'held'], open), [[], []]);
    assert.deepEqual(both('line.settled', ['held', 'held'], open, { has: {} }), [[], ['cut']], 'gone too early');
    assert.deepEqual(both('line.settled', ['held', 'held'], open, { has: cut }), [['cut'], []], 'come too late');

    // Two ears are enough in a whole line, and nobody has to tap in it.
    assert.deepEqual(both('fact.not_checked', ['held', 'held'], ['not_checked', 'held']), [[], []], 'its quiet check had begun and did not say yes');
    assert.deepEqual(both('fact.clear', open, ['clear', 'not_checked'], { by: 'tap', has: {} }), [['fact-state'], []]);
    assert.deepEqual(both('fact.clear', ['held', 'held'], ['clear', 'held'], { by: 'ear2' }), [[], ['cut']]);

    // The first value was tapped, so the line has no `cut` any more. The second one was only heard again.
    const tapped = { had: {}, has: {}, by: 'listen_again' };
    assert.deepEqual(both('fact.clear', ['clear', 'checking'], ['clear', 'clear'], { ...tapped, k: 2 }, ['them-3/f1']), [[], ['cut']]);
    assert.deepEqual(both('fact.clear', ['checking', 'not_checked'], ['clear', 'not_checked'], tapped, ['them-3/f1']), [[], []], 'the tapped one, heard again');
  });

  test('a line without a fact is clear when it is whole, and not checked when it was cut', () => {
    const line = (state, cut) => ({ ...heardTwice('them-3', 5000, 'We agree.'), state, ...(cut && { cut }) });
    assert.deepEqual(['clear', 'not_checked'].map((state) => record(line(state))), [[], ['line-state']]);
    assert.deepEqual(['clear', 'not_checked'].map((state) => record(line(state, true))), [['line-state'], []]);
  });
});

describe('check of cards and the deal', () => {
  const topic = { id: 't-website', names: { en: 'Website', ar: 'الموقع', ur: 'ویب سائٹ' } };
  const riyals = (value) => ({ kind: 'amount', value, unit: 'SAR' });
  /** The cards of a call in which these lines were said, on Monday 11 January 2027 in Riyadh. */
  function cardsAfter(...lines) {
    const broke = new Set();
    const cards = new Cards(new Map(lines.map((line) => [line.id, { line, phase: 'settled' }])), (rule) => broke.add(rule));
    const wall = '2027-01-11T23:30:00+03:00';
    return { broke, cards, open: (card) => (cards.open(card, wall), [...broke]), agree: (state, items, more) => cards.agree({ state, items, ...more }) };
  }
  const proofOf = ({ id, side, start_ms, end_ms, shown }) => ({ kind: 'this_call', line_id: id, start_ms, end_ms, said_by: side, quote: shown.text, quote_lang: 'en' });
  const earlier = sample('agreed.changed').data.items[0].deal.proof;

  test('the agreed value on a card is the deal of its topic', () => {
    const line = heardTwice('them-5', 20_000, 'So {amount:4,000 riyals} for all.', { amount: { value: 4000, unit: 'riyal' } });
    const card = (agreed, of = topic) => ({
      id: 'card-1', check: 1, level: 'amber', title_key: 'check.price_changed', topic: of, vars: { agreed: riyals(agreed), now: riyals(4000) }, proof: earlier,
      why: { line_id: 'them-5', fact_id: 'them-5/f1' }, since_ms: 23_000,
    });
    const deal = [{ id: 'ag-1', version: 1, topic, deal: { value: riyals(5000), proof: earlier } }];
    for (const [items, one, rules] of [
      [deal, card(5000), []],
      [deal, card(6000), ['card']],
      [deal, card(5000, { ...topic, id: 't-app' }), ['card']],
      [[{ ...deal[0], deal: undefined }], card(5000), ['card']],
      [[], card(5000), ['card']],
    ]) {
      const { open, agree } = cardsAfter(line);
      agree('draft', items);
      assert.deepEqual(open(one), rules, JSON.stringify([items.length, one.vars.agreed, one.topic.id]));
    }
  });

  test('the date on a card is the day that was said', () => {
    const { card } = sample('cards/4-day-off').data;
    const day = (date, words, values) => {
      const line = heardTwice('them-196', 20_000, words, values);
      const about = { ...card, vars: { date, country: 'SA', reason: 'holiday' }, proof: [{ ...card.proof[0], date }], why: { line_id: line.id, fact_id: `${line.id}/f1` } };
      return cardsAfter(line).open(about);
    };
    const [fifteenth, friday] = [{ date: { value: { day: 15, month: 1 } } }, { weekday: { value: 'friday' } }];
    assert.deepEqual(day('2027-01-15', 'We start on {date:15 January}.', fifteenth), []);
    assert.deepEqual(day('2027-02-15', 'We start on {date:15 January}.', fifteenth), ['card']);
    assert.deepEqual(day('2027-01-16', 'We start on {date:15 January}.', fifteenth), ['card']);
    assert.deepEqual(day('2027-01-15', 'We start on {weekday:Friday}.', friday), []);
    assert.deepEqual(day('2027-01-14', 'We start on {weekday:Friday}.', friday), ['card']);
    assert.deepEqual(day('2027-01-25', 'We start in {duration:two weeks}.', { duration: { value: 2, unit: 'week' } }), []);
    assert.deepEqual(day('2027-01-24', 'We start in {duration:two weeks}.', { duration: { value: 2, unit: 'week' } }), ['card']);

    const line = heardTwice('them-196', 20_000, 'We start on {weekday:Friday}.', friday);
    const about = { ...card, vars: { date: '2027-01-15', country: 'SA', reason: 'weekend' }, why: { line_id: line.id, fact_id: `${line.id}/f1` } };
    assert.deepEqual(cardsAfter(line).open(about), ['card'], 'its proof is about 22 February');
  });

  test('the week on a card is Monday to Sunday, and a day is good when both sides work on it', () => {
    const { card } = sample('cards/4-day-off').data;
    const line = heardTwice('them-196', 20_000, 'We start on {date:22 February}.', { date: { value: { day: 22, month: 2 } } });
    /** The rules the card breaks with these `vars`, one version of it after the other. Riyadh and London are on the phone. */
    const broke = (...versions) => {
      const { cards, open } = cardsAfter(line);
      cards.sides = sample('call.state').data.sides;
      return versions.map((vars) => open({ ...card, vars: { ...card.vars, ...vars }, why: { line_id: line.id, fact_id: `${line.id}/f1` } })).at(-1);
    };
    const week = (from, ...off) => [0, 1, 2, 3, 4, 5, 6].map((i) => ({ date: `2027-02-${from + i}`, off: off.includes(from + i) }));
    assert.deepEqual(card.vars.days, week(22, 22, 26, 27, 28));
    assert.deepEqual(broke({}, { better: '2027-02-24' }), [], 'our user takes Wednesday');
    assert.deepEqual(broke({}, { better: '2027-02-26' }), ['card'], 'a Friday');
    assert.deepEqual(broke({}, { better: '2027-03-01' }), ['card'], 'a day of the next week');
    assert.deepEqual(broke({ better: '2027-03-01' }), [], 'the first card may offer it');
    assert.deepEqual(broke({ better: '2027-02-21', days: undefined }), ['card'], 'Sunday is good in Riyadh and not in London');
    assert.deepEqual(broke({ better: card.vars.date }), ['card'], 'the day itself');
    assert.deepEqual(broke({ days: week(22, 22, 26, 27) }), ['card'], 'Sunday stands as a good day');
    assert.deepEqual(broke({ days: week(22, 26, 27, 28) }), ['card'], 'the holiday stands as a good day');
    assert.deepEqual(broke({ days: week(21, 21, 22, 26, 27) }), ['card'], 'a week that starts on Sunday');
    assert.deepEqual(broke({ reason: 'weekend', holiday: undefined }), ['card'], 'Monday is no weekend');

    for (const name of ['4-day-off', '4-day-off-expected']) {
      const { cards, open } = cardsAfter();
      cards.sides = sample('call.state').data.sides;
      assert.deepEqual(open(sample(`cards/${name}`).data.card), ['used'], `${name}: only its line is not there`);
    }
  });

  test('"What did I miss?" stands on what was said in the last minute', () => {
    const said = [
      heardTwice('them-4', 38_000, 'We are ready on Sunday.'),
      heardTwice('me-5', 41_000, 'We {not:cannot} pay before that.', { not: { value: 'not' } }),
      heardTwice('them-5', 44_000, 'The first payment is {percent:15%}.', { percent: { value: 15 } }),
      { ...heardTwice('both-1', 47_000, 'Good morning.'), side: 'both' },
    ];
    /** `ids`: the lines of the points; `doubt`: a line with a fact that is open. */
    const missed = (ids, { at_ms = 60_000, why = ids.at(-1), text = 'They want 15% first.', doubt } = {}) => {
      const lines = said.map((line) => (line.id === doubt ? { ...line, facts: [{ ...line.facts[0], state: 'checking' }] } : line));
      const { broke, cards } = cardsAfter(...lines);
      cards.say({ id: 'say-1', purpose: 'missed', lang: 'en', points: ids.map((line_id) => ({ line_id, text })), why: { line_id: why } }, at_ms);
      return [...broke];
    };
    assert.deepEqual(missed(['them-4', 'me-5', 'them-5']), []);
    assert.deepEqual(missed(['them-4', 'them-5'], { at_ms: 100_000 }), [], 'them-4 ended at 40.0 s');
    assert.deepEqual(missed(['them-4', 'them-5'], { at_ms: 100_001 }), ['missed'], 'a line that is too old');
    assert.deepEqual(missed(['me-5', 'them-4']), ['missed'], 'not in their order');
    assert.deepEqual(missed(['them-4', 'me-5'], { why: 'them-4' }), ['missed'], 'the why is not the newest');
    assert.deepEqual(missed(['both-1']), ['used'], 'everybody on one microphone');
    assert.deepEqual(missed(['them-99']), ['used'], 'no such line');
    assert.deepEqual(missed(['me-5'], { doubt: 'me-5', text: 'They pay before that.' }), ['used'], 'nobody knows whether there is a "not"');
    assert.deepEqual(missed(['them-5'], { doubt: 'them-5' }), ['used'], 'a percent that is in doubt');
    assert.deepEqual(missed(['them-5'], { doubt: 'them-5', text: 'They talk about the first payment.' }), []);
  });

  test('a deal both said yes to again is a new version with its own proof, also when the value is the same', () => {
    const read = heardTwice('me-9', 30_000, 'So {amount:5,000 riyals} for the website?', { amount: { value: 5000, unit: 'riyal' } });
    const yes = heardTwice('them-12', 33_000, '{yesno:Yes}, that is right.', { yesno: { value: 'yes' } });
    const old = { id: 'ag-1', version: 1, topic, deal: { value: riyals(5000), proof: earlier } };
    const offer = (state) => ({ ...old, offer: { value: riyals(5000), by: 'me', state, proof: [proofOf(read)] } });
    const agreed = (item) => {
      const { broke, agree } = cardsAfter(read, yes);
      agree('draft', [old]);
      agree('draft', [offer('proposed')]);
      agree('reading_back', [offer('read_back')]);
      agree('waiting_them', [offer('yes_me')]);
      agree('agreed', [item], { agreed_at: '2027-01-11T23:29:00+03:00' });
      return [...broke];
    };
    const deal = { value: riyals(5000), proof: [proofOf(read), proofOf(yes)] };
    assert.deepEqual(agreed({ ...old, version: 2, deal }), []);
    assert.deepEqual(agreed({ ...old, deal }), ['agreed'], 'no new version');
    assert.deepEqual(agreed(old), ['agreed'], 'nothing new at all');
    assert.deepEqual(agreed({ ...old, version: 2, deal: { ...deal, proof: [proofOf(read)] } }), ['agreed'], 'no yes');
    assert.deepEqual(agreed({ ...old, version: 2, deal: { value: riyals(6000), proof: deal.proof } }), ['agreed'], 'another value than the one that was read');
  });

  test('our user says by hand that they said yes only while ear 2 is off and the deal waits for it', () => {
    const read = heardTwice('me-9', 30_000, 'So {amount:5,000 riyals} for the website?', { amount: { value: 5000, unit: 'riyal' } });
    const yes = heardTwice('them-12', 33_000, '{yesno:Yes}, that is right.', { yesno: { value: 'yes' } });
    const by = (said_by) => ({ kind: 'user', text: 'Yes', at: '2027-01-11T23:29:00+03:00', said_by });
    const agreed = (proof, { checks = 'paused', from = 'waiting_them' } = {}) => {
      const { broke, cards, agree } = cardsAfter(read, yes);
      cards.checks = checks;
      const offer = (state) => [{ id: 'ag-1', version: 0, topic, offer: { value: riyals(5000), by: 'me', state, proof: [proofOf(read)] } }];
      agree('draft', offer('proposed'));
      agree('reading_back', offer('read_back'));
      if (from !== 'reading_back') agree(from, offer('yes_me'));
      agree('agreed', [{ id: 'ag-1', version: 1, topic, deal: { value: riyals(5000), proof: [proofOf(read), ...proof] } }], { agreed_at: '2027-01-11T23:29:00+03:00' });
      return [...broke];
    };
    assert.deepEqual(agreed([by('them')]), []);
    assert.deepEqual(agreed([by('me'), by('them')], { checks: 'off' }), []);
    assert.deepEqual(agreed([by('them')], { checks: 'on' }), ['agreed'], 'ear 2 is on');
    assert.deepEqual(agreed([by('them')], { from: 'reading_back' }), ['agreed'], 'nobody waited for it');
    assert.deepEqual(agreed([by('them'), proofOf(yes)]), ['agreed'], 'by hand and heard by two ears');
    assert.deepEqual(agreed([by('me')]), ['agreed'], 'only our own yes');
    assert.deepEqual(agreed([by(undefined)]), ['agreed'], 'a proof from before 1.3.0 is our own yes');
    assert.deepEqual(agreed([proofOf(yes)], { from: 'waiting_me' }), ['agreed'], 'nobody sends waiting_me yet');
  });
});

describe('made calls', () => {
  /** A few minutes of each, so the breaks of the long one are in it. */
  const short = { 'three-hours': 4, 'fast-speaker': 0.5 };

  test('each is a good call, and names no field the contract does not know', () => {
    for (const name of Object.keys(MADE)) {
      const { errors, messages } = checkCall(makeCall(name, { minutes: short[name] }), { strict: true });
      assert.deepEqual(errors, [], name);
      assert.ok(messages > 300, `${name} has ${messages} messages`);
    }
  });

  test('the same seed gives the same bytes, and another seed another call', () => {
    for (const name of Object.keys(MADE)) {
      const make = (seed) => makeCall(name, { seed, minutes: short[name] });
      assert.ok(make(7).equals(make(7)), name);
      assert.notDeepEqual(rowsOf(make(7)).slice(1).map(({ at_ms }) => at_ms), rowsOf(make(8)).slice(1).map(({ at_ms }) => at_ms), name);
    }
  });

  test('when everything goes wrong, every message, state and reason comes', () => {
    const rows = rowsOf(makeCall('all-wrong')).slice(1);
    const all = (values) => [...new Set(values)].sort();
    const reasons = (...types) => all(rows.filter(({ type }) => types.includes(type)).map(({ data }) => data.reason));
    assert.deepEqual(all(rows.map(({ type }) => type)), firstColumn('| Type | When |').filter((type) => type !== 'call.snapshot').sort());
    assert.deepEqual(all(rows.map(({ data }) => data.line?.state)).filter(Boolean), firstColumn('| State | Meaning |').sort());
    assert.deepEqual(reasons('check.gone'), [...SCHEMA.$defs.goneReason.enum].sort());
    assert.deepEqual(reasons('line.gone'), ['echo', 'empty']);
    assert.deepEqual(all(rows.map(({ data }) => data.by)).filter(Boolean), ['answer', 'ear2', 'ears', 'listen_again', 'tap', 'user']);
    assert.ok(rows.some(({ data }) => data.line?.side === 'both') && rows.some(({ wait_ms }) => wait_ms > 40_000));

    assert.deepEqual(all(rows.map(({ data }) => data.purpose)).filter(Boolean), ['answer', 'missed', 'read_back', 'reply']);
    const better = rows.map(({ data }) => data.card).filter((card) => card?.check === 4).map(({ id, vars }) => `${id} ${vars.better}`);
    assert.deepEqual(better, ['card-7 2027-01-14', 'card-7 2027-01-13'], 'our user takes another day');
    const deals = rows.filter(({ type }) => type === 'agreed.changed').map(({ data: { state, items } }) => ({ state, proof: items.flatMap(({ deal }) => deal?.proof ?? []) }));
    assert.ok(deals.some(({ state }, i) => state === 'reading_back' && deals[i + 1].state === 'draft'), 'a read back is stopped');
    assert.ok(deals.some(({ proof }) => proof.some(({ kind, said_by }) => kind === 'user' && said_by === 'them')), 'their yes is given by hand');

    const answered = Object.values(Object.groupBy(rows.filter(({ data }) => data.command_id), ({ data }) => data.command_id)).map((some) => some.at(-1));
    const ends = ['fact.not_checked', 'answer', 'reply', 'fact.clear', 'reply', 'missed', 'missed', 'answer'];
    assert.deepEqual(answered.map(({ type, data }) => data.purpose ?? type), ends, 'what our user waits for names his command');
    const answers = rows.filter(({ data }) => data.purpose === 'answer').map(({ data }) => data.id);
    const back = rows.filter(({ type, data }) => type === 'say.gone' && answers.includes(data.id)).map(({ data }) => data.reason);
    assert.deepEqual(back, ['fact_changed', 'file_changed'], 'an answer that is not right any more is taken back');
    const lines = rows.filter(({ data }) => data.line).map(({ type, at_ms, data: { line } }) => ({ type, at_ms, ...line }));
    const [none] = lines.filter(({ type, lang, translation }) => type === 'line.translation' && translation.text === '' && translation.lang !== lang);
    assert.equal(none.at_ms - none.end_ms, 6000, 'after six seconds a line has no translation');
    assert.ok(lines.some(({ type, facts }) => type === 'line.settled' && facts.some(({ state }) => state === 'not_checked')), 'nobody can hear this line again');
  });

  test('a translation that is only begun has to do when its time is over, with a mark for each fact that it leaves out', () => {
    const app = new App('small', 'A small call', 1, { sides: SIDES });
    const call = app.run((function* () {
      app.change({ state: 'live' });
      yield 500;
      yield app.line({ side: 'them', sentence: the('month'), heard: { month: FACTS.month.pairs[0] } }).speak().settle({ translated: 3500 }).end + 5000;
      app.finish();
    })());
    assert.deepEqual(checkCall(call).errors, []);
    const [begun, whole] = rowsOf(call).filter(({ type }) => type === 'line.translation')
      .map(({ at_ms, data: { line } }) => ({ after: at_ms - line.end_ms, ...line.translation, facts: line.facts }));
    assert.deepEqual([begun.after, begun.state, whole.after, whole.state, whole.doubt], [2000, 'settled', 3500, 'settled', undefined]);
    assert.ok(whole.text.startsWith(begun.text) && begun.text.length < whole.text.length);
    const [{ at: [from, to], fact_id }] = begun.doubt;
    assert.deepEqual([fact_id, begun.facts[0].in_translation], ['them-1/f1', undefined]);
    assert.equal(begun.text.slice(from, to), begun.text.split(' ').at(-1));
  });
});

/** What a reader knows after these messages, none of which may be missing. */
function reads(messages, reader = new Reader()) {
  for (const { text } of messages) assert.notEqual(reader.take(JSON.parse(text)), 'missing');
  return reader;
}

describe('saved calls', () => {
  const CALLS = new URL('madad-pretend-call/calls/', import.meta.url);
  const names = readdirSync(CALLS).filter((file) => file.endsWith('.jsonl')).map((file) => file.replace('.jsonl', ''));

  test('each is a good call, and a reader knows at its end what stands beside it', () => {
    assert.deepEqual(names.sort(), ['story-ar', 'story-en', 'story-ur']);
    for (const name of names) {
      const call = readFileSync(new URL(`${name}.jsonl`, CALLS));
      const { name: called, errors } = checkCall(call, { strict: true });
      assert.deepEqual([called, errors], [name, []]);
      assert.equal(String(reads(readCall(call))), readFileSync(new URL(`${name}.end.json`, CALLS), 'utf8'), name);
    }
  });
});

describe('a reader that comes late', () => {
  const messages = readCall(makeCall('all-wrong'));
  const whole = String(reads(messages));

  test('ends with exactly the same as one that was there from the start, wherever it comes in', () => {
    for (let now = 1; now <= messages.length; now += 8) {
      assert.equal(String(reads(answer(messages, { now }))), whole, `with a snapshot at ${now}`);
    }
  });

  test('gets what it missed after a lost connection: the messages, or after two minutes a snapshot', () => {
    const kinds = new Set();
    for (const [had, now] of [[1, 9], [60, 61], [100, 180], [150, 400], [200, 200], [250, 421], [420, 421]]) {
      const got = answer(messages, { from: had + 1, now });
      kinds.add(JSON.parse(got[0]?.text ?? '{}').type === 'call.snapshot');
      assert.equal(String(reads(got, reads(messages.slice(0, had)))), whole, `it had ${had} and came back at ${now}`);
    }
    assert.equal(kinds.size, 2, 'both ways');
  });

  test('gets a long call in parts that are not too large, the newest lines first, or only as many lines as it wants', () => {
    const long = readCall(makeCall('three-hours', { minutes: 25 }));
    const now = long.length - 40;
    const parts = answer(long, { now }).map(({ text }) => text).filter((text) => text.includes('"call.snapshot"'));
    assert.ok(parts.length > 2, `${parts.length} parts`);
    assert.ok(parts.every((part) => Buffer.byteLength(part) <= 64 * 1024));
    const starts = parts.slice(1).map((part) => JSON.parse(part).data.lines.map(({ start_ms }) => start_ms));
    assert.deepEqual(starts.flat(), starts.flat().toSorted((a, b) => b - a));

    const all = reads(long);
    assert.equal(String(reads(answer(long, { now }))), String(all));
    const some = reads(answer(long, { now, lines: 10 }));
    assert.ok(some.lines.size >= 10 && some.lines.size < 30, `${some.lines.size} lines`);
    for (const [id, line] of some.lines) assert.deepEqual(line, all.lines.get(id));
    assert.deepEqual([some.last, some.state, some.agreed], [all.last, all.state, all.agreed]);
  });

  test('gets the lines of a "What did I miss?" that is open, however few it wants', () => {
    const now = messages.findIndex(({ text }) => JSON.parse(text).data.purpose === 'missed') + 2;
    const { sentence, lines } = reads(answer(messages, { now, lines: 1 }).slice(0, 1));
    assert.equal(sentence.points.length, 3);
    assert.deepEqual(sentence.points.filter(({ line_id }) => !lines.has(line_id)), []);
  });

  test('loses only what a message names: an earlier answer goes, and the sentence in the strip stays', () => {
    const reader = new Reader();
    const take = (type, data) => reader.take({ seq: reader.last + 1, type, call: 'c_1', at_ms: 0, data });
    const [answer, other] = ['say.text-answer-to-our-user', 'say.text-another'].map((name) => sample(name).data);
    take('say.text', answer);
    take('say.text', other);
    take('say.gone', sample('say.gone-earlier-answer').data);
    assert.deepEqual([sample('say.gone-earlier-answer').data.id, reader.sentence], [answer.id, other]);
    take('say.gone', { id: other.id, reason: 'closed' });
    assert.equal(reader.sentence, null);
  });

  test('keeps one record of each line, however many messages come', () => {
    const lines = new Set(messages.map(({ text }) => JSON.parse(text).data.line?.id).filter(Boolean));
    const gone = messages.filter(({ text }) => JSON.parse(text).type === 'line.gone').length;
    assert.equal(reads(messages).lines.size, lines.size - gone);
  });
});

describe('every rule', () => {
  const wrong = rowsOf(makeCall('all-wrong'));
  /** The rules the call breaks after `change`, which may give other rows. Then the messages are numbered again. */
  function after(change) {
    const rows = structuredClone(wrong);
    const other = change(rows);
    return broken((Array.isArray(other) ? other : rows).map((row, i) => (i === 0 ? row : { ...row, seq: i })));
  }
  /** What a message of this type says; the first one that fits, or the last one. */
  const all = (rows, type, fits = () => true) => rows.filter((row) => row.type === type && fits(row.data)).map(({ data }) => data);
  const first = (...asked) => all(...asked)[0] ?? assert.fail(`no ${asked[1]} fits`);
  const last = (...asked) => all(...asked).at(-1) ?? assert.fail(`no ${asked[1]} fits`);
  /** All messages about one line, and the line in the newest of them. */
  const about = (rows, id) => rows.filter(({ data }) => data?.line?.id === id).map(({ data }) => data);
  const newest = (rows, id) => about(rows, id).at(-1).line;
  /** These messages as if ear 1 had never finished their line, so nothing in it is clear. Gives those since its end. */
  const cutOff = (messages) => {
    const finished = messages.filter(({ line }) => line.end_ms !== undefined);
    const notSure = (one) => Object.assign(one, one.state === 'clear' && { state: 'not_checked' });
    for (const { line } of finished) {
      line.cut = true;
      [line, ...line.facts].forEach(notSure);
    }
    return finished;
  };
  const remove = (rows, data) => rows.splice(rows.findIndex((row) => row.data === data), 1)[0];

  // A line of our user without a fact, whose translation came late enough to be a message of its own.
  const plain = last(wrong, 'line.translation', ({ line }) => line.side === 'me' && line.facts.length === 0).line.id;
  // A line whose price was heard again: "The full price is 50,000 riyals with delivery."
  const price = first(wrong, 'fact.clear', ({ by, line }) => by === 'listen_again' && line.facts[0].kind === 'amount').line.id;
  const range = first(wrong, 'line.settled', ({ line }) => line.facts[0]?.range).line.id;
  // The question nobody answers: what stands in the text is changed from both readings to one.
  const onlyOne = ({ line: { shown, facts: [fact] } }) => {
    const { in_shown: [from, to], readings: [{ text }] } = fact;
    shown.text = shown.text.slice(0, from) + text + shown.text.slice(to);
    fact.in_shown = [from, from + text.length];
  };

  const CASES = {
    'line-id': (rows) => about(rows, plain).forEach(({ line }) => (line.n -= 1)),
    rev: (rows) => about(rows, plain).slice(1).forEach(({ line }) => (line.rev += 1)),
    order: (rows) => {
      const again = rows.find(({ data }) => data === about(rows, plain).at(-1));
      again.type = 'line.settled';
      again.data.changed = false;
    },
    ends: (rows) => void remove(rows, last(rows, 'say.gone')),
    times: (rows) => (newest(rows, plain).end_ms -= 10),
    length: (rows) => about(rows, plain).forEach(({ line }) => (line.start_ms -= 20_000)),
    echo: (rows) => about(rows, plain).filter(({ line }) => line.heard).forEach(({ line }) => (line.echo = true)),
    cut: (rows) => {
      const { line } = cutOff(about(rows, plain)).at(-1);
      delete line.cut;
      line.state = 'clear';
    },
    heard: (rows) => (newest(rows, plain).heard.text += ' x'),
    words: (rows) => (newest(rows, plain).shown.text += ' x'),
    changed: (rows) => (first(rows, 'line.settled').changed = true),
    stable: (rows) => {
      const words = all(rows, 'line.words', ({ line }) => line.id === plain);
      words[words.findIndex(({ line }) => line.shown.stable > 0) + 1].line.shown.stable = 0;
    },
    translation: (rows) => all(rows, 'line.translation').forEach(({ line }) => delete line.translation.doubt),
    'line-state': (rows) => (newest(rows, price).state = 'held'),
    place: (rows) => (newest(rows, price).facts[0].in_shown[1] -= 1),
    covers: (rows) => {
      const { shown, facts: [{ in_shown }] } = newest(rows, price);
      in_shown[1] = shown.text.indexOf(' ', in_shown[1] + 1);
    },
    'fact-list': (rows) => JSON.parse(JSON.stringify(rows).replaceAll(`"${price}/f1"`, `"${price}/f2"`)),
    readings: (rows) => {
      const messages = about(rows, price);
      const clear = messages.findIndex(({ line }) => line.state === 'clear');
      for (const { line: { facts: [{ readings }] } } of messages.slice(clear)) readings.push({ ...readings[1], ears: 1 });
    },
    ears: (rows) => (newest(rows, price).facts[0].ears += 1),
    tries: (rows) => {
      const [fact] = newest(rows, price).facts;
      fact.tries = (fact.tries + 1) % 3;
    },
    partners: (rows) => about(rows, range).filter(({ line }) => line.end_ms).forEach(({ line }) => (line.facts[1].range.end = 'low')),
    'fact-state': (rows) => (first(rows, 'fact.clear', ({ by }) => by === 'answer').by = 'listen_again'),
    doubt: (rows) => {
      const messages = about(rows, range);
      const clear = messages.findIndex(({ by }) => by === 'ear2');
      for (const { line } of messages.slice(clear)) line.facts[0].readings.push({ ...line.facts[0].readings[0], value: 99, text: '99', ears: 1 });
    },
    question: (rows) => {
      const { id } = last(rows, 'fact.ask', ({ line }) => about(rows, line.id).at(-1).line.state === 'ask').line;
      about(rows, id).filter(({ line }) => line.state === 'ask').forEach(onlyOne);
    },
    'late-doubt': (rows) => rows.filter(({ data }) => data?.fact_id && data.command_id).forEach(({ data }) => {
      delete data.command_id;
      if (data.by === 'user') data.by = 'ears';
    }),
    answer: (rows) => (first(rows, 'fact.clear', ({ by }) => by === 'tap').by = 'answer'),
    command: (rows) => delete first(rows, 'fact.clear', ({ command_id }) => command_id).command_id,
    'one-card': (rows) => void remove(rows, first(rows, 'check.gone', ({ reason }) => reason === 'replaced')),
    say: (rows) => JSON.parse(JSON.stringify(rows).replaceAll('"say-2"', '"say-1"')),
    missed: (rows) => {
      const { why, points } = first(rows, 'say.text', ({ purpose }) => purpose === 'missed');
      why.line_id = points[0].line_id;
    },
    used: (rows) => {
      const { line, fact_id } = first(rows, 'fact.not_checked');
      first(rows, 'check.card', ({ card }) => card.check === 4).card.why = { line_id: line.id, fact_id };
    },
    proof: (rows) => (first(rows, 'check.card', ({ card }) => card.check === 9).card.proof[0].quote = 'Nobody said this.'),
    card: (rows) => (first(rows, 'check.card').card.vars.now.value += 1),
    withdrawn: (rows) => {
      const gone = remove(rows, first(rows, 'check.gone', ({ reason }) => reason === 'fact_changed'));
      rows.splice(rows.findIndex(({ type, at_ms }) => type === 'fact.checking' && at_ms === gone.at_ms) + 1, 0, gone);
    },
    private: (rows) => (all(rows, 'say.text')[1].text += ' I can pay 40,000 riyals.'),
    file: (rows) => (first(rows, 'check.card').card.file_id = 'p_somebody_else'),
    agreed: (rows) => (first(rows, 'agreed.changed', ({ state }) => state === 'agreed').items[0].version -= 1),
  };
  for (const [rule, change] of Object.entries(CASES)) test(rule, () => assert.deepEqual(after(change), [rule]));

  test('what was missed goes before one of its lines is doubted', () => {
    const { id } = first(wrong, 'say.text', ({ purpose }) => purpose === 'missed');
    assert.deepEqual(after((rows) => void remove(rows, first(rows, 'say.gone', (data) => data.id === id))), ['withdrawn']);
  });

  test('an answer that is not right any more is taken back, also when it has left the strip', () => {
    const answers = all(wrong, 'say.text', ({ purpose }) => purpose === 'answer').map(({ id }) => id);
    const gone = (rows, why) => first(rows, 'say.gone', ({ id, reason }) => answers.includes(id) && reason === why);
    assert.deepEqual(after((rows) => void remove(rows, gone(rows, 'file_changed'))), ['file']);
    assert.deepEqual(after((rows) => void remove(rows, gone(rows, 'fact_changed'))), ['withdrawn', 'file']);
    assert.deepEqual(after((rows) => (gone(rows, 'fact_changed').reason = 'closed')), ['say', 'withdrawn', 'file'], 'it was closed long ago');
  });

  test('an answer from a page stays when the line it was asked on changes or goes, and one from the line goes first', () => {
    const answer = sample('say.text-answer').data;
    const line = { id: answer.why.line_id, facts: [], shown: { text: 'Hello.' } };
    const refused = (change) => {
      const rules = [];
      const cards = new Cards(new Map([[line.id, { line, phase: 'settled' }]]), (rule) => rules.push(rule));
      cards.say({ ...answer, ...change }, 0);
      cards.before(line, [], { ...line, shown: { text: 'Hello?' } });
      cards.before(line, [], null);
      return rules;
    };
    const here = { kind: 'this_call', line_id: line.id, quote: 'Hello.' };
    assert.deepEqual(refused({}), []);
    assert.deepEqual(refused({ sources: undefined }), ['withdrawn', 'withdrawn'], 'nothing else stands behind it');
    assert.deepEqual(refused({ sources: [here] }), ['withdrawn', 'withdrawn'], 'its source is this very line');
    assert.deepEqual(refused({ purpose: 'reply' }), ['withdrawn', 'withdrawn'], 'a reply belongs to its line');
  });

  test('a round that the ears began names no command, and one of our user the same in every message', () => {
    const inRound = (fits) => after((rows) => (first(rows, 'fact.checking', fits).command_id = 'k-99'));
    assert.deepEqual(inRound(({ by }) => by === 'ears'), ['command']);
    assert.deepEqual(inRound(({ command_id, line, fact_id }) => command_id && line.facts.find(({ id }) => id === fact_id).tries === 2), ['command']);
  });

  /** The rules a small call breaks: a script in the recording app of the made calls. */
  function small(script, change = () => {}) {
    const app = new App('small', 'A small call', 1, { sides: SIDES });
    const rows = rowsOf(app.run((function* () {
      app.change({ state: 'live' });
      yield 500;
      yield* script(app);
      app.finish();
    })()));
    change(rows);
    return broken(rows);
  }

  test('one-moving', () => {
    const together = (wait) => small(function* (app) {
      const line = app.line({ side: 'them', sentence: SENTENCES[0] }).speak().settle();
      yield wait ? line.finalAt : app.time + 300;
      app.line({ side: 'them', sentence: SENTENCES[1] }).speak().settle();
      yield app.time + 6000;
    });
    assert.deepEqual(together(true), []);
    assert.deepEqual(together(false), ['one-moving']);
  });

  test('pace', () => {
    const quick = (change) => small(function* (app) {
      yield app.line({ side: 'them', sentence: SENTENCES[8] }).speak({ fast: true }).settle().settledAt + 3000;
    }, change);
    assert.deepEqual(quick(), []);
    assert.deepEqual(quick((rows) => (rows.filter(({ type }) => type === 'line.words')[10].at_ms -= 1)), ['pace'], 'eleven in 999 ms');
  });

  const code = { sentence: the('code'), heard: { code: [{ value: '4471', said: { en: '4471', ar: '4471' } }] } };

  test('limit', () => {
    const settle = (after) => small(function* (app) {
      yield app.line({ side: 'me', ...code }).speak().settle({ after }).settledAt + 3000;
    });
    assert.deepEqual(settle(600), []);
    assert.deepEqual(settle(1500), ['limit']);

    const untranslated = (ms) => small(function* (app) {
      yield app.line({ side: 'them', sentence: SENTENCES[4], untranslated: true }).speak().settle().end + 7000;
    }, (rows) => (rows.find(({ type }) => type === 'line.translation').at_ms += ms));
    assert.deepEqual([untranslated(0), untranslated(1)], [[], ['limit']], 'after six seconds nobody waits for a translation any longer');
  });

  test('one engine is never counted twice, and each new round of Listen again may bring other ones', () => {
    const heard = (rounds, change) => small(function* (app) {
      const line = app.line({ side: 'me', ...code }).speak().settle();
      yield line.settledAt + 1500;
      for (let i = 0; i < rounds; i += 1) {
        line.listenAgain(line.facts[0], 'first', { by: 'user', tries: 1 });
        yield app.time + 1500;
      }
    }, change);
    const records = (rows) => rows.map(({ data }) => data?.line).filter((line) => line?.ears > 1);
    assert.deepEqual(heard(0), []);
    assert.deepEqual(heard(0, (rows) => records(rows).forEach((line) => {
      line.ears = 1;
      delete line.ear2;
    })), ['ears'], 'two ears heard the fact, and one heard the line');
    assert.deepEqual(heard(3, (rows) => {
      const [fact] = records(rows).at(-1).facts;
      assert.deepEqual([fact.ears, fact.tries], [5, 1], 'both ears of the line, and one more engine in each round');
    }), []);

    const isWord = ({ line, fact_id, by }) => by === 'listen_again' && line.facts.some(({ id, kind }) => id === fact_id && kind === 'word');
    const quietly = (ears) => after((rows) => {
      const { line, fact_id } = first(rows, 'fact.clear', isWord);
      const facts = about(rows, line.id).flatMap((data) => data.line.facts).filter(({ id, state }) => id === fact_id && state === 'clear');
      for (const fact of facts) fact.ears = fact.readings.find(({ value }) => value === fact.value).ears = ears;
    });
    assert.deepEqual([quietly(3), quietly(4)], [[], ['ears']], 'nobody sees the quiet check of a word, and it brings one more at most');
  });

  test('a line that was cut says so until our user taps, and hearing it again makes nothing clear', () => {
    // Without a fact, from its end to the end of the call.
    assert.deepEqual(after((rows) => void cutOff(about(rows, plain))), []);
    assert.deepEqual(after((rows) => (newest(rows, plain).cut = true) && void (newest(rows, plain).state = 'not_checked')), ['cut'], 'it is known at line.final or never');
    // An open question, and the tap or the next line of the same side that closes it. The name beside the first one waits for its own tap.
    const closed = (by, takesAll) => after((rows) => {
      const clear = first(rows, 'fact.clear', (data) => data.by === by);
      const messages = about(rows, clear.line.id);
      cutOff(messages.slice(0, messages.indexOf(clear)));
      const others = clear.line.facts.filter(({ id }) => id !== clear.fact_id && !takesAll);
      if (others.length > 0) [clear.line, ...others].forEach((one) => (one.state = 'not_checked'));
    });
    assert.deepEqual([closed('tap'), closed('tap', true), closed('answer')], [[], ['fact-state'], ['cut']]);

    /** A code that both ears heard, in a line that was cut, and one message more about it. `more` may change the row. */
    const half = (type, more) => small(function* (app) {
      yield app.line({ side: 'me', ...code }).speak().settle().settledAt + 3000;
    }, (rows) => {
      const line = rows.findLast(({ data }) => data?.line).data.line;
      const finished = cutOff(about(rows, line.id));
      const { facts: [fact], ...rest } = structuredClone(finished.at(-1).line);
      const k = rows.findLastIndex(({ data }) => data?.line);
      const row = { ...rows[k], type, data: { line: { ...rest, rev: rest.rev + 1, facts: [fact] }, fact_id: fact.id } };
      if (more) rows.splice(k + 1, 0, more(row, row.data.line, fact, finished) ?? row);
      rows.forEach((one, i) => i > 0 && (one.seq = i));
    });
    const clear = (by, isCut) => (row, line, fact) => {
      Object.assign(row.data, { by, changed: false });
      [line.state, fact.state] = ['clear', 'clear'];
      if (!isCut) delete line.cut;
    };
    assert.deepEqual(half(), [], 'both ears heard it, and it is not checked');
    assert.deepEqual(half('fact.clear', clear('tap')), [], 'a tap counts on a value that is not checked');
    assert.deepEqual(half('fact.clear', clear('listen_again')), ['cut', 'fact-state']);
    assert.deepEqual(half('fact.clear', clear('tap', true)), ['schema'], 'the tap takes the cut away');
    // The quiet check of a value that both ears heard: one ear more, and it is not checked all the same.
    const quietly = (ears) => half('fact.not_checked', (row, line, fact, finished) => {
      for (const { line: before } of finished) before.state = before.facts[0].state = 'held';
      fact.ears = fact.readings[0].ears = ears;
    });
    assert.deepEqual([quietly(3), quietly(4)], [[], ['ears']]);
  });

  test('nothing is used of a line that was cut, not even one without a fact', () => {
    const answer = sample('say.text-answer').data;
    const line = { id: answer.why.line_id, side: 'them', facts: [], shown: { text: 'Hello.' } };
    const refused = (more) => {
      const rules = [];
      new Cards(new Map([[line.id, { line: { ...line, ...more }, phase: 'settled' }]]), (rule) => rules.push(rule)).say({ ...answer, purpose: 'reply', sources: undefined, file_id: undefined }, 0);
      return rules;
    };
    assert.deepEqual([refused({}), refused({ cut: true })], [[], ['used']]);
  });

  test('no rule is without a case that breaks it alone', () => {
    assert.deepEqual(Object.keys(RULES).filter((rule) => !provenAlone.has(rule)), []);
  });
});

describe('what one half of a sentence in the text says', () => {
  const TEXT = CONTRACT.replace(/\s+/g, ' ');
  /** The text says this in these words, wherever its lines are cut. What follows shows that the player and the check keep to it. */
  const says = (...words) => words.forEach((part) => assert.ok(TEXT.includes(part), `the text does not say: ${part}`));
  const good = (part, value) => checker(SCHEMA, `#/$defs/${part}`)(value).errors.map(({ path, text }) => `${path} ${text}`);
  const wrong = rowsOf(makeCall('all-wrong')).slice(1);
  const of = (type, fits = () => true) => wrong.filter((row) => row.type === type && fits(row.data));
  const at = (row) => wrong.indexOf(row);
  /** A small call, made by a script in its recording app, and what `check` says about it. */
  const small = (script) => {
    const app = new App('small', 'A small call', 1, { sides: SIDES });
    return checkCall(app.run((function* () {
      app.change({ state: 'live' });
      yield 500;
      yield* script(app);
      app.finish();
    })()), { strict: true });
  };

  test('our user may ask for help without a word', () => {
    says('| `say.ask` | `text`, which may be empty | asks something. Empty: wants any good answer to the other side\'s newest line |');
    const ask = sample('commands/say.ask-any-answer');
    assert.deepEqual([ask.command, ask.data.text], ['say.ask', '']);
    assert.deepEqual(good('command', ask), []);
    assert.deepEqual(good('command', { ...ask, data: {} }), ['data has no "text"'], 'empty is not the same as missing');
  });

  test('when the suggested answers of a call are used up, its state says so until it ends', () => {
    says('`sentences_why?` stands only beside `off`: `used_up` means that this call has had as many as it may.', 'It stays so until the call ends, and the next call begins with `on`.',
      'A window says it once and calmly, without red and without an offer.');
    const { data } = sample('call.state-answers-used-up');
    assert.deepEqual([data.sentences, data.sentences_why, data.captions, data.checks], ['off', 'used_up', 'on', 'on']);
    assert.deepEqual(good('call.state', { ...data, sentences_why: 'later' }), ['sentences_why is not one of used_up']);
    for (const sentences of ['on', undefined]) assert.deepEqual(good('call.state', JSON.parse(JSON.stringify({ ...data, sentences }))), ['sentences_why is not allowed here'], sentences);
  });

  test('when the language of a call is not open yet, its state says so until the checks are on', () => {
    says('`language` means that the server has no translation and no checks for the language of this call yet');
    const { data } = sample('call.state-language-not-open');
    assert.deepEqual([data.checks, data.checks_why, data.captions], ['paused', 'language', 'on']);
    says('`language_unknown` means that nobody knows the language of this call yet');
    assert.deepEqual(good('call.state', { ...data, checks_why: 'language_unknown' }), []);
    for (const checks of ['on', 'off']) assert.deepEqual(good('call.state', { ...data, checks }), ['checks_why is not allowed here'], checks);
  });

  test('when the checks of a call are used up, its state says so until they are on again', () => {
    says('`checks_why?` stands only beside `paused`: `used_up` means that this call has had as many checks as it may.', 'It ends when `checks` is `on` again.',
      'A window says `used_up` once and calmly, without red and without an offer.');
    const { data } = sample('call.state-checks-used-up');
    assert.deepEqual([data.checks, data.checks_why, data.captions, data.sentences], ['paused', 'used_up', 'on', undefined]);
    assert.deepEqual(good('call.state', { ...data, checks_why: 'later' }), ['checks_why is not one of used_up, language, language_unknown']);
    for (const checks of ['on', 'off']) assert.deepEqual(good('call.state', { ...data, checks }), ['checks_why is not allowed here'], checks);
    const both = { ...data, sentences: 'off', sentences_why: 'used_up' };
    assert.deepEqual(good('call.state', both), [], 'both may be used up');
    assert.deepEqual(good('call.state', { ...both, checks: 'on', sentences: 'on' }), ['sentences_why is not allowed here', 'checks_why is not allowed here'], 'each is looked at by itself');
  });

  test('the state of the call says whether anybody can write a sentence', () => {
    says('- `sentences?`: `on`, or `off` while nobody can write a sentence', 'Missing means `on`. With `off` a window sends no question (`say.ask`), and its button says why.');
    const { data } = sample('call.state-no-sentences');
    assert.equal(data.sentences, 'off');
    for (const sentences of ['on', 'off', undefined]) assert.deepEqual(good('call.state', JSON.parse(JSON.stringify({ ...data, sentences }))), [], sentences);
    assert.deepEqual(good('call.state', { ...data, sentences: 'paused' }), ['sentences is not one of on, off']);
    const [off, on] = ['off', 'on'].map((sentences) => of('call.state', (state) => state.sentences === sentences)[0]);
    assert.ok(at(off) > 0 && at(on) > at(off), 'the call in which everything goes wrong shows both');
    assert.deepEqual(wrong.slice(at(off), at(on)).filter(({ data: { command_id } }) => command_id), [], 'nobody asks in between');
    const [{ text }] = checkCall(saved(quietCall([['live', 0, { data: { sentences: 'paused' } }], ['ended', 9000]]))).errors;
    assert.equal(text, 'data.sentences is not one of on, off: "paused"', 'a mistake may show it, it is no secret');
  });

  test('the state of the call says whether a model looks at the lines, and whether a check is off', () => {
    says('- `looks?`: `on`, or `off` while no model looks at the lines', 'The second ear goes on, so `checks` stays `on`, but only the plainest prices are compared.',
      'It is `off` too while one of the checks 1 to 6 is off for this person (section 6.1)',
      'Without a `ready` pack, with `looks: "off"` and while `checks` is not `on` no reader says "Nothing to fix": it says what is not checked.');
    const { data } = sample('call.state-no-looks');
    assert.deepEqual([data.looks, data.checks, data.pack.state], ['off', 'on', 'ready']);
    for (const looks of ['on', 'off', undefined]) assert.deepEqual(good('call.state', JSON.parse(JSON.stringify({ ...data, looks }))), [], looks);
    assert.deepEqual(good('call.state', { ...data, looks: 'paused' }), ['looks is not one of on, off']);
  });

  test('a proof names the recording, and not its sound file', () => {
    says('- **`recording_id`** in a proof is the id of `GET /api/sessions/{id}`, never the id of a sound file.');
  });

  test('lines', () => {
    says('| `rev` | 1 in the first message about this line, and 1 more in each one after it |');
    const late = small(function* (app) {
      const line = app.line({ side: 'them', sentence: SENTENCES[0] });
      line.rev = 1;
      yield line.speak().settle().end + 6500;
    });
    assert.deepEqual(late.errors.map(({ rule, text }) => [rule, text]), [['rev', 'them-1 starts with rev 2']]);

    says('lines that start at the same moment by `side` (`me` before `them`), then by `n`');
    const reader = new Reader();
    for (const id of ['them-1', 'me-2', 'me-1']) reader.lines.set(id, heardTwice(id, 5000, 'Good morning.'));
    assert.deepEqual(reader.inOrder().map(({ id }) => id), ['me-1', 'me-2', 'them-1']);

    says('Everything outside of the facts stays as it was heard', 'then its place there is that whole word, and so is the one of a fact beside it');
    says('in the order of `shown.text`, and their places there never overlap');
    const line = heardTwice('them-3', 5000, 'We pay {percent:15%} first.', { percent: { value: 15 } });
    const twice = { ...line, facts: [...line.facts, { ...line.facts[0], id: 'them-3/f2' }] };
    assert.deepEqual([line, twice].map((one) => rulesOf((refuse) => checkRecord(one, refuse))), [[], ['fact-list']]);

    says('| `shown.stable?` | only while `moving`, see below. Missing means 0 |', '| `translation.stable?` | only while `moving`. Missing means 0 |');
    const moving = sample('line.words').data.line;
    const without = structuredClone(moving);
    delete without.shown.stable;
    delete without.translation?.stable;
    const step = (before, now) => rulesOf((refuse) => checkStep({ type: 'line.words', data: { line: now }, before, highest: 9 }, refuse));
    assert.ok(moving.shown.stable > 0);
    assert.deepEqual([step(without, moving), step(moving, without)], [[], ['stable']], 'it never goes down, also not to nothing');
  });

  test('facts', () => {
    says('`value` is missing as long as no reading has one');
    const heard = (...values) => {
      const line = heardTwice('them-3', 5000, 'It costs {amount:seven thou}.', { amount: {} });
      line.state = line.facts[0].state = 'held';
      line.facts[0].readings = values.map((value, i) => ({ ...(value && { value }), text: ['seven thou', '7,000'][i], ears: 2 }));
      return rulesOf((refuse) => checkRecord(line, refuse));
    };
    assert.deepEqual([heard(undefined), heard(undefined, 7000).includes('readings')], [[], true]);
    // Nobody can read the words that stand there, and the other ear wrote a value or heard nothing.
    says('`missing` names the text', '`value: null` means "this ear did not hear it"');
    const unread = (value, missing, other) => {
      const line = heardTwice('them-3', 5000, 'It costs {amount:seven thou}.', { amount: {} });
      line.state = line.facts[0].state = 'checking';
      Object.assign(line.facts[0], { ...(value && { value }), ...(missing && { missing }), ears: 1, readings: [{ text: 'seven thou', ears: 1 }, { value: other, text: '7,000', ears: 1 }] });
      return rulesOf((refuse) => checkRecord(line, refuse));
    };
    assert.deepEqual([unread(7000, ['heard', 'shown'], 7000), unread(7000, undefined, 7000).includes('covers'), unread(undefined, undefined, 7000).includes('readings'), unread(undefined, undefined, null)], [[], true, true, []]);

    says('| `number` | number | the thing counted, when said: the word as it was said, never translated. It is compared only within one language', '`half` is only `"am"` or `"pm"`');
    for (const unit of ['pages', 'صفحات', 'صفحے']) assert.deepEqual(good('valueByKind', { kind: 'number', value: 3, unit }), []);
    const time = (half) => good('valueByKind', { kind: 'time', value: { min: 210, half } });
    assert.deepEqual([time('am'), time('pm'), time('noon').length], [[], [], 1]);

    says('They begin at 1 again when our user taps Listen again');
    const taps = of('fact.checking', ({ by }) => by === 'user').filter(({ data }, i, all) => all.findIndex((one) => one.data.command_id === data.command_id) === i);
    assert.ok(taps.length > 1);
    for (const { data: { line, fact_id } } of taps) assert.equal(line.facts.find(({ id }) => id === fact_id).tries, 1);

    says('Without an answer or a tap a `not`, a `yesno` and a name always need two.');
    const clear = heardTwice('them-3', 5000, 'We {not:cannot} pay.', { not: { value: 'not' } });
    clear.ears = clear.facts[0].ears = clear.facts[0].readings[0].ears = 1;
    const held = { ...clear, state: 'held', facts: [{ ...clear.facts[0], state: 'held' }] };
    const by = (how) => rulesOf((refuse) => checkStep({ type: 'fact.clear', data: { line: clear, fact_id: 'them-3/f1', changed: false, by: how }, before: held, highest: 1 }, refuse));
    assert.deepEqual([by('tap'), by('ear2'), by('listen_again')], [[], ['ears'], ['ears']]);
    says('says exactly one of the readings again, in a later line where it is clear and both ears heard it');
  });

  test('messages and their times', () => {
    says('`check` of the player refuses only what is over an "at most" of this table, or over the 3.0 s for a new translation (section 4.2).',
      'It counts the other times and says in a note when a call misses them, all but the first row');
    const { errors, notes } = small(function* (app) {
      const line = app.line({ side: 'them', sentence: SENTENCES[0] }).speak();
      yield line.settle({ after: line.end + 1400 - line.finalAt }).end + 6500;
    });
    assert.deepEqual([errors, notes.map(({ text }) => text.slice(0, 43))], [[], ['1 of 1 lines settled later than 1.2 s; the ']], 'late, and not too late');

    says('when ear 2 is not used, a fact that needs it may be `not_checked` already here', 'the value is not the one ear 1 wrote; the `kind` may change with it');
    const meets = (words, first, kind) => {
      const line = heardTwice('them-3', 5000, words, { [kind]: { value: 5 } });
      const readings = [{ kind: 'amount', value: 5, unit: 'riyal', text: '5 riyals', ears: 1 }, { kind: 'time', value: { min: 300, half: 'am' }, text: '5 am', ears: 2 }];
      const { value, unit, ears } = readings[first];
      const own = readings.map(({ kind: other, ...reading }) => (other === kind ? reading : { kind: other, ...reading }));
      return { ...line, heard: { text: 'Bring it at 5 riyals.' }, facts: [{ ...line.facts[0], value, unit, ears, tries: 1, in_heard: [12, 20], readings: own }] };
    };
    const before = meets('Bring it at {amount:5 riyals}.', 0, 'amount');
    before.state = before.facts[0].state = 'checking';
    const now = meets('Bring it at {time:5 am}.', 1, 'time');
    now.shown.corrected = true;
    const step = (refuse) => {
      checkRecord(now, refuse);
      checkStep({ type: 'fact.clear', data: { line: now, fact_id: 'them-3/f1', changed: true, by: 'listen_again' }, before, final: before, highest: 1 }, refuse);
    };
    assert.deepEqual([rulesOf((refuse) => checkRecord(before, refuse)), rulesOf(step)], [[], []]);

    says('What goes with `call_ended` goes before the `call.state` that says `ended`.');
    const last = wrong.filter(({ data }) => data.reason === 'call_ended');
    assert.ok(last.length > 0 && at(last.at(-1)) < at(of('call.state', ({ state }) => state === 'ended')[0]));
    says('is taken back with `agreed.changed`, also before the change of its line is sent');
    const back = of('agreed.changed').find((row) => wrong[at(row) + 1].type === 'fact.checking');
    assert.ok(checkCall(saved([rowsOf(makeCall('all-wrong'))[0], ...wrong.filter((row) => row !== back)])).errors.some(({ rule }) => rule === 'withdrawn'));
  });

  test('cards, sentences and the deal', () => {
    says('a private card keeps `id`, `check`, `level`, `title_key` and `private`, and no other field: `vars` and `proof` are taken out, and `why`, `topic`, `file_id` and `since_ms` too');
    assert.deepEqual(Object.keys(sample('cards/6-your-rule-on-a-web-page').data.card).sort(), ['check', 'id', 'level', 'private', 'title_key']);
    says('on the first card it may also be one outside this week');

    says('A corrected answer has a new `id` and may carry the same `command_id`; the wrong one is taken back first.');
    const answers = small(function* (app) {
      const line = app.line({ side: 'them', sentence: SENTENCES[0] }).speak().settle();
      yield line.settledAt + 500;
      const command_id = app.command();
      const answer = (text) => app.say({ purpose: 'answer', command_id, note: { lang: 'ar', text }, why: line.why() });
      answer('لا.');
      yield app.time + 900;
      app.unsay('wrong');
      answer('نعم.');
      yield app.time + 4000;
    });
    assert.deepEqual(answers.errors, []);

    says('one without a deal has `version` 0');
    const items = of('agreed.changed').flatMap(({ data }) => data.items);
    const open = items.filter(({ deal }) => !deal);
    assert.ok(open.length > 0 && open.every(({ version }) => version === 0) && items.every(({ deal, version }) => !deal || version > 0));

    says('after one of them our user has to speak again before their next yes counts');
    const lines = of('line.settled').map(({ data: { line } }) => line);
    const but = lines.findIndex(({ side, facts }) => side === 'them' && facts.some(({ value }) => value === 'not yet'));
    const [{ data: agreed }] = of('agreed.changed', ({ state }) => state === 'agreed');
    const yes = lines.findIndex(({ id }) => id === agreed.items.flatMap(({ deal }) => deal.proof).findLast(({ said_by, kind }) => kind === 'this_call' && said_by === 'them').line_id);
    assert.ok(but > 0 && yes > but && lines.slice(but, yes).some(({ side, echo }) => side === 'me' && !echo));

    says('The sentence of the read back goes before that (`closed`).');
    const deals = of('agreed.changed');
    const stopped = deals.find(({ data }, i) => data.state === 'draft' && deals[i - 1]?.data.state === 'reading_back');
    const { type, data: { reason } } = wrong[at(stopped) - 1];
    assert.deepEqual([type, reason], ['say.gone', 'closed']);
  });

  test('the state, commands, late readers and files', () => {
    says('It stands in every `call.state`, whatever that one comes for.');
    const { wall, ...state } = sample('call.state').data;
    assert.deepEqual([good('call.state', { ...state, wall }), good('call.state', state)], [[], [' has no "wall"']]);

    says('`data` is always there: an empty object where the table says "none".');
    const none = table('| Command |').filter(([, data]) => data === 'none').flatMap(([command]) => named(command));
    assert.ok(none.length > 4);
    for (const command of none) assert.deepEqual(sample(`commands/${command}`).data, {}, command);
    const { data, ...missed } = sample('commands/say.missed');
    assert.deepEqual([good('command', { ...missed, data }), good('command', missed)], [[], [' has no "data"']]);

    says('at most the newest n lines, and in addition those that the card, the sentence and the deal point to', 'Only the part with `"last": true` has `older`');
    const long = readCall(makeCall('three-hours', { minutes: 25 }));
    const parts = answer(long, { now: long.length - 40 }).map(({ text }) => JSON.parse(text)).filter(({ type }) => type === 'call.snapshot');
    assert.ok(parts.length > 2);
    assert.deepEqual(parts.map(({ data: part }) => 'older' in part), parts.map(({ data: part }) => part.last));
    says('the player waits this long before the message, only while the call is paused or after the recording');
  });
});

describe('numbers and days in words', () => {
  test('the same number in digits and in words, in three languages', () => {
    for (const [fact, same, another] of [
      [{ kind: 'amount', value: 15_000, unit: 'riyal' }, ['15,000 riyals', '15k', 'fifteen thousand riyals', 'خمسة عشر ألف ريال', '١٥٬٠٠٠ ريال', 'پندرہ ہزار ریال'], ['50,000 riyals', 'fifty thousand', 'خمسون ألف ريال']],
      [{ kind: 'amount', value: 125, unit: 'riyal' }, ['one hundred twenty-five riyals', 'مئة وخمسة وعشرون ريالًا', 'ایک سو پچیس ریال'], ['152 riyals']],
      [{ kind: 'percent', value: 30 }, ['30%', 'thirty per cent', 'ثلاثين في المئة', 'تیس فیصد'], ['13%', 'thirteen percent', 'تیرہ فیصد']],
      [{ kind: 'time', value: { min: 590 } }, ['9:50', 'nine fifty', '٩:٥٠'], ['9:15', 'nine fifteen']],
      [{ kind: 'time', value: { min: 660 } }, ['11 AM', 'الحادية عشرة', 'گیارہ بجے'], ['العاشرة', 'one o’clock']],
      [{ kind: 'date', value: { day: 13, month: 1 } }, ['13 January', 'the thirteenth of January 13'], ['30 January', 'تیس جنوری']],
    ]) {
      for (const words of same) assert.deepEqual([saysAnother(fact, words), countSaid([fact], `Now 7 or ${words}?`)], [false, 1], words);
      for (const words of another) assert.deepEqual([saysAnother(fact, words), saysTheSame(fact, words)], [true, false], words);
    }
    assert.equal(saysTheSame({ kind: 'amount', value: 15, unit: 'riyal' }, '15 dollars'), false, 'another unit');
    const [thirteen, thirty] = [13, 30].map((value) => ({ kind: 'percent', value }));
    for (const [readings, words, count] of [
      [[thirteen, thirty], '13% or 30%?', 2],
      [[thirteen, thirty], 'thirteen or thirty percent?', 2],
      [[thirteen, thirty], 'ثلاثة عشر أم ثلاثون بالمئة؟', 2],
      [[thirteen, thirty], '13% of 13?', 1],
      [[thirteen, thirty], 'the first part?', 0],
      [[{ kind: 'amount', value: 4000 }, { kind: 'amount', value: 5000 }], '4 or 5 thousand?', 2],
      [[{ kind: 'amount', value: 5 }, { kind: 'time', value: { min: 300 } }], 'five riyals or 5 AM?', 2],
      [[{ kind: 'amount', value: 5 }, { kind: 'time', value: { min: 300 } }], 'five riyals?', 1],
      [[{ kind: 'time', value: { min: 315 } }, { kind: 'time', value: { min: 350 } }], '5:15 or five fifty?', 2],
    ]) assert.equal(countSaid(readings, words), count, words);
    for (const words of ['نصف مليون', 'half a million', 'ڈیڑھ لاکھ']) assert.equal(countSaid([thirteen], words), 1, `not sure about ${words}`);
    for (const words of ['half past 4', 'الساعة 4 والنصف', 'الرابعة والنصف', 'ساڑھے چار بجے']) assert.equal(saysAnother({ kind: 'time', value: { min: 270 } }, words), false, words);
    assert.equal(saysAnother({ kind: 'amount', value: 125, unit: 'riyal' }, 'المئة والخمسة والعشرين ريالًا'), false, 'every word with its "the"');
  });

  test('the day somebody said, worked out from the date of the call', () => {
    const today = '2026-12-30'; // a Wednesday
    for (const [fact, right, wrong] of [
      [{ kind: 'date', value: { day: 15 } }, ['2027-01-15'], ['2026-12-15', '2027-01-16']],
      [{ kind: 'date', value: { day: 1, month: 3, year: 2028 } }, ['2028-03-01'], ['2027-03-01']],
      [{ kind: 'weekday', value: 'monday' }, ['2027-01-04', '2027-01-11'], ['2027-01-05', '2026-12-28', '2027-01-18']],
      [{ kind: 'day', value: 'tomorrow' }, ['2026-12-31'], ['2026-12-30', '2027-01-01']],
      [{ kind: 'day', value: 'kal' }, ['2026-12-31', '2026-12-29'], ['2026-12-30']],
      [{ kind: 'day', value: 'next week' }, ['2027-01-04'], ['2026-12-30', '2027-01-20']],
      [{ kind: 'day', value: 'next month' }, ['2027-01-20'], ['2027-02-01', '2026-12-31']],
      [{ kind: 'month', value: 2 }, ['2027-02-10'], ['2027-03-10']],
      [{ kind: 'duration', value: 10, unit: 'day' }, ['2027-01-09'], ['2027-01-10']],
      [{ kind: 'duration', value: 2, unit: 'week', soft: true }, ['2027-01-15'], ['2027-01-20']],
      [{ kind: 'duration', value: 2, unit: 'month' }, ['2027-02-28'], ['2027-03-01']],
      [{ kind: 'duration', value: 36, unit: 'hour' }, ['2027-01-01'], ['2027-01-02']],
      [{ kind: 'event', value: 'eid', unit: 'after' }, ['2027-03-12'], []],
    ]) {
      for (const date of right) assert.equal(isTheDay(date, fact, today), true, `${date} ${JSON.stringify(fact)}`);
      for (const date of wrong) assert.equal(isTheDay(date, fact, today), false, `${date} ${JSON.stringify(fact)}`);
    }
    const friday = { kind: 'weekday', value: 'friday' };
    assert.equal(isTheDay('2027-01-29', friday, today), false);
    assert.equal(isTheDay('2027-01-29', friday, today, [{ kind: 'date', value: { day: 29 } }]), true, 'Friday the 29th');
  });
});

describe('command line', () => {
  const run = (args, input) => spawnSync(process.execPath, [fileURLToPath(new URL('madad-pretend-call/cli.mjs', import.meta.url)), ...args], { input, encoding: 'utf8' });
  const call = saved(quietCall());

  test('check says good or what is wrong, play sends every message, state gives what a reader knows', () => {
    const good = run(['check', '-'], call);
    assert.deepEqual([good.status, good.stdout, good.stderr], [0, 'good: 4 messages\n', '']);
    const bad = run(['check', '-'], saved(quietCall([['live', 0], ['before', 0], ['ended', 0]])));
    assert.deepEqual([bad.status, bad.stderr], [1, 'line 3: call-state: the call goes from live to before\n']);
    assert.match(bad.stdout, /^refused: 1 mistakes in 3 messages\n {2}call-state: a call starts with call\.state/);

    const [, ...messages] = call.toString().split(/(?<=\n)/);
    assert.equal(run(['play', '-', '--speed', 'max'], call).stdout, messages.join(''));
    const { stdout } = run(['state', '-'], call);
    assert.equal(JSON.parse(stdout).call.state, 'ended');
    assert.equal(JSON.parse(stdout).seq, 4);
  });

  test('make writes the same bytes as the generator, and every command knows the calls by their names', async (t) => {
    assert.equal(run(['make', 'all-wrong', '--seed', '3']).stdout, makeCall('all-wrong', { seed: 3 }).toString());
    const said = t.mock.method(console, 'log', () => {});
    for (const name of ['all-wrong', 'story-en']) assert.equal(await main(['check', name]), 0, name);
    assert.match(said.mock.calls.map(({ arguments: [text] }) => text).join(), /^good: \d+ messages,good: 297 messages$/);
  });

  test('a wrong command is one text on standard error, and the exit code is 2', async (t) => {
    const said = t.mock.method(console, 'error', () => {});
    const file = fileURLToPath(import.meta.url); // a file, and no call
    for (const [args, text] of [
      [[], /^usage: [^]*story-ar, story-en, story-ur\n {2}three-hours, fast-speaker, all-wrong /], [['sing', file], /^usage: /], [['check'], /^usage: /],
      [['check', 'nobody'], /^there is no file and no call named nobody$/], [['check', 'all-wrong', '--seed', 'x'], /^--seed is a whole number from 0, not x$/],
      [['play', file, '--speed', '0'], /^--speed is a number above 0, or max, not 0$/], [['play', file, '--from', 'x'], /^--from is a whole number from 1, not x$/],
      [['play', file, '--loud'], /--loud/], [['state', file], /^row 1 is not JSON: this is not a saved call$/],
    ]) {
      assert.equal(await main(args), 2, args.join(' '));
      assert.match(said.mock.calls.at(-1).arguments.join(), text);
    }
    assert.equal(said.mock.callCount(), 9, 'one text each');
  });
});

/** Messages of a pretend call, 1 ms apart. */
const numbered = (texts) => texts.map((text, i) => ({ id: i + 1, at: i, text }));

/** What a web socket client gives after the call: its texts and how it was closed. */
function readWebSocket(url) {
  return new Promise((resolve, reject) => {
    const texts = [];
    const socket = new WebSocket(url);
    socket.onmessage = (event) => texts.push(event.data);
    socket.onerror = (event) => reject(event.error ?? new Error(`cannot read ${url}`));
    socket.onclose = ({ code, wasClean }) => resolve({ texts, code, wasClean });
  });
}

/** The events of an event stream: [id, text]. */
const events = (body) => [...body.matchAll(/^id: (\d+)\ndata: (.*)\n\n/gm)].map(([, id, text]) => [Number(id), text]);

/** A reader that speaks the web socket's own language: sends `bytes` when the call has begun and gives all it got. */
async function rawReader(port, bytes, path = '/') {
  const socket = connect(port, '127.0.0.1');
  const parts = [];
  socket.on('data', (part) => parts.push(part));
  socket.write(`GET ${path} HTTP/1.1\r\nHost: 127.0.0.1\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n`);
  socket.write('Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n');
  await once(socket, 'data');
  for (const part of bytes) socket.write(part);
  await once(socket, 'close');
  const all = Buffer.concat(parts);
  const end = all.indexOf('\r\n\r\n') + 4;
  return { head: all.subarray(0, end).toString(), body: all.subarray(end) };
}

/** A frame as a reader must send it: masked. */
function masked(first, payload) {
  const mask = Buffer.from([7, 11, 13, 17]);
  const data = Buffer.from(payload);
  const length = data.length < 126 ? [0x80 | data.length] : [0x80 | 126, data.length >> 8, data.length & 0xff];
  return Buffer.concat([Buffer.from([first, ...length]), mask, data.map((byte, i) => byte ^ mask[i % 4])]);
}

describe('player', () => {
  // The lengths where a web socket writes the length in another form, and letters of more than one byte.
  const messages = numbered(['', 'a', 'نعم 🙂 ٹھیک ہے', ...[125, 126, 127, 65535, 65536, 200_000].map((n) => 'x'.repeat(n))]);
  let server;
  let address;

  before(async () => {
    server = await serve({ messagesFor: ({ from = 1 }) => messages.filter((m) => m.id >= from), speed: Infinity });
    address = `127.0.0.1:${server.address().port}`;
  });
  after(() => server.close());

  test('a web socket gets every message once and in order, also in the longest form of a frame', async () => {
    const { texts, code, wasClean } = await readWebSocket(`ws://${address}/`);
    assert.deepEqual(texts, messages.map((m) => m.text));
    assert.deepEqual([code, wasClean], [1000, true]);
  });

  test('an event stream gets the same, each with its seq as the id', async () => {
    const response = await fetch(`http://${address}/`);
    assert.equal(response.headers.get('content-type'), 'text/event-stream; charset=utf-8');
    assert.deepEqual(events(await response.text()), messages.map((m) => [m.id, m.text]));
  });

  test('a whole call comes in all three ways, every message once and in order', async () => {
    const call = readCall(makeCall('all-wrong'));
    const texts = call.map(({ text }) => text);
    const all = await serve({ messagesFor: (asked) => answer(call, asked), speed: Infinity });
    const { port } = all.address();
    assert.deepEqual((await readWebSocket(`ws://127.0.0.1:${port}/`)).texts, texts);
    assert.deepEqual(events(await (await fetch(`http://127.0.0.1:${port}/`)).text()), texts.map((text, i) => [i + 1, text]));
    assert.deepEqual((await readWebSocket(`ws://127.0.0.1:${port}/?from=400`)).texts, texts.slice(399));
    all.close();
    const out = new PassThrough();
    const read = out.toArray();
    await toStream(answer(call), Infinity, out);
    out.end();
    assert.equal(Buffer.concat(await read).toString(), `${texts.join('\n')}\n`);
  });

  test('standard output gets the same, one message on each line, also when its reader is slow', async () => {
    const out = new PassThrough({ highWaterMark: 16 });
    const read = out.toArray();
    await toStream(messages, Infinity, out);
    out.end();
    assert.equal(Buffer.concat(await read).toString(), messages.map((m) => `${m.text}\n`).join(''));
  });

  test('a reader may ask for the messages from any seq, and an event stream that comes back asks by itself', async () => {
    assert.equal((await readWebSocket(`ws://${address}/?from=8`)).texts.length, 2);
    assert.deepEqual(events(await (await fetch(`http://${address}/?from=8`)).text()).map(([id]) => id), [8, 9]);
    const back = (last) => fetch(`http://${address}/?from=1`, { headers: { 'last-event-id': last } });
    assert.deepEqual(events(await (await back('7')).text()).map(([id]) => id), [8, 9]);
    assert.equal((await back('9')).status, 204, 'nothing is left, so a browser stops asking');
  });

  test('a question it cannot answer is refused in both ways of asking', async () => {
    for (const [path, status] of [['?from=0', 400], ['?from=two', 400], ['?from=1.5', 400], ['?from=', 400], ['call', 404]]) {
      assert.equal((await fetch(`http://${address}/${path}`)).status, status, path);
      assert.match((await rawReader(server.address().port, [], `/${path}`)).head, new RegExp(`^HTTP/1.1 ${status} `), path);
    }
    assert.equal((await fetch(`http://${address}/`, { method: 'POST' })).status, 405);
  });

  test('the handshake and the frames are those of RFC 6455', async () => {
    assert.equal(acceptKey('dGhlIHNhbXBsZSBub25jZQ=='), 's3pPLMBiTxaQ9kYGzzhZRbK+xOo=', 'the example in the RFC');
    assert.deepEqual([...frame(1, 'Hi')], [0x81, 2, 0x48, 0x69]);
    assert.deepEqual([...frame(1, 'x'.repeat(126)).subarray(0, 4)], [0x81, 126, 0, 126]);
    assert.deepEqual([...frame(1, 'x'.repeat(65536)).subarray(0, 10)], [0x81, 127, 0, 0, 0, 0, 0, 1, 0, 0]);
  });
});

describe('a reader that speaks', () => {
  // One message now and one in an hour, so the connection stays open until the reader does something.
  const waiting = [{ id: 1, at: 0, text: 'now' }, { id: 2, at: 3_600_000, text: 'later' }];
  let server;
  let port;

  before(async () => {
    server = await serve({ messagesFor: () => waiting });
    port = server.address().port;
  });
  after(() => server.close());

  const now = [...frame(1, 'now')];
  const closed = (code) => [...frame(8, [code >> 8, code & 0xff])];

  test('gets a pong for each ping, and its own close code back; what it says is dropped', async () => {
    const { head, body } = await rawReader(port, [
      masked(0x81, 'hello'), masked(0x01, 'in two '), masked(0x89, 'still here?'), masked(0x80, 'parts'), masked(0x82, 'x'.repeat(300)), masked(0x88, [0x0f, 0xa1]),
    ]);
    assert.match(head, /^HTTP\/1\.1 101 [\s\S]*\r\nSec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK\+xOo=\r\n/);
    assert.deepEqual([...body], [...now, ...frame(10, 'still here?'), ...closed(4001)]);
  });

  test('is understood when its frames come in small pieces', async () => {
    const bytes = Buffer.concat([masked(0x82, 'x'.repeat(130)), masked(0x89, 'ping'), masked(0x88, [])]);
    const { body } = await rawReader(port, [...bytes].map((byte) => Buffer.from([byte])));
    assert.deepEqual([...body], [...now, ...frame(10, 'ping'), ...closed(1000)]);
  });

  test('is refused when it breaks the protocol', async () => {
    const huge = Buffer.from([0x82, 0xff, 0, 0, 0, 1, 0, 0, 0, 0]);
    for (const [what, bytes, code] of [
      ['a frame without a mask', Buffer.from([0x81, 0x02, 0x48, 0x69]), 1002],
      ['a long ping', masked(0x89, 'x'.repeat(126)), 1002],
      ['a ping in parts', masked(0x09, 'x'), 1002],
      ['an extension nobody agreed on', masked(0xc1, 'x'), 1002],
      ['four gigabytes', huge, 1009],
    ]) {
      assert.deepEqual([...(await rawReader(port, [bytes])).body], [...now, ...closed(code)], what);
    }
  });
});

describe('time and place', () => {
  const at = (...times) => times.map((time, i) => ({ id: i + 1, at: time, text: '' }));
  const lasts = async (messages, speed) => {
    const start = performance.now();
    await inTime(messages, speed, () => {});
    return performance.now() - start;
  };

  test('messages come at their moment, or as many times faster as asked', async () => {
    // From the first message on, not from 0: a call that is joined late does not wait for its past. Never too early.
    for (let i = 0; i < 20; i++) {
      const real = await lasts(at(9_000_000, 9_000_003, 9_000_006 + i / 10), 1);
      assert.ok(real >= 6 + i / 10, `real time: ${6 + i / 10} ms took ${real} ms`);
    }
    const fast = await lasts(at(0, 2_500, 5_000), 100);
    assert.ok(fast >= 45 && fast < 5_000, `100 times faster took ${fast} ms`);
    assert.ok((await lasts(at(0, 36_000_000), Infinity)) < 5_000, 'max does not wait');
  });

  test('the server is not reachable on another interface', async () => {
    const server = await serve({ messagesFor: () => [] });
    const { address, port } = server.address();
    assert.equal(address, '127.0.0.1');
    const others = Object.values(networkInterfaces()).flat().filter((a) => a.family === 'IPv4' && !a.internal);
    for (const host of ['::1', ...others.map((a) => a.address)]) {
      const socket = connect({ host, port, timeout: 1000 });
      const answer = await new Promise((resolve) => {
        for (const event of ['connect', 'error', 'timeout']) socket.on(event, () => resolve(event));
      });
      socket.destroy();
      assert.notEqual(answer, 'connect', host);
    }
    server.close();
  });
});
