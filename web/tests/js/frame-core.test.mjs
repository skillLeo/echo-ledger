// The three levels' decisions (resources/js/frame-core.cjs), without a browser:
// node --test tests/js/frame-core.test.mjs (Pest runs it too: tests/Feature/V2/NavFrameTest.php).
import { createRequire } from 'node:module';
import { test } from 'node:test';
import assert from 'node:assert/strict';

const require = createRequire(import.meta.url);
const core = require('../../resources/js/frame-core.cjs');
const origin = 'https://echoledger.test';
const page = { tagName: 'BODY' };
const key = (k, more = {}) => ({ key: k, code: '', ctrlKey: false, metaKey: false, altKey: false, shiftKey: false, defaultPrevented: false, target: page, ...more });
const frame = (more = {}) => ({ mac: true, modal: false, rail: 6, items: 9, ...more });

test('a rail icon brings you back where you left that place, and starts the place you are in over', () => {
    // Another place: where you left it (its view, filters, page), from this browser's memory.
    assert.deepEqual(core.railTarget({ key: 'library', current: 'projects', home: '/app/sessions', last: '/app/sessions?tab=unread&f[source][op]=is', origin }),
        { go: '/app/sessions?tab=unread&f[source][op]=is', reset: false });
    // Never been there, or nothing kept: its own page.
    assert.deepEqual(core.railTarget({ key: 'ask', current: 'library', home: '/app/ask', last: null, origin }), { go: '/app/ask', reset: false });
    // The place you are in: its own page, the memory dropped (clicking the selected icon resets that place).
    assert.deepEqual(core.railTarget({ key: 'library', current: 'library', home: '/app/sessions', last: '/app/sessions?tab=unread', origin }), { go: '/app/sessions', reset: true });
    // From Home (no place): where you left each one.
    assert.deepEqual(core.railTarget({ key: 'library', current: null, home: '/app/sessions', last: '/app/sessions?v=01J', origin }), { go: '/app/sessions?v=01J', reset: false });
});

test('a remembered address is only ever a page of this console', () => {
    for (const bad of ['https://elsewhere.example/app', '//elsewhere.example/app', 'javascript:alert(1)', 'app/sessions', '', null, 42]) {
        assert.equal(core.sameConsole(bad, origin), false, String(bad));
        assert.deepEqual(core.railTarget({ key: 'library', current: 'ask', home: '/app/sessions', last: bad, origin }), { go: '/app/sessions', reset: false });
    }
    assert.equal(core.sameConsole('/app/sessions?tab=unread#x', origin), true);
});

test('under the flyout width a rail icon opens its place\'s panel over the page, the same icon again closes it', () => {
    assert.equal(core.railFlyout({ narrow: true, hasPanel: true, flyout: null, key: 'library' }), 'open');
    assert.equal(core.railFlyout({ narrow: true, hasPanel: true, flyout: 'library', key: 'library' }), 'close');
    assert.equal(core.railFlyout({ narrow: true, hasPanel: true, flyout: 'library', key: 'projects' }), 'open');
    // Wide: the icon goes to the place; a place without a panel is always followed.
    assert.equal(core.railFlyout({ narrow: false, hasPanel: true, flyout: null, key: 'library' }), 'go');
    assert.equal(core.railFlyout({ narrow: true, hasPanel: false, flyout: null, key: 'home' }), 'go');
});

test('under the flyout width the place you are in starts over from its icon too (its flyout opening or closing with it)', () => {
    assert.equal(core.railFlyout({ narrow: true, hasPanel: true, flyout: null, key: 'library', current: 'library' }), 'restart');
    assert.equal(core.railFlyout({ narrow: true, hasPanel: true, flyout: 'library', key: 'library', current: 'library' }), 'restart');
    // Another place still opens its flyout; wide, the place you are in starts over as always.
    assert.equal(core.railFlyout({ narrow: true, hasPanel: true, flyout: null, key: 'projects', current: 'library' }), 'open');
    assert.equal(core.railFlyout({ narrow: false, hasPanel: true, flyout: null, key: 'library', current: 'library' }), 'go');
    // Starting over: its own page, the memory dropped (All recordings, no filter).
    assert.deepEqual(core.railTarget({ key: 'library', current: 'library', home: '/app/sessions', last: '/app/sessions?f[source][op]=is', origin }), { go: '/app/sessions', reset: true });
});

