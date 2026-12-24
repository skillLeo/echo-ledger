{{--
    Customize mode on the console's rail (sidebar_custom, since 2.0.0-cg; the markup is filament.v2.sidebar-custom):
    elSidebarCustom. The rail's items are the server's; in Customize mode they are moved in place (so Tab, the arrows and
    assistive tools follow the order you see) and Done sends the whole order and the hidden ones once. The server draws
    the rail again from what it kept. ElSidebarCore (resources/js/sidebar-core.cjs, tests/js) decides.
--}}
<script>
    {!! file_get_contents(resource_path('js/sidebar-core.cjs')) !!}
    (() => {
        // A dialog kept in the page while closed has no box, so only one on screen counts.
        const dialogOpen = () => Array.from(document.querySelectorAll('.fi-modal-open[aria-modal="true"], [role="dialog"][aria-modal="true"]'))
            .some((el) => el.getClientRects().length > 0);
        const register = () => window.Alpine.data('elSidebarCustom', () => {
            // The rail. The menu and the bar are teleported out of it, and there `root` is the button pressed.
            let root = null;
            return {
            on: false,
            menu: null,
            config: null,
            drawn: [],
            hidden: [],
            was: [],
            chosen: null,
            said: '',
            line: null,
            skipClick: false,

            init() {
                root = this.$el;
                // Right-click on the rail: its menu, Customize sidebar….
                root.addEventListener('contextmenu', (e) => {
                    if (this.on || e.defaultPrevented) return;
                    e.preventDefault();
                    // A right-click (button 2), or the keyboard's menu key: the ring then shows on the item.
                    this.menu = { x: e.clientX, y: e.clientY, pointer: e.button === 2 };
                    this.$nextTick(() => {
                        // Kept inside the window: moved up above the window's foot.
                        const box = document.querySelector('[data-sidebar-menu]')?.getBoundingClientRect();
                        if (box && box.bottom > window.innerHeight - 8) this.menu = { ...this.menu, y: Math.max(8, window.innerHeight - 8 - box.height) };
                        document.querySelector('[data-sidebar-start]')?.focus();
                    });
                });
                // In Customize mode nothing in the rail opens a page: an item is chosen, its eye shows or hides it.
                root.addEventListener('click', (e) => {
                    if (! this.on) return;
                    e.preventDefault();
                    e.stopPropagation();
                    if (this.skipClick) {
                        this.skipClick = false;
                        return;
                    }
                    const eye = e.target.closest('[data-sidebar-eye]');
                    if (eye) return this.toggle(eye.dataset.sidebarEye);
                    const item = e.target.closest('[data-sidebar-item]');
                    if (item) this.choose(item.dataset.sidebarItem);
                }, true);
                root.addEventListener('keydown', (e) => {
                    if (! this.on) return;
                    const item = e.target.closest?.('[data-sidebar-item]');
                    if (! item) return;
                    const id = item.dataset.sidebarItem;
                    if (e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
                        e.preventDefault();
                        e.stopPropagation();
                        this.chosen = id;
                        this.move(e.key === 'ArrowUp' ? -1 : 1);
                    } else if (e.key === ' ') {
                        e.preventDefault();
                        e.stopPropagation();
                        this.toggle(id);
                    }
                }, true);
                root.addEventListener('pointerdown', (e) => this.down(e));
                // The items are links: the browser's own drag of a link would take the pointer away from ours.
                root.addEventListener('dragstart', (e) => { if (this.on) e.preventDefault(); });
                // Done on Esc and on a press outside the rail and the bar (Reset's question and the menus are their own).
                this.away = (e) => {
                    const t = e.target instanceof Element ? e.target : null;
                    if (! t || root.contains(t) || t.closest('[data-sidebar-bar], [data-sidebar-menu], .fi-modal, [role="dialog"], [role="menu"], .fi-dropdown-panel')) return;
                    this.done();
                };
                this.esc = (e) => {
                    if (e.key !== 'Escape' || e.defaultPrevented || dialogOpen()) return;
                    e.preventDefault();
                    this.done();
                };
                window.addEventListener('el-sidebar-customize', () => this.start());
                window.addEventListener('el-sidebar-saved', () => this.stop());
            },

            read() {
                try {
                    return JSON.parse(root.querySelector('[data-sidebar-config]')?.textContent || 'null');
                } catch (e) {
                    return null;
                }
            },
            item(id) { return root.querySelector('[data-sidebar-item="' + id + '"]'); },
            link(id) { return this.item(id)?.querySelector('.v2-rail-item'); },
            name(id) { return this.config?.names?.[id] ?? id; },
            // From the pointer (which counts from the left either way) toward the page: right to left, it ends there.
            menuAt() {
                if (this.menu === null) return '';
                const across = document.documentElement.dir === 'rtl' ? 'right: ' + (window.innerWidth - this.menu.x) : 'left: ' + this.menu.x;
                return across + 'px; top: ' + this.menu.y + 'px';
            },
            closeMenu() {
                this.menu = null;
                root.querySelector('.v2-rail-item[tabindex="0"]')?.focus();
            },

            start() {
                this.menu = null;
                if (this.on) return;
                this.config = this.read();
                if (! this.config) return;
                this.drawn = this.config.middle.slice();
                this.hidden = this.config.hidden.slice();
                this.was = this.config.hidden.slice();
                this.chosen = null;
                this.said = '';
                this.on = true;
                document.addEventListener('pointerdown', this.away, true);
                document.addEventListener('keydown', this.esc);
                this.paint();
                this.$nextTick(() => this.link(this.drawn[0])?.focus());
            },
            stop() {
                if (! this.on) return;
                this.on = false;
                this.line = null;
                document.removeEventListener('pointerdown', this.away, true);
                document.removeEventListener('keydown', this.esc);
                this.unpaint();
            },

            /** Each item as Customize mode draws and says it; Record, Settings and the account say they stay put. */
            paint() {
                const core = window.ElSidebarCore;
                const words = this.config.words;
                this.drawn.forEach((id, at) => {
                    const li = this.item(id);
                    if (! li) return;
                    const off = this.hidden.includes(id);
                    li.hidden = false;
                    li.classList.toggle('is-off', off);
                    li.classList.toggle('is-chosen', this.chosen === id);
                    const link = li.querySelector('.v2-rail-item');
                    link?.setAttribute('aria-label', core.editName(words, this.name(id), off, at, this.drawn.length));
                    link?.setAttribute('aria-description', words.hint);
                });
                this.lock(root.querySelector('.v2-rail-rec'), words.locked);
                this.lock(root.querySelector('.v2-rail-foot [data-rail="settings"]'), words.bottom);
            },
            unpaint() {
                root.querySelectorAll('[data-sidebar-item]').forEach((li) => {
                    const id = li.dataset.sidebarItem;
                    li.classList.remove('is-off', 'is-chosen', 'is-lifted');
                    li.style.transform = '';
                    // Until the server draws the rail again, as it was saved.
                    li.hidden = this.hidden.includes(id);
                    li.querySelector('.v2-rail-item')?.removeAttribute('aria-label');
                    li.querySelector('.v2-rail-item')?.removeAttribute('aria-description');
                });
                root.querySelectorAll('[data-sb-label]').forEach((el) => {
                    if (el.dataset.sbLabel === '') el.removeAttribute('aria-label');
                    else el.setAttribute('aria-label', el.dataset.sbLabel);
                    delete el.dataset.sbLabel;
                });
            },
            lock(el, words) {
                if (! el) return;
                if (el.dataset.sbLabel === undefined) el.dataset.sbLabel = el.getAttribute('aria-label') ?? '';
                const name = el.dataset.sbLabel || el.querySelector('.v2-rail-label')?.textContent.trim() || el.getAttribute('title') || '';
                el.setAttribute('aria-label', name + ', ' + words);
            },

            choose(id) {
                this.chosen = id;
                this.paint();
            },
            toggle(id) {
                this.hidden = window.ElSidebarCore.toggled(this.hidden, id);
                this.chosen = id;
                this.said = (this.hidden.includes(id) ? this.config.words.hiddenNow : this.config.words.shownNow).replace(':name', this.name(id));
                this.paint();
            },
            canMove(by) {
                if (! this.on || this.chosen === null) return false;
                const to = this.drawn.indexOf(this.chosen) + by;
                return to >= 0 && to < this.drawn.length;
            },
            moveName(by) {
                const words = this.config?.words;
                if (! words) return '';
                if (this.chosen === null) return by < 0 ? words.upPlain : words.downPlain;
                return (by < 0 ? words.up : words.down).replace(':name', this.name(this.chosen));
            },
            move(by) {
                if (! this.canMove(by)) return;
                const id = this.chosen;
                const focus = document.activeElement === this.link(id);
                this.drawn = window.ElSidebarCore.movedBy(this.drawn, id, by);
                this.arrange();
                this.said = window.ElSidebarCore.movedWords(this.config.words, this.name(id), this.drawn.indexOf(id), this.drawn.length);
                if (focus) this.link(id)?.focus();
            },
            /** The items in the draft's order, in place (More stays last). */
            arrange() {
                const list = root.querySelector('.v2-rail-list');
                const more = list?.querySelector('[data-sidebar-more]') ?? null;
                this.drawn.forEach((id) => { const li = this.item(id); if (li && list) list.insertBefore(li, more); });
                this.paint();
            },

            /** A drag: past 4 px the item follows the pointer, the others make room and a line shows where it goes. */
            down(e) {
                if (! this.on || e.button !== 0 || e.target.closest('[data-sidebar-eye]')) return;
                const li = e.target.closest('[data-sidebar-item]');
                if (! li) return;
                const core = window.ElSidebarCore;
                const id = li.dataset.sidebarItem;
                const from = this.drawn.indexOf(id);
                const items = this.drawn.map((d) => this.item(d));
                const rects = items.map((el) => el.getBoundingClientRect());
                const step = rects.length > 1 ? rects[1].top - rects[0].top : rects[0].height;
                const gap = step - rects[0].height;
                const startY = e.clientY;
                let moved = false;
                let to = from;
                const follow = (ev) => {
                    const dy = ev.clientY - startY;
                    if (! moved && Math.abs(dy) < 4) return;
                    if (! moved) {
                        moved = true;
                        li.classList.add('is-lifted');
                        this.chosen = id;
                        this.paint();
                    }
                    li.style.transform = 'translateY(' + dy + 'px)';
                    to = core.dropIndex(rects.filter((r, j) => j !== from).map((r) => r.top + r.height / 2), ev.clientY);
                    items.forEach((el, j) => { if (j !== from) el.style.transform = 'translateY(' + (core.shiftOf(j, from, to) * step) + 'px)'; });
                    const box = root.getBoundingClientRect();
                    this.line = Math.round(rects[to].top - gap / 2 - box.top + root.scrollTop);
                };
                const end = () => {
                    document.removeEventListener('pointermove', follow);
                    document.removeEventListener('pointerup', end);
                    document.removeEventListener('pointercancel', end);
                    items.forEach((el) => { el.style.transform = ''; });
                    li.classList.remove('is-lifted');
                    this.line = null;
                    if (! moved) return;
                    // The click that ends the drag chooses nothing; let go outside the rail, there is none to skip.
                    this.skipClick = true;
                    setTimeout(() => { this.skipClick = false; }, 0);
                    this.drawn = core.movedTo(this.drawn, id, to);
                    this.arrange();
                    this.said = core.movedWords(this.config.words, this.name(id), this.drawn.indexOf(id), this.drawn.length);
                };
                document.addEventListener('pointermove', follow);
                document.addEventListener('pointerup', end);
                document.addEventListener('pointercancel', end);
            },

            /** Done: one save when something changed (then "Sidebar saved" with Undo), nothing otherwise. */
            done() {
                if (! this.on) return;
                const change = window.ElSidebarCore.change(this.config.order, this.drawn, this.hidden, this.was);
                if (change === null) {
                    this.drawn = this.config.middle.slice();
                    this.arrange();
                    this.stop();
                    return;
                }
                this.stop();
                this.$wire.saveSidebar(change.order, change.hidden);
            },
            /** Reset asks first (Sidebar::resetSidebarAction); Customize mode ends once it is done. */
            reset() {
                this.$wire.mountAction('resetSidebar');
            },
            };
        });
        // Settings › Appearance › Sidebar: a row dragged by its handle (the others make room, a line shows where it
        // goes), one change on release (sidebarOrder); Move up and Move down are the keyboard's way.
        const registerList = () => window.Alpine.data('elSidebarList', () => ({
            line: null,
            init() { this.$el.addEventListener('pointerdown', (e) => this.down(e)); },
            down(e) {
                const grip = e.target.closest('[data-sidebar-grip]');
                if (! grip || e.button !== 0) return;
                e.preventDefault();
                const core = window.ElSidebarCore;
                const rows = Array.from(this.$el.querySelectorAll('[data-sidebar-row]'));
                const ids = rows.map((r) => r.dataset.sidebarRow);
                const row = grip.closest('[data-sidebar-row]');
                const id = row.dataset.sidebarRow;
                const from = ids.indexOf(id);
                const rects = rows.map((r) => r.getBoundingClientRect());
                const step = rects.length > 1 ? rects[1].top - rects[0].top : rects[0].height;
                const startY = e.clientY;
                let moved = false;
                let to = from;
                const follow = (ev) => {
                    const dy = ev.clientY - startY;
                    if (! moved && Math.abs(dy) < 4) return;
                    moved = true;
                    row.classList.add('is-lifted');
                    row.style.transform = 'translateY(' + dy + 'px)';
                    to = core.dropIndex(rects.filter((r, j) => j !== from).map((r) => r.top + r.height / 2), ev.clientY);
                    rows.forEach((r, j) => { if (j !== from) r.style.transform = 'translateY(' + (core.shiftOf(j, from, to) * step) + 'px)'; });
                    this.line = Math.round(rects[to].top - this.$el.getBoundingClientRect().top);
                };
                const end = () => {
                    document.removeEventListener('pointermove', follow);
                    document.removeEventListener('pointerup', end);
                    document.removeEventListener('pointercancel', end);
                    rows.forEach((r) => { r.style.transform = ''; });
                    row.classList.remove('is-lifted');
                    this.line = null;
                    if (moved && to !== from) this.$wire.sidebarOrder(core.movedTo(ids, id, to));
                };
                document.addEventListener('pointermove', follow);
                document.addEventListener('pointerup', end);
                document.addEventListener('pointercancel', end);
            },
        }));
        if (window.Alpine) { register(); registerList(); } else document.addEventListener('alpine:init', () => { register(); registerList(); });
    })();
</script>
