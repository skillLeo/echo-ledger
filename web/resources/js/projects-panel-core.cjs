// The redesigned Projects panel (projects_v2, PROJECTS_REDESIGN.md 1) as plain decisions with no browser in them, so a
// test runs them under Node (tests/js/projects-panel-core.test.mjs). resources/views/filament/v2/projects-panel-script
// .blade.php reads the panel, asks these what to do and does it, through window.ElProjectsPanelCore. The same rules as
// the desktop's panel (desktop/src/v2/projects/ProjectsSidebar.tsx): which projects are open is kept in this browser,
// the arrow keys walk the rows, and the search finds a project by any part of its name. The sort is the server's.
(function (root, factory) {
    const core = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = core;
    } else {
        root.ElProjectsPanelCore = core;
    }
})(typeof self !== 'undefined' ? self : this, function () {
    /** The projects whose rows are open, kept in this browser (the desktop's key). */
    const OPEN_KEY = 'echoledger-v2-projects-open';
    /** The open projects from what was kept: a list of ids, anything else none. */
    function readOpen(saved) {
        try {
            const list = JSON.parse(saved || '[]');
            return Array.isArray(list) ? list.filter((v) => typeof v === 'string' && v !== '') : [];
        } catch (e) {
            return [];
        }
    }

    /** The open projects after a click on one's chevron: closed when it was open, else open (kept last). */
    function toggleOpen(open, id) {
        return open.includes(id) ? open.filter((v) => v !== id) : [...open, id];
    }

    /**
     * What a key does on a row of the panel. s: {key, shift, index (the row in hand among all), count (rows),
     * project (it is a project's own row, not a recording or All projects), open (its recordings show), canOpen (it has
     * any), rtl}. Answers {focus: i} (another row), {toggle: true} (open or fold the project), {parent: true} (the
     * project it is in), {menu: true} (its menu, Shift+F10 or the menu key) or null (the browser's own).
     */
    function keyAction(s) {
        if (s.key === 'ArrowDown') return { focus: Math.min(s.count - 1, s.index + 1) };
        if (s.key === 'ArrowUp') return { focus: Math.max(0, s.index - 1) };
        if (s.key === 'Home') return { focus: 0 };
        if (s.key === 'End') return { focus: s.count - 1 };
        if ((s.key === 'F10' && s.shift) || s.key === 'ContextMenu') return s.project ? { menu: true } : null;
        if (s.key !== 'ArrowRight' && s.key !== 'ArrowLeft') return null;
        const forward = (s.key === 'ArrowRight') !== !! s.rtl;
        if (! s.project) return forward ? null : { parent: true };
        if (forward) return s.canOpen && ! s.open ? { toggle: true } : (s.open ? { focus: Math.min(s.count - 1, s.index + 1) } : null);
        return s.open ? { toggle: true } : { parent: true };
    }

    /** The projects whose name holds what was typed (case and accents aside), in the order given. */
    function matches(rows, find) {
        const q = fold(find).trim();
        return q === '' ? [] : rows.filter((r) => fold(r.name).includes(q)).map((r) => r.id);
    }

    function fold(text) {
        return String(text || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    }

    return { OPEN_KEY, readOpen, toggleOpen, keyAction, matches };
});
