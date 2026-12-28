// The check of the call "added-name" finds a name that is not known, one that nobody added yet, and a line that was written anew.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readCall } from './call.mjs';
import { knownOf } from './checks.mjs';

const call = readCall('added-name');
const fact = (value) => ({ kind: 'name', value, ref: `n-${value}`, state: 'clear' });
/** Every line as it should end, and `change` says what is another way in one of them. */
const times = (n, change) => ({
  said: call.lines.map((line) => ({ line, row: { line: { shown: { text: line.text }, facts: (line.known ?? []).map(fact), ...(line.n === n && change) } } })),
});

test('our user adds a name after two of the lines, as it is written right', () => {
  assert.deepEqual(call.commands.map(({ command, name }) => [command, name]), [['name.add', 'Zentrix'], ['name.add', 'Orbitalis']]);
});

test('a call in which the added names are known is good', () => assert.deepEqual(knownOf(times()), []));

test('a name that is not known afterwards is a fault, and so is one without the mark of a checked fact', () => {
  assert.deepEqual(knownOf(times(3, { facts: [] })), ['line 3 knows no name, and not Zentrix']);
  assert.deepEqual(knownOf(times(3, { facts: [{ ...fact('Zentrix'), state: 'ask' }] })), ['line 3 knows no name, and not Zentrix']);
});

test('a name that nobody has added yet, and a line that was written anew, are faults', () => {
  assert.deepEqual(knownOf(times(1, { facts: [fact('Zentrix')] })), ['line 1 knows Zentrix, and not none']);
  assert.deepEqual(knownOf(times(1, { shown: { text: 'We talked to Zentrix about the boxes.' } })), ['line 1 says "We talked to Zentrix about the boxes." at the end']);
});
