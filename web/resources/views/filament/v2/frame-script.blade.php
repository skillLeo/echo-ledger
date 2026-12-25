{{--
    The three levels' behaviour (docs/PLAN_NAV_3_LEVELS.md section 6), only under ConsoleV2::frame(). elV2Frame keeps
    each place's panel open or folded (remembered by this browser for each place), folds it away under the flyout width
    (--el-breakpoint-flyout), where a rail icon opens it over the page and choosing closes it, remembers where you left
    each place (its page with its filters and view) so its rail icon brings you back there, and starts a place over when
    its icon is clicked while you are in it (under the flyout width too, its flyout opening with it). A flyout gives focus
    back to what opened it after Esc, ⊟ or a click outside, and its rail icon says aria-expanded. The memory is one
    person's in one workspace (config.scope), anyone else's goes, and the login page forgets it all (forget-places).
    The keys: ⌘1…⌘6 (Ctrl off a Mac) the rail's places, Alt+1…9 the panel's first nine (never in a field), ⌘\ the
    panel. UX-03: the panel's edge sets its width, kept for each place and put on the page before its first paint.
    UX-02 (config.flyouts, v21_panel_flyout): docked from 1200 px; from 760 to 1199 px the rail stays and the panel is a
    flyout over a scrim (the page behind it inert) unless pinned there; the top bar's ⊟ while it is off the screen; ⌃⌘S.
    ElFrameCore decides (resources/js/frame-core.cjs, tests/js).
--}}
@php
    $edge = \App\Filament\Support\NavFrame::panelEdge();
    $flyouts = \App\Filament\Support\ConsoleV2::panelFlyout();
@endphp
<script>
    {!! file_get_contents(resource_path('js/frame-core.cjs')) !!}
</script>
<script>
    // UX-03: the place's panel at the width its edge was given in this browser, set before the page is first drawn, so
    // the panel and the page beside it never move once shown (elV2Frame keeps it from then on).
    (() => {
        const core = window.ElFrameCore;
        try {
            const kept = localStorage.getItem(core.memoryKey(@js(\App\Filament\Support\NavFrame::memoryScope()), 'width', @js(\App\Filament\Support\NavFrame::place() ?? 'home')));
            const width = core.keptWidth(kept, @js($edge['min']), @js($edge['max']));
            if (width !== null) document.documentElement.style.setProperty('--el-panel-width', width + 'px');
        } catch (e) { /* a private window keeps nothing */ }
    })();
</script>
@if ($flyouts)
    <script>
        // UX-02: how the panel shows at this width (docked, a flyout or the phone's drawer; pinned in a small window), on
        // the root before the first paint, so the rail and the page are drawn in place at once (elV2Frame follows it).
        (() => {
            const core = window.ElFrameCore;
            let pinned = false;
            try { pinned = localStorage.getItem(core.memoryKey(@js(\App\Filament\Support\NavFrame::memoryScope()), 'pinned', 'small')) === '1'; } catch (e) { /* a private window */ }
            document.documentElement.dataset.elPanel = core.panelMode(window.innerWidth, { pinned });
        })();
    </script>
