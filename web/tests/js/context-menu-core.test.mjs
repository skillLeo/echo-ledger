// UX-22 on the web console: the right-click menu's contents and keys (resources/js/context-menu-core.cjs), without a
// browser, from the console's copy of the one action list; at the end, the page's own menu script on a small page of
// its own (BW-85: what a scroll does to an open menu).
//   node --test tests/js/context-menu-core.test.mjs
import { createRequire } from 'node:module';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const require = createRequire(import.meta.url);
const core = require('../../resources/js/context-menu-core.cjs');
const here = dirname(fileURLToPath(import.meta.url));
const { actions } = JSON.parse(readFileSync(join(here, '..', '..', 'resources', 'js', 'actions.json'), 'utf8'));
const ALL = ['recording.open', 'recording.transcribe', 'recording.pin', 'recording.important', 'recording.unread', 'recording.labels',
    'recording.moveToProject', 'file.rename', 'file.share', 'file.copyLink', 'file.shareWithPeople', 'file.sendToWhatsApp', 'recording.exportAs',
    'recording.moveToTrash'];
const words = (items) => items.map((i) => (i.separator ? `| ${i.label}` : i.label));

test('one recording: only what fits and runs, in 3b\'s groups, in the file\'s words', () => {
    const items = core.menu(actions, core.RECORDING_ONE, {
        targets: ['a'], state: { pinned: true, important: false, unread: false },
        runnable: ALL.filter((id) => id !== 'recording.transcribe'),
        children: {
            'recording.labels': core.choices('recording.labels', [{ value: 'q4', label: 'Q4', checked: true }]),
            'recording.moveToProject': core.choices('recording.moveToProject', [{ value: 'none', label: 'No project', checked: true }]),
            'recording.exportAs': [],
        },
    });
    // Unpin while pinned; Mark as unread while read; Export with no formats goes; Transcribe can't run here.
    assert.deepEqual(words(items), ['Open', '| Unpin', 'Mark as important', 'Mark as unread', 'Labels', 'Move to project', '| Rename…', '| Move to Trash']);
    // PIN-01: an action, never a tick.
    assert.equal(items.find((i) => i.label === 'Mark as important').checked, undefined);
    assert.equal(items.find((i) => i.label === 'Move to Trash').danger, true);
    assert.deepEqual(items.find((i) => i.label === 'Labels').items, [{ action: 'recording.labels', choice: 'q4', label: 'Q4', checked: true }]);
    // Every word is the action list's.
    for (const item of items) assert.ok(actions.some((a) => a.id === item.action && [a.label, a.state && a.state.on].includes(item.label)), item.label);
});

test('PIN-01: an on/off item says and draws what a press does (Unpin with the slashed pin, Not important, Mark as read), never a tick', () => {
    const at = (state) => core.menu(actions, ['recording.pin', 'recording.important', 'recording.unread'], { targets: ['a'], state, runnable: ALL })
        .map((i) => [i.label, i.icon, i.checked]);
    assert.deepEqual(at({}), [['Pin', 'PinIcon', undefined], ['Mark as important', 'StarIcon', undefined], ['Mark as unread', 'MailIcon', undefined]]);
    assert.deepEqual(at({ pinned: true, important: true, unread: true }),
        [['Unpin', 'PinOffIcon', undefined], ['Not important', 'StarOffIcon', undefined], ['Mark as read', 'MailOpenIcon', undefined]]);
    // A project's Pin the same way.
    const project = (state) => core.objectMenu({ actions, runnable: { project: ['project.pin'] } }, 'project', { id: '7', state }).items.map((i) => [i.label, i.icon]);
    assert.deepEqual(project({ pinned: true }), [['Unpin', 'PinOffIcon']]);
    assert.deepEqual(project({}), [['Pin', 'PinIcon']]);
});

test('several: Rename and Open need one; the title says how many', () => {
    const items = core.menu(actions, core.RECORDING_MANY, { targets: ['a', 'b', 'c'], state: {}, runnable: ALL, children: { 'recording.exportAs': core.choices('recording.exportAs', [{ value: 'txt', label: 'Text (.txt)' }]) } });
    assert.deepEqual(words(items), ['Transcribe', '| Pin', 'Mark as important', 'Mark as unread', '| Export', '| Move to Trash']);
    assert.equal(core.title(3, ':count recordings'), '3 recordings');
    assert.equal(core.title(1, ':count recordings'), null);
});

test('keys: arrows wrap, Home and End go to the ends; a menu never opens off the window', () => {
    assert.deepEqual([core.move(4, -1, 'ArrowDown'), core.move(4, 3, 'ArrowDown'), core.move(4, 0, 'ArrowUp'), core.move(4, 2, 'Home'), core.move(4, 1, 'End')], [0, 0, 3, 0, 3]);
    assert.deepEqual(core.place(1000, 700, 240, 300, 1280, 800), { x: 1000, y: 496 });
    assert.deepEqual(core.place(1200, 10, 240, 300, 1280, 800), { x: 1036, y: 10 });
});