test('a closed flyout gives focus back to what opened it after Esc and ⊟, after a click outside only when focus was left nowhere', () => {
    assert.equal(core.flyoutFocusBack('escape', false), true);
    assert.equal(core.flyoutFocusBack('toggle', false), true);
    assert.equal(core.flyoutFocusBack('outside', true), true);
    // A click outside that went to a field or a button keeps it there; choosing something changes the page.
    assert.equal(core.flyoutFocusBack('outside', false), false);
    assert.equal(core.flyoutFocusBack('chosen', true), false);
});

test('after a click outside, focus counts as lost only on nothing, the body, the main or the hidden flyout', () => {
    const el = (tag, more = {}) => ({ tagName: tag.toUpperCase(), matches: (sel) => sel === tag, ...more });
    const body = el('body');
    const inside = el('a');
    const panel = { contains: (node) => node === inside };
    // Lost: focus may go back to the flyout's opener.
    assert.equal(core.focusLost(null, body, panel), true);
    assert.equal(core.focusLost(undefined, body, panel), true);
    assert.equal(core.focusLost(body, body, panel), true);
    assert.equal(core.focusLost(el('main'), body, panel), true);
    assert.equal(core.focusLost(inside, body, panel), true);
    // Kept where the click put it: audio and video controls, a frame, a script's tabindex -1, a field, a button.
    for (const kept of [el('audio'), el('video'), el('iframe'), el('div', { tabIndex: -1 }), el('input'), el('button'), el('section')]) {
        assert.equal(core.focusLost(kept, body, panel), false, kept.tagName);
    }
    // No panel (it is gone): only nothing, the body and the main are lost.
    assert.equal(core.focusLost(el('div'), body, null), false);
    assert.equal(core.focusLost(el('main'), body, null), true);
});

test('a key, a click or the focus in a dialog opened from the flyout never closes it', () => {
    const at = (selector) => ({ closest: (sel) => (sel.split(',').map((x) => x.trim()).includes(selector) ? {} : null) });
    assert.equal(core.inDialog(at('.fi-modal')), true);
    assert.equal(core.inDialog(at('[role="dialog"]')), true);
    assert.equal(core.inDialog(at('[role="alertdialog"]')), true);
    assert.equal(core.inDialog(at('main')), false);
    assert.equal(core.inDialog(null), false);
    assert.equal(core.inDialog({}), false);
});

test('the places\' memory is one person\'s in one workspace: anyone else\'s goes, and the login page forgets it all', () => {
    const mine = 'aaaaaaaaaaaa.11111111';
    assert.equal(core.memoryKey(mine, 'last', 'library'), 'el-nav:aaaaaaaaaaaa.11111111:last:library');
    assert.equal(core.memoryKey(mine, 'panel', 'projects'), 'el-nav:aaaaaaaaaaaa.11111111:panel:projects');
    const keys = [
        'el-nav:aaaaaaaaaaaa.11111111:last:library', // mine, here
        'el-nav:aaaaaaaaaaaa.22222222:last:library', // mine, in my other workspace
        'el-nav:bbbbbbbbbbbb.11111111:last:library', // someone else's, in this workspace
        'el-nav:bbbbbbbbbbbb.33333333:panel:ask', // someone else's
        'el-nav-last:library', 'el-nav-panel:library', // kept before the memory had a scope
        'filament:theme:mode', 'el-lib-filters', // not the places' memory
    ];
    assert.deepEqual(core.staleMemory(keys, mine), ['el-nav:bbbbbbbbbbbb.11111111:last:library', 'el-nav:bbbbbbbbbbbb.33333333:panel:ask', 'el-nav-last:library', 'el-nav-panel:library']);
    assert.deepEqual(core.allMemory(keys), keys.slice(0, 6));
});

test('Alt+digit in a field does nothing: no panel item opens, whichever field or editor has the focus', () => {
    for (const field of [{ tagName: 'INPUT' }, { tagName: 'input' }, { tagName: 'TEXTAREA' }, { tagName: 'SELECT' }, { field: true }, { editable: true }, { tagName: 'DIV', isContentEditable: true }]) {
        for (let n = 1; n <= 9; n++) {
            assert.equal(core.frameKey(key(String(n), { altKey: true, code: 'Digit' + n, target: field }), frame()), null, `${JSON.stringify(field)} Alt+${n}`);
            assert.equal(core.frameKey(key(String(n), { altKey: true, code: 'Numpad' + n, target: field }), frame()), null, `${JSON.stringify(field)} Alt+Numpad${n}`);
        }
    }
    // Out of a field the same keys open the panel's items.
    assert.deepEqual(core.frameKey(key('1', { altKey: true, code: 'Digit1' }), frame()), { do: 'item', at: 0 });
});

