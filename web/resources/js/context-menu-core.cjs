// UX-22 (PLAN_V2_1_POLISH 3b) on the web console: what a right-click menu holds and how its keys move, as plain
// decisions with no browser in them, so a test runs them under Node (tests/js/context-menu-core.test.mjs). The words,
// icons and kinds come from the one action list (resources/js/actions.json, the desktop's byte for byte), in the
// console's language where it has them (say); the web uses sentence case and shows no shortcuts (the console answers
// none of the desktop's). Only what fits is shown: what
// doesn't apply to what was clicked, or that the page can't run, is left out, and a sub-menu with no choices goes too.
// resources/views/filament/v2/context-menu.blade.php draws the menu and sends picks to the page.
(function (root, factory) {
    const core = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = core;
    } else {
        root.ElContextMenuCore = core;
    }
})(typeof self !== 'undefined' ? self : this, function () {
    /**
     * One recording (3b): Open · Transcribe (Audio only) | Pin · Important · Unread · Labels › · Move › | Rename… · Share ›
     * · Export › | Move to trash.
     */
    const RECORDING_ONE = [
        'recording.open', 'recording.transcribe',
        '-', 'recording.pin', 'recording.important', 'recording.unread', 'recording.labels', 'recording.moveToProject',
        '-', 'file.rename', 'file.share', 'recording.exportAs',
        '-', 'recording.moveToTrash',
    ];
    /** Share › (3b), one recording at a time: Copy link, Share with people…, Send to WhatsApp… (these two need its audio). */
    const SHARE = ['file.copyLink', 'file.shareWithPeople', 'file.sendToWhatsApp'];
    const NEEDS_AUDIO = ['file.copyLink', 'file.sendToWhatsApp'];
    /** Several (titled "3 recordings"): Transcribe | Pin · Important · Unread · Labels › · Move › | Export › | Move to trash. */
    const RECORDING_MANY = [
        'recording.transcribe',
        '-', 'recording.pin', 'recording.important', 'recording.unread', 'recording.labels', 'recording.moveToProject',
        '-', 'recording.exportAs',
        '-', 'recording.moveToTrash',
    ];

    /**
     * Since 2.0.0-cf (row_menu_v2, ROW_MENU.md 5 and RM5), a row's one menu, as the apps' (desktop contextMenus.ts
     * ROW_MENU_ONE): Open · Transcribe (Audio only) | Pin · Important · Unread · Labels › · Move to project › | Select ·
     * Rename… · Share › · Export › · For AI, with screens › | Move to Trash.
     */
    const ROW_MENU_ONE = [
        'recording.open', 'recording.transcribe',
        '-', 'recording.pin', 'recording.important', 'recording.unread', 'recording.labels', 'recording.moveToProject',
        '-', 'recording.select', 'file.rename', 'file.share', 'recording.exportAs', 'recording.exportForAi',
        '-', 'recording.moveToTrash',
    ];
    /** The same for several rows (titled "3 recordings"): Pin · Important · Unread · Labels › · Move › | Export › | Move to Trash. */
    const ROW_MENU_MANY = [
        'recording.pin', 'recording.important', 'recording.unread', 'recording.labels', 'recording.moveToProject',
        '-', 'recording.exportAs',
        '-', 'recording.moveToTrash',
    ];

    /** UX-22 3b, the other objects (desktop: contextMenus.ts, ProjectMenu.tsx, ActivityV2.tsx). An Activity item: Open · Mark as read | Retry (an upload that failed). */
    const ACTIVITY_ITEM = ['place.open', 'activity.markRead', '-', 'activity.retry'];
    /** A project: Open · Pin | Rename… · Instructions & memory… · Request files… · Members… | Archive | Delete project…. */
    const PROJECT = ['project.open', 'project.pin', '-', 'project.rename', 'project.instructions', 'project.requestFiles', 'project.members', '-', 'project.archive', '-', 'project.delete'];
    /** One of My views: Open | Rename… · Edit filters… · Duplicate · Move up · Move down | Delete view…. */
    const MY_VIEW = ['place.open', '-', 'file.rename', 'view.editFilters', 'view.duplicate', 'view.moveUp', 'view.moveDown', '-', 'view.delete'];
    /** A label: Show recordings | Edit label… (labels_v2) or Rename… · Colour › · Move up · Move down | Delete label…. */
    const LABEL = ['label.showRecordings', '-', 'label.edit', 'file.rename', 'label.colour', 'view.moveUp', 'view.moveDown', '-', 'label.delete'];
    /** A recording in Trash: Restore | Delete immediately…; Trash itself: Empty trash…. */
    const TRASH_ITEM = ['trash.restore', '-', 'recording.deleteNow'];
    const TRASH = ['trash.empty'];
    /** A place of the Library (LibraryNav.tsx): Open | Mark all as read (Unread's) · Transcribe all… (Audio only's). */
    const PLACE = ['place.open', '-', 'view.markAllRead', 'view.transcribeAll'];
    const OBJECTS = { activity: ACTIVITY_ITEM, project: PROJECT, view: MY_VIEW, label: LABEL, trashItem: TRASH_ITEM, trash: TRASH, place: PLACE };

    /** How many things an action needs (actions.json appliesTo). */
    function fits(applies, n) {
        if (! applies || applies === 'none') return true;
        if (applies === 'one') return n === 1;
        if (applies === 'many') return n >= 2;
        return n >= 1;
    }

    /** The list's words in the console's language: say maps its English to it (ListCaptureSessions::menuData). */
    function said(words, say) {
        return (say && Object.prototype.hasOwnProperty.call(say, words) && say[words]) || words;
    }

    /** Whether an action's state is on now (pinned, so Pin says Unpin). */
    function on(action, state) {
        const s = action.state || null;
        return !! (s && s.key && s.on && state && state[s.key]);
    }

    /**
     * A glyph drawn from one named set of the page (data-v2-menu-icons="<set>", its <template data-icon>), looked for
     * in root (the document, or the component the menu was opened in): the Library row's menu ("recording") and the
     * panel's object menus ("object") share a page, each with its own glyphs, so never the first set found. Null when
     * the set has no such glyph.
     */
    function glyph(root, set, name) {
        if (! root || ! set || ! name) return null;
        const clean = (v) => String(v).replace(/["\\]/g, '');
        const t = root.querySelector('[data-v2-menu-icons="' + clean(set) + '"] template[data-icon="' + clean(name) + '"]');
        return t ? t.content.cloneNode(true) : null;
    }

    /** An action's words now: its state's ("Unpin" while pinned), as the file writes them (sentence case). */
    function label(action, state, say) {
        return said(on(action, state) ? action.state.on : action.label, say);
    }

    /** PIN-01: an action's glyph now: its state's while that is on (Unpin's slashed pin, Not important's slashed star). */
    function icon(action, state) {
        return (on(action, state) && action.state.onIcon) || action.icon || null;
    }

    /**
     * A menu from ids ("-" starts a group). ctx: {targets (ids), state ({pinned, important, unread, hasTranscript…}),
     * runnable (the ids the page can do), children ({id: [items]}: a sub-menu's choices), say (the words in the
     * console's language)}. Each item: {action, label, icon, danger, checked, separator, items, choice}. A hairline
     * starts each group that has something in it.
     */
    function menu(actions, ids, ctx) {
        const byId = new Map(actions.map((a) => [a.id, a]));
        const runnable = new Set(ctx.runnable || []);
        const children = ctx.children || {};
        const n = (ctx.targets || []).length;
        const out = [];
        let group = [];
        const flush = () => {
            const shown = [];
            for (const id of group) {
                const a = byId.get(id);
                if (! a || ! fits(a.appliesTo, n) || ! runnable.has(id)) continue;
                const item = { action: id, label: label(a, ctx.state, ctx.say), icon: icon(a, ctx.state), danger: !! a.destructive };
                if (a.state && a.state.check) item.checked = !! (ctx.state && ctx.state[a.state.check]);
                if (a.submenu) {
                    const kids = children[id] || [];
                    if (! kids.length) continue;
                    item.items = kids;
                }
                shown.push(item);
            }
            shown.forEach((item, at) => out.push(at === 0 && out.length > 0 ? { ...item, separator: true } : item));
            group = [];
        };
        for (const id of ids) {
            if (id === '-') flush();
            else group.push(id);
        }
        flush();
        return out;
    }

    /** A sub-menu's choices (a label, a project, a format): each sends its sub-menu's action with its value. */
    function choices(action, list) {
        return list.map((c) => ({ action, choice: String(c.value), label: c.label, checked: c.checked }));
    }

    /** "3 recordings": a several-things menu's title (none for one). */
    function title(n, many) {
        return n > 1 ? many.replace(':count', String(n)) : null;
    }

    /**
     * The menu of the rows it was opened on (each as the page draws it: {id, pinned, important, opened, state, project,
     * labels}) with the page's choices (data: ListCaptureSessions::menuData). Pin says Unpin, Mark as important says Not
     * important and Mark as unread says Mark as read, each with its glyph slashed or open (PIN-01), only when every one
     * is so; Transcribe is there while one of them is Audio only; Labels › ticks each label every one has, then New
     * label…; Move to project › ticks where every one is (No project when none is in one); Share › is one recording's;
     * Export › lists the formats. Several are titled with their count; more than the console takes at a time
     * (data.max) get one greyed line saying how many to unselect, and nothing to pick. With row_menu_v2 (data.rowMenu)
     * the lists are ROW_MENU_ONE and ROW_MENU_MANY: Select, and For AI, with screens › (data.aiFormats) for one row with a
     * finished transcript (ai), and Mark as important and Remove important by bothImportant. Returns {items, title, targets}.
     */
    function recordingMenu(data, rows) {
        const n = rows.length;
        const every = (f) => n > 0 && rows.every(f);
        const targets = rows.map((r) => String(r.id));
        const words = data.words || {};
        const many = title(n, words.many || ':count');
        if (data.max && n > data.max) {
            const limit = (words.limit || 'Up to :max at a time: unselect :count').replace(':max', String(data.max)).replace(':count', String(n - data.max));
            return { items: [{ label: limit, disabled: true }], title: many, targets };
        }
        const silent = rows.some((r) => r.audio === false);
        const v2 = !! data.rowMenu;
        const runnable = (data.runnable || []).filter((id) => (id !== 'recording.transcribe' || rows.some((r) => r.state === 'audio_only'))
            && ! (silent && NEEDS_AUDIO.includes(id)) && (id !== 'recording.exportForAi' || (n === 1 && rows[0].ai === true)));
        const ctx = { targets, runnable, say: data.say };
        const has = (r, value) => (r.labels || []).includes(String(value).toLowerCase());
        const labels = choices('recording.labels', (data.labels || []).map((l) => ({ value: l.value, label: l.label, checked: every((r) => has(r, l.value)) })));
        const fresh = menu(data.actions, ['label.new'], ctx).map((item, at) => (at === 0 && labels.length ? { ...item, separator: true } : item));
        const children = {
            'file.share': menu(data.actions, SHARE, ctx),
            'recording.labels': [...labels, ...fresh],
            'recording.moveToProject': choices('recording.moveToProject', [
                { value: 'none', label: words.noProject || 'No project', checked: every((r) => ! r.project) },
                ...(data.projects || []).map((p) => ({ value: p.value, label: p.label, checked: every((r) => String(r.project) === String(p.value)) })),
            ]),
            'recording.exportAs': choices('recording.exportAs', data.formats || []),
            'recording.exportForAi': choices('recording.exportForAi', data.aiFormats || []),
        };
        const state = { pinned: every((r) => r.pinned), important: every((r) => r.important), unread: every((r) => r.opened === false) };
        const items = menu(data.actions, v2 ? (n > 1 ? ROW_MENU_MANY : ROW_MENU_ONE) : (n > 1 ? RECORDING_MANY : RECORDING_ONE), { ...ctx, state, children });

        return { items: v2 ? bothImportant(items, data, rows) : items, title: many, targets };
    }

    /**
     * row_menu_v2, as the apps': Mark as important while any of the rows is not, Remove important while any is, both for
     * a mix; each says which it is (choice "on" or "off"), so a mix is never toggled the wrong way.
     */
    function bothImportant(items, data, rows) {
        const at = items.findIndex((item) => item.action === 'recording.important');
        const a = (data.actions || []).find((x) => x.id === 'recording.important');
        if (at < 0 || ! a) return items;
        const both = [
            ...(rows.some((r) => ! r.important) ? [{ action: a.id, choice: 'on', label: said(a.label, data.say), icon: a.icon || null, danger: false }] : []),
            ...(rows.some((r) => r.important) ? [{ action: a.id, choice: 'off', label: said('Remove important', data.say), icon: (a.state && a.state.onIcon) || a.icon || null, danger: false }] : []),
        ];
        if (items[at].separator && both.length) both[0] = { ...both[0], separator: true };
        return [...items.slice(0, at), ...both, ...items.slice(at + 1)];
    }

    /**
     * The menu of one object of `kind` (a view, a label, a project, an Activity item, a recording in Trash, Trash itself)
     * with its page's choices (data: ObjectMenus::data): the kind's items the page can run (data.runnable[kind]) less
     * what does not fit this one (target.not: Mark as read once read, Move up for the first view…), its words by its
     * state (Unpin while pinned) and Colour ›'s choices with the label's own ticked. Returns {items, targets}.
     */
    function objectMenu(data, kind, target) {
        const ids = Object.prototype.hasOwnProperty.call(OBJECTS, kind) ? OBJECTS[kind] : null;
        if (! ids || ! data) return { items: [], targets: [] };
        const not = new Set(target.not || []);
        const runnable = ((data.runnable || {})[kind] || []).filter((id) => ! not.has(id));
        const targets = [String(target.id)];
        const children = {
            'label.colour': choices('label.colour', (data.colours || []).map((c) => ({ value: c.value, label: c.label, checked: c.value === target.colour }))),
        };

        return { items: menu(data.actions, ids, { targets, runnable, state: target.state || {}, children, say: data.say }), targets };
    }

    /** Where focus goes in a menu of `count` items from `at` on a key: arrows wrap, Home and End go to the ends. */
    function move(count, at, key) {
        if (! count) return -1;
        if (key === 'ArrowDown') return at < 0 ? 0 : (at + 1) % count;
        if (key === 'ArrowUp') return at < 0 ? count - 1 : (at - 1 + count) % count;
        if (key === 'Home') return 0;
        if (key === 'End') return count - 1;
        return at;
    }

    /** Where a menu of w × h opens at x, y inside a window of W × H: never off its right or bottom edge. */
    function place(x, y, w, h, W, H) {
        return { x: Math.max(0, Math.min(x, W - w - 4)), y: Math.max(0, Math.min(y, H - h - 4)) };
    }

    /** How far a menu keeps from every edge of the window, and from what it opened on (row_menu_v2, ROW_MENU.md 4). */
    const MARGIN = 8;
    const GAP = 4;
    /** A sub-menu takes no pick this soon after it opened (ms): the tap that opened it lands on its item, never in it. */
    const SUB_SETTLE = 400;

    /** Whether a pick in a sub-menu opened at `openedAt` comes too soon to be meant (BW-79). */
    function tooSoon(openedAt, now) {
        return Number.isFinite(openedAt) && now - openedAt < SUB_SETTLE;
    }

    /**
     * Where the page stands as a menu opens (BW-85): the window's scrollX and scrollY, and the scrollLeft and scrollTop
     * of each element from `from` (what the menu was opened on) up to the page. Read once the menu is placed and has the
     * focus, so a scroll its own opening or placing caused is already in it.
     */
    function scrollsAt(win, from) {
        const els = new Map();
        for (let el = from; el && el.nodeType === 1; el = el.parentElement) els.set(el, [el.scrollLeft, el.scrollTop]);
        return { win: [win.scrollX, win.scrollY], els };
    }

    /**
     * Whether a scroll event on `target` (the document for the window's own) while a menu is open is the page moving
     * away from it, so the menu closes (BW-85): the window, or the element that scrolled, is a pixel or more from where
     * it stood as the menu opened (`seen`, from scrollsAt). A scroll event that moved nothing (the browser's own as the
     * menu opens at the end of the list) leaves it open, and so does a scroll in the menu's own `layer` (a sub-menu as
     * tall as the room scrolling). A scroll of an element it did not see (another part of the page) closes it, as every
     * scroll did before.
     */
    function scrolledAway(seen, target, win, layer) {
        const moved = (was, now) => ! was || Math.abs(now[0] - was[0]) >= 1 || Math.abs(now[1] - was[1]) >= 1;
        if (! seen || moved(seen.win, [win.scrollX, win.scrollY])) return true;
        if (! target || target === win || target.nodeType === 9) return false;
        if (layer && layer.contains(target)) return false;
        return moved(seen.els.get(target), [target.scrollLeft, target.scrollTop]);
    }

    /**
     * Where a menu of w × h opens inside a window of W × H (window px, as getBoundingClientRect gives them), at least
     * MARGIN from every edge. From a row's arrow (anchor: its box): just below it, GAP apart, with the menu's end edge on
     * the arrow's (right; left right to left), else above it. From a right-click (point): at the pointer, growing
     * towards the line's end and down. A sub-menu (item: its parent item's box): beside the item, overlapping the parent
     * by GAP, its top level with the item's. Each way first; the other way (flipped, up) where the first would cross the
     * margin and the other does not; with no room either way, the side that crosses less, kept inside from the margin.
     * A sub-menu is never over its own item (BW-79): with no room beside it on either side (a long project name at 390
     * px), it opens just under the item, start edges level (over it when there is more room above), and is no taller than
     * that room (`maxHeight` when less than h; it scrolls), so a tap on the item never lands in it. Returns {x, y, up,
     * flipped}, with `under: true` and `maxHeight` (a number or null) for a sub-menu under or over its item.
     */
    function position({ w, h, W, H, rtl = false, anchor = null, point = null, item = null }) {
        const num = (v) => (Number.isFinite(v) ? v : MARGIN);
        const over = (at, size, total) => Math.max(0, MARGIN - at) + Math.max(0, at + size - (total - MARGIN));
        // [the first place, the other], along one axis: which one, and whether it is the other.
        const pick = ([first, other], size, total) => {
            const turn = over(first, size, total) > 0 && over(other, size, total) < over(first, size, total);
            return [Math.max(MARGIN, Math.min(turn ? other : first, total - MARGIN - size)), turn];
        };
        let xs;
        let ys;
        if (anchor || item) {
            const b = anchor || item;
            const [left, right, top, bottom] = [num(b.left), num(b.right), num(b.top), num(b.bottom)];
            if (anchor) {
                xs = rtl ? [left, right - w] : [right - w, left];
                ys = [bottom + GAP, top - GAP - h];
            } else {
                xs = rtl ? [left - w + GAP, right - GAP] : [right - GAP, left - w + GAP];
                ys = [top - GAP, bottom + GAP - h];
            }
        } else {
            const [px, py] = [num(point && point.x), num(point && point.y)];
            xs = rtl ? [px - w, px] : [px, px - w];
            ys = [py, py - h];
        }
        const [x, flipped] = pick(xs, w, W);
        if (item && x < num(item.right) - GAP && x + w > num(item.left) + GAP) {
            const [left, right, top, bottom] = [num(item.left), num(item.right), num(item.top), num(item.bottom)];
            // Touching the item, with no gap: a pointer going from the item into it crosses no other item on the way.
            const below = H - MARGIN - bottom;
            const above = top - MARGIN;
            const down = below >= h || below >= above;
            const tall = Math.max(0, Math.min(h, down ? below : above));

            return { x: Math.max(MARGIN, Math.min(rtl ? right - w : left, W - MARGIN - w)), y: down ? bottom : top - tall,
                up: ! down, flipped: false, under: true, maxHeight: tall < h ? tall : null };
        }
        const [y, up] = pick(ys, h, H);

        return { x, y, up, flipped };
    }

    return { RECORDING_ONE, RECORDING_MANY, ROW_MENU_ONE, ROW_MENU_MANY, SHARE, OBJECTS, MARGIN, SUB_SETTLE, menu, choices, title, label, icon, glyph, recordingMenu, objectMenu, move, place, position, tooSoon, scrollsAt, scrolledAway };
});