// row_menu_v2 (ROW_MENU.md 4): every menu inside the window, 8 px from each edge, in a 1280 × 800 window here.
const W = 1280;
const H = 800;
const chevron = { left: 1200, top: 300, right: 1224, bottom: 324 };

test('from a row\'s arrow: just below it, right edges aligned, 4 px apart', () => {
    assert.deepEqual(core.position({ w: 240, h: 300, W, H, anchor: chevron }), { x: 984, y: 328, up: false, flipped: false });
    // Right to left: left edges aligned, the menu grows towards the line's end (left).
    assert.deepEqual(core.position({ w: 240, h: 300, W, H, anchor: { left: 56, top: 300, right: 80, bottom: 324 }, rtl: true }), { x: 56, y: 328, up: false, flipped: false });
});

test('from the arrow of the last rows: opens upward, its bottom 4 px above the arrow', () => {
    assert.deepEqual(core.position({ w: 240, h: 300, W, H, anchor: { left: 1200, top: 700, right: 1224, bottom: 724 } }), { x: 984, y: 396, up: true, flipped: false });
});

test('from an arrow near the start edge: the menu goes the other way, still 8 px inside', () => {
    assert.deepEqual(core.position({ w: 240, h: 300, W, H, anchor: { left: 20, top: 300, right: 44, bottom: 324 } }), { x: 20, y: 328, up: false, flipped: true });
    assert.deepEqual(core.position({ w: 240, h: 300, W, H, anchor: { left: 1240, top: 300, right: 1264, bottom: 324 }, rtl: true }), { x: 1024, y: 328, up: false, flipped: true });
});

test('from a right-click: at the pointer, flipped left or up where it would cross the 8 px margin', () => {
    assert.deepEqual(core.position({ w: 240, h: 300, W, H, point: { x: 600, y: 200 } }), { x: 600, y: 200, up: false, flipped: false });
    assert.deepEqual(core.position({ w: 240, h: 300, W, H, point: { x: 1100, y: 600 } }), { x: 860, y: 300, up: true, flipped: true });
    // Exactly at the margin still fits; one pixel more flips.
    assert.deepEqual(core.position({ w: 240, h: 300, W, H, point: { x: 1032, y: 492 } }), { x: 1032, y: 492, up: false, flipped: false });
    assert.deepEqual(core.position({ w: 240, h: 300, W, H, point: { x: 1033, y: 493 } }), { x: 793, y: 193, up: true, flipped: true });
    // Right to left it grows towards the left of the pointer, and flips right near the left edge.
    assert.deepEqual(core.position({ w: 240, h: 300, W, H, point: { x: 600, y: 200 }, rtl: true }), { x: 360, y: 200, up: false, flipped: false });
    assert.deepEqual(core.position({ w: 240, h: 300, W, H, point: { x: 100, y: 200 }, rtl: true }), { x: 100, y: 200, up: false, flipped: true });
});

test('a sub-menu: beside its item, on the other side or upward where there is no room', () => {
    const item = { left: 990, top: 400, right: 1222, bottom: 432 };
    assert.deepEqual(core.position({ w: 200, h: 160, W, H, item: { left: 600, top: 100, right: 832, bottom: 132 } }), { x: 828, y: 96, up: false, flipped: false });
    assert.deepEqual(core.position({ w: 200, h: 160, W, H, item }), { x: 794, y: 396, up: false, flipped: true });
    assert.deepEqual(core.position({ w: 200, h: 160, W, H, item: { left: 600, top: 700, right: 832, bottom: 732 } }), { x: 828, y: 576, up: true, flipped: false });
    assert.deepEqual(core.position({ w: 200, h: 160, W, H, item: { left: 600, top: 100, right: 832, bottom: 132 }, rtl: true }), { x: 404, y: 96, up: false, flipped: false });
});

test('BW-79: a sub-menu with no room beside its item opens just under it (over it near the bottom), never over the item', () => {
    // 390 px: the Move list with a long project name (291 px) beside a 250 px menu has no room on either side.
    const [w, h, W, H] = [291, 200, 390, 844];
    const item = { left: 8, top: 300, right: 258, bottom: 336 };
    assert.deepEqual(core.position({ w, h, W, H, item }), { x: 8, y: 336, up: false, flipped: false, under: true, maxHeight: null });
    // Right to left: its right edge on the item's.
    assert.deepEqual(core.position({ w, h, W, H, rtl: true, item: { left: 132, top: 300, right: 382, bottom: 336 } }),
        { x: 91, y: 336, up: false, flipped: false, under: true, maxHeight: null });
    // Near the bottom: over the item, its bottom on the item's top.
    assert.deepEqual(core.position({ w, h, W, H, item: { left: 8, top: 760, right: 258, bottom: 796 } }), { x: 8, y: 560, up: true, flipped: false, under: true, maxHeight: null });
    // Taller than the room on either side: as tall as the larger room, and it scrolls.
    assert.deepEqual(core.position({ w, h: 600, W, H, item: { left: 8, top: 400, right: 258, bottom: 436 } }), { x: 8, y: 436, up: false, flipped: false, under: true, maxHeight: 400 });
    // With room beside it, as before.
    assert.deepEqual(core.position({ w: 120, h, W, H, item }), { x: 254, y: 296, up: false, flipped: false });
});

