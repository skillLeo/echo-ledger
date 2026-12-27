import assert from 'node:assert/strict';
import test from 'node:test';

import { stoodStill } from './checks.mjs';

test('the table says when the computer held the app up, and for how long', () => {
  assert.equal(stoodStill([[47_500, 1_000], [60_020, 480]]), 'the app stood still for 1.00 s at second 47.50, for 0.48 s at second 60.02');
  assert.equal(stoodStill([]), 'the app never stood still');
  assert.equal(stoodStill(undefined), 'this program does not say whether it stood still', 'an older one');
});
