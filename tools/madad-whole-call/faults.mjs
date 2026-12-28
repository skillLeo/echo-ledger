// One thing goes wrong in the call of ten lines, or in a short one with two changes of the live streams (`of`). The captions go on in every one of them, and a number that only one ear has
// heard never looks like a checked one.
//
//   happens   [ms of the call, what is done to the machine then]
//   mutes     our user is muted from one moment to another
//   stays     lines that our user says then: they are in the recording and nowhere else
//   ends_as   how the number of a line stands at the end, for the lines whose second ear is away; every other line has to
//             come as in the whole call
//   one_ear   lines that the second ear cannot hear in time; every other one has to be heard by two ears
//   asked     the only lines that the second ear may be asked about, as it says how long to wait. The others are counted as lines
//             that the limit held back: nothing of them was sent, and they cost nothing
//   asleep    where the computer sleeps, and how long: the recording stands still, the time of day does not
//   late      lines that were said, or whose first words were said, while the live engine was away: the app keeps that sound, and the
//             next stream hears it, so they come later
//   open      lines that the live engine had not finished when it went away: they end there, up to a second later
//   starts    so often the live streams start
//   of        the call it happens in, when it is not the first one, and how many `rounds` of it are said
//   grant_s   how long a grant of it lasts; null for as long as the server gives it
//   ends_ms   how long it goes on after its last line
//   every_line a model translates every finished line, and that is what it writes of one
//   by        its name for the server; without it that of OpenAI. Or two names with a comma: the second model stands in for the first
//   within_ms so long the server lets a line wait for it; without it the usual 2 s
//   translator_cents so much the translator may spend in the call, and used_up the model for which that is too little from its first line on
//   stands    what stands under a line at the end then; without it what the live engine wrote
//   ends_so   how its answers end: one word of the app's counts (services/madad-record, `EveryLine`) for each line
//   stood_in  the lines for which it is the text of the second model
//   customer  the person is not on the list of our trial, as every customer: a kind of check that is off by its number has no card
//   reads     every finished text that a line has, one after the other, when the first of two models is late; without it there is one
//   alone     it is played when all others are over: it would disturb them
//   by_hand   "all" leaves it out, because it is too long for every day: it is played only when somebody names it
//
// Where a list of lines depends on the call, it is a function of it.

import { EVERY_LINE as EVERY_LINE_MODEL } from './call.mjs';

/** Before the first word is said. */
const FROM_THE_START = 0;
const SECOND_EAR = 'groq-whisper';
const EVERY_LINE = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];
const ASLEEP = { at_ms: 12_400, ms: 60_000 };

/** The lines that are said between two moments of the call. */
const said = (from_ms, until_ms) => ({ lines }) => lines.filter((line) => line.start_ms < until_ms && line.end_ms > from_ms).map(({ n }) => n);
const everyLine = ({ lines }) => lines.map(({ n }) => n);

/**
 * A change of the live streams, with grants of a minute: 40 s after a stream has opened the next one is asked for, 55 s after it
 * the sound has moved, and at 60 s it is over. The first two streams open less than a second before the first sample. When no next
 * stream came, another start follows 5 s after the end, and it hears what was said meanwhile (`stt/kept.rs`). It opens at 62.8 s
 * and asks for the next one at 102.8 s: the call goes on for 5 s after that, so there is always one.
 */
const TWO_CHANGES = { of: 'changes', rounds: 3, ends_ms: 14_000, starts: 3 };
const LIVE_ENGINE = 'soniox-live';

/** The call with a price that is wrong: four lines of the other side get a translation, two of them with a number. */
const EVERY_LINE_TOO = { of: 'wrong-price', every_line: ({ by_openai }) => by_openai };
const HAS_NUMBER = /\d/;
const ANOTHER_PRICE = ({ by_openai }) => by_openai.replace(/\d+/, '9000');
/**
 * Two models, the first one of OpenAI: the other company is asked for the cards too, and has to be well for them. The second one
 * writes `by_openai`, and the first one the words of the live engine, or what `first` says.
 */
const TWO_MODELS = (first = ({ translated }) => translated) => ({
  of: 'wrong-price', by: `${EVERY_LINE_MODEL},claude-sonnet-5-6`, every_line: (line, model) => (model === EVERY_LINE_MODEL ? first(line) : line.by_openai), stands: ({ by_openai }) => by_openai, ends_so: () => 'taken',
});