test('BW-79: wherever its item is and however wide it is, a sub-menu never covers its item', () => {
    for (const W of [320, 390, 430, 600, 1280]) {
        for (const rtl of [false, true]) {
            for (let at = 0; at < 40; at++) {
                const width = 160 + ((at * 37) % 160);
                const left = Math.max(8, Math.min(W - 8 - width, (at * 53) % W));
                const top = 40 + ((at * 97) % 700);
                const item = { left, right: left + width, top, bottom: top + 36 };
                for (const w of [140, 200, 260, 300]) {
                    const box = core.position({ w, h: 220, W, H: 844, rtl, item });
                    const tall = box.maxHeight ?? 220;
                    const across = box.x < item.right - 4 && box.x + w > item.left + 4;
                    const down = box.y < item.bottom && box.y + tall > item.top;
                    assert.ok(! (across && down), JSON.stringify({ W, rtl, item, w, box }));
                }
            }
        }
    }
});

test('BW-79: a pick in a sub-menu that comes within a moment of its opening is not taken', () => {
    assert.equal(core.SUB_SETTLE, 400);
    assert.equal(core.tooSoon(1000, 1000), true);
    assert.equal(core.tooSoon(1000, 1399), true);
    assert.equal(core.tooSoon(1000, 1400), false);
    assert.equal(core.tooSoon(undefined, 5000), false);
});

test('a menu taller or wider than the room it has stays inside, from the 8 px margin', () => {
    // No room below or above the arrow: the side with more room, kept 8 px from the edges.
    assert.deepEqual(core.position({ w: 240, h: 700, W, H, anchor: { left: 1200, top: 300, right: 1224, bottom: 324 } }), { x: 984, y: 92, up: false, flipped: false });
    assert.deepEqual(core.position({ w: 240, h: 900, W, H, point: { x: 600, y: 200 } }), { x: 600, y: 8, up: false, flipped: false });
    assert.deepEqual(core.position({ w: 1400, h: 300, W, H, point: { x: 600, y: 200 } }), { x: 8, y: 200, up: false, flipped: false });
    // Every answer, any input: inside or at the margin, never NaN.
    for (const [w, h, x, y] of [[240, 300, -50, -50], [240, 300, 5000, 5000], [10, 10, 0, 0], [240, 300, Number.NaN, 10]]) {
        const at = core.position({ w, h, W, H, point: { x, y } });
        assert.ok(Number.isFinite(at.x) && Number.isFinite(at.y), JSON.stringify(at));
        assert.ok(at.x >= 8 && at.y >= 8 && at.x + w <= W - 8 && at.y + h <= H - 8, JSON.stringify({ w, h, x, y, at }));
    }
});

// The menu for rows as the page draws them (data-* on .v2-lib-row) and the page's choices (ListCaptureSessions::menuData).
const DATA = {
    actions, runnable: ALL.filter((id) => id !== 'recording.unread').concat('label.new'),
    labels: [{ value: 'Q4', label: 'Q4' }, { value: 'Clients', label: 'Clients' }],
    projects: [{ value: 'c1', label: 'Acme' }],
    formats: [{ value: 'docx', label: 'Word (.docx)' }, { value: 'txt', label: 'Text (.txt)' }],
    words: { many: ':count recordings', noProject: 'No project', limit: 'Up to :max at a time: unselect :count' },
    max: 200,
    say: { Pin: 'پن کریں', Unpin: 'پن ہٹائیں' },
};
const rowOf = (id, more = {}) => ({ id, pinned: false, important: false, state: 'ready', project: null, labels: [], audio: true, ...more });

test('a row\'s menu from what it shows: Transcribe only while Audio only, its labels and project ticked, the words in the console\'s language', () => {
    const { items, title, targets } = core.recordingMenu(DATA, [rowOf('a', { pinned: true, state: 'audio_only', project: 'c1', labels: ['q4'] })]);
    assert.equal(title, null);
    assert.deepEqual(targets, ['a']);
    assert.deepEqual(words(items), ['Open', 'Transcribe', '| پن ہٹائیں', 'Mark as important', 'Labels', 'Move to project', '| Rename…', 'Share', 'Export', '| Move to Trash']);
    const sub = (label) => items.find((i) => i.label === label).items;
    assert.deepEqual(sub('Labels').map((i) => [i.label, i.checked, !! i.separator]), [['Q4', true, false], ['Clients', false, false], ['New label…', undefined, true]]);
    assert.equal(sub('Labels')[2].action, 'label.new');
    assert.deepEqual(sub('Move to project').map((i) => [i.choice, i.label, i.checked]), [['none', 'No project', false], ['c1', 'Acme', true]]);
    assert.deepEqual(sub('Export').map((i) => i.choice), ['docx', 'txt']);
    // A recording with its transcript: no Transcribe.
    assert.ok(! words(core.recordingMenu(DATA, [rowOf('b')]).items).includes('Transcribe'));
});

