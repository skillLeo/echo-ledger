{{--
    The redesigned Projects panel's behaviour (projects_v2; filament.v2.frame-panel-projects-v2): which projects are
    open, kept in this browser as the desktop keeps them; the panel head's search (Find a project: Enter opens the first
    match, ↓ goes into the list, Esc ends it); and the keys on its rows: ↑ ↓ Home End through every row shown, → opens a
    project or goes into it, ← folds it or goes back to its project (mirrored right to left). Shift+F10 and the menu key
    are the context menu's (filament.v2.context-menu-script), as on every object. The decisions are
    resources/js/projects-panel-core.cjs (tests/js).
--}}
<script>
    {!! file_get_contents(resource_path('js/projects-panel-core.cjs')) !!}
    window.elProjectsPanel = window.elProjectsPanel || function (projects) {
        const core = window.ElProjectsPanelCore;
        const ROWS = '.v2-pv2-all, .v2-pv2-main, .v2-pv2-rec-hit';
        const kept = () => { try { return core.readOpen(window.localStorage.getItem(core.OPEN_KEY)); } catch (e) { return []; } };

        return {
            open: kept(),
            find: '',
            searching: false,
            isOpen(id) {
                return this.open.includes(id);
            },
            toggle(id) {
                this.open = core.toggleOpen(this.open, id);
                try { window.localStorage.setItem(core.OPEN_KEY, JSON.stringify(this.open)); } catch (e) { /* Not kept: open as left only this time. */ }
            },
            found() {
                const ids = core.matches(projects, this.find);
                return ids.map((id) => projects.find((p) => p.id === id));
            },
            // The head's search button: shows the box (and puts the typing there); with an empty box, a second press hides it.
            startFind() {
                if (this.searching && this.find === '') {
                    this.searching = false;
                    return;
                }
                this.searching = true;
                this.$nextTick(() => this.$refs.find && this.$refs.find.focus());
            },
            findKeys(e) {
                const first = this.found()[0];
                if (e.key === 'Enter' && first) {
                    e.preventDefault();
                    window.location.href = first.url;
                } else if (e.key === 'ArrowDown') {
                    const row = this.rows()[0];
                    if (row) { e.preventDefault(); row.focus(); }
                } else if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                    this.find = '';
                    this.searching = false;
                }
            },
            rows() {
                return Array.from(this.$root.querySelectorAll(ROWS)).filter((el) => el.offsetParent !== null);
            },
            keys(e) {
                const target = e.target;
                if (! (target instanceof Element) || ! target.matches(ROWS) || e.altKey || e.ctrlKey || e.metaKey) return;
                const rows = this.rows();
                const index = rows.indexOf(target);
                const item = target.closest('.v2-pv2-item');
                const fold = item ? item.querySelector(':scope > .v2-pv2-row > .v2-pv2-fold') : null;
                const project = target.classList.contains('v2-pv2-main');
                const did = core.keyAction({ key: e.key, shift: e.shiftKey, index, count: rows.length, project,
                    open: !! fold && fold.getAttribute('aria-expanded') === 'true', canOpen: !! fold, rtl: getComputedStyle(target).direction === 'rtl' });
                if (! did || did.menu) return;
                e.preventDefault();
                if (did.focus !== undefined) {
                    if (rows[did.focus]) rows[did.focus].focus();
                } else if (did.toggle && fold) {
                    fold.click();
                } else if (did.parent) {
                    // A recording or a folder: its own project's row; a project at the top stays where it is.
                    const own = project ? (item && item.parentElement ? item.parentElement.closest('.v2-pv2-item') : null) : item;
                    const main = own ? own.querySelector(':scope > .v2-pv2-row > .v2-pv2-main') : null;
                    if (main) main.focus();
                }
            },
        };
    };
</script>
