// The v2.0 Library selection's choices with no browser in them (parity plan 3), so a test runs them under Node
// (tests/js/library-selection-core.test.mjs); resources/views/filament/v2/library-selection.blade.php reads the page and
// asks these, through window.ElLibrarySelectionCore.
(function (root, factory) {
    const core = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = core;
    } else {
        root.ElLibrarySelectionCore = core;
    }
})(typeof self !== 'undefined' ? self : this, function () {
    /**
     * Whether ⋮ offers Mark important ('important') or Unmark important ('unimportant') for the selected rows, by the
     * apps' rule (as Pin and Unpin on the desktop): Mark unless every one is important, Unmark unless none is, both when
     * it is mixed. flags: each selected row's data-important ('1' or '0'); anything else (a row not drawn, a selection
     * of every page) is not known, and then both are offered.
     */
    function importantShows(which, flags) {
        return shows(which, flags);
    }

    /** PIN-01: each of ⋮'s on/off actions, the row's data-* it is read from, and whether it turns that on. */
    const TOGGLES = {
        important: ['important', true], unimportant: ['important', false],
        pin: ['pinned', true], unpin: ['pinned', false],
        keep: ['kept', true], unkeep: ['kept', false],
    };

    /** The row's flag an action of ⋮ is offered by (data-pinned for Pin and Unpin…), or null for one always offered. */
    function flagOf(which) {
        return Object.prototype.hasOwnProperty.call(TOGGLES, which) ? TOGGLES[which][0] : null;
    }

    /**
     * Whether ⋮ offers `which` for the selected rows, by the apps' rule for every on/off pair (PIN-01): Pin unless every
     * one is pinned, Unpin unless none is, both when mixed; the same for Mark as important / Not important and Keep
     * forever / Delete with plan. flags: each selected row's flag for it ('1' or '0'); anything else (a row not drawn, a
     * selection of every page) is not known, and then both are offered. Any other action is always offered.
     */
    function shows(which, flags) {
        if (! flagOf(which) || ! flags.length || flags.some((f) => f !== '1' && f !== '0')) return true;
        return TOGGLES[which][1] ? ! flags.every((f) => f === '1') : ! flags.every((f) => f === '0');
    }

    return { importantShows, shows, flagOf };
});