test('several rows: titled with the count; Unpin and Not important only when every one is so; Transcribe while any is Audio only', () => {
    const rows = [rowOf('a', { pinned: true, important: true, labels: ['q4'] }), rowOf('b', { pinned: false, important: true, state: 'audio_only', labels: ['q4', 'clients'] })];
    const { items, title, targets } = core.recordingMenu(DATA, rows);
    assert.equal(title, '2 recordings');
    assert.deepEqual(targets, ['a', 'b']);
    assert.deepEqual(words(items), ['Transcribe', '| پن کریں', 'Not important', 'Labels', 'Move to project', '| Export', '| Move to Trash']);
    assert.equal(items.find((i) => i.label === 'Not important').icon, 'StarOffIcon');
    const labels = items.find((i) => i.label === 'Labels').items;
    assert.deepEqual(labels.slice(0, 2).map((i) => i.checked), [true, false]);
    // Neither in a project: No project is ticked; one in Acme and one not: nothing is.
    assert.equal(items.find((i) => i.label === 'Move to project').items[0].checked, true);
    const mixed = core.recordingMenu(DATA, [rowOf('a', { project: 'c1' }), rowOf('b')]).items.find((i) => i.label === 'Move to project').items;
    assert.deepEqual(mixed.map((i) => i.checked), [false, false]);
});

test('a read-only console\'s menu holds only Open, and nothing for several', () => {
    const readOnly = { ...DATA, runnable: ['recording.open'] };
    assert.deepEqual(words(core.recordingMenu(readOnly, [rowOf('a')]).items), ['Open']);
    assert.deepEqual(core.recordingMenu(readOnly, [rowOf('a'), rowOf('b')]).items, []);
});

test('Mark as unread while any is read, Mark as read once every one is unread', () => {
    const data = { ...DATA, runnable: [...DATA.runnable, 'recording.unread'] };
    assert.ok(words(core.recordingMenu(data, [rowOf('a', { opened: true })]).items).includes('Mark as unread'));
    assert.ok(words(core.recordingMenu(data, [rowOf('a', { opened: false })]).items).includes('Mark as read'));
    assert.ok(words(core.recordingMenu(data, [rowOf('a', { opened: false }), rowOf('b', { opened: true })]).items).includes('Mark as unread'));
});

test('Share › for one recording: Copy link, Share with people…, Send to WhatsApp…; a recording with no audio has only Share with people…', () => {
    const share = (row) => core.recordingMenu(DATA, [row]).items.find((i) => i.action === 'file.share');
    assert.deepEqual(share(rowOf('a')).items.map((i) => [i.action, i.label]),
        [['file.copyLink', 'Copy link'], ['file.shareWithPeople', 'Share with people…'], ['file.sendToWhatsApp', 'Send to WhatsApp…']]);
    assert.deepEqual(share(rowOf('a', { audio: false })).items.map((i) => i.action), ['file.shareWithPeople']);
    // Several: the console shares one recording at a time.
    assert.ok(! core.recordingMenu(DATA, [rowOf('a'), rowOf('b')]).items.some((i) => i.action === 'file.share'));
    // A read-only console: none of it.
    assert.ok(! core.recordingMenu({ ...DATA, runnable: ['recording.open'] }, [rowOf('a')]).items.some((i) => i.action === 'file.share'));
});

test('more than the console takes at a time: one greyed line saying how many to unselect, and nothing to pick', () => {
    const rows = Array.from({ length: 203 }, (_, i) => rowOf(`r${i}`));
    const made = core.recordingMenu(DATA, rows);
    assert.equal(made.title, '203 recordings');
    assert.deepEqual(made.items, [{ label: 'Up to 200 at a time: unselect 3', disabled: true }]);
    assert.equal(core.recordingMenu(DATA, rows.slice(0, 200)).items.length > 1, true);
});

// UX-22 3b: the other objects' menus (ObjectMenus::data gives what the page can run, in the console's language).
const objects = {
    actions: JSON.parse(readFileSync(new URL('../../resources/js/actions.json', import.meta.url))).actions,
    runnable: {
        view: ['place.open', 'file.rename', 'view.editFilters', 'view.duplicate', 'view.moveUp', 'view.moveDown', 'view.delete'],
        label: ['label.showRecordings', 'file.rename', 'label.colour', 'label.delete'],
        project: ['project.open', 'project.pin', 'project.rename', 'project.delete'],
        activity: ['place.open', 'activity.markRead', 'activity.retry'],
        trashItem: ['trash.restore', 'recording.deleteNow'],
        trash: ['trash.empty'],
        place: ['place.open', 'view.markAllRead', 'view.transcribeAll'],
    },
    colours: [{ value: 'red', label: 'Red' }, { value: 'blue', label: 'Blue' }],
    say: { 'Delete view…': 'ویو حذف کریں…' },
};
const shown = (made) => made.items.map((i) => (i.separator ? '| ' : '') + i.label);

