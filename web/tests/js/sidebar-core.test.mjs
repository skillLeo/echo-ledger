// Customize mode's decisions (resources/js/sidebar-core.cjs), without a browser:
// node --test tests/js/sidebar-core.test.mjs (Pest runs it too: tests/Feature/V2/SidebarCustomRailTest.php).
import { createRequire } from 'node:module';
import { test } from 'node:test';
import assert from 'node:assert/strict';

const require = createRequire(import.meta.url);
const core = require('../../resources/js/sidebar-core.cjs');
const ORDER = ['record', 'library', 'projects', 'live', 'coach', 'ask', 'activity', 'help', 'settings', 'account'];

test('the drawn items take their new order in the slots drawn items had; the others (Coach here) keep theirs', () => {
    const drawn = ['ask', 'library', 'projects', 'live', 'activity', 'help'];
    assert.deepEqual(core.withDrawnOrder(ORDER, drawn), ['record', 'ask', 'library', 'projects', 'coach', 'live', 'activity', 'help', 'settings', 'account']);
    assert.deepEqual(core.withDrawnOrder(ORDER, ['library', 'projects', 'live', 'ask', 'activity', 'help']), ORDER);
});

test('Move up and Move down go one place and stop at the ends; a drop goes to its index', () => {
    const list = ['library', 'projects', 'ask'];
    assert.deepEqual(core.movedBy(list, 'ask', -1), ['library', 'ask', 'projects']);
    assert.deepEqual(core.movedBy(list, 'library', 1), ['projects', 'library', 'ask']);
    assert.equal(core.movedBy(list, 'library', -1), list);
    assert.equal(core.movedBy(list, 'ask', 1), list);
    assert.equal(core.movedBy(list, 'nothing', 1), list);
    assert.deepEqual(core.movedTo(list, 'ask', 0), ['ask', 'library', 'projects']);
    assert.deepEqual(core.movedTo(list, 'library', 9), ['projects', 'ask', 'library']);
});

test('the eye hides an item and shows it again', () => {
    assert.deepEqual(core.toggled([], 'activity'), ['activity']);
    assert.deepEqual(core.toggled(['activity', 'help'], 'activity'), ['help']);
});

test('Done sends the whole order and the hidden ones once, and nothing when nothing changed', () => {
    const drawn = ['library', 'projects', 'live', 'ask', 'activity', 'help'];
    assert.equal(core.change(ORDER, drawn, ['help'], ['help']), null);
    // The same hidden items in another order are no change either.
    assert.equal(core.change(ORDER, drawn, ['help', 'ask'], ['ask', 'help']), null);
    assert.deepEqual(core.change(ORDER, drawn, ['help', 'activity'], ['help']), { order: ORDER, hidden: ['help', 'activity'] });
    const moved = core.change(ORDER, core.movedBy(drawn, 'ask', -1), [], []);
    assert.deepEqual(moved.order.slice(0, 6), ['record', 'library', 'projects', 'ask', 'coach', 'live']);
});

test('a dragged item goes where the pointer is among the others, and they make room', () => {
    // The others' middles at 20, 60, 100: above the first, between, below the last.
    assert.equal(core.dropIndex([20, 60, 100], 5), 0);
    assert.equal(core.dropIndex([20, 60, 100], 70), 2);
    assert.equal(core.dropIndex([20, 60, 100], 140), 3);
    // Item 4 dragged to 1: items 1 to 3 move down one; dragged from 1 to 3: items 2 and 3 move up one.
    assert.deepEqual([0, 1, 2, 3, 4, 5].map((j) => core.shiftOf(j, 4, 1)), [0, 1, 1, 1, 0, 0]);
    assert.deepEqual([0, 1, 2, 3, 4].map((j) => core.shiftOf(j, 1, 3)), [0, 0, -1, -1, 0]);
});

test('each item says its name, whether it is shown and its place, in the console\'s words', () => {
    const words = { item: ':name, :state, :n of :total', shown: 'shown', hidden: 'hidden', moved: ':name moved to :n of :total' };
    assert.equal(core.editName(words, 'Library', false, 1, 8), 'Library, shown, 2 of 8');
    assert.equal(core.editName(words, 'Help', true, 7, 8), 'Help, hidden, 8 of 8');
    assert.equal(core.movedWords(words, 'Ask', 0, 6), 'Ask moved to 1 of 6');
});
