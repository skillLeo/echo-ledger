// The console's three levels of navigation (docs/PLAN_NAV_3_LEVELS.md) as plain decisions with no browser in them, so a
// test runs them under Node (tests/js/frame-core.test.mjs). resources/views/filament/v2/frame-script.blade.php reads
// the page, asks these what to do and does it, through window.ElFrameCore.
(function (root, factory) {
    const core = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = core;
    } else {
        root.ElFrameCore = core;
    }
})(typeof self !== 'undefined' ? self : this, function () {
    const FIELDS = ['input', 'textarea', 'select'];
    function isField(target) {
        return !! target && (FIELDS.includes(String(target.tagName || '').toLowerCase()) || target.field === true || target.editable === true || target.isContentEditable === true);
    }

    /**
     * Where a click on a rail icon goes (section 6, "remember per place"; section 0, "clicking the selected rail icon
     * resets that place"). s: {key (the place clicked), current (the place you are in, null on Home), home (its own
     * page), last (where you left that place, from this browser's memory), origin (this console's)}. On the place you
     * are in: its own page, and the memory goes ({go, reset: true}). On another: where you left it, when that is a page
     * of this console, else its own page ({go}).
     */
    function railTarget(s) {
        if (s.key === s.current) return { go: s.home, reset: true };
        return { go: sameConsole(s.last, s.origin) ? s.last : s.home, reset: false };
    }

    /** Whether a remembered address is a page of this console (never another site, never a script). */
    function sameConsole(address, origin) {
        if (typeof address !== 'string' || address === '' || address[0] !== '/' || address.startsWith('//')) return false;
        try {
            return new URL(address, origin).origin === origin;
        } catch (e) {
            return false;
        }
    }

    /**
     * What the rail does with a click when the panel is folded away (under the flyout width, or on a phone's drawer):
     * another place with a panel opens its panel as a flyout (the same one again closes it), the place you are in starts
     * over as on a computer and its flyout opens or closes too ('restart'), a place without one is followed.
     * s: {narrow, hasPanel, flyout (the place whose panel is open), key, current (the place you are in)}. Returns
     * 'open', 'close', 'restart' or 'go'.
     */
    function railFlyout(s) {
        if (! s.narrow || ! s.hasPanel) return 'go';
        if (s.key === s.current) return 'restart';
        return s.flyout === s.key ? 'close' : 'open';
    }

    /**
     * Whether focus goes back to what opened the flyout when it closes: after Esc and ⊟ (or ⌘\) always; after a click
     * outside it only when that click left focus nowhere a person works with (the body, the page's main, or the flyout
     * now hidden), never taking it from a field or button the click went to; after choosing something in it, never (the
     * page changes). how: 'escape' | 'toggle' | 'outside' | 'chosen'; lost: whether focus is on nothing a person works
     * with, or still in the flyout.
     */
    function flyoutFocusBack(how, lost) {
        if (how === 'escape' || how === 'toggle') return true;
        return how === 'outside' && lost === true;
    }

    /**
     * Whether focus was left nowhere after a click outside the flyout (so it may go back to the flyout's opener): on
     * nothing (null), on the page's body, on its main (a click there focuses the skip link's target), or still in the
     * flyout now hidden. Anything else the click focused keeps it: a field or a button, audio or video controls, a
     * frame, an element a script made focusable (tabindex -1). active, body, panel: the elements (panel may be null).
     */
    function focusLost(active, body, panel) {
        if (active === null || active === undefined || active === body) return true;
        if (typeof active.matches === 'function' && active.matches('main')) return true;
        return !! panel && typeof panel.contains === 'function' && panel.contains(active);
    }

    /** The dialogs a flyout leaves open behind it: Filament's, and any other dialog or alert dialog. */
    const DIALOGS = '.fi-modal, [role="dialog"], [role="alertdialog"]';

    /** Whether an event's target is in a dialog (a key, a click or the focus there never closes the flyout). */
    function inDialog(target) {
        return !! target && typeof target.closest === 'function' && target.closest(DIALOGS) !== null;
    }

    /**
     * This browser's memory of each place (where you left it, whether its panel was folded) belongs to one person in one
     * workspace: scope is an opaque name of both (person.workspace, from the server), so it never carries over to
     * someone else signing in here, and the login page forgets it all (signing out). what: 'last' | 'panel' | 'width'
     * (the Library's filters keep their width as the place 'filters').
     */
    function memoryKey(scope, what, place) {
        return 'el-nav:' + scope + ':' + what + ':' + place;
    }

    /** The unscoped keys kept before memory had a scope (the filters' width had one for all, el-lib-filters-width). */
    function unscoped(k) {
        return k.startsWith('el-nav-last:') || k.startsWith('el-nav-panel:') || k === 'el-lib-filters-width';
    }

    /**
     * The remembered keys to forget when scope signs in here: anyone else's (another person; the same person's other
     * workspaces stay) and the unscoped ones kept before memory had a scope. keys: this browser's storage keys.
     */
    function staleMemory(keys, scope) {
        const person = String(scope).split('.')[0];
        return keys.filter((k) => {
            if (typeof k !== 'string') return false;
            if (unscoped(k)) return true;
            if (! k.startsWith('el-nav:')) return false;
            return k.slice('el-nav:'.length).split(':')[0].split('.')[0] !== person;
        });
    }

    /** Every key of the places' memory, to forget on the login page (after signing out). */
    function allMemory(keys) {
        return keys.filter((k) => typeof k === 'string' && (k.startsWith('el-nav:') || unscoped(k)));
    }

    /**
     * Whether the panel shows beside the page for a place, from this browser's memory of it ('open', 'closed' or
     * nothing): open unless that place was folded. Home and a place without a panel: never.
     */
    function panelOpen(memory, hasPanel) {
        return hasPanel && memory !== 'closed';
    }

    /**
     * The frame's keys (section 6), on every page. e: {key, code, ctrlKey, metaKey, altKey, shiftKey, defaultPrevented,
     * target}; s: {mac, modal, rail (how many places the rail has, at most 6), items (how many of the panel's first
     * nine answer a number), place (the place you are in), flyouts (v21_panel_flyout)}. ⌘1…⌘6 (Ctrl off a Mac) open
     * the rail's places, Alt+1…9 the panel's first nine (saved views keep these, so the two never clash), ⌘\ hides or
     * shows the panel, ⌘, opens Settings as the apps' Settings… does. Not over a dialog. No number and no ⌘, while a
     * field or an editor has the focus (they leave the page and lose what was typed; Alt types letters there on a Mac);
     * ⌘\ works from a field too. In Settings already ⌘, is taken and does nothing, so the open group and what was typed
     * stay. Returns {do: 'rail' | 'item' | 'panel' | 'settings' | 'none', at?} or null.
     */
    function frameKey(e, s) {
        if (e.defaultPrevented || s.modal || e.shiftKey) return null;
        // UX-02 (s.flyouts): ⌃⌘S, the Mac's own Show/Hide Sidebar, as ⌘\ (from a field too); the S key in any layout.
        if (s.flyouts && s.mac && e.metaKey && e.ctrlKey && ! e.altKey && (e.code === 'KeyS' || String(e.key).toLowerCase() === 's')) return { do: 'panel' };
        const mod = s.mac ? e.metaKey && ! e.ctrlKey : e.ctrlKey && ! e.metaKey;
        const digit = /^Digit([1-9])$/.exec(e.code || '') || /^Numpad([1-9])$/.exec(e.code || '');
        if (mod && ! e.altKey) {
            if (e.code === 'Backslash' || e.key === '\\') return { do: 'panel' };
            if (e.code === 'Comma' || e.key === ',') {
                if (isField(e.target)) return null;
                return s.place === 'settings' ? { do: 'none' } : { do: 'settings' };
            }
            if (digit && ! isField(e.target)) {
                const at = Number(digit[1]) - 1;
                return at < Math.min(6, s.rail) ? { do: 'rail', at } : null;
            }
            return null;
        }
        if (e.altKey && ! e.metaKey && ! e.ctrlKey && digit && ! isField(e.target)) {
            const at = Number(digit[1]) - 1;
            return at < Math.min(9, s.items) ? { do: 'item', at } : null;
        }
        return null;
    }

    /**
     * UX-03: a panel's edge sets its width (the place's panel 200 to 360 px, the Library's filters 280 to 420 px), as
     * the desktop's ResizeEdge does. A width in its range, in whole pixels.
     */
    function clampWidth(width, min, max) {
        return Math.min(max, Math.max(min, Math.round(width)));
    }

    /** What a drag let go at raw px does: below closeBelow the panel closes ({close: true}), else {width} in range. */
    function dragEnd(raw, min, max, closeBelow) {
        return typeof closeBelow === 'number' && raw < closeBelow ? { close: true } : { width: clampWidth(raw, min, max) };
    }

    /** The keyboard's step: 8 px, 32 px with Shift. */
    function stepOf(shift) {
        return shift ? 32 : 8;
    }

    /**
     * Which way the pointer widens a panel: 1 when moving right widens it, -1 when moving left does. The place's panel
     * has its edge at its end ('end'); the filters sit at the page's end, so theirs is their start ('start'). Right to
     * left mirrors both.
     */
    function outward(rtl, side) {
        return (rtl ? -1 : 1) * (side === 'start' ? -1 : 1);
    }

    /** The width while dragging: the width at the start, moved by the pointer from x `from` to x `to`. */
    function dragWidth(start, from, to, rtl, side) {
        return start + outward(rtl, side) * (to - from);
    }

    /**
     * The edge's keys: ← and → move it 8 px (32 px with Shift), the way the edge goes on the screen, so right to left
     * they mirror with the page; Home and End the least and the most; Enter the usual width. With ⌘, Ctrl or Alt they are
     * someone else's. e: {key, shiftKey, ctrlKey, metaKey, altKey}; s: {width, min, max, rtl, side}. Returns {width},
     * {reset: true} or null.
     */
    function edgeKey(e, s) {
        if (e.ctrlKey || e.metaKey || e.altKey) return null;
        if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
            const way = (e.key === 'ArrowRight' ? 1 : -1) * outward(s.rtl, s.side);
            return { width: clampWidth(s.width + way * stepOf(e.shiftKey), s.min, s.max) };
        }
        if (e.key === 'Home') return { width: s.min };
        if (e.key === 'End') return { width: s.max };
        if (e.key === 'Enter') return { reset: true };
        return null;
    }

    /** A width this browser kept ('300'): a whole number in range, else null (the usual width). */
    function keptWidth(value, min, max) {
        if (typeof value !== 'string' || ! /^\d+$/.test(value)) return null;
        const width = Number(value);
        return width >= min && width <= max ? width : null;
    }

    /**
     * UX-02 (v21_panel_flyout), as the desktop's NavShell: from 1200 px the panel is docked beside the page; from 760 to
     * 1199 px it is a flyout over the page from the rail (docked when pinned there); below 760 px the whole frame is the
     * menu's drawer. These are CSS pixels, so zooming in can make the panel a flyout.
     */
    const DOCK_FROM = 1200;
    const RAIL_FROM = 760;

    /** How the panel is shown at a window width: 'dock', 'flyout' or 'drawer'. s: {pinned} (pinned in a small window). */
    function panelMode(width, s) {
        if (width >= DOCK_FROM) return 'dock';
        if (width >= RAIL_FROM) return s && s.pinned === true ? 'dock' : 'flyout';
        return 'drawer';
    }

    /** Whether the window is small (760 to 1199 px), where the panel's pin shows. */
    function smallWindow(width) {
        return width >= RAIL_FROM && width < DOCK_FROM;
    }

    /**
     * The ⊟ at the start of the top bar (UX-02): shown while the place's panel is off the screen beside a docked page, and
     * in a small window whenever the place has a panel (it opens and closes the flyout, saying whether it is open).
     * s: {mode, hasPanel, open (the panel beside the page), flyout (the place whose flyout is open), place}. Returns
     * {show, expanded} (expanded null when it says nothing).
     */
    function rowToggle(s) {
        if (! s.hasPanel || s.mode === 'drawer') return { show: false, expanded: null };
        if (s.mode === 'flyout') return { show: true, expanded: s.flyout === s.place };
        return { show: ! s.open, expanded: null };
    }

    return {
        isField, railTarget, sameConsole, railFlyout, flyoutFocusBack, focusLost, inDialog, memoryKey, staleMemory, allMemory, panelOpen, frameKey,
        clampWidth, dragEnd, stepOf, outward, dragWidth, edgeKey, keptWidth, DOCK_FROM, RAIL_FROM, panelMode, smallWindow, rowToggle,
    };
});