test('a view: Open | Rename… · Edit filters… · Duplicate · Move up · Move down | Delete view…, without what does not fit it', () => {
    assert.deepEqual(shown(core.objectMenu({ ...objects, say: {} }, 'view', { id: 'v1', not: ['view.moveUp'] })),
        ['Open', '| Rename…', 'Edit filters…', 'Duplicate', 'Move down', '| Delete view…']);
    // In Urdu, the words the console has.
    const made = core.objectMenu(objects, 'view', { id: 'v1', not: ['view.moveUp', 'view.moveDown'] });
    assert.deepEqual(made.targets, ['v1']);
    assert.equal(made.items.at(-1).label, 'ویو حذف کریں…');
    assert.equal(made.items.at(-1).danger, true);
});

test('a label: Show recordings | Rename… · Colour › (its own ticked) | Delete label…', () => {
    const made = core.objectMenu(objects, 'label', { id: 'clients', colour: 'blue' });
    assert.deepEqual(shown(made), ['Show recordings', '| Rename…', 'Colour', '| Delete label…']);
    const colour = made.items.find((i) => i.action === 'label.colour');
    assert.deepEqual(colour.items.map((c) => [c.choice, c.checked]), [['red', false], ['blue', true]]);
});

test('a Library place: Open | Unread\'s Mark all as read, Audio only\'s Transcribe all…, as LibraryNav.tsx', () => {
    assert.deepEqual(shown(core.objectMenu(objects, 'place', { id: 'unread', not: ['view.transcribeAll'] })), ['Open', '| Mark all as read']);
    assert.deepEqual(shown(core.objectMenu(objects, 'place', { id: 'audio_only', not: ['view.markAllRead'] })), ['Open', '| Transcribe all…']);
    assert.deepEqual(shown(core.objectMenu(objects, 'place', { id: 'important', not: ['view.markAllRead', 'view.transcribeAll'] })), ['Open']);
});

test('a project: Open · Pin (Unpin while pinned) | Rename… | Delete project…; what the web lacks is left out', () => {
    assert.deepEqual(shown(core.objectMenu(objects, 'project', { id: '7' })), ['Open', 'Pin', '| Rename…', '| Delete project…']);
    assert.deepEqual(shown(core.objectMenu(objects, 'project', { id: '7', state: { pinned: true } })), ['Open', 'Unpin', '| Rename…', '| Delete project…']);
});

test('a glyph is the action list\'s, as the desktop registry reads it: state.onIcon while the state is on, else icon', () => {
    const list = [
        { id: 'project.pin', label: 'Pin', icon: 'PinIcon', appliesTo: 'one', state: { key: 'pinned', on: 'Unpin', onIcon: 'PinOffIcon' } },
        { id: 'project.archive', label: 'Archive', icon: 'ArchiveIcon', appliesTo: 'one', state: { key: 'archived', on: 'Unarchive' } },
        { id: 'project.rename', label: 'Rename…', appliesTo: 'one' },
    ];
    const glyphs = (state) => Object.fromEntries(core.menu(list, ['project.pin', 'project.archive', 'project.rename'],
        { targets: ['7'], state, runnable: list.map((a) => a.id) }).map((i) => [i.label, i.icon]));
    assert.deepEqual(glyphs({}), { Pin: 'PinIcon', Archive: 'ArchiveIcon', 'Rename…': null });
    assert.deepEqual(glyphs({ pinned: true, archived: true }), { Unpin: 'PinOffIcon', Unarchive: 'ArchiveIcon', 'Rename…': null });
    // The console's own list: every glyph is the one it names, nothing the web makes up.
    for (const a of objects.actions) {
        assert.equal(core.icon(a, {}), a.icon || null, a.id);
        if (a.state && a.state.key && a.state.on) assert.equal(core.icon(a, { [a.state.key]: true }), a.state.onIcon || a.icon || null, a.id);
    }
});

