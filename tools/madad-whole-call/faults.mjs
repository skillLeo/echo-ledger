// One thing goes wrong in the call of ten lines. The captions go on in every one of them, and a number that only one ear has
// heard never looks like a checked one.
//
//   happens   [ms of the call, what is done to the machine then]
//   mutes     our user is muted from one moment to another
//   stays     lines that our user says then: they are in the recording and nowhere else
//   ends_as   how the number of a line stands at the end, for the lines whose second ear is away; every other line has to
//             come as in the whole call
//   one_ear   lines that the second ear cannot hear in time; every other one has to be heard by two ears
//   lost      lines that were said while the live engine was away
//   late      lines whose first words were said then
//   open      lines that the live engine had not finished when it went away: they end there, up to a second later
//   starts    so often the live streams start

/** Before the first word is said. */
const FROM_THE_START = 0;
const SECOND_EAR = 'groq-whisper';
const EVERY_LINE = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];

/** From the line `ears_away_from` on no company hears a line of the call again. */
export const earsAway = ({ ears, ears_away_from, lines, pause_ms }) => (ears_away_from
  ? [[lines[ears_away_from - 1].start_ms - pause_ms / 2, ({ companies }) => ears.forEach((engine) => companies.fail(engine, 'down'))]] : []);

export const FAULTS = {
  none: { says: 'nothing goes wrong' },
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
  },
  'soniox-away': {
    says: 'the live engine is away for 5 s, while line 3 is said',
    happens: [[8_300, ({ toSoniox }) => toSoniox.pull()], [13_200, ({ toSoniox }) => toSoniox.mend()]],
    lost: [3],
    late: [4],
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
    says: 'the office switches Madad in calls off when this one begins, so its checks end within 20 s',
    happens: [[FROM_THE_START, (machine) => machine.switchOff()]],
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
    happens: [[12_400, (machine) => machine.sleep(60_000)]],
    lost: [4],
    late: [5],
    open: [3],
    starts: 2,
  },
};