test('each place\'s panel stays as it was left there: open unless folded, never on Home', () => {
    assert.equal(core.panelOpen(null, true), true);
    assert.equal(core.panelOpen('open', true), true);
    assert.equal(core.panelOpen('closed', true), false);
    assert.equal(core.panelOpen(null, false), false);
});

test('⌘1…⌘6 open the rail\'s places (Ctrl off a Mac), and only those there are', () => {
    assert.deepEqual(core.frameKey(key('1', { metaKey: true, code: 'Digit1' }), frame()), { do: 'rail', at: 0 });
    assert.deepEqual(core.frameKey(key('6', { metaKey: true, code: 'Digit6' }), frame()), { do: 'rail', at: 5 });
    assert.deepEqual(core.frameKey(key('3', { ctrlKey: true, code: 'Digit3' }), frame({ mac: false })), { do: 'rail', at: 2 });
    // Seven and up are not the rail's; a rail with fewer places answers fewer.
    assert.equal(core.frameKey(key('7', { metaKey: true, code: 'Digit7' }), frame()), null);
    assert.equal(core.frameKey(key('5', { metaKey: true, code: 'Digit5' }), frame({ rail: 4 })), null);
    // The other platform's modifier is the browser's.
    assert.equal(core.frameKey(key('1', { ctrlKey: true, code: 'Digit1' }), frame()), null);
    assert.equal(core.frameKey(key('1', { metaKey: true, code: 'Digit1' }), frame({ mac: false })), null);
});

test('⌘1…⌘6 (Ctrl off a Mac) do nothing while a field or an editor has the focus: what was typed stays', () => {
    const fields = [{ tagName: 'INPUT' }, { tagName: 'input' }, { tagName: 'TEXTAREA' }, { tagName: 'SELECT' }, { field: true }, { editable: true }, { tagName: 'DIV', isContentEditable: true }];
    for (const field of fields) {
        for (let n = 1; n <= 6; n++) {
            assert.equal(core.frameKey(key(String(n), { metaKey: true, code: 'Digit' + n, target: field }), frame()), null, `${JSON.stringify(field)} ⌘${n}`);
            assert.equal(core.frameKey(key(String(n), { ctrlKey: true, code: 'Digit' + n, target: field }), frame({ mac: false })), null, `${JSON.stringify(field)} Ctrl+${n}`);
            assert.equal(core.frameKey(key(String(n), { ctrlKey: true, code: 'Numpad' + n, target: field }), frame({ mac: false })), null, `${JSON.stringify(field)} Ctrl+Numpad${n}`);
        }
        // ⌘\ still hides or shows the panel from there.
        assert.deepEqual(core.frameKey(key('\\', { metaKey: true, code: 'Backslash', target: field }), frame()), { do: 'panel' }, `${JSON.stringify(field)} ⌘\\`);
    }
    // Out of a field the same keys open the places.
    assert.deepEqual(core.frameKey(key('2', { ctrlKey: true, code: 'Digit2' }), frame({ mac: false })), { do: 'rail', at: 1 });
});

