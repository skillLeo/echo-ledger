{{--
    The new Library's filter panel and keys (2.0.0-p, docs/PLAN_LIBRARY_FILTERS.md sections 1 and 5), only under
    ui_v2.library. elV2LibraryShell keeps the panel open or closed (remembered by this browser, closed by default) and
    makes it a drawer over the list when the window is narrower than --el-breakpoint-panel (tokens.css), a modal dialog
    then; the keys: F opens or closes the filters while the Library has the focus (WCAG 2.1.4), ⌘F / Ctrl+F goes to the
    search, and Esc closes the panel before it clears a selection (the numbers are the frame's: filament.v2.frame-script).
    ElLibraryKeysCore.shellKey decides (tests/js). On every page
    of the console, ⌘[ / ⌘] (Ctrl+[ / Ctrl+] off a Mac) go Back and Forward (ElLibraryKeysCore.historyKey). UX-03: with
    the three levels (config.widths) the filters' edge sets their width, kept in this browser with the places' memory
    (ElFrameCore.memoryKey under config.scope: one person's in one workspace, forgotten on signing out).
--}}
<script>
    (() => {
        if (window.elV2LibraryShell) return;
        window.elV2LibraryShell = true;
        const remembered = () => { try { return localStorage.getItem('el-lib-filters') === 'open'; } catch (e) { return false; } };
        const remember = (open) => { try { localStorage.setItem('el-lib-filters', open ? 'open' : 'closed'); } catch (e) { /* private window */ } };
        const keptWidth = (key) => { try { return localStorage.getItem(key); } catch (e) { return null; } };
        const keepWidth = (key, width) => {
            try { if (width === null) localStorage.removeItem(key); else localStorage.setItem(key, String(width)); } catch (e) { /* private window */ }
        };
        const register = () => window.Alpine.data('elV2LibraryShell', (config) => ({
            filtersOpen: false,
            drawer: false,
            // UX-03: the filters' width as their edge set it (null: the usual 320), read before they first open.
            filtersWidth: null,
            init() {
                const widths = config && config.widths;
                if (widths && window.ElFrameCore) this.filtersWidth = window.ElFrameCore.keptWidth(keptWidth(this.widthKey()), widths.min, widths.max);
                // The design token --el-breakpoint-panel (1280): narrower than it, the panel is a drawer over the list. With
                // the three levels (config.side) the filters come from the right and stay beside the list from --el-breakpoint-wide.
                const panel = getComputedStyle(document.documentElement).getPropertyValue((config && config.side) || '--el-breakpoint-panel').trim() || '0';
                const wide = window.matchMedia('(min-width: ' + panel + ')');
                const decide = () => { this.drawer = ! wide.matches; this.filtersOpen = this.drawer ? false : remembered(); };
                decide();
                wide.addEventListener('change', decide);
                this.offWide = () => wide.removeEventListener('change', decide);
                this.onFilters = (e) => {
                    const d = e.detail || {};
                    if (d.action === 'close') this.closeFilters(); else if (d.action === 'open' || d.open) this.openFilters(d.section); else this.toggleFilters();
                };
                this.onNewView = () => this.$wire.mountAction('saveView');
                window.addEventListener('el-filters', this.onFilters);
                window.addEventListener('el-new-view', this.onNewView);
                if (config && config.compose) this.$nextTick(() => this.$wire.mountAction('saveView'));
                // A view's menu › Edit filters… (UX-22 3b): the view, its filter panel open (Save changes keeps them).
                if (config && config.edit) this.$nextTick(() => this.openFilters());
            },
            destroy() {
                window.removeEventListener('el-filters', this.onFilters);
                window.removeEventListener('el-new-view', this.onNewView);
                this.offWide?.();
            },
            // The filters' width's key: the place 'filters' in the places' memory.
            widthKey() { return window.ElFrameCore.memoryKey(config.scope, 'width', 'filters'); },
            toggleFilters() { this.filtersOpen ? this.closeFilters() : this.openFilters(); },
            openFilters(section) {
                this.filtersOpen = true;
                if (! this.drawer) remember(true);
                this.$nextTick(() => {
                    const panel = this.$el.querySelector('#v2-lib-filters');
                    const target = section ? panel?.querySelector('[data-section="' + section + '"]') : null;
                    panel?.querySelectorAll('.is-target').forEach((el) => el.classList.remove('is-target'));
                    if (target) { target.classList.add('is-target'); target.scrollIntoView({ block: 'nearest' }); }
                    (target?.querySelector('input') || panel?.querySelector('input, button'))?.focus({ preventScroll: !! target });
                });
            },
            closeFilters() {
                this.filtersOpen = false;
                if (! this.drawer) remember(false);
                this.$nextTick(() => this.$el.querySelector('[data-filters-button]')?.focus());
            },
            // null forgets the width: the usual one again.
            setFiltersWidth(width) {
                this.filtersWidth = width;
                keepWidth(this.widthKey(), width);
            },
            filtersEdgeKeys(e) {
                const widths = config.widths;
                const act = window.ElFrameCore.edgeKey(e, { width: this.filtersWidth ?? widths.usual, min: widths.min, max: widths.max,
                    rtl: getComputedStyle(e.currentTarget).direction === 'rtl', side: 'start' });
                if (act === null) return;
                e.preventDefault();
                this.setFiltersWidth(act.reset ? null : act.width);
            },
            // As the place's panel's edge (filament.v2.frame-script): the pointer captured, only the filters' own width
            // changing while it moves, fading below the closing width; let go there they close, keeping their width.
            filtersEdgeDown(e) {
                if (e.button !== 0) return;
                e.preventDefault();
                const core = window.ElFrameCore;
                const widths = config.widths;
                const edge = e.currentTarget;
                const panel = edge.closest('.v2-lib-panel');
                const rtl = getComputedStyle(edge).direction === 'rtl';
                const start = this.filtersWidth ?? widths.usual;
                const before = panel?.style.getPropertyValue('--el-filters-width') ?? '';
                const from = e.clientX;
                let raw = start;
                const move = (m) => {
                    raw = core.dragWidth(start, from, m.clientX, rtl, 'start');
                    const width = core.clampWidth(raw, widths.min, widths.max);
                    panel?.style.setProperty('--el-filters-width', width + 'px');
                    panel?.toggleAttribute('data-closing', raw < widths.close);
                    edge.setAttribute('aria-valuenow', String(width));
                };
                const end = (keep) => {
                    edge.removeEventListener('pointermove', move);
                    edge.removeEventListener('pointerup', up);
                    edge.removeEventListener('pointercancel', cancel);
                    edge.removeEventListener('lostpointercapture', cancel);
                    window.removeEventListener('blur', cancel);
                    document.body.classList.remove('el-resizing');
                    panel?.removeAttribute('data-closing');
                    if (before) panel?.style.setProperty('--el-filters-width', before); else panel?.style.removeProperty('--el-filters-width');
                    edge.setAttribute('aria-valuenow', String(this.filtersWidth ?? widths.usual));
                    if (! keep) return;
                    const done = core.dragEnd(raw, widths.min, widths.max, widths.close);
                    if (done.close) this.closeFilters(); else if (done.width !== start) this.setFiltersWidth(done.width);
                };
                const up = () => end(true);
                const cancel = () => end(false);
                try { edge.setPointerCapture(e.pointerId); } catch (err) { /* a pointer already gone */ }
                document.body.classList.add('el-resizing');
                edge.addEventListener('pointermove', move);
                edge.addEventListener('pointerup', up);
                edge.addEventListener('pointercancel', cancel);
                edge.addEventListener('lostpointercapture', cancel);
                window.addEventListener('blur', cancel);
            },
        }));
        if (window.Alpine) register(); else document.addEventListener('alpine:init', register);

        // ⌘[ / ⌘] (Ctrl+[ / Ctrl+] off a Mac): Back and Forward on every page of the console (ElLibraryKeysCore.historyKey),
        // asked as the key bubbles up, so an editor of rich text that uses it (outdent, indent) has claimed it first.
        const mac = /mac|iphone|ipad/i.test(navigator.userAgentData?.platform || navigator.platform || '');
        document.addEventListener('keydown', (e) => {
            const core = window.ElLibraryKeysCore;
            if (! core || typeof core.historyKey !== 'function') return;
            // Any field left over (an input, a text area, a list, an editor that did not claim the key) and a dialog keep the page and the typing.
            const where = (t) => ! (t instanceof Element) ? t
                : (t.closest('[contenteditable]:not([contenteditable="false"])') !== null ? { editable: true } : (t.closest('input, textarea, select') !== null ? { field: true } : t));
            const way = core.historyKey({ key: e.key, code: e.code, ctrlKey: e.ctrlKey, metaKey: e.metaKey, altKey: e.altKey, shiftKey: e.shiftKey,
                defaultPrevented: e.defaultPrevented, target: where(e.target) }, { mac, modal: document.querySelector('.fi-modal-open[aria-modal="true"]') !== null });
            if (! way) return;
            e.preventDefault();
            if (way === 'stay') return;
            e.stopImmediatePropagation();
            if (way === 'back') window.history.back(); else window.history.forward();
        });

        // The keys, before the list's own (library-keys): ElLibraryKeysCore.shellKey decides.
        document.addEventListener('keydown', (e) => {
            const shellEl = document.querySelector('.v2-lib-shell');
            const core = window.ElLibraryKeysCore;
            if (! shellEl || ! core || typeof core.shellKey !== 'function') return;
            const data = window.Alpine ? window.Alpine.$data(shellEl) : null;
            const field = (t) => t instanceof Element && t.closest('input, textarea, select, [contenteditable="true"]') !== null ? { typing: true } : t;
            // The single key F answers only while the Library has the focus (WCAG 2.1.4): the list, its toolbar or the panel.
            const act = core.shellKey({ key: e.key, code: e.code, shiftKey: e.shiftKey, ctrlKey: e.ctrlKey, metaKey: e.metaKey, altKey: e.altKey, defaultPrevented: e.defaultPrevented, target: field(e.target) }, {
                modal: document.querySelector('.fi-modal-open[aria-modal="true"]') !== null, panelOpen: !! (data && data.filtersOpen),
                focused: e.target instanceof Element && shellEl.contains(e.target),
            });
            if (! act) return;
            e.preventDefault();
            e.stopImmediatePropagation();
            if (act.do === 'search') {
                const box = shellEl.querySelector('.fi-ta-search-field input, input[type="search"]');
                box?.focus();
                box?.select();
            } else if (act.do === 'toggle-filters') {
                data?.toggleFilters();
            } else if (act.do === 'close-filters') {
                data?.closeFilters();
            } else if (act.do === 'help') {
                window.dispatchEvent(new CustomEvent('el-help'));
            }
        }, true);
    })();
</script>