test('a menu draws its glyphs from its own set, never from the other set on the page', () => {
    // The Library page: the panel's object menus come first, the row's menu after, each set with glyphs of its own
    // (here the same name drawn two ways, so a lookup in the wrong set shows).
    const sets = [
        { set: 'object', icons: { PinIcon: 'pin', PinOffIcon: 'pin-off', check: 'check' } },
        { set: 'recording', icons: { PinIcon: 'star', PinOffIcon: 'star', check: 'check' } },
    ];
    const asked = [];
    const page = {
        querySelector(selector) {
            asked.push(selector);
            const m = /^\[data-v2-menu-icons(?:="([^"]*)")?\] template\[data-icon="([^"]*)"\]$/.exec(selector);
            const found = m && sets.find((s) => (m[1] === undefined || s.set === m[1]) && s.icons[m[2]]);
            return found ? { content: { cloneNode: () => found.icons[m[2]] } } : null;
        },
    };
    assert.equal(core.glyph(page, 'recording', 'PinIcon'), 'star');
    assert.equal(core.glyph(page, 'recording', 'PinOffIcon'), 'star');
    assert.equal(core.glyph(page, 'object', 'PinIcon'), 'pin');
    assert.equal(core.glyph(page, 'object', 'PinOffIcon'), 'pin-off');
    assert.equal(core.glyph(page, 'recording', 'ArchiveIcon'), null);
    assert.equal(core.glyph(page, 'object', null), null);
    assert.equal(core.glyph(null, 'object', 'PinIcon'), null);
    // Every lookup names its set, and a quote in a name cannot reach out of the selector.
    core.glyph(page, 'object', 'Pin"] *[x="');
    assert.ok(asked.every((q) => /^\[data-v2-menu-icons="(object|recording)"\] /.test(q)), asked.join(' '));
    assert.equal(asked.at(-1), '[data-v2-menu-icons="object"] template[data-icon="Pin] *[x="]');
});

test('an Activity item: Open · Mark as read | Try again, each only where it fits', () => {
    assert.deepEqual(shown(core.objectMenu(objects, 'activity', { id: 'n1' })), ['Open', 'Mark as read', '| Try again']);
    // Read, about nothing to open, not an upload that failed: no menu at all.
    assert.deepEqual(shown(core.objectMenu(objects, 'activity', { id: 'n2', not: ['place.open', 'activity.markRead', 'activity.retry'] })), []);
});

test('Trash: a recording there Restore | Delete immediately…; Trash itself Empty Trash…; an unknown kind nothing', () => {
    assert.deepEqual(shown(core.objectMenu(objects, 'trashItem', { id: '12' })), ['Restore', '| Delete immediately…']);
    assert.deepEqual(shown(core.objectMenu(objects, 'trash', { id: 'trash' })), ['Empty Trash…']);
    assert.deepEqual(core.objectMenu(objects, 'nothing', { id: 'x' }).items, []);
    // A read-only console runs none of them.
    assert.deepEqual(core.objectMenu({ ...objects, runnable: {} }, 'view', { id: 'v1' }).items, []);
});

// Since 2.0.0-cf (row_menu_v2, ROW_MENU.md 5 and RM5): the rows' one menu, in the apps' order (desktop contextMenus.ts).
const ROW = {
    ...DATA, rowMenu: true,
    runnable: ALL.concat('label.new', 'recording.select', 'recording.exportForAi'),
    aiFormats: [{ value: 'zip', label: 'ZIP (.zip)' }, { value: 'pdf', label: 'PDF (.pdf)' }],
    say: { 'Remove important': 'اہم سے ہٹائیں' },
};

test('row_menu_v2: one row\'s menu in the apps\' order, Select before Rename…, For AI only with a finished transcript', () => {
    const { items } = core.recordingMenu(ROW, [rowOf('a', { state: 'audio_only', opened: true, ai: true })]);
    assert.deepEqual(words(items), ['Open', 'Transcribe', '| Pin', 'Mark as important', 'Mark as unread', 'Labels', 'Move to project',
        '| Select', 'Rename…', 'Share', 'Export', 'For AI, with screens', '| Move to Trash']);
    assert.deepEqual(items.find((i) => i.label === 'For AI, with screens').items.map((i) => [i.action, i.choice, i.label]),
        [['recording.exportForAi', 'zip', 'ZIP (.zip)'], ['recording.exportForAi', 'pdf', 'PDF (.pdf)']]);
    // Without a finished transcript, or while not Audio only, they go.
    const plain = core.recordingMenu(ROW, [rowOf('a', { opened: true })]).items.map((i) => i.label);
    assert.ok(! plain.includes('Transcribe') && ! plain.includes('For AI, with screens') && plain.includes('Select'), plain.join(', '));
    // Off, the old list: no Select, no For AI.
    const off = core.recordingMenu({ ...ROW, rowMenu: false }, [rowOf('a', { ai: true })]).items.map((i) => i.label);
    assert.ok(! off.includes('Select') && ! off.includes('For AI, with screens'), off.join(', '));
});

test('row_menu_v2: several rows get Pin · Important · Unread · Labels › · Move › | Export › | Move to Trash, titled with their count', () => {
    const { items, title } = core.recordingMenu(ROW, [rowOf('a', { state: 'audio_only', ai: true }), rowOf('b', { ai: true })]);
    assert.equal(title, '2 recordings');
    assert.deepEqual(words(items), ['Pin', 'Mark as important', 'Mark as unread', 'Labels', 'Move to project', '| Export', '| Move to Trash']);
});

test('row_menu_v2: Mark as important while any is not, Remove important while any is, both for a mix, each saying which', () => {
    const pickOf = (rows) => core.recordingMenu(ROW, rows).items.filter((i) => i.action === 'recording.important').map((i) => [i.label, i.choice, i.icon]);
    assert.deepEqual(pickOf([rowOf('a')]), [['Mark as important', 'on', 'StarIcon']]);
    assert.deepEqual(pickOf([rowOf('a', { important: true })]), [['اہم سے ہٹائیں', 'off', 'StarOffIcon']]);
    assert.deepEqual(pickOf([rowOf('a'), rowOf('b', { important: true })]), [['Mark as important', 'on', 'StarIcon'], ['اہم سے ہٹائیں', 'off', 'StarOffIcon']]);
    // Several rows: the group's first keeps the hairline above it only when it starts a group (it does not here).
    const many = core.recordingMenu(ROW, [rowOf('a'), rowOf('b', { important: true })]).items;
    assert.ok(! many.some((i) => i.action === 'recording.important' && i.separator));
    assert.ok(core.recordingMenu(ROW, [rowOf('a', { important: true })]).items.find((i) => i.choice === 'off').separator === undefined);
});

// BW-85: what a scroll does to an open menu. The page as the menu sees it: the window at the end of a long list, the
// list (which may scroll on its own) with the row the menu was opened on, a sidebar already scrolled, and the menu's
// own layer with a sub-menu in it.
function scrolling() {
    const document = { nodeType: 9 };
    const window = { scrollX: 0, scrollY: 2668, document };
    const el = (parentElement, scrollTop = 0) => ({ nodeType: 1, parentElement, scrollLeft: 0, scrollTop });
    const body = el(el(null));
    const list = el(body);
    const sub = el(null);
    return { window, document, list, row: el(list), sidebar: el(body, 120), sub, layer: { contains: (node) => node === sub } };
}

test('BW-85: a scroll event that moved nothing leaves the menu open, and so does one in the menu itself', () => {
    const p = scrolling();
    const seen = core.scrollsAt(p.window, p.row);
    // The browser's own as the menu opens at the end of the list: the window, or the list, where they stood.
    assert.equal(core.scrolledAway(seen, p.document, p.window, p.layer), false);
    assert.equal(core.scrolledAway(seen, p.list, p.window, p.layer), false);
    // Less than a pixel is the browser rounding the list's end, not a scroll.
    p.window.scrollY = 2668.4;
    assert.equal(core.scrolledAway(seen, p.document, p.window, p.layer), false);
    // A sub-menu as tall as the room, scrolling (BW-79): the menu's own.
    p.sub.scrollTop = 64;
    assert.equal(core.scrolledAway(seen, p.sub, p.window, p.layer), false);
});

test('BW-85: a real scroll still closes the menu: the window, the list it was opened in, or another part of the page', () => {
    const p = scrolling();
    const seen = core.scrollsAt(p.window, p.row);
    p.window.scrollY = 2628;
    assert.equal(core.scrolledAway(seen, p.document, p.window, p.layer), true);
    // The page moving on past the end of the sub-menu's own scroll: closed too.
    assert.equal(core.scrolledAway(seen, p.sub, p.window, p.layer), true);
    p.window.scrollY = 2668;
    // The list on its own, a pixel down or sideways.
    p.list.scrollTop = 1;
    assert.equal(core.scrolledAway(seen, p.list, p.window, p.layer), true);
    p.list.scrollTop = 0;
    p.list.scrollLeft = -1;
    assert.equal(core.scrolledAway(seen, p.list, p.window, p.layer), true);
    p.list.scrollLeft = 0;
    p.window.scrollX = 30;
    assert.equal(core.scrolledAway(seen, p.document, p.window, p.layer), true);
    p.window.scrollX = 0;
    // A part of the page the menu did not see, and a menu with nothing seen: closed, as every scroll before.
    assert.equal(core.scrolledAway(seen, p.sidebar, p.window, p.layer), true);
    assert.equal(core.scrolledAway(null, p.document, p.window, p.layer), true);
});

// The page's own menu script (filament.v2.context-menu-script, its Blade filled in) on a small page that keeps its
// listeners: the window at the end of the list (390 × 844), the list and its last row.
const menuScript = readFileSync(join(here, '..', '..', 'resources', 'views', 'filament', 'v2', 'context-menu-script.blade.php'), 'utf8')
    .split('<script>')[1].split('</script>')[0]
    .replace("{!! file_get_contents(resource_path('js/context-menu-core.cjs')) !!}", () => readFileSync(join(here, '..', '..', 'resources', 'js', 'context-menu-core.cjs'), 'utf8'));
assert.ok(menuScript.includes('@js(\\App\\Filament\\Support\\ConsoleV2::rowMenu())'), 'the menu script reads row_menu_v2');

class Listening {
    constructor() { this.listeners = new Map(); }
    addEventListener(type, fn) { this.listeners.set(type, [...(this.listeners.get(type) ?? []).filter((f) => f !== fn), fn]); }
    removeEventListener(type, fn) { this.listeners.set(type, (this.listeners.get(type) ?? []).filter((f) => f !== fn)); }
    dispatch(type, event) { [...(this.listeners.get(type) ?? [])].forEach((fn) => fn(event)); }
}

function menuPage(rowMenu) {
    const document = new Listening();
    class PageElement extends Listening {
        constructor(tag) {
            super();
            const classes = new Set();
            Object.assign(this, { tagName: tag.toUpperCase(), nodeType: 1, children: [], parentElement: null, attrs: {}, dataset: {}, style: {},
                scrollLeft: 0, scrollTop: 0, clientWidth: 390, clientHeight: 844, dir: '' });
            this.classList = {
                add: (c) => classes.add(c),
                contains: (c) => classes.has(c),
                toggle: (c, on = ! classes.has(c)) => {
                    if (on) classes.add(c); else classes.delete(c);
                    return on;
                },
            };
        }
        get isConnected() { return document.documentElement.contains(this); }
        setAttribute(name, value) { this.attrs[name] = String(value); }
        getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; }
        removeAttribute(name) { delete this.attrs[name]; }
        append(...nodes) { for (const node of nodes) { node.remove(); node.parentElement = this; this.children.push(node); } }
        remove() {
            if (this.contains(document.activeElement)) document.activeElement = document.body;
            if (this.parentElement) this.parentElement.children = this.parentElement.children.filter((c) => c !== this);
            this.parentElement = null;
        }
        contains(node) { for (let at = node; at; at = at.parentElement) if (at === this) return true; return false; }
        querySelectorAll(selector) {
            assert.equal(selector, ':scope > [role^="menuitem"]');
            return this.children.filter((c) => (c.getAttribute('role') || '').startsWith('menuitem'));
        }
        getBoundingClientRect() { return { left: 0, top: 0, right: 240, bottom: 420, width: 240, height: 420 }; }
        focus() { document.activeElement = this; }
    }
    Object.assign(document, { nodeType: 9, documentElement: new PageElement('html'), body: new PageElement('body'), createElement: (tag) => new PageElement(tag),
        querySelector: (selector) => (selector === '[data-v2-menu-data]' ? { textContent: JSON.stringify(ROW) } : null) });
    document.documentElement.append(document.body);
    document.activeElement = document.body;
    const list = new PageElement('div');
    const row = new PageElement('div');
    Object.assign(row.dataset, { recording: '42', pinned: '0', important: '0', opened: '1', state: 'ready', project: '', audio: '1', ai: '0', labels: '[]' });
    list.append(row);
    document.body.append(list);
    const window = Object.assign(new Listening(), { scrollX: 0, scrollY: 2668, innerWidth: 390, innerHeight: 844, document });
    const context = vm.createContext({ window, self: window, document, HTMLElement: PageElement, Element: PageElement });
    vm.runInContext(menuScript.replace('@js(\\App\\Filament\\Support\\ConsoleV2::rowMenu())', String(rowMenu)), context);
    const layer = () => document.body.children.find((c) => c.className === 'v2-ctx-layer') ?? null;
    return {
        window, document, list, layer,
        // A right-click in the bottom few pixels of the last row, at the end of the list.
        open: () => window.elV2ContextMenu.openFor([row], { x: 195, y: 648 }, { menuAction() {} }),
        scroll: (target) => document.dispatch('scroll', { target }),
    };
}