test('DES-07: Setup & health is a group of Settings, no item of the rail: its pages are Settings\', with its keys, its icon and its panel', () => {
    // ⌘1…⌘6 are the rail's six places, Settings the sixth; there is no seventh (no Setup of its own).
    assert.deepEqual(core.frameKey(key('6', { metaKey: true, code: 'Digit6' }), frame({ place: 'settings' })), { do: 'rail', at: 5 });
    assert.equal(core.frameKey(key('7', { metaKey: true, code: 'Digit7' }), frame({ place: 'settings' })), null);
    // On Devices or Get the apps the place is Settings: ⌘, is taken there and does nothing.
    assert.deepEqual(core.frameKey(key(',', { metaKey: true, code: 'Comma' }), frame({ place: 'settings' })), { do: 'none' });
    // Settings' icon brings you back to Devices when you left Settings there, and starts Settings over from it.
    assert.deepEqual(core.railTarget({ key: 'settings', current: 'library', home: '/app/settings', last: '/app/settings/devices', origin }),
        { go: '/app/settings/devices', reset: false });
    assert.deepEqual(core.railTarget({ key: 'settings', current: 'settings', home: '/app/settings', last: '/app/get-the-apps', origin }),
        { go: '/app/settings', reset: true });
    // Settings' panel stays beside them as it was left (no place without a panel any more), and folds as any other.
    assert.equal(core.panelOpen(null, true), true);
    assert.deepEqual(core.rowToggle({ mode: 'dock', hasPanel: true, open: false, flyout: null, place: 'settings' }), { show: true, expanded: null });
    assert.equal(core.railFlyout({ narrow: true, hasPanel: true, flyout: null, key: 'settings', current: 'settings' }), 'restart');
});

test('Alt+1…9 open the panel\'s first nine (saved views keep these), never in a field, where Alt types letters', () => {
    assert.deepEqual(core.frameKey(key('¡', { altKey: true, code: 'Digit1' }), frame()), { do: 'item', at: 0 });
    assert.deepEqual(core.frameKey(key('ª', { altKey: true, code: 'Digit9' }), frame()), { do: 'item', at: 8 });
    assert.equal(core.frameKey(key('™', { altKey: true, code: 'Digit2' }), frame({ items: 1 })), null);
    for (const field of [{ tagName: 'INPUT' }, { tagName: 'TEXTAREA' }, { tagName: 'SELECT' }, { field: true }, { editable: true }]) {
        assert.equal(core.frameKey(key('¡', { altKey: true, code: 'Digit1', target: field }), frame()), null);
    }
});

test('⌘\\ hides or shows the panel, also from a field; nothing over a dialog, with Shift, or when already taken', () => {
    assert.deepEqual(core.frameKey(key('\\', { metaKey: true, code: 'Backslash' }), frame()), { do: 'panel' });
    assert.deepEqual(core.frameKey(key('\\', { ctrlKey: true, code: 'Backslash', target: { tagName: 'INPUT' } }), frame({ mac: false })), { do: 'panel' });
    assert.equal(core.frameKey(key('\\', { metaKey: true, code: 'Backslash' }), frame({ modal: true })), null);
    assert.equal(core.frameKey(key('|', { metaKey: true, shiftKey: true, code: 'Backslash' }), frame()), null);
    assert.equal(core.frameKey(key('\\', { metaKey: true, code: 'Backslash', defaultPrevented: true }), frame()), null);
    // A plain digit or backslash is the page's.
    assert.equal(core.frameKey(key('1', { code: 'Digit1' }), frame()), null);
    assert.equal(core.frameKey(key('\\', { code: 'Backslash' }), frame()), null);
});

test('⌘, opens Settings (Ctrl+, off a Mac), as the apps\' Settings… does; in Settings already it does nothing', () => {
    assert.deepEqual(core.frameKey(key(',', { metaKey: true, code: 'Comma' }), frame()), { do: 'settings' });
    assert.deepEqual(core.frameKey(key(',', { ctrlKey: true, code: 'Comma' }), frame({ mac: false })), { do: 'settings' });
    // Not from a field or an editor: it leaves the page, and what was typed would be lost.
    for (const field of [{ tagName: 'INPUT' }, { tagName: 'TEXTAREA' }, { tagName: 'SELECT' }, { field: true }, { editable: true }, { tagName: 'DIV', isContentEditable: true }]) {
        assert.equal(core.frameKey(key(',', { metaKey: true, code: 'Comma', target: field }), frame()), null, JSON.stringify(field));
        assert.equal(core.frameKey(key(',', { ctrlKey: true, code: 'Comma', target: field }), frame({ mac: false })), null, JSON.stringify(field));
    }
    // Not over a dialog, not with Shift or Alt held, not once taken.
    assert.equal(core.frameKey(key(',', { metaKey: true, code: 'Comma' }), frame({ modal: true })), null);
    assert.equal(core.frameKey(key('<', { metaKey: true, shiftKey: true, code: 'Comma' }), frame()), null);
    assert.equal(core.frameKey(key('≤', { metaKey: true, altKey: true, code: 'Comma' }), frame()), null);
    assert.equal(core.frameKey(key(',', { metaKey: true, code: 'Comma', defaultPrevented: true }), frame()), null);
    // The other platform's modifier is the browser's: Ctrl+, on a Mac, ⌘ (the Windows key) off one.
    assert.equal(core.frameKey(key(',', { ctrlKey: true, code: 'Comma' }), frame()), null);
    assert.equal(core.frameKey(key(',', { metaKey: true, code: 'Comma' }), frame({ mac: false })), null);
    // In Settings already: taken, and nothing happens, so the open group and what was typed stay.
    assert.deepEqual(core.frameKey(key(',', { metaKey: true, code: 'Comma' }), frame({ place: 'settings' })), { do: 'none' });
    assert.deepEqual(core.frameKey(key(',', { metaKey: true, code: 'Comma' }), frame({ place: 'library' })), { do: 'settings' });
    // A plain comma is the page's.
    assert.equal(core.frameKey(key(',', { code: 'Comma' }), frame()), null);
});

