// The second ear says how long to wait: which lines may go out then, and how the others are counted.

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { waitOf } from './checks.mjs';

const clip = (n, ms) => ({ line: { n }, ms });
/** Ten lines, of which the first and the seventh go out. The relay counts the other eight as held back, without a sound. */
const good = { asked: [1, 7], clips: [clip(1, 3_000), clip(7, 1_920)], lines: 10, tries: 10, held: 8, sound_ms: 4_920 };

test('two lines go out, and eight are held back', () => assert.deepEqual(waitOf(good), { clips: [], numbers: [] }));

for (const [name, wrong, clips, numbers] of [
  ['a line that goes out all the same', { clips: [...good.clips, clip(2, 2_700)], held: 7, sound_ms: 7_620 }, ['line 2 went out while the second ear says to wait'], []],
  ['a line that nobody asks about when the wait is over', { clips: [clip(1, 3_000)], held: 9, sound_ms: 3_000 }, ['nobody asked about line 7'], []],
  ['a clip that is counted two times', { tries: 11 }, [], ['11 tries for 2 clips and 8 lines that were held back', '11 tries for 10 lines']],
  ['a line that is in no number', { tries: 9, held: 7 }, [], ['9 tries for 10 lines']],
  ['the sound of a line that never went out', { sound_ms: 7_620 }, [], ['7620 ms of sound were counted, and 4920 ms went out']],
]) test(`found: ${name}`, () => assert.deepEqual(waitOf({ ...good, ...wrong }), { clips, numbers }));