test('BW-85: in the page, the row menu opened at the end of the list stays open through a scroll event that moved nothing', () => {
    const page = menuPage(true);
    assert.equal(page.open(), true);
    page.scroll(page.document);
    page.scroll(page.list);
    assert.ok(page.layer(), 'the menu is still open');
    // Its own list scrolling (a sub-menu as tall as the room): still open.
    page.scroll(page.layer().children[0]);
    assert.ok(page.layer(), 'the menu is still open after its own list scrolled');
    // The keys are as before: Esc closes it.
    page.layer().dispatch('keydown', { key: 'Escape', target: page.layer().children[0], preventDefault() {}, stopPropagation() {} });
    assert.equal(page.layer(), null);
});

test('BW-85: in the page, a real scroll closes the row menu, and the classic menu closes on every scroll as before', () => {
    const page = menuPage(true);
    page.open();
    page.window.scrollY -= 40;
    page.scroll(page.document);
    assert.equal(page.layer(), null);
    // The list scrolled on its own.
    page.open();
    page.list.scrollTop = 120;
    page.scroll(page.list);
    assert.equal(page.layer(), null);
    // Classic (row_menu_v2 off): any scroll, as before.
    const classic = menuPage(false);
    assert.equal(classic.open(), true);
    classic.scroll(classic.document);
    assert.equal(classic.layer(), null);
});