test('UX-03: a panel\'s width stays in its range, and a drag let go below 160 px closes it', () => {
    // The place's panel: 200 to 360 px.
    assert.equal(core.clampWidth(150, 200, 360), 200);
    assert.equal(core.clampWidth(400, 200, 360), 360);
    assert.equal(core.clampWidth(287.6, 200, 360), 288);
    assert.deepEqual(core.dragEnd(300, 200, 360, 160), { width: 300 });
    assert.deepEqual(core.dragEnd(180, 200, 360, 160), { width: 200 });
    assert.deepEqual(core.dragEnd(160, 200, 360, 160), { width: 200 });
    assert.deepEqual(core.dragEnd(159, 200, 360, 160), { close: true });
    assert.deepEqual(core.dragEnd(-40, 200, 360, 160), { close: true });
    assert.deepEqual(core.dragEnd(900, 200, 360, 160), { width: 360 });
    // The filters: 280 to 420 px, closing below 160 too; with no closing width a drag only ever clamps.
    assert.deepEqual(core.dragEnd(250, 280, 420, 160), { width: 280 });
    assert.deepEqual(core.dragEnd(120, 280, 420, 160), { close: true });
    assert.deepEqual(core.dragEnd(120, 280, 420), { width: 280 });
});

test('UX-03: dragging widens the panel the way its edge faces, mirrored right to left', () => {
    // The place's panel (its end edge): to the right widens it left to right, to the left right to left.
    assert.equal(core.outward(false, 'end'), 1);
    assert.equal(core.outward(true, 'end'), -1);
    assert.equal(core.dragWidth(240, 500, 540, false, 'end'), 280);
    assert.equal(core.dragWidth(240, 500, 540, true, 'end'), 200);
    // The filters, at the page's end (their start edge): to the left widens them left to right, to the right in Urdu.
    assert.equal(core.outward(false, 'start'), -1);
    assert.equal(core.outward(true, 'start'), 1);
    assert.equal(core.dragWidth(320, 900, 860, false, 'start'), 360);
    assert.equal(core.dragWidth(320, 300, 340, true, 'start'), 360);
});