/**
 * The first of two models answers so late that the second one stands in for it. `reads` says what is finished in a line, one after the
 * other. The first one has words of its own, `by_first`: neither the live engine nor the second model writes them.
 */
const FIRST_IS_LATE = (ms, reads, first = ({ by_first }) => by_first) => ({
  ...TWO_MODELS(first),
  happens: [[FROM_THE_START, ({ companies }) => companies.fail(EVERY_LINE_MODEL, 'slow', { ms })]],
  reads,
  // Whoever read the first text may have said it already, so the line keeps it in `was` (docs/MADAD_CONTRACT.md, 1.16.0). Into Arabic
  // nothing is held against each other: other words for the same are told as well.
  tells: (line) => (reads(line).length > 1 ? reads(line)[0] : undefined),
  stands: (line) => reads(line).at(-1),
  stood_in: () => true,
});
const TAKEN_BACK = ({ by_openai, by_first }) => [by_openai, by_first];
const STAYS = ({ by_openai }) => [by_openai];
/** The second model names somebody whom nobody named: "This is fine for Khalid" instead of "for us", in one line. */
const NAMES_ANOTHER = ({ by_openai }) => by_openai.replace(' لنا.', ' لخالد.');

/** From the line `ears_away_from` on no company hears a line of the call again. */
export const earsAway = ({ ears, ears_away_from, lines, pause_ms }) => (ears_away_from
  ? [[lines[ears_away_from - 1].start_ms - pause_ms / 2, ({ companies }) => ears.forEach((engine) => companies.fail(engine, 'down'))]] : []);

