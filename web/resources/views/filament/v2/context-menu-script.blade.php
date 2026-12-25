{{--
    UX-22 (PLAN_V2_1_POLISH 3b) on the web console, only under ui_v2.library: a Library row's right-click menu, in
    Windows 11's style (8 px corners, 32 px rows, 16 px glyphs, light and dark), the desktop's on Windows. A right-click
    on a row opens it at the pointer, the row's ⋯ below the button, and Shift+F10 or the Menu key for the row in hand
    (the focused one, else the one J / K is on): one menu, the same items. A row that is part of the selection opens the menu of the selection, titled "3 recordings".
    Only what fits is in it (resources/js/context-menu-core.cjs decides, from the page's
    filament.v2.context-menu); sub-menus are one level deep. Arrows, Home and End move, Enter or Space picks, → opens
    a sub-menu and ← closes it (the other way round right to left), Esc and Tab close. A pick goes to the page
    (ListCaptureSessions::menuAction), Open as the row's own click. Everywhere else the browser keeps its own menu.
--}}
<script>
    {!! file_get_contents(resource_path('js/context-menu-core.cjs')) !!}

    (() => {
        if (window.elV2ContextMenu) return;
        const core = window.ElContextMenuCore;
        const rtl = () => document.documentElement.dir === 'rtl';
        // Since 2.0.0-cf (row_menu_v2): every menu by core.position, 8 px inside the window, from a button below it.
        const rowMenu = @js(\App\Filament\Support\ConsoleV2::rowMenu());
        const dataOf = () => {
            const el = document.querySelector('[data-v2-menu-data]');
            try { return el ? JSON.parse(el.textContent) : null; } catch (e) { return null; }
        };
        const rowOf = (el) => ({
            id: el.dataset.recording, pinned: el.dataset.pinned === '1', important: el.dataset.important === '1', opened: el.dataset.opened !== '0',
            state: el.dataset.state || 'ready', project: el.dataset.project || null, audio: el.dataset.audio !== '0', ai: el.dataset.ai === '1',
            labels: (() => { try { return JSON.parse(el.dataset.labels || '[]'); } catch (e) { return []; } })(),
        });
        // The menu now open: its lists (the menu, then its open sub-menu), what it was opened on, and where focus goes back.
        let open = null;
        let subNumber = 0;

        function close(back = true) {
            if (! open) return;
            const was = open;
            open = null;
            was.layer.remove();
            if (was.onClose) was.onClose();
            window.removeEventListener('resize', onAway, true);
            window.removeEventListener('blur', onAway);
            document.removeEventListener('scroll', onScroll, true);
            document.removeEventListener('pointerdown', onPointer, true);
            if (back && was.back && was.back.isConnected) was.back.focus({ preventScroll: true });
        }
        const onAway = () => close(false);
        // A scroll closes it too; with row_menu_v2 only one that moved the page from where it stood as the menu opened
        // (BW-85): a scroll event that moved nothing, as at the end of the list, or one in the menu itself leaves it open.
        const onScroll = (e) => { if (open && (! rowMenu || core.scrolledAway(open.seen, e.target, window, open.layer))) close(false); };
        const onPointer = (e) => { if (open && ! open.layer.contains(e.target)) close(false); };

        const itemsOf = (list) => Array.from(list.querySelectorAll(':scope > [role^="menuitem"]'));
        function focusAt(list, at) {
            const items = itemsOf(list);
            if (items[at]) items[at].focus({ preventScroll: true });
        }
        function closeSub() {
            if (open && open.sub) {
                const parent = open.sub.parentItem;
                open.sub.remove();
                open.sub = null;
                parent.setAttribute('aria-expanded', 'false');
                parent.removeAttribute('aria-controls');
                return parent;
            }
            return null;
        }

        /**
         * One list of items (the menu, or a sub-menu beside its item); glyph(name) draws an icon from the menu's own set
         * (core.glyph: the Library row's, or the objects' of the component it was opened in).
         */
        function list(items, label, title, glyph) {
            const ul = document.createElement('div');
            ul.className = 'v2-ctx';
            ul.setAttribute('role', 'menu');
            ul.setAttribute('aria-label', title || label);
            ul.setAttribute('aria-orientation', 'vertical');
            ul.tabIndex = -1;
            const line = () => {
                const sep = document.createElement('div');
                sep.className = 'v2-ctx-sep';
                sep.setAttribute('role', 'separator');
                ul.append(sep);
            };
            // Several: a greyed title line ("3 recordings") and a hairline, as the desktop's.
            if (title) {
                const head = document.createElement('div');
                head.className = 'v2-ctx-title';
                head.setAttribute('role', 'presentation');
                head.textContent = title;
                ul.append(head);
                line();
            }
            items.forEach((item, at) => {
                if (item.separator && at > 0) line();
                const row = document.createElement('div');
                const checkable = item.checked !== undefined;
                row.className = 'v2-ctx-item' + (item.danger ? ' is-danger' : '');
                row.setAttribute('role', checkable && ! item.items ? 'menuitemcheckbox' : 'menuitem');
                if (checkable && ! item.items) row.setAttribute('aria-checked', item.checked ? 'true' : 'false');
                // A greyed line (more than the console takes at a time): read, never picked.
                if (item.disabled) row.setAttribute('aria-disabled', 'true');
                row.tabIndex = -1;
                if (item.action) row.dataset.action = item.action;
                if (item.choice !== undefined) row.dataset.choice = item.choice;
                const icon = document.createElement('span');
                icon.className = 'v2-ctx-icon';
                const shown = item.checked ? glyph('check') : glyph(item.icon);
                if (shown) icon.append(shown);
                const words = document.createElement('span');
                words.className = 'v2-ctx-label';
                words.dir = 'auto';
                words.textContent = item.label;
                row.append(icon, words);
                if (item.items) {
                    row.setAttribute('aria-haspopup', 'menu');
                    row.setAttribute('aria-expanded', 'false');
                    const more = document.createElement('span');
                    more.className = 'v2-ctx-more';
                    const chevron = glyph('more');
                    if (chevron) more.append(chevron);
                    row.append(more);
                }
                row.elItem = item;
                ul.append(row);
            });
            return ul;
        }

        /** At x, y: its start there (its right edge, right to left), never off the window. */
        function placeAt(el, x, y, start = true) {
            const box = el.getBoundingClientRect();
            const at = core.place(start && rtl() ? x - box.width : x, y, box.width, box.height, window.innerWidth, window.innerHeight);
            el.style.left = at.x + 'px';
            el.style.top = at.y + 'px';
        }

        /** row_menu_v2: where core.position puts it (how: {anchor}, {point} or {item}, window px), inside the window. */
        function placeBy(el, how) {
            const box = el.getBoundingClientRect();
            const page = document.documentElement;
            const at = core.position({ w: box.width, h: box.height, W: page.clientWidth, H: page.clientHeight, rtl: rtl(), ...how });
            el.style.left = at.x + 'px';
            el.style.top = at.y + 'px';
            // Under or over its item with less room than it needs: as tall as the room, scrolling (BW-79).
            el.style.maxHeight = Number.isFinite(at.maxHeight) ? at.maxHeight + 'px' : '';
            el.classList.toggle('is-up', at.up);
        }

        function openSub(row, focusFirst) {
            if (open.sub && open.sub.parentItem === row) {
                if (focusFirst) focusAt(open.sub, 0);
                return;
            }
            closeSub();
            const sub = list(row.elItem.items, row.elItem.label, null, open.glyph);
            sub.parentItem = row;
            sub.classList.add('is-sub');
            // The sub-menu is its item's: linked both ways for a screen reader.
            sub.id = 'el-ctx-sub-' + (++subNumber);
            open.layer.append(sub);
            open.sub = sub;
            open.subAt = Date.now();
            row.setAttribute('aria-expanded', 'true');
            row.setAttribute('aria-controls', sub.id);
            // Beside its item, on the reading side, turned over when there is no room; never off the window.
            const r = row.getBoundingClientRect();
            if (rowMenu) {
                placeBy(sub, { item: r });
            } else {
                const w = sub.getBoundingClientRect().width;
                const after = rtl() ? r.left - w + 4 : r.right - 4;
                const room = rtl() ? after >= 0 : after + w <= window.innerWidth;
                placeAt(sub, room ? after : (rtl() ? r.right - 4 : r.left - w + 4), r.top - 4, false);
                // Kept inside the window it may slide over its own item (BW-79): then under or over it instead.
                const s = sub.getBoundingClientRect();
                if (s.left < r.right - 4 && s.right > r.left + 4) placeBy(sub, { item: r });
            }
            if (focusFirst) focusAt(sub, 0);
        }

        function pick(row) {
            const item = row.elItem;
            if (! item || item.disabled) return;
            if (item.items) { openSub(row, true); return; }
            const was = open;
            close(true);
            const ids = was.targets;
            if (was.send) { was.send(item); return; }
            // row_menu_v2: Select ticks the row (selection mode, its bar); For AI, with screens › opens the recording
            // page's own export in a new tab, where a long recording's waits while it is made.
            if (item.action === 'recording.select') { selectRow(ids[0]); return; }
            if (item.action === 'recording.exportForAi') {
                const url = String((dataOf() || {}).aiExport || '');
                if (url) window.open(url.replace('__session__', encodeURIComponent(ids[0])).replace('__format__', encodeURIComponent(item.choice)), '_blank', 'noopener');
                return;
            }
            if (item.action === 'recording.open') {
                if (window.matchMedia('(min-width: 1024px)').matches && typeof was.wire.selectRecording === 'function') was.wire.selectRecording(ids[0]);
                else window.location.href = window.location.pathname.replace(/\/$/, '') + '/' + encodeURIComponent(ids[0]);
                return;
            }
            was.wire.menuAction(item.action, ids, item.choice === undefined ? null : item.choice, was.selection);
        }

        /** Ticks the row of recording [id] through its own box, as a click on it, so Filament's selection and its bar follow. */
        function selectRow(id) {
            const el = document.querySelector('.v2-library [data-recording="' + CSS.escape(String(id)) + '"]');
            const box = el ? el.closest('.fi-ta-record, .fi-ta-row')?.querySelector('input.fi-ta-record-checkbox') : null;
            if (box && ! box.checked) box.click();
            if (box) box.focus({ preventScroll: true });
        }

        function onKey(e) {
            if (! open) return;
            const inSub = open.sub && open.sub.contains(e.target);
            const menu = inSub ? open.sub : open.menu;
            const items = itemsOf(menu);
            const at = items.indexOf(e.target);
            const forward = rtl() ? 'ArrowLeft' : 'ArrowRight';
            const backward = rtl() ? 'ArrowRight' : 'ArrowLeft';
            if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(e.key)) {
                e.preventDefault();
                focusAt(menu, core.move(items.length, at, e.key));
            } else if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                if (items[at]) pick(items[at]);
            } else if (e.key === forward && items[at] && items[at].elItem.items) {
                e.preventDefault();
                openSub(items[at], true);
            } else if ((e.key === backward || e.key === 'Escape') && inSub) {
                e.preventDefault();
                const parent = closeSub();
                if (parent) parent.focus({ preventScroll: true });
            } else if (e.key === 'Escape' || e.key === 'Tab') {
                e.preventDefault();
                close(true);
            }
            e.stopPropagation();
        }

        /**
         * Opens the menu for rows (the .v2-lib-row elements) at x, y; false when it has nothing to show or the page has
         * no menu (the caller keeps the browser's). From the keyboard its first item has the focus; from the pointer the
         * menu has it, and nothing is lit until the pointer or an arrow moves.
         */
        function openFor(rows, at, wire, byKeyboard = false, selection = false) {
            const data = dataOf();
            if (! data || ! wire || ! rows.length) return false;
            return show(core.recordingMenu(data, rows.map(rowOf)), (data.words || {}).menu || 'Recording actions', at, byKeyboard,
                { wire, selection, glyph: (name) => core.glyph(document, 'recording', name), origin: rows[0] });
        }

        /**
         * Shows a menu made by the core ({items, title, targets}) at x, y; `extra` says where its picks go, draws its glyphs
         * and names what it was opened on (origin: a row, an object).
         */
        function show(made, label, at, byKeyboard, extra) {
            if (! made.items.length) return false;
            const back = document.activeElement instanceof HTMLElement && document.activeElement !== document.body ? document.activeElement : null;
            close(false);
            const layer = document.createElement('div');
            layer.className = 'v2-ctx-layer';
            const menu = list(made.items, label, made.title, extra.glyph);
            layer.append(menu);
            document.body.append(layer);
            open = { layer, menu, sub: null, targets: made.targets, back, ...extra };
            if (rowMenu) placeBy(menu, at.anchor ? { anchor: at.anchor } : { point: at });
            else placeAt(menu, at.x, at.y);
            layer.addEventListener('keydown', onKey);
            layer.addEventListener('click', (e) => {
                const row = e.target instanceof Element ? e.target.closest('.v2-ctx-item') : null;
                // The tap or click that opened a sub-menu (pointerover) is never a pick in it (BW-79).
                if (row && open.sub && open.sub.contains(row) && core.tooSoon(open.subAt, Date.now())) return;
                if (row) pick(row);
            });
            layer.addEventListener('pointerover', (e) => {
                const row = e.target instanceof Element ? e.target.closest('.v2-ctx-item') : null;
                if (! row) return;
                row.focus({ preventScroll: true });
                if (! open.sub || ! open.sub.contains(row)) {
                    if (row.elItem.items) openSub(row, false);
                    else if (open.menu.contains(row)) closeSub();
                }
            });
            layer.addEventListener('contextmenu', (e) => e.preventDefault());
            window.addEventListener('resize', onAway, true);
            window.addEventListener('blur', onAway);
            document.addEventListener('scroll', onScroll, true);
            document.addEventListener('pointerdown', onPointer, true);
            if (byKeyboard) focusAt(menu, 0);
            else menu.focus({ preventScroll: true });
            // Where the page stands now that the menu is placed and has the focus: what onScroll compares with (BW-85).
            if (rowMenu) open.seen = core.scrollsAt(window, extra.origin || null);
            return true;
        }

        /*
         * UX-22 3b, the other objects: a view, a label, a project, Trash (the panel), an Activity item, a recording in
         * Trash. Each is marked data-v2-object="<kind>" with its id, what of its menu does not fit it (-not), its
         * state (-pinned) and a label's colour (-colour, ticked under Colour ›); its menu's words are the Livewire
         * component's around it (data-v2-object-menus) and a pick goes to that component (objectAction). Open, Show
         * recordings and a project's Open follow the object's own link.
         */
        const objectOf = (el) => {
            if (! (el instanceof Element)) return null;
            const own = el.closest('[data-v2-object]');
            if (own) return own;
            const row = el.closest('.fi-ta-record, .fi-ta-row');
            return row ? row.querySelector('[data-v2-object]') : null;
        };
        function openObject(el, at, byKeyboard = false) {
            const host = el.closest('[wire\\:id]');
            const json = host ? host.querySelector('script[data-v2-object-menus]') : null;
            let data = null;
            try { data = json ? JSON.parse(json.textContent) : null; } catch (e) { data = null; }
            if (! data || ! window.Livewire) return false;
            const d = el.dataset;
            const kind = d.v2Object;
            const made = core.objectMenu(data, kind, { id: d.v2ObjectId, not: (d.v2ObjectNot || '').split(' ').filter(Boolean), state: { pinned: d.v2ObjectPinned === '1', archived: d.v2ObjectArchived === '1' },
                colour: d.v2ObjectColour || null });
            const wire = window.Livewire.find(host.getAttribute('wire:id'));
            const link = el.matches('a[href]') ? el : el.querySelector('a[href]');
            const send = (item) => {
                if (['place.open', 'label.showRecordings', 'project.open'].includes(item.action) && link) { window.location.href = link.href; return; }
                wire.objectAction(kind, item.action, String(d.v2ObjectId), item.choice === undefined ? null : item.choice);
            };
            return show(made, (data.words || {}).menu || 'Actions', at, byKeyboard, { wire, send, glyph: (name) => core.glyph(host, 'object', name), origin: el });
        }
        document.addEventListener('contextmenu', (e) => {
            const el = objectOf(e.target);
            if (el && openObject(el, { x: e.clientX, y: e.clientY })) e.preventDefault();
        });

        // Shift+F10 and the Menu key: the menu of the row in hand, at its start. The browser's own menu, which the
        // Menu key opens too, is kept away while ours is open.
        let byKey = 0;
        document.addEventListener('keydown', (e) => {
            if (! (e.key === 'ContextMenu' || (e.key === 'F10' && e.shiftKey)) || e.ctrlKey || e.metaKey || e.altKey) return;
            const object = objectOf(document.activeElement);
            if (object) {
                const r = (document.activeElement || object).getBoundingClientRect();
                if (openObject(object, { x: rtl() ? r.right - 24 : r.left + 24, y: r.top + r.height / 2 }, true)) {
                    e.preventDefault();
                    byKey = Date.now();
                }
                return;
            }
            const lib = document.querySelector('.v2-library');
            const host = lib ? lib.closest('[wire\\:id]') : null;
            if (! lib || ! host || ! window.Livewire) return;
            const focused = document.activeElement instanceof Element ? document.activeElement.closest('.v2-library [data-recording]') : null;
            const current = lib.querySelector('.el-kb-row [data-recording]');
            const row = focused || current;
            if (! row) return;
            const rows = window.elV2ContextMenu.rowsFor(row);
            const r = row.getBoundingClientRect();
            if (openFor(rows, { x: rtl() ? r.right - 24 : r.left + 24, y: r.top + r.height / 2 }, window.Livewire.find(host.getAttribute('wire:id')), true, window.elV2ContextMenu.picked(row))) {
                e.preventDefault();
                byKey = Date.now();
            }
        });
        document.addEventListener('contextmenu', (e) => {
            if (open && Date.now() - byKey < 1000) e.preventDefault();
        }, true);

        window.elV2ContextMenu = {
            openFor,
            close,
            /** An object's ⋯ (a view's, a label's): its menu below the button; from the keyboard its first item has the focus. */
            openObjectFromButton(button, e) {
                const el = button.closest('[data-v2-object]');
                if (! el) return;
                if (e) { e.preventDefault(); e.stopPropagation(); }
                if (open && open.from === button) { close(true); return; }
                const r = button.getBoundingClientRect();
                if (openObject(el, { x: rtl() ? r.right : r.left, y: r.bottom + 4, anchor: r }, ! e || e.detail === 0)) {
                    open.from = button;
                    button.setAttribute('aria-expanded', 'true');
                    open.onClose = () => button.setAttribute('aria-expanded', 'false');
                }
            },
            /**
             * The row's ⋯: the same menu as a right-click on its row, below the button (on its reading side); from the
             * keyboard (Enter or Space on it) its first item has the focus.
             */
            openFromButton(button, e) {
                const record = button.closest('.fi-ta-record, .fi-ta-row');
                const row = record ? record.querySelector('.v2-lib-row[data-recording]') : null;
                const lib = document.querySelector('.v2-library');
                const host = lib ? lib.closest('[wire\\:id]') : null;
                if (! row || ! host || ! window.Livewire) return;
                if (e) { e.preventDefault(); e.stopPropagation(); }
                if (open && open.from === button) { close(true); return; }
                const rows = this.rowsFor(row);
                const r = button.getBoundingClientRect();
                if (openFor(rows, { x: rtl() ? r.right : r.left, y: r.bottom + 4, anchor: r }, window.Livewire.find(host.getAttribute('wire:id')), ! e || e.detail === 0, this.picked(row))) {
                    open.from = button;
                    button.setAttribute('aria-expanded', 'true');
                    open.onClose = () => button.setAttribute('aria-expanded', 'false');
                }
            },
            /**
             * Whether the row's own box is ticked: its menu is then the selection's (one row or more), which its actions
             * clear when they end, as the selection bar's do.
             */
            picked(row) {
                const mine = (row.closest('.fi-ta-record, .fi-ta-row') || row).querySelector('input.fi-ta-record-checkbox');
                return !! (mine && mine.checked);
            },
            /** What a row's menu is for: the selection when the row is part of it (two or more), else the row. */
            rowsFor(row) {
                const box = (el) => (el.closest('.fi-ta-record, .fi-ta-row') || el).querySelector('input.fi-ta-record-checkbox');
                const mine = box(row);
                if (! mine || ! mine.checked) return [row];
                const all = Array.from(document.querySelectorAll('.v2-library input.fi-ta-record-checkbox:checked'))
                    .map((b) => (b.closest('.fi-ta-record, .fi-ta-row') || b).querySelector('[data-recording]')).filter(Boolean);
                return all.length > 1 ? all : [row];
            },
        };
    })();
</script>