test('UX-03: the edge\'s keys move it 8 px, 32 px with Shift, mirrored right to left; Home, End and Enter', () => {
    const edge = (k, more = {}) => ({ key: k, shiftKey: false, ctrlKey: false, metaKey: false, altKey: false, ...more });
    const panel = (more = {}) => ({ width: 240, min: 200, max: 360, rtl: false, side: 'end', ...more });
    assert.equal(core.stepOf(false), 8);
    assert.equal(core.stepOf(true), 32);
    // Left to right: → widens the place's panel, ← narrows it.
    assert.deepEqual(core.edgeKey(edge('ArrowRight'), panel()), { width: 248 });
    assert.deepEqual(core.edgeKey(edge('ArrowLeft'), panel()), { width: 232 });
    assert.deepEqual(core.edgeKey(edge('ArrowRight', { shiftKey: true }), panel()), { width: 272 });
    assert.deepEqual(core.edgeKey(edge('ArrowLeft', { shiftKey: true }), panel()), { width: 208 });
    // Right to left (Urdu) the panel is on the right: ← widens it, → narrows it.
    assert.deepEqual(core.edgeKey(edge('ArrowLeft'), panel({ rtl: true })), { width: 248 });
    assert.deepEqual(core.edgeKey(edge('ArrowRight'), panel({ rtl: true })), { width: 232 });
    assert.deepEqual(core.edgeKey(edge('ArrowLeft', { shiftKey: true }), panel({ rtl: true })), { width: 272 });
    // Never past the ends: a step stops at 200 or 360 (the keys never close the panel).
    assert.deepEqual(core.edgeKey(edge('ArrowLeft', { shiftKey: true }), panel({ width: 210 })), { width: 200 });
    assert.deepEqual(core.edgeKey(edge('ArrowRight', { shiftKey: true }), panel({ width: 350 })), { width: 360 });
    assert.deepEqual(core.edgeKey(edge('Home'), panel()), { width: 200 });
    assert.deepEqual(core.edgeKey(edge('End'), panel()), { width: 360 });
    assert.deepEqual(core.edgeKey(edge('Enter'), panel()), { reset: true });
    // The filters' start edge: ← widens them left to right, → in Urdu.
    const filters = (more = {}) => ({ width: 320, min: 280, max: 420, rtl: false, side: 'start', ...more });
    assert.deepEqual(core.edgeKey(edge('ArrowLeft'), filters()), { width: 328 });
    assert.deepEqual(core.edgeKey(edge('ArrowRight'), filters()), { width: 312 });
    assert.deepEqual(core.edgeKey(edge('ArrowRight'), filters({ rtl: true })), { width: 328 });
    // With ⌘, Ctrl or Alt, and any other key, they are someone else's.
    for (const more of [{ metaKey: true }, { ctrlKey: true }, { altKey: true }]) {
        assert.equal(core.edgeKey(edge('ArrowRight', more), panel()), null, JSON.stringify(more));
    }
    for (const other of ['ArrowUp', 'ArrowDown', ' ', 'Escape', 'Tab', 'a']) {
        assert.equal(core.edgeKey(edge(other), panel()), null, other);
    }
});

test('UX-03: a kept width counts only when it is a whole number in range, else the usual width', () => {
    assert.equal(core.keptWidth('300', 200, 360), 300);
    assert.equal(core.keptWidth('200', 200, 360), 200);
    assert.equal(core.keptWidth('360', 200, 360), 360);
    for (const bad of [null, undefined, '', '199', '361', '300.5', '-240', ' 240', '240px', 'NaN', 300]) {
        assert.equal(core.keptWidth(bad, 200, 360), null, String(bad));
    }
    // Each place's width is kept with the rest of that place's memory (one person, one workspace), and forgotten with it.
    const mine = 'aaaaaaaaaaaa.11111111';
    assert.equal(core.memoryKey(mine, 'width', 'library'), 'el-nav:aaaaaaaaaaaa.11111111:width:library');
    assert.deepEqual(core.staleMemory(['el-nav:bbbbbbbbbbbb.11111111:width:library', core.memoryKey(mine, 'width', 'ask')], mine), ['el-nav:bbbbbbbbbbbb.11111111:width:library']);
    // The Library's filters keep theirs the same way (the place 'filters'); the one width kept for everyone before goes.
    const filters = core.memoryKey(mine, 'width', 'filters');
    assert.equal(filters, 'el-nav:aaaaaaaaaaaa.11111111:width:filters');
    assert.deepEqual(core.staleMemory([filters, 'el-nav:aaaaaaaaaaaa.22222222:width:filters', 'el-nav:bbbbbbbbbbbb.11111111:width:filters', 'el-lib-filters-width', 'el-lib-filters'], mine),
        ['el-nav:bbbbbbbbbbbb.11111111:width:filters', 'el-lib-filters-width']);
    assert.deepEqual(core.allMemory([core.memoryKey(mine, 'width', 'ask'), filters, 'el-lib-filters-width', 'el-lib-filters']),
        [core.memoryKey(mine, 'width', 'ask'), filters, 'el-lib-filters-width']);
});