export const FAULTS = {
  none: { says: 'nothing goes wrong' },
  'a-customer': {
    of: 'wrong-price',
    says: 'nothing goes wrong, and the person is a customer: the kind of check that would warn them finds too few problems, so there is no card',
    customer: true,
  },
  'every-line': {
    ...EVERY_LINE_TOO,
    says: 'nothing goes wrong, and a model of OpenAI translates every line',
    stands: ({ by_openai }) => by_openai,
    ends_so: () => 'taken',
  },
  'every-line-claude': {
    ...EVERY_LINE_TOO,
    says: 'nothing goes wrong, and a model of Anthropic translates every line',
    by: 'claude-sonnet-5-6',
    stands: ({ by_openai }) => by_openai,
    ends_so: () => 'taken',
  },
  'every-line-slow': {
    ...EVERY_LINE_TOO,
    says: 'the model that translates every line answers after 1.5 s, too late for 2 s from the last word, and the server gives it 3 s',
    within_ms: 3_000,
    happens: [[FROM_THE_START, ({ companies }) => companies.fail(EVERY_LINE_MODEL, 'slow', { ms: 1_500 })]],
    stands: ({ by_openai }) => by_openai,
    ends_so: () => 'taken',
  },
  'every-line-late': {
    ...EVERY_LINE_TOO,
    says: 'the model that translates every line answers after 4 s',
    happens: [[FROM_THE_START, ({ companies }) => companies.fail(EVERY_LINE_MODEL, 'slow', { ms: 4_000 })]],
    ends_so: () => 'late',
  },
  'every-line-down': {
    ...EVERY_LINE_TOO,
    says: 'the model that translates every line says 503',
    happens: [[FROM_THE_START, ({ companies }) => companies.fail(EVERY_LINE_MODEL, 'down')]],
    ends_so: () => 'nobody',
  },
  'every-line-wrong': {
    of: 'wrong-price',
    says: 'the model that translates every line writes another price, and it stands there with a mark',
    every_line: ANOTHER_PRICE,
    stands: ANOTHER_PRICE,
    ends_so: ({ by_openai }) => (HAS_NUMBER.test(by_openai) ? 'marked' : 'taken'),
  },
  'every-line-two': {
    ...TWO_MODELS(),
    says: 'two models translate every line, and the text of the first one stands',
    by: `claude-sonnet-5-6,${EVERY_LINE_MODEL}`,
  },
  'every-line-two-used-up': {
    // One cent is less than the highest price of one line of the dear model, so the other one has them all.
    ...TWO_MODELS(),
    says: 'the translator has one cent of its own, so the second of two models translates every line alone, and the window is told once',
    by: `claude-sonnet-5-6,${EVERY_LINE_MODEL}`,
    translator_cents: 1,
    every_line: (line, model) => (model === EVERY_LINE_MODEL ? line.by_openai : line.by_first),
    stood_in: () => true,
    used_up: 'claude-sonnet-5-6',
  },
  'every-line-two-late': {
    ...FIRST_IS_LATE(4_000, TAKEN_BACK),
    says: 'the first of two models answers after 4 s: at the end of the time the text of the second one stands, and then the first one takes its line back, once, and the line tells what stood there',
  },
  'every-line-two-corrects': {
    ...FIRST_IS_LATE(4_000, (line) => [NAMES_ANOTHER(line), line.by_first]),
    every_line: (line, model) => (model === EVERY_LINE_MODEL ? line.by_first : NAMES_ANOTHER(line)),
    says: 'the second of two models stands in with another name in one line, and the first one puts it right after 4 s: each line tells what stood there before, because nothing is held against each other into Arabic',
  },
  'every-line-two-late-wrong': {
    // A text that our check calls right never gives way to one that it does not like (services/madad-record, `late_answer`).
    ...FIRST_IS_LATE(4_000, (line) => (HAS_NUMBER.test(line.by_openai) ? STAYS : TAKEN_BACK)(line), ({ by_first }) => by_first.replace(/\d+/, '9000')),
    says: 'the first of two models answers after 4 s and writes another price: the right one of the second model stays, without a mark',
  },
  'every-line-two-too-late': {
    // The relay waits 5 s for an answer (services/assist-relay, `LATE`).
    ...FIRST_IS_LATE(7_000, STAYS),
    says: 'the first of two models would answer after 7 s, and nobody waits so long: the text of the second one stays',
  },
  'every-line-two-down': {
    ...TWO_MODELS(),
    says: 'the first of two models says 503, and the second one stands in for it',
    happens: [[FROM_THE_START, ({ companies }) => companies.fail(EVERY_LINE_MODEL, 'down')]],
    stood_in: () => true,
  },
  'every-line-two-wrong': {
    ...TWO_MODELS(ANOTHER_PRICE),
    says: 'the first of two models writes another price, and the second one stands in for it',
    stood_in: ({ by_openai }) => HAS_NUMBER.test(by_openai),
  },
  'ear2-slow': {
    says: 'the second ear answers after 3 s, all through the call',
    happens: [[FROM_THE_START, ({ companies }) => companies.fail(SECOND_EAR, 'slow', { ms: 3_000 })]],
    ends_as: { 5: ['not_checked', 'ask', 'clear'], 7: ['not_checked', 'clear'] },
    one_ear: EVERY_LINE,
  },
  'ear2-down': {
    says: 'the second ear says 503, all through the call',
    happens: [[FROM_THE_START, ({ companies }) => companies.fail(SECOND_EAR, 'down')]],
    ends_as: { 5: ['not_checked'], 7: ['not_checked'] },
    one_ear: EVERY_LINE,
  },
  'ear2-full': {
    says: 'the second ear says 429 and to wait 20 s, all through the call',
    happens: [[FROM_THE_START, ({ companies }) => companies.fail(SECOND_EAR, 'busy', { ms: 20_000 })]],
    ends_as: { 5: ['not_checked'], 7: ['not_checked'] },
    one_ear: EVERY_LINE,
    // Line 1 is over at 3.9 s and line 7 is the first one after the 20 s. Both are theirs, so nothing of our user goes out.
    asked: [1, 7],
  },
  'soniox-away': {
    says: 'the live engine is away for 5 s, while line 3 is said',
    happens: [[8_300, ({ toSoniox }) => toSoniox.pull()], [13_200, ({ toSoniox }) => toSoniox.mend()]],
    late: [3, 4],
    open: [2],
    starts: 2,
  },
  'relay-away': {
    says: 'the relay is away for 5 s, from the middle of line 5 to line 6',
    happens: [[17_500, ({ toRelay }) => toRelay.pull()], [22_500, ({ toRelay }) => toRelay.mend()]],
    ends_as: { 5: ['not_checked', 'ask', 'clear'] },
    // The app tries again after 4 s at the most, and it keeps the last 5 s of the sound.
    one_ear: [5, 6, 7],
  },
  'server-stops': {
    says: 'the office switches Madad in calls off 9 s after this one began, so its checks end within 20 s',
    // The relay asks every 15 s who must stop, whenever the call began. By 9 s a line of each side was heard again, and before
    // line 7 the checks have ended.
    happens: [[9_000, (machine) => machine.switchOff()]],
    ends_as: { 5: ['not_checked', 'ask', 'clear'], 7: ['not_checked'] },
    one_ear: EVERY_LINE,
  },
  mute: {
    says: 'our user is muted while line 4 is said',
    mutes: [{ from_ms: 12_800, until_ms: 16_000 }],
    stays: [4],
  },
  sleep: {
    says: 'the computer sleeps for 60 s between lines 3 and 4',
    happens: [[ASLEEP.at_ms, (machine) => machine.sleep(ASLEEP.ms)]],
    asleep: ASLEEP,
    late: [4, 5],
    // It is cut when the computer falls asleep, and grey. Awake again, the next stream hears the sound that the app has kept, and writes it
    // whole: its times count from then on (docs/MADAD_CONTRACT.md, words that a break held up), so two ears hear it like any other line.
    open: [3],
    starts: 2,
  },
  'change-late': {
    ...TWO_CHANGES,
    says: 'the next live stream needs 8 s to open, so the sound moves later',
    happens: [[30_000, ({ toSoniox }) => toSoniox.slow(8_000)], [60_000, ({ toSoniox }) => toSoniox.slow(0)]],
  },
  'change-too-late': {
    ...TWO_CHANGES,
    says: 'the next live stream does not open before the grant of the old one is over',
    happens: [[30_000, ({ toSoniox }) => toSoniox.slow(40_000)], [61_000, ({ toSoniox }) => toSoniox.slow(0)]],
    late: said(57_000, 72_000),
    starts: 4, // also the one that never opened
  },
  'change-refused': {
    ...TWO_CHANGES,
    says: 'the live engine refuses the next stream, once',
    happens: [[30_000, ({ companies }) => companies.fail(LIVE_ENGINE, 'busy', { times: 1 })]],
    late: said(57_000, 72_000),
  },
  'change-old-dies': {
    ...TWO_CHANGES,
    says: 'the old live stream breaks while the next one still opens',
    happens: [[30_000, ({ toSoniox }) => toSoniox.slow(8_000)], [43_000, ({ toSoniox }) => { toSoniox.slow(0); toSoniox.cut(); }]],
    late: said(41_000, 56_000),
    starts: 4, // also the one that never opened
  },
  'change-long-away': {
    of: 'changes',
    rounds: 7,
    grant_s: null,
    says: 'the live engine is away for a minute and a half, from the middle of line 13, and nearly two minutes of kept sound come at once',
    happens: [[48_900, ({ toSoniox }) => toSoniox.pull()], [140_000, ({ toSoniox }) => toSoniox.mend()]],
    // The app tries again 5, 15, 30 and 60 s after each other: the last try, at 159 s, is the first one that finds the engine. The new
    // stream needs more than a minute to hear all that was kept, so what is said meanwhile waits too.
    late: said(48_000, Infinity),
    // The relay keeps the last 80 s of the sound: what was said before that when its words come has only one ear.
    one_ear: said(48_000, 90_000),
    starts: 5, // also those that never opened
  },
  'change-usual': {
    of: 'changes',
    rounds: 31,
    grant_s: null,
    starts: 2,
    says: 'nothing goes wrong, with the usual grants of 15 minutes, over their change',
  },
  'change-three-hours': {
    of: 'changes',
    rounds: 342,
    grant_s: null,
    starts: 13,
    by_hand: true,
    says: 'nothing goes wrong for three hours, with the usual grants of 15 minutes, over twelve changes',
  },
  'change-busy': {
    ...TWO_CHANGES,
    alone: true,
    says: 'the computer is busy with something else, all through the call',
    happens: [[FROM_THE_START, (machine) => machine.load()]],
    late: everyLine,
    one_ear: everyLine,
  },
};

/** What "all" plays. */
export const ALL_FAULTS = Object.keys(FAULTS).filter((one) => !FAULTS[one].by_hand);
