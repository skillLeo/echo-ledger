// The redesigned Projects panel's decisions (resources/js/projects-panel-core.cjs), the desktop's rules.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const core = createRequire(import.meta.url)('../../resources/js/projects-panel-core.cjs');

test('keeps the open projects as a list of ids, nothing else', () => {
    assert.deepEqual(core.readOpen('["a","b"]'), ['a', 'b']);
    assert.deepEqual(core.readOpen('[1,"a",null,""]'), ['a']);
    assert.deepEqual(core.readOpen('{"a":1}'), []);
    assert.deepEqual(core.readOpen('not json'), []);
    assert.deepEqual(core.readOpen(null), []);
    assert.equal(core.OPEN_KEY, 'echoledger-v2-projects-open');
});

test('a chevron opens a closed project and folds an open one', () => {
    assert.deepEqual(core.toggleOpen(['a'], 'b'), ['a', 'b']);
    assert.deepEqual(core.toggleOpen(['a', 'b'], 'a'), ['b']);
});

test('walks the rows with the arrows, Home and End', () => {
    const at = (key, index, more = {}) => core.keyAction({ key, index, count: 5, project: true, open: false, canOpen: true, rtl: false, ...more });
    assert.deepEqual(at('ArrowDown', 1), { focus: 2 });
    assert.deepEqual(at('ArrowDown', 4), { focus: 4 });
    assert.deepEqual(at('ArrowUp', 0), { focus: 0 });
    assert.deepEqual(at('Home', 3), { focus: 0 });
    assert.deepEqual(at('End', 1), { focus: 4 });
    assert.equal(at('a', 1), null);
});

test('opens a project with the forward arrow, goes into it once open, folds it or goes back to its project', () => {
    const on = (key, more) => core.keyAction({ key, index: 1, count: 5, project: true, open: false, canOpen: true, rtl: false, ...more });
    assert.deepEqual(on('ArrowRight', {}), { toggle: true });
    assert.deepEqual(on('ArrowRight', { open: true }), { focus: 2 });
    assert.equal(on('ArrowRight', { canOpen: false }), null);
    assert.deepEqual(on('ArrowLeft', { open: true }), { toggle: true });
    assert.deepEqual(on('ArrowLeft', {}), { parent: true });
    // A recording under a project: back goes to its project, forward does nothing.
    assert.deepEqual(on('ArrowLeft', { project: false }), { parent: true });
    assert.equal(on('ArrowRight', { project: false }), null);
});

test('mirrors the arrows right to left', () => {
    const on = (key, more) => core.keyAction({ key, index: 1, count: 5, project: true, open: false, canOpen: true, rtl: true, ...more });
    assert.deepEqual(on('ArrowLeft', {}), { toggle: true });
    assert.deepEqual(on('ArrowRight', {}), { parent: true });
});

test('opens a project\'s menu from the keyboard, never a recording\'s or All projects\'', () => {
    const on = (key, more) => core.keyAction({ key, index: 1, count: 5, project: true, open: false, canOpen: true, rtl: false, shift: false, ...more });
    assert.deepEqual(on('ContextMenu', {}), { menu: true });
    assert.deepEqual(on('F10', { shift: true }), { menu: true });
    assert.equal(on('F10', {}), null);
    assert.equal(on('ContextMenu', { project: false }), null);
});

test('finds a project by any part of its name, case and accents aside', () => {
    const rows = [{ id: 'a', name: 'Café Royal' }, { id: 'b', name: 'Acme' }, { id: 'c', name: 'اسلام آباد' }];
    assert.deepEqual(core.matches(rows, 'cafe'), ['a']);
    assert.deepEqual(core.matches(rows, 'ROY'), ['a']);
    assert.deepEqual(core.matches(rows, 'آباد'), ['c']);
    assert.deepEqual(core.matches(rows, '  '), []);
});
