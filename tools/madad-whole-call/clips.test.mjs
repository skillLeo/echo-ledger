import assert from 'node:assert/strict';
import test from 'node:test';

import { readCall } from './call.mjs';
import { startsOf, stoodStill, withoutPieces } from './checks.mjs';
import { ALL_FAULTS, FAULTS } from './faults.mjs';

const [first, third, fifth] = [
  { n: 3, loudness: 3_000, start_ms: 9_200, end_ms: 11_700 },
  { n: 13, loudness: 3_000, start_ms: 40_500, end_ms: 43_000 },
  { n: 15, loudness: 5_000, start_ms: 48_100, end_ms: 49_900 },
];
const lines = [first, third, fifth];
const left = (clips, pieces) => withoutPieces(clips.map(([line, ms]) => ({ line, ms })), pieces, lines).map(({ ms }) => ms);

test('of a line that a break cut the piece and the rest are asked for', () => {
  assert.deepEqual(left([[third, 2_700], [third, 1_020]], [{ start_ms: 40_500, ms: 2_100 }]), []);
  assert.deepEqual(left([[fifth, 1_200]], [{ start_ms: 48_100, ms: 600 }]), []);
  assert.deepEqual(left([[first, 1_020]], [{ start_ms: 40_500, ms: 2_100 }]), [], 'the clip only knows how loud its line is');
});

test('each of the two once, with its own length and of its own line', () => {
  const piece = [{ start_ms: 40_500, ms: 2_100 }];
  assert.deepEqual(left([[third, 1_020], [third, 1_020]], piece), [1_020], 'a second time');
  assert.deepEqual(left([[third, 300], [third, 1_500]], piece), [300, 1_500], 'neither the piece nor the rest');
  assert.deepEqual(left([[fifth, 1_020], [undefined, 1_020]], piece), [1_020, 1_020], 'another line, and none at all');
  assert.deepEqual(left([[third, 1_020]], []), [1_020], 'nothing broke');
});

test('a line that was whole when it broke has no rest', () => {
  assert.deepEqual(left([[third, 400]], [{ start_ms: 40_500, ms: 2_500 }]), [400]);
});

test('three hours are played only by hand, and have a change of streams every quarter of an hour', () => {
  assert.ok(!ALL_FAULTS.includes('change-three-hours') && ALL_FAULTS.includes('change-usual') && ALL_FAULTS.length === Object.keys(FAULTS).length - 1);
  const { rounds, grant_s, starts } = FAULTS['change-three-hours'];
  const { duration_ms, lines } = readCall('changes', { rounds, grant_s });
  // The app asks for the next stream 880 s after one has opened (`stt/handover.rs`). Slower by 10 s at each change, there are as many.
  for (const every_s of [880, 890]) assert.equal(1 + Math.floor(duration_ms / 1000 / every_s), starts);
  assert.ok(duration_ms > 175 * 60_000 && duration_ms < 180 * 60_000, `${duration_ms / 60_000} minutes`);
  assert.equal(lines.at(-1).n, lines.length);
  assert.equal(startsOf(duration_ms), starts);
});

test('a call with the usual grants has a stream for every quarter of an hour, and no more', () => {
  assert.deepEqual([46_000, 870_000, 1_208_000, 4_190_000, 10_814_000].map(startsOf), [1, 1, 2, 5, 13]);
});

test('the table says when the computer held the app up, and for how long', () => {
  assert.equal(stoodStill([[47_500, 1_000], [60_020, 480]]), 'the app stood still for 1.00 s at second 47.50, for 0.48 s at second 60.02');
  assert.equal(stoodStill([]), 'the app never stood still');
  assert.equal(stoodStill(undefined), 'this program does not say whether it stood still', 'an older one');
});
