// Customize the sidebar (sidebar_custom, docs/API.md "Customizing the sidebar", since 2.0.0-cg): what Customize mode on
// the console's rail decides, without a browser (tests/js/sidebar-core.test.mjs). The rail draws its items; this says
// where each goes, what is saved and what is said. The same rules as the desktop's (desktop/src/lib/sidebar.ts).
(function (root) {
    'use strict';

    /** The order with the drawn items in their new order, each in a slot a drawn item had: the rest keep their places. */
    function withDrawnOrder(order, drawn) {
        const slots = new Set(drawn);
        const next = drawn.slice();
        return order.map((id) => (slots.has(id) ? next.shift() : id));
    }

    /** [id] moved [by] places (−1 up, +1 down) in [list]; the same list when it can't move. */
    function movedBy(list, id, by) {
        const at = list.indexOf(id);
        const to = at + by;
        if (at < 0 || to < 0 || to >= list.length) return list;
        const next = list.slice();
        next.splice(at, 1);
        next.splice(to, 0, id);
        return next;
    }

    /** [id] moved to index [to] (counted in the list without it). */
    function movedTo(list, id, to) {
        const at = list.indexOf(id);
        if (at < 0) return list;
        const next = list.slice();
        next.splice(at, 1);
        next.splice(Math.max(0, Math.min(to, next.length)), 0, id);
        return next;
    }

    /** [hidden] with [id] shown again, or hidden. */
    function toggled(hidden, id) {
        return hidden.includes(id) ? hidden.filter((h) => h !== id) : [...hidden, id];
    }

    /** Whether two lists hold the same ids in the same order. */
    function sameOrder(a, b) {
        return a.length === b.length && a.every((id, i) => id === b[i]);
    }

    /** Whether two hidden lists hold the same ids, in any order. */
    function sameSet(a, b) {
        return a.length === b.length && a.every((id) => b.includes(id));
    }

    /**
     * What Done sends: the whole order (the drawn items in their new slots) and the hidden ones, or null when nothing
     * changed (no request at all).
     */
    function change(order, drawn, hidden, was) {
        const next = withDrawnOrder(order, drawn);
        if (sameOrder(next, order) && sameSet(hidden, was)) return null;
        return { order: next, hidden: hidden.slice() };
    }

    /**
     * Where a dragged item goes: its index among the others, from where the pointer is ([y]) and the others' middles
     * ([middles], top to bottom, the dragged one left out).
     */
    function dropIndex(middles, y) {
        let at = 0;
        while (at < middles.length && y > middles[at]) at += 1;
        return at;
    }

    /** How far item [j] moves while one dragged from [from] would go to [to]: one item's room up (−1), down (1) or none. */
    function shiftOf(j, from, to) {
        if (j === from) return 0;
        if (from < to && j > from && j <= to) return -1;
        if (to < from && j >= to && j < from) return 1;
        return 0;
    }

    /** The item's name as said in Customize mode: "Library, shown, 2 of 8" (the console's words, already translated). */
    function editName(words, name, hidden, at, of) {
        return words.item.replace(':name', name).replace(':state', hidden ? words.hidden : words.shown).replace(':n', String(at + 1)).replace(':total', String(of));
    }

    /** What is said after a move: "Library moved to 2 of 8". */
    function movedWords(words, name, at, of) {
        return words.moved.replace(':name', name).replace(':n', String(at + 1)).replace(':total', String(of));
    }

    const api = { withDrawnOrder, movedBy, movedTo, toggled, sameOrder, sameSet, change, dropIndex, shiftOf, editName, movedWords };
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.ElSidebarCore = api;
})(typeof window !== 'undefined' ? window : globalThis);
