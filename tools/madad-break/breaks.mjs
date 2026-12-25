// The break switch for a whole call: puts one fault at a time into the relay or into the core that keeps the call, and
// looks whether services/assist-relay/tests/call_breaks.rs sees it. A test that stays green with its fault in the code
// watches nothing.
//
//   node tools/madad-break/breaks.mjs            every fault: one build, then each test with its fault and all without one
//   node tools/madad-break/breaks.mjs keys       only the faults whose name or text holds this word
//   node tools/madad-break/breaks.mjs --places   only whether every place is still in the code (no build)
//
// The code of the repository is never touched: services/ is copied, and in the copy each fault waits behind the variable
// MADAD_BREAK, so all of them need one build. CARGO_TARGET_DIR is used when it is set.

import { spawnSync } from 'node:child_process';
import { cpSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { basename, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const SERVICES = fileURLToPath(new URL('../../services/', import.meta.url));

/** The fault's place in Rust: true only in the run that wants it. */
const on = (name) => `(std::env::var("MADAD_BREAK").as_deref() == Ok("${name}"))`;

/**
 * name: for MADAD_BREAK. what: the fault as a person would tell it. tests: each of them has to turn red. change: the code as
 * it is, and with the fault behind its switch; every place has to be there exactly once.
 */
export const FAULTS = [
  {
    name: 'open-for-ever',
    what: 'The live engine stops, and its open line never ends',
    tests: ['when_the_live_engine_stops_in_a_line_the_line_ends_and_its_number_is_marked'],
    changes: [
      ['madad-record/src/keeper/speaking.rs', 'pub(super) fn broken(&mut self, side: Side) {', (code, bad) => `${code}\n        if ${bad} { return; }`],
      ['madad-record/src/keeper/speaking.rs', 'pub(super) fn all_broken(&mut self) {', (code, bad) => `${code}\n        if ${bad} { return; }`],
    ],
  },
  {
    name: 'one-ear-is-enough',
    what: 'Nobody could hear the line again, and its number is shown as certain',
    tests: [
      'when_the_live_engine_stops_in_a_line_the_line_ends_and_its_number_is_marked',
      'a_line_whose_result_is_lost_with_the_connection_is_marked_at_once',
      'when_the_money_is_gone_every_number_after_it_is_marked',
    ],
    changes: [
      ['madad-record/src/keeper/doubts.rs', 'false => State::NotChecked,\n            })\n            .collect();\n        self.settle(i, line, &own);', (code, bad) => code.replace('false =>', `false if ${bad} => State::Clear,\n                false =>`)],
      ['madad-record/src/keeper/doubts.rs', 'fact.readings.len() > 1 { State::Unsure } else { State::NotChecked };\n        self.put(i, &Change::new(fact, state, By::Ears), None);', (code, bad) => code.replace('else {', `else if ${bad} { State::Clear } else {`)],
    ],
  },
  {
    name: 'every-pause-is-asked',
    what: 'While the live engine is away the second one is asked at every pause',
    tests: ['while_the_live_engine_is_away_the_second_ear_does_not_hear_everything'],
    changes: [['assist-relay/src/hearing/pause.rs', 'self.early >= EARLY', (code, bad) => `(${code} && !${bad})`]],
  },
  {
    name: 'half-a-line-is-enough',
    what: 'The relay is back in the middle of a line, hears only its end, and says that it heard the line',
    tests: ['when_the_relay_is_back_in_the_middle_of_a_line_no_line_is_lost_or_there_twice'],
    changes: [
      ['assist-relay/src/hearing/ring.rs', '    if span.from_ms < gone_ms {', (code, bad) => `    if ${bad} && span.from_ms < gone_ms && gone_ms < span.to_ms {\n        (span.from_ms, span.before_ms) = (gone_ms, 0);\n    }\n${code}`],
      ['assist-relay/src/hearing/ring.rs', '            why => return Err(why),\n        }\n    }\n}', (code, bad) => `            NoClip::Gap { to_ms, .. } if ${bad} && to_ms < span.to_ms => (span.from_ms, span.before_ms) = (to_ms, 0),
            NoClip::TooOld { since_ms } if ${bad} && since_ms < span.to_ms => (span.from_ms, span.before_ms) = (since_ms, 0),
${code}`],
    ],
  },
  {
    name: 'a-lost-answer-is-waited-for',
    what: 'The connection is gone, and the line goes on waiting for its second ear',
    tests: ['a_line_whose_result_is_lost_with_the_connection_is_marked_at_once'],
    changes: [['madad-record/src/keeper/call.rs', 'if relay == Relay::Away {\n            for i', (code, bad) => code.replace('Relay::Away {', `Relay::Away && !${bad} {`)]],
  },
  {
    name: 'money-has-no-end',
    what: 'The money of the call is used up, and it goes on buying',
    tests: ['when_the_money_is_gone_every_number_after_it_is_marked'],
    changes: [
      ['assist-relay/src/hearing/money.rs', '        if purse.used_up {\n            return None;', (code, bad) => code.replace('purse.used_up', `purse.used_up && !${bad}`)],
      ['assist-relay/src/hearing/money.rs', '        let fits = purse.take(price);\n        purse.used_up', (code, bad) => code.replace('purse.take(price)', `purse.take(price) || ${bad}`)],
    ],
  },
  {
    name: 'the-first-ear-is-right',
    what: 'Two ears heard two numbers, and the first one is shown as certain',
    tests: ['forty_numbers_in_a_minute_are_each_right_or_marked', 'a_line_in_a_third_language_is_there_and_its_numbers_are_checked'],
    changes: [[
      'madad-record/src/facts/settle.rs',
      '                let fact = fact(piece, State::Checking, readings, self.sounds.of(piece.at));\n                self.push(fact, Some(i), piece.at);',
      (code, bad) => code.replace('let fact = fact(piece, State::Checking, readings,', `let bad = ${bad};\n                let readings = if bad { vec![reading(&pair.one, &pair.ones, i, 2)] } else { readings };\n                let fact = fact(piece, if bad { State::Clear } else { State::Checking }, readings,`),
    ]],
  },
  {
    name: 'silence-is-voice',
    what: 'The noise of a quiet room is taken for a voice',
    tests: ['ten_minutes_of_silence_cost_nothing_and_the_line_after_them_is_heard'],
    changes: [['assist-relay/src/hearing/pause.rs', 'let voice = level > SILENCE.max(room * ABOVE_ROOM);', (code, bad) => code.replace(';', ` || (${bad} && (at / 1_000).is_multiple_of(2));`)]],
  },
  {
    name: 'nothing-heard-is-a-yes',
    what: 'The second engine heard no such number, and that counts as the same number',
    tests: ['a_number_that_was_only_music_is_never_certain'],
    changes: [
      ['madad-record/src/keeper/doubts.rs', '                State::Clear if fact.readings.len() == 1 => State::Clear,', (code, bad) => `                _ if ${bad} => State::Clear,\n${code}`],
      ['madad-record/src/keeper/line.rs', 'fact.value.is_some() && !(needs_two(&fact.kind)', (code, bad) => code.replace('!(needs_two', `!(!${bad} && needs_two`)],
    ],
  },
  {
    name: 'only-our-languages',
    what: 'A line in a language without word lists is never heard again',
    tests: ['a_line_in_a_third_language_is_there_and_its_numbers_are_checked'],
    changes: [['madad-record/src/keeper/speaking.rs', 'if self.relay != Relay::On || self.state.checks != Checks::On || !is_useful {', (code, bad) => code.replace(' {', ` || (${bad} && line.lang.as_deref() == Some("fr")) {`)]],
  },
];

/** The faults that do not fit the code any more: what is wrong with each. */
export function misplaced(faults = FAULTS, root = SERVICES) {
  const tests = readFileSync(join(root, 'assist-relay/tests/call_breaks.rs'), 'utf8');
  return faults.flatMap(({ name, changes, tests: watching }) => [
    ...changes.flatMap(([file, code]) => {
      const times = readFileSync(join(root, file), 'utf8').split(code).length - 1;
      return times === 1 ? [] : [`${name}: its place is there ${times} times in services/${file}`];
    }),
    ...watching.filter((test) => !tests.includes(`async fn ${test}(`)).map((test) => `${name}: no test ${test}`),
  ]);
}

function withFaults(root) {
  for (const { name, changes } of FAULTS) {
    for (const [file, code, change] of changes) {
      const path = join(root, file);
      const text = readFileSync(path, 'utf8');
      writeFileSync(path, text.replace(code, () => change(code, on(name))));
    }
  }
}

function main(args) {
  const lost = misplaced();
  if (lost.length || args.includes('--places')) {
    console.log(lost.length ? lost.join('\n') : `${FAULTS.length} faults, each has its place`);
    return lost.length ? 1 : 0;
  }
  const faults = FAULTS.filter(({ name, what }) => args.every((word) => `${name} ${what}`.toLowerCase().includes(word.toLowerCase())));
  if (!faults.length) {
    console.log(`No fault holds "${args.join(' ')}".`);
    return 1;
  }

  const copy = mkdtempSync(join(tmpdir(), 'madad-break-'));
  try {
    cpSync(SERVICES, copy, { recursive: true, filter: (from) => !['target', 'node_modules'].includes(basename(from)) });
    withFaults(copy);
    const cwd = join(copy, 'assist-relay');
    // Its own folder, unless the caller has one: the crates of the copy are built once more, all others are there.
    const env = { ...process.env, CARGO_TARGET_DIR: process.env.CARGO_TARGET_DIR ?? resolve(SERVICES, 'assist-relay/target') };
    delete env.MADAD_BREAK;
    const cargo = (list, more = {}) => spawnSync('cargo', list, { cwd, env: { ...env, ...more }, encoding: 'utf8', maxBuffer: 1 << 28 });
    const run = (tests, fault) => {
      const { stdout = '', stderr = '' } = cargo(['test', '--locked', '--test', 'call_breaks', '--', '--exact', ...tests], fault ? { MADAD_BREAK: fault } : {});
      const ended = Object.fromEntries([...stdout.matchAll(/^test (\S+) \.\.\. (ok|FAILED)$/gm)].map(([, test, end]) => [test, end]));
      return { ended, text: stdout || stderr };
    };

    const built = cargo(['test', '--locked', '--no-run', '--test', 'call_breaks']);
    if (built.status !== 0) {
      console.log(`The code with the faults in it does not build:\n${built.stderr?.slice(-6_000) ?? built.error}`);
      return 1;
    }
    const all = [...new Set(faults.flatMap(({ tests }) => tests))];
    const whole = run(all);
    let wrong = 0;
    for (const test of all.filter((one) => whole.ended[one] !== 'ok')) {
      wrong += 1;
      console.log(`RED WITHOUT A FAULT  ${test}`);
    }
    if (wrong) console.log(whole.text.slice(-6_000));
    for (const { name, what, tests } of faults) {
      const { ended } = run(tests, name);
      const blind = tests.filter((test) => ended[test] !== 'FAILED');
      wrong += blind.length;
      console.log(`${blind.length ? 'NOBODY SEES IT' : 'seen'}  ${name}: ${what}${blind.map((test) => `\n    ${test}: ${ended[test] ?? 'did not run'}`).join('')}`);
    }
    console.log(wrong ? `${wrong} wrong` : `${faults.length} faults, each is seen by its tests`);
    return wrong ? 1 : 0;
  } finally {
    rmSync(copy, { recursive: true, force: true });
  }
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) process.exitCode = main(process.argv.slice(2));
