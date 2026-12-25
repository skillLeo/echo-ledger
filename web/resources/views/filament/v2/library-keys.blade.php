{{--
    The v2.0 Library's keys and mouse (parity plan 3), only under ui_v2.library: J / K move through the list (so do ↓ ↑
    on a row, or on the page once a row is the current one; from a focused row the focus goes along), Enter opens, X
    selects, Esc clears the selection; Ctrl/Cmd+A selects all; Delete (or Backspace) deletes the selection, with Undo
    in the notice; on an Urdu keyboard layout the letters answer by their key's place (ElLibraryKeysCore.latinKey); while something is selected a click on a row adds or takes it away and Shift-click takes the range;
    right-click opens the row's menu, or the selection's when the row is part of it (UX-22, filament.v2.context-menu-script).
    The recording commands answer the apps' keys (ElLibraryKeysCore.commandKey): ⇧⌘L important, ⇧⌘U unread, F2 rename,
    ⌘I details, ⌥⌘F the filters, ⌘/ Help (Ctrl, Alt+Enter and Ctrl+Shift+F elsewhere); on a recording's page also ⇧⌘E
    Download and ⌘⌫ / Delete Move to Trash.
--}}
<script>
    {!! file_get_contents(resource_path('js/library-keys-core.cjs')) !!}

    (() => {
        if (window.elV2LibraryKeys) return;
        window.elV2LibraryKeys = true;
        const core = window.ElLibraryKeysCore;
        const field = (t) => t instanceof Element && t.closest('input, textarea, select, [contenteditable="true"]') !== null ? { typing: true }
            : (t instanceof Element && t.closest('button, a[href], summary, [role="button"], [role="menuitem"]') !== null ? { control: true } : t);
        const library = () => {
            const list = document.querySelector('.v2-library');
            const host = list ? list.closest('[wire\\:id]') : null;
            return list && host && window.Livewire ? { list, wire: window.Livewire.find(host.getAttribute('wire:id')) } : null;
        };
        const rowOf = (el) => el.closest('.fi-ta-record, .fi-ta-row') || el;
        const boxOf = (el) => rowOf(el).querySelector('input.fi-ta-record-checkbox');
        const checked = (lib) => Array.from(lib.list.querySelectorAll('input.fi-ta-record-checkbox:checked'));
        // What the table holds selected (its own count, which reaches past this page after "Select all N").
        const selected = (lib) => {
            const table = lib.list.closest('.fi-ta') || document.querySelector('.fi-ta');
            const data = table && window.Alpine ? window.Alpine.$data(table) : null;
            return data && typeof data.getSelectedRecordsCount === 'function' ? data.getSelectedRecordsCount() : checked(lib).length;
        };
        const wide = () => window.matchMedia('(min-width: 1024px)').matches;
        const modal = () => document.querySelector('.fi-modal-open[aria-modal="true"]') !== null;
        // A row's own link (what opens it): the focus is on a row there, and the arrows walk the list.
        const linkOf = (el) => rowOf(el).querySelector('.fi-ta-record-content');
        // The J / K row's recording: a redraw (Mark as important, unread, a rename) draws the rows again without their
        // mark, so it goes back on the same recording, and the next key, F2 and ⌘I still act on it.
        let current = null;
        const remark = () => {
            const lib = current ? library() : null;
            if (! lib || lib.list.querySelector('.el-kb-row')) return;
            const el = Array.from(lib.list.querySelectorAll('[data-recording]')).find((item) => item.dataset.recording === current);
            if (el) rowOf(el).classList.add('el-kb-row');
        };
        const redraws = () => window.Livewire.hook('morphed', () => requestAnimationFrame(remark));
        if (window.Livewire) redraws(); else document.addEventListener('livewire:init', redraws, { once: true });
        document.addEventListener('livewire:navigated', () => { current = null; });
        document.addEventListener('keydown', (e) => {
            const lib = library();
            if (! lib) return;
            const items = Array.from(lib.list.querySelectorAll('[data-recording]'));
            const all = lib.list.querySelector('input.fi-ta-page-checkbox');
            const on = checked(lib);
            const focusAt = e.target instanceof Element ? items.findIndex((el) => linkOf(el) === e.target) : -1;
            const act = core.keyAction({ key: e.key, code: e.code, shiftKey: e.shiftKey, ctrlKey: e.ctrlKey, metaKey: e.metaKey, altKey: e.altKey,
                defaultPrevented: e.defaultPrevented, target: field(e.target), onRow: focusAt >= 0, onPage: e.target === document.body || e.target === document.documentElement }, {
                modal: modal(), items: items.length, at: items.findIndex((el) => rowOf(el).classList.contains('el-kb-row')), focusAt,
                checked: on.length, selected: selected(lib), allChecked: !! (all && all.checked),
            });
            if (! act) return;
            if (act.do === 'none') { e.preventDefault(); return; }
            if (act.do === 'select-all') {
                if (all) { e.preventDefault(); all.click(); }
            } else if (act.do === 'move') {
                e.preventDefault();
                items.forEach((el) => rowOf(el).classList.remove('el-kb-row'));
                rowOf(items[act.at]).classList.add('el-kb-row');
                current = items[act.at].dataset.recording;
                rowOf(items[act.at]).scrollIntoView({ block: 'nearest' });
                if (act.focus) linkOf(items[act.at])?.focus();
            } else if (act.do === 'open') {
                e.preventDefault();
                const id = items[act.at].dataset.recording;
                if (wide()) lib.wire.selectRecording(id); else window.location.href = window.location.pathname.replace(/\/$/, '') + '/' + id;
            } else if (act.do === 'toggle') {
                const box = boxOf(items[act.at]);
                if (box) { e.preventDefault(); box.click(); }
            } else if (act.do === 'clear') {
                e.preventDefault();
                on.forEach((b) => b.click());
            } else if (act.do === 'delete') {
                const del = document.querySelector('.v2-sel-actions [data-selection-delete]') || document.querySelector('[data-selection-delete]');
                if (del) { e.preventDefault(); del.click(); }
            }
        });
        // Selection mode: while something is selected a row click adds or takes away; Shift takes the range (the
        // table's own Shift-click on the checkbox); with row_menu_v2 Cmd/Ctrl-click starts it too.
        const rowMenu = @js(\App\Filament\Support\ConsoleV2::rowMenu());
        document.addEventListener('click', (e) => {
            const row = e.target instanceof Element ? e.target.closest('.v2-library [data-recording]') : null;
            const lib = library();
            if (! lib) return;
            const act = core.clickAction({ button: e.button, shiftKey: e.shiftKey, metaKey: e.metaKey, ctrlKey: e.ctrlKey, target: field(e.target) }, {
                inRow: !! row, onControl: !! (row && e.target.closest('button, input')), checked: checked(lib).length, rowMenu,
            });
            const box = act && boxOf(row);
            if (! box) return;
            e.preventDefault();
            e.stopPropagation();
            box.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, shiftKey: e.shiftKey }));
        }, true);
        // Right-click: the row's menu, or the selection's when the row is part of it (UX-22: ours, filament.v2.
        // context-menu-script); ⋮ of the selection while it is every page's (its rows are not all here), and the row's
        // ⋯ where the page has no menu of its own.
        document.addEventListener('contextmenu', (e) => {
            const row = e.target instanceof Element ? e.target.closest('.v2-library [data-recording]') : null;
            const lib = library();
            if (! lib) return;
            const box = row && boxOf(row);
            const act = core.contextAction({ target: field(e.target) }, { inRow: !! row, rowChecked: !! (box && box.checked), checked: checked(lib).length });
            const table = lib.list.closest('.fi-ta') || document.querySelector('.fi-ta');
            const data = table && window.Alpine ? window.Alpine.$data(table) : null;
            const everyPage = !! (data && data.isTrackingDeselectedRecords);
            const menu = window.elV2ContextMenu;
            if (act && menu && ! (act === 'selection-menu' && everyPage)
                && menu.openFor(act === 'selection-menu' ? menu.rowsFor(row) : [row], { x: e.clientX, y: e.clientY }, lib.wire, false, menu.picked(row))) {
                e.preventDefault();
                return;
            }
            const more = act === 'selection-menu' ? (document.querySelector('.v2-sel-actions button[data-selection-more], .v2-sel-actions [data-selection-more] button') || document.querySelector('button[data-selection-more], [data-selection-more] button'))
                : (act === 'row-menu' ? rowOf(row).querySelector('button.fi-ac-icon-btn-group') : null);
            if (! more) return;
            e.preventDefault();
            // Filament's menus open on a left-button mousedown; on the next tick, as the right button's own events would
            // close a menu opened now.
            setTimeout(() => more.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true, button: 0 })), 0);
        });
        // The recording commands' keys, as the apps' (ElLibraryKeysCore.commandKey): on a recording's own page its own
        // actions; in the Library the selection's, else the recording open on the right, else the current row's
        // (Mark as important and as unread for any of them, Rename… and Recording details for one); ⌘/ Help everywhere.
        const mac = /mac|iphone|ipad/i.test(navigator.userAgentData?.platform || navigator.platform || '');
        const PAGE_ACTIONS = { 'recording.important': 'important', 'recording.unread': 'unread', 'file.export': 'download', 'file.rename': 'rename', 'recording.moveToTrash': 'delete' };
        document.addEventListener('keydown', (e) => {
            const id = core.commandKey({ key: e.key, code: e.code, shiftKey: e.shiftKey, ctrlKey: e.ctrlKey, metaKey: e.metaKey, altKey: e.altKey,
                defaultPrevented: e.defaultPrevented, target: field(e.target) }, { mac, modal: modal() });
            if (! id) return;
            if (id === 'help.shortcuts') {
                e.preventDefault();
                window.dispatchEvent(new CustomEvent('el-help'));
                return;
            }
            const page = document.querySelector('[data-recording-page]')?.closest('[wire\\:id]');
            if (page && window.Livewire && PAGE_ACTIONS[id]) {
                e.preventDefault();
                window.Livewire.find(page.getAttribute('wire:id'))?.mountAction(PAGE_ACTIONS[id]);
                return;
            }
            const lib = library();
            if (! lib) return;
            if (id === 'view.filters') {
                const shellEl = document.querySelector('.v2-lib-shell');
                const data = shellEl && window.Alpine ? window.Alpine.$data(shellEl) : null;
                if (data && typeof data.toggleFilters === 'function') { e.preventDefault(); data.toggleFilters(); }
                return;
            }
            const items = Array.from(lib.list.querySelectorAll('[data-recording]'));
            const row = items.find((el) => rowOf(el).classList.contains('el-kb-row'));
            const open = document.querySelector('[data-recording-drawer]')?.dataset.recordingDrawer;
            const on = checked(lib).map((box) => box.value).filter((v) => v);
            const ids = on.length > 0 ? on : (open ? [open] : (row ? [row.dataset.recording] : []));
            if (ids.length === 0) return;
            if (id === 'recording.important' || id === 'recording.unread') {
                e.preventDefault();
                lib.wire.menuAction(id, ids, null, false);
            } else if (id === 'file.rename' && ids.length === 1) {
                e.preventDefault();
                lib.wire.menuAction('file.rename', ids, null, false);
            } else if (id === 'recording.details' && ids.length === 1) {
                e.preventDefault();
                if (wide()) lib.wire.selectRecording(ids[0]); else window.location.href = window.location.pathname.replace(/\/$/, '') + '/' + ids[0];
            } else if (id === 'recording.moveToTrash' && e.metaKey && on.length > 0 && on.length === selected(lib)) {
                // ⌘⌫ as Delete (keyAction): the selection on screen, with Undo in the notice.
                const del = document.querySelector('.v2-sel-actions [data-selection-delete]') || document.querySelector('[data-selection-delete]');
                if (del) { e.preventDefault(); del.click(); }
            }
        });
    })();
</script>