@endif
<script>
    (() => {
        if (window.elV2FrameReady) return;
        window.elV2FrameReady = true;
        const store = {
            get(key) { try { return localStorage.getItem(key); } catch (e) { return null; } },
            set(key, value) { try { localStorage.setItem(key, value); } catch (e) { /* a private window */ } },
            drop(key) { try { localStorage.removeItem(key); } catch (e) { /* a private window */ } },
        };
        const token = (name, fallback) => {
            const css = getComputedStyle(document.documentElement);
            return css.getPropertyValue(name).trim() || css.getPropertyValue(fallback).trim();
        };
        const session = {
            take(key) { try { const v = sessionStorage.getItem(key); sessionStorage.removeItem(key); return v; } catch (e) { return null; } },
            set(key, value) { try { sessionStorage.setItem(key, value); } catch (e) { /* a private window */ } },
        };
        const keys = () => { try { return Object.keys(localStorage); } catch (e) { return []; } };
        const wide = () => window.matchMedia('(min-width: ' + token('--el-breakpoint-medium', '--el-breakpoint-medium') + ')').matches;
        const register = () => window.Alpine.data('elV2Frame', (config) => ({
            place: config.place,
            panels: config.panels || [],
            scope: config.scope || '',
            flyout: null,
            opener: null,
            peeking: false,
            narrow: false,
            edge: config.edge || { min: 200, max: 360, close: 160, usual: 260 },
            edges: config.edges || {},
            // UX-03: the shown panel's width as its edge set it for that place (null: the usual width).
            width: null,
            // UX-02 (v21_panel_flyout): how the panel shows ('dock', 'flyout' or 'drawer'), whether the window is small
            // (760 to 1199 px, where the pin shows) and whether it is pinned there.
            flyouts: config.flyouts === true,
            mode: null,
            small: false,
            pinned: false,
            showLabel: config.show ?? null,
            // What the frame listens to outside itself (the window, the document, the window's widths, Livewire), taken
            // off again in destroy(): a page reached by wire:navigate starts a new frame, which listens for itself.
            offs: [],
            init() {
                const core = window.ElFrameCore;
                // This browser's memory is this person's in this workspace: anyone else's (and the unscoped kind) goes.
                core.staleMemory(keys(), this.scope).forEach((k) => store.drop(k));
                // The flyout shows another place's panel at that place's width, and the place's own once it closes.
                this.applyWidth();
                this.$watch('flyout', () => this.applyWidth());
                if (this.flyouts) {
                    this.initFlyouts();
                } else {
                    this.initFolding();
                }
                // The place started over from its rail icon under the flyout width: its flyout opens on the new page.
                const reopen = session.take('el-nav-flyout');
                if (reopen !== null && reopen === this.place && this.narrow && this.hasPanel(this.place)) {
                    this.openFlyout(this.place, this.$root.querySelector('[data-rail="' + this.place + '"]'));
                }
                // Where you are in this place: its page with its filters and view, for its rail icon next time.
                if (this.place) {
                    const save = () => store.set(this.memory('last', this.place), location.pathname + location.search + location.hash);
                    save();
                    this.listen(window, 'pagehide', save);
                    this.listen(window, 'popstate', save);
                    // The Library writes its filters and view into the address after each of its requests.
                    const unhook = window.Livewire?.hook?.('commit', ({ succeed }) => succeed(() => setTimeout(save, 0)));
                    if (typeof unhook === 'function') this.offs.push(unhook);
                }
            },
            destroy() {
                this.offs.splice(0).forEach((off) => off());
            },
            listen(target, type, handler) {
                target.addEventListener(type, handler);
                this.offs.push(() => target.removeEventListener(type, handler));
            },
            // Without the flyouts (as before UX-02): docked from the flyout width, a flyout down to the medium width.
            initFolding() {
                const core = window.ElFrameCore;
                const flyoutAt = window.matchMedia('(min-width: ' + token('--el-breakpoint-flyout', '--el-breakpoint-medium') + ')');
                const decide = () => {
                    this.narrow = ! flyoutAt.matches;
                    this.flyout = null;
                    const sidebar = window.Alpine.store('sidebar');
                    // On a computer the panel sits beside the page as this place was left; under the flyout width it folds away.
                    if (wide()) {
                        const open = ! this.narrow && core.panelOpen(store.get(this.memory('panel', this.place)), this.hasPanel(this.place));
                        open ? sidebar.open() : sidebar.close();
                    }
                };
                decide();
                this.listen(flyoutAt, 'change', decide);
            },
            // UX-02: the panel's way at each width (ElFrameCore.panelMode: docked from 1200 px, a flyout from 760 px unless
            // pinned, the drawer below), on the root for the stylesheet. From 760 px the rail stays, so Filament's sidebar is
            // told it is not the phone's drawer there (it would make the rail inert and close it). The flyout's scrim keeps
            // the page behind it inert, and the top bar's ⊟ follows the panel (Alpine store elPanel).
            initFlyouts() {
                const core = window.ElFrameCore;
                this.pinned = store.get(this.memory('pinned', 'small')) === '1';
                this.decideFlyouts();
                // Each width the way changes at (the medium one is where Filament's sidebar changes its own): the frame decides
                // at once.
                [core.RAIL_FROM + 'px', token('--el-breakpoint-medium', '--el-breakpoint-medium'), core.DOCK_FROM + 'px'].forEach((width) => {
                    this.listen(window.matchMedia('(min-width: ' + width + ')'), 'change', () => {
                        const had = document.activeElement;
                        this.decideFlyouts();
                        this.keepFocus(had);
                    });
                });
                // Filament's sidebar store says it is the phone's drawer again under the medium width as the window crosses
                // it (its query is made again on each page, so it hears the change after the frame's), which would make the
                // rail inert and close the panel. Outside the drawer the frame puts it back as soon as it changes, before the
                // browser draws: no frame drawn as the drawer in between, and focus stays where it was.
                this.$watch('$store.sidebar.isMobile', (mobile) => {
                    if (! mobile || this.mode === null || this.mode === 'drawer') return;
                    const had = document.activeElement;
                    this.applySidebar();
                    this.keepFocus(had);
                });
                // It says so on each page too (livewire:navigated, the first one included), its own listener just before this
                // one: the frame's way again at once, before anything is drawn, so a panel pinned in a small window (docked)
                // stays open as this place was left, and an open flyout stays open.
                this.listen(document, 'livewire:navigated', () => {
                    if (this.mode === 'drawer') return;
                    const had = document.activeElement;
                    this.applySidebar();
                    this.keepFocus(had);
                });
                this.$watch('flyout', (key) => document.querySelector('.fi-main')?.toggleAttribute('inert', key !== null && this.mode === 'flyout'));
            },
            // The top bar's ⊟ (x-effect on the frame, so it follows the mode, the flyout and the sidebar's store).
            syncRowToggle() {
                const row = window.ElFrameCore.rowToggle({ mode: this.mode, hasPanel: this.hasPanel(this.place), open: window.Alpine.store('sidebar').isOpen,
                    flyout: this.flyout, place: this.place });
                const toggle = window.Alpine.store('elPanel');
                toggle.show = row.show;
                toggle.expanded = row.expanded;
                toggle.label = this.showLabel;
            },
            decideFlyouts() {
                const core = window.ElFrameCore;
                const mode = core.panelMode(window.innerWidth, { pinned: this.pinned });
                // An open flyout stays while the way stays (across the medium width, say); a new way closes it as the toggle
                // does (focus back to what opened it).
                if (mode !== this.mode && this.flyout !== null) this.closeFlyout('toggle');
                this.mode = mode;
                this.small = core.smallWindow(window.innerWidth);
                this.narrow = this.mode === 'flyout';
                document.documentElement.dataset.elPanel = this.mode;
                this.applySidebar();
            },
            // Filament's sidebar as the way says: the phone's drawer (Filament's own, closed until its menu button opens it),
            // else beside the rail (never the drawer there), the panel docked as this place was left or folded for the flyout.
            applySidebar() {
                const sidebar = window.Alpine.store('sidebar');
                if (this.mode === 'drawer') {
                    if (! sidebar.isMobile) {
                        sidebar.isMobile = true;
                        if (sidebar.isOpen) sidebar.close();
                    }
                    return;
                }
                sidebar.isMobile = false;
                const open = ! this.narrow && window.ElFrameCore.panelOpen(store.get(this.memory('panel', this.place)), this.hasPanel(this.place));
                open ? sidebar.open() : sidebar.close();
            },
            // Focus that fell to the page's body while the frame was inert for a moment goes back where it was, if that
            // still shows.
            keepFocus(had) {
                if (! (had instanceof HTMLElement) || had === document.body) return;
                this.$nextTick(() => {
                    const now = document.activeElement;
                    if ((now === null || now === document.body) && had.isConnected && had.closest('[inert]') === null && had.getClientRects().length > 0) {
                        had.focus({ preventScroll: true });
                    }
                });
            },
            // The pin (a small window): pinned, the panel stays beside the page there (shown, also when this place's was
            // hidden); unpinned, it is a flyout again, closed, and focus goes to the top bar's ⊟. Kept for small windows.
            togglePin() {
                this.pinned = ! this.pinned;
                store.set(this.memory('pinned', 'small'), this.pinned ? '1' : '0');
                if (this.pinned && this.hasPanel(this.place)) store.set(this.memory('panel', this.place), 'open');
                this.decideFlyouts();
                this.$nextTick(() => (this.pinned
                    ? this.$root.querySelector('[data-panel="' + this.place + '"] [data-panel-pin]')
                    : document.querySelector('[data-panel-row-toggle]'))?.focus());
            },
            // The top bar's ⊟: in a small window it opens or closes the flyout; beside the page it shows the panel again.
            rowToggle(e) {
                const button = e?.detail?.button instanceof HTMLElement ? e.detail.button : null;
                if (! this.hasPanel(this.place)) return;
                if (this.folded()) {
                    // The click is outside the frame, so the frame's click.outside would close a flyout opened now: it
                    // opens once that click is over.
                    if (this.flyout !== null) this.closeFlyout('toggle'); else setTimeout(() => this.openFlyout(this.place, button));
                    return;
                }
                this.togglePanel();
                this.$nextTick(() => this.$root.querySelector('[data-panel="' + this.place + '"] [data-panel-toggle]')?.focus());
            },
            memory(what, place) { return window.ElFrameCore.memoryKey(this.scope, what, place); },
            hasPanel(key) { return this.panels.includes(key); },
            // A dialog opened from the flyout (⋮ › Rename, + New label) is the flyout's own: a key, a click or the focus in
            // it never closes the flyout, so focus comes back to what opened the dialog when it closes.
            inDialog(target) { return window.ElFrameCore.inDialog(target); },
            shown() { return this.flyout ?? this.place; },
            folded() { return this.flyouts ? this.narrow || this.mode === 'drawer' : this.narrow || ! wide(); },
            // The rail icon's state for assistive tools while its panel is a flyout: expanded or not, and what it opens.
            expanded(el, key) {
                if (this.narrow && this.hasPanel(key)) {
                    el.setAttribute('aria-expanded', String(this.flyout === key));
                    el.setAttribute('aria-controls', 'v2-panel-' + key);
                } else {
                    el.removeAttribute('aria-expanded');
                    el.removeAttribute('aria-controls');
                }
            },
            openFlyout(key, opener) {
                this.flyout = key;
                this.opener = opener instanceof HTMLElement ? opener : null;
                this.$nextTick(() => this.$root.querySelector('[data-panel="' + key + '"] .v2-panel-body a, [data-panel="' + key + '"] .v2-panel-body input')?.focus());
            },
            railClick(e, key) {
                if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
                const core = window.ElFrameCore;
                const home = e.currentTarget.getAttribute('href');
                const fold = core.railFlyout({ narrow: this.folded(), hasPanel: this.hasPanel(key), flyout: this.flyout, key, current: this.place });
                if (fold === 'open' || fold === 'close') {
                    e.preventDefault();
                    fold === 'open' ? this.openFlyout(key, e.currentTarget) : this.closeFlyout('toggle');
                    return;
                }
                const to = core.railTarget({ key, current: this.place, home, last: store.get(this.memory('last', key)), origin: location.origin });
                if (to.reset) store.drop(this.memory('last', key));
                e.preventDefault();
                if (fold === 'restart') {
                    // The place you are in, folded away: it starts over, and its flyout opens (or closes, when open).
                    const open = this.flyout !== key;
                    if (location.pathname + location.search + location.hash === to.go) {
                        open ? this.openFlyout(key, e.currentTarget) : this.closeFlyout('toggle');
                        return;
                    }
                    if (open) session.set('el-nav-flyout', key);
                }
                window.location.href = to.go;
            },
            togglePanel() {
                if (this.folded()) {
                    if (this.flyout !== null) {
                        this.closeFlyout('toggle');
                    } else if (this.hasPanel(this.place)) {
                        const active = document.activeElement;
                        this.openFlyout(this.place, active instanceof HTMLElement && active !== document.body ? active : this.$root.querySelector('[data-rail="' + this.place + '"]'));
                    }
                    return;
                }
                const sidebar = window.Alpine.store('sidebar');
                if (! this.hasPanel(this.place)) return;
                sidebar.isOpen ? sidebar.close() : sidebar.open();
                store.set(this.memory('panel', this.place), sidebar.isOpen ? 'open' : 'closed');
                // UX-02: hidden, the panel's ⊟ goes with it, so focus goes to the top bar's.
                if (this.flyouts && ! sidebar.isOpen && this.$root.contains(document.activeElement)) {
                    this.$nextTick(() => document.querySelector('[data-panel-row-toggle]')?.focus());
                }
            },
            // Recordings dragged over the rail's Projects (shell/head's drag): its panel shows over the page while they are
            // dragged, so they can be let go on one of its projects; the place's own panel comes back when the drag ends.
            dragPeek(key) {
                if (! document.body.classList.contains('el-dragging-recordings') || ! this.hasPanel(key) || this.shown() === key) return;
                this.flyout = key;
                this.peeking = true;
            },
            dragPeekEnd() {
                if (! this.peeking) return;
                this.peeking = false;
                this.flyout = null;
            },
            // A page's "Show groups" (Settings' home): the panel beside the page again, or its flyout.
            showPanel(e) {
                if (! this.hasPanel(this.place)) return;
                if (this.folded()) {
                    if (this.flyout === this.place) return;
                    const open = () => this.openFlyout(this.place, e?.target instanceof HTMLElement ? e.target : null);
                    // UX-02: the button is on the page, outside the frame, as the top bar's ⊟ is (rowToggle).
                    if (this.flyouts) setTimeout(open); else open();
                    return;
                }
                const sidebar = window.Alpine.store('sidebar');
                if (! sidebar.isOpen) {
                    sidebar.open();
                    store.set(this.memory('panel', this.place), 'open');
                }
            },
            // UX-03: the panel's width on the page (--el-panel-width, the sidebar's and the panel's), from this browser's memory.
            applyWidth() {
                const key = this.shown();
                this.width = key ? window.ElFrameCore.keptWidth(store.get(this.memory('width', key)), this.edge.min, this.edge.max) : null;
                const root = document.documentElement.style;
                if (this.width === null) root.removeProperty('--el-panel-width'); else root.setProperty('--el-panel-width', this.width + 'px');
            },
            // A place's width kept (null forgets it: the usual width again).
            setWidth(key, width) {
                if (! key) return;
                if (width === null) store.drop(this.memory('width', key)); else store.set(this.memory('width', key), String(width));
                this.applyWidth();
            },
            edgeLabel() { return this.edges[this.shown()] ?? this.edges[this.panels[0]] ?? null; },
            edgeKeys(e) {
                const act = window.ElFrameCore.edgeKey(e, { width: this.width ?? this.edge.usual, min: this.edge.min, max: this.edge.max,
                    rtl: getComputedStyle(e.currentTarget).direction === 'rtl', side: 'end' });
                if (act === null) return;
                e.preventDefault();
                this.setWidth(this.shown(), act.reset ? null : act.width);
            },
            // A drag of the edge: the pointer is captured, so its moves and its end are heard off the window too. While it
            // moves only the page's width changes (nothing is kept); below the closing width the panel fades, and let go
            // there it closes as ⊟ does, keeping its width. Losing the pointer or the window ends it as a cancel.
            edgeDown(e) {
                if (e.button !== 0) return;
                e.preventDefault();
                const core = window.ElFrameCore;
                const edge = e.currentTarget;
                const panels = this.$root.querySelector('.v2-panels');
                const key = this.shown();
                const rtl = getComputedStyle(edge).direction === 'rtl';
                const { min, max, close } = this.edge;
                const start = this.width ?? this.edge.usual;
                const from = e.clientX;
                let raw = start;
                const move = (m) => {
                    raw = core.dragWidth(start, from, m.clientX, rtl, 'end');
                    const width = core.clampWidth(raw, min, max);
                    document.documentElement.style.setProperty('--el-panel-width', width + 'px');
                    panels?.toggleAttribute('data-closing', raw < close);
                    edge.setAttribute('aria-valuenow', String(width));
                };
                const end = (keep) => {
                    edge.removeEventListener('pointermove', move);
                    edge.removeEventListener('pointerup', up);
                    edge.removeEventListener('pointercancel', cancel);
                    edge.removeEventListener('lostpointercapture', cancel);
                    window.removeEventListener('blur', cancel);
                    document.body.classList.remove('el-resizing');
                    panels?.removeAttribute('data-closing');
                    edge.setAttribute('aria-valuenow', String(this.width ?? this.edge.usual));
                    this.applyWidth();
                    if (! keep) return;
                    const done = core.dragEnd(raw, min, max, close);
                    if (done.close) this.edgeClose(); else if (done.width !== start) this.setWidth(key, done.width);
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
            // Let go below the closing width: the flyout closes, the panel beside the page hides (remembered for the place).
            edgeClose() {
                if (this.flyout !== null) this.closeFlyout('toggle'); else if (! this.folded()) this.togglePanel();
            },
            // how: 'escape', 'toggle' (⊟, ⌘\, its rail icon again), 'outside' (a click elsewhere) or 'chosen'.
            closeFlyout(how) {
                if (this.flyout === null) return;
                const key = this.flyout;
                const opener = this.opener;
                this.flyout = null;
                this.opener = null;
                this.$nextTick(() => {
                    const active = document.activeElement;
                    const panel = this.$root.querySelector('[data-panel="' + key + '"]');
                    // Focus is lost only on nothing, the body, the page's main or the flyout now hidden (ElFrameCore.focusLost);
                    // audio or video controls, a frame or an element a script focused keep it.
                    const lost = window.ElFrameCore.focusLost(active, document.body, panel);
                    if (! window.ElFrameCore.flyoutFocusBack(how, lost)) return;
                    const back = opener && opener.isConnected ? opener : this.$root.querySelector('[data-rail="' + key + '"]');
                    back?.focus();
                });
            },
        }));
        // UX-02: the top bar's ⊟ shows and says expanded as the frame decides (another component, so a store).
        const registerToggle = () => window.Alpine.store('elPanel', { show: false, expanded: null, label: null });
        if (window.Alpine) { registerToggle(); register(); } else document.addEventListener('alpine:init', () => { registerToggle(); register(); });

        // BW-173: an answer that comes after its page was left (wire:navigate) is not drawn. Livewire would still draw it
        // into the page that is gone, whose Alpine state is gone too, and every binding there would end in an error
        // ("isHidden is not defined"). The rest of the answer goes on as before (a download, say).
        const onlyOnThePage = () => window.Livewire.interceptMessage(({ message, onSuccess }) => onSuccess(({ payload }) => {
            if (! message.component.el.isConnected) delete payload.effects.html;
        }));
        if (window.Livewire) onlyOnThePage(); else document.addEventListener('livewire:init', onlyOnThePage, { once: true });

        // The frame's keys, on every page (ElFrameCore.frameKey).
        const mac = /mac|iphone|ipad/i.test(navigator.userAgentData?.platform || navigator.platform || '');
        // A dialog in front (Filament's, Help & shortcuts, an image viewer, the filters as a drawer): none of the keys.
        // A dialog kept in the page while closed (x-show) has no box, so only one on screen counts.
        const dialogOpen = () => Array.from(document.querySelectorAll('.fi-modal-open[aria-modal="true"], .el-help, [role="dialog"][aria-modal="true"]'))
            .some((el) => el.getClientRects().length > 0);
        document.addEventListener('keydown', (e) => {
            const core = window.ElFrameCore;
            const frame = document.querySelector('.v2-frame-inner');
            if (! core || ! frame) return;
            const rail = Array.from(frame.querySelectorAll('[data-rail-shortcut]')).sort((a, b) => Number(a.dataset.railShortcut) - Number(b.dataset.railShortcut));
            const items = Array.from(document.querySelectorAll('.v2-panel:not([hidden]) [data-shortcut]')).filter((a) => a.dataset.shortcut !== '')
                .sort((a, b) => Number(a.dataset.shortcut) - Number(b.dataset.shortcut));
            const where = (t) => ! (t instanceof Element) ? t
                : (t.closest('[contenteditable]:not([contenteditable="false"])') !== null ? { editable: true } : (t.closest('input, textarea, select') !== null ? { field: true } : t));
            const act = core.frameKey({ key: e.key, code: e.code, ctrlKey: e.ctrlKey, metaKey: e.metaKey, altKey: e.altKey, shiftKey: e.shiftKey,
                defaultPrevented: e.defaultPrevented, target: where(e.target) }, {
                mac, modal: dialogOpen(), rail: rail.length, items: Math.min(9, items.length),
                place: frame.closest('[data-place]')?.dataset.place ?? null, flyouts: frame.dataset.flyouts === 'on',
            });
            if (! act) return;
            e.preventDefault();
            const data = window.Alpine ? window.Alpine.$data(frame) : null;
            if (act.do === 'panel') {
                data?.togglePanel();
            } else if (act.do === 'rail' && rail[act.at]) {
                // As a click on that icon: where you left that place, or the place started over when you are in it.
                rail[act.at].dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, button: 0 }));
            } else if (act.do === 'item' && items[act.at]) {
                window.location.href = items[act.at].href;
            } else if (act.do === 'settings' && frame.dataset.settingsUrl) {
                // ⌘, as the apps' Settings… (a browser that keeps the key for its own settings never passes it here).
                window.location.href = frame.dataset.settingsUrl;
            }
        });
    })();
</script>