test('UX-02: docked from 1200 px, a flyout from 760 to 1199 px unless pinned there, the drawer below 760 px', () => {
    assert.equal(core.DOCK_FROM, 1200);
    assert.equal(core.RAIL_FROM, 760);
    for (const width of [1200, 1280, 1440, 2560]) {
        assert.equal(core.panelMode(width, { pinned: false }), 'dock', String(width));
        assert.equal(core.panelMode(width, { pinned: true }), 'dock', String(width));
        assert.equal(core.smallWindow(width), false, String(width));
    }
    for (const width of [760, 900, 1023, 1024, 1100, 1199]) {
        assert.equal(core.panelMode(width, { pinned: false }), 'flyout', String(width));
        // Pinned in a small window: beside the page.
        assert.equal(core.panelMode(width, { pinned: true }), 'dock', String(width));
        assert.equal(core.smallWindow(width), true, String(width));
    }
    for (const width of [390, 720, 759]) {
        assert.equal(core.panelMode(width, { pinned: false }), 'drawer', String(width));
        assert.equal(core.panelMode(width, { pinned: true }), 'drawer', String(width));
        assert.equal(core.smallWindow(width), false, String(width));
    }
});

test('UX-02: the top bar\'s ⊟ shows while the panel is off the screen, and in a small window says whether its flyout is open', () => {
    const at = (more) => core.rowToggle({ mode: 'dock', hasPanel: true, open: true, flyout: null, place: 'library', ...more });
    // Docked: only while hidden; it says nothing of being expanded (it shows the panel beside the page).
    assert.deepEqual(at({}), { show: false, expanded: null });
    assert.deepEqual(at({ open: false }), { show: true, expanded: null });
    // A flyout: always, expanded while the place's own flyout is open.
    assert.deepEqual(at({ mode: 'flyout', open: false }), { show: true, expanded: false });
    assert.deepEqual(at({ mode: 'flyout', open: false, flyout: 'library' }), { show: true, expanded: true });
    assert.deepEqual(at({ mode: 'flyout', open: false, flyout: 'projects' }), { show: true, expanded: false });
    // The phone's drawer has the menu button; Home has no panel.
    assert.deepEqual(at({ mode: 'drawer', open: false }), { show: false, expanded: null });
    assert.deepEqual(at({ hasPanel: false, open: false }), { show: false, expanded: null });
    assert.deepEqual(at({ hasPanel: false, mode: 'flyout' }), { show: false, expanded: null });
});

test('UX-02: ⌃⌘S hides or shows the panel on a Mac with the flyouts on, from a field too; never elsewhere', () => {
    const on = frame({ flyouts: true });
    assert.deepEqual(core.frameKey(key('s', { metaKey: true, ctrlKey: true, code: 'KeyS' }), on), { do: 'panel' });
    assert.deepEqual(core.frameKey(key('s', { metaKey: true, ctrlKey: true, code: 'KeyS', target: { tagName: 'INPUT' } }), on), { do: 'panel' });
    // Another layout's letter at the S key.
    assert.deepEqual(core.frameKey(key('س', { metaKey: true, ctrlKey: true, code: 'KeyS' }), on), { do: 'panel' });
    // Without the flyouts, off a Mac, with Alt or Shift, over a dialog, or taken already: not the frame's.
    assert.equal(core.frameKey(key('s', { metaKey: true, ctrlKey: true, code: 'KeyS' }), frame()), null);
    assert.equal(core.frameKey(key('s', { metaKey: true, ctrlKey: true, code: 'KeyS' }), frame({ flyouts: true, mac: false })), null);
    assert.equal(core.frameKey(key('s', { metaKey: true, ctrlKey: true, altKey: true, code: 'KeyS' }), on), null);
    assert.equal(core.frameKey(key('S', { metaKey: true, ctrlKey: true, shiftKey: true, code: 'KeyS' }), on), null);
    assert.equal(core.frameKey(key('s', { metaKey: true, ctrlKey: true, code: 'KeyS' }), frame({ flyouts: true, modal: true })), null);
    assert.equal(core.frameKey(key('s', { metaKey: true, ctrlKey: true, code: 'KeyS', defaultPrevented: true }), on), null);
    // ⌘S alone and Ctrl+S alone stay the browser's (Save).
    assert.equal(core.frameKey(key('s', { metaKey: true, code: 'KeyS' }), on), null);
    assert.equal(core.frameKey(key('s', { ctrlKey: true, code: 'KeyS' }), on), null);
    // ⌘\ still works with them on.
    assert.deepEqual(core.frameKey(key('\\', { metaKey: true, code: 'Backslash' }), on), { do: 'panel' });
});
