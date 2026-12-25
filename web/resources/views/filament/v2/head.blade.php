{{--
    The v2.0 design values (tokens/ → resources/css/tokens.css): resources/css/v2/console.css for the console while a
    v2.0 part is on for the person, admin.css for the admin panel under ui_v2.admin. tokens.css follows data-theme on the root; Filament marks dark mode with
    the "dark" class, so the two are kept the same here, also when the theme changes on the page.
--}}
@vite('resources/css/v2/'.($sheet ?? 'console').'.css')
{{--
    The Urdu face for Arabic script only (as the meeting pack's ARABIC_SCRIPT_RANGE): Latin letters and digits in an
    Urdu page fall through to the console's own face, instead of a Nastaliq font installed on the computer. It has a name
    of its own ("EchoLedger Nastaliq", here and in tokens/): Macs come with a "Noto Nastaliq Urdu", and Safari draws that
    one, 4 % narrower and with its own digits, for weights 400 and 700 when our face carries the same name.
--}}
<style>
    @font-face { font-family: "EchoLedger Nastaliq"; src: url("{{ asset('fonts/noto-nastaliq-urdu-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC; }
</style>
{{-- DES-08: a person's photo that does not load becomes their initials on their colour. In Urdu, the file picker's own
     words (Filament brings none for FilePond), on the same line so that an English page keeps every byte. --}}
@includeWhen(($sheet ?? 'console') === 'console', 'filament.v2.avatar-script')@includeWhen(($sheet ?? 'console') === 'console' && \App\Filament\Support\ConsoleV2::language() === 'ur', 'filament.v2.filepond-urdu')
<script>
    (() => {
        const root = document.documentElement;
        const sync = () => { root.dataset.theme = root.classList.contains('dark') ? 'dark' : 'light'; };
        sync();
        new MutationObserver(sync).observe(root, { attributes: true, attributeFilter: ['class'] });
    })();
    // The new frame's sidebar: the classic shell's (its width, the rail, what it remembers), with the edge that resizes
    // it following the reading direction (right to left in Urdu the sidebar is on the right, so dragging left widens it).
    window.elV2Sidebar = window.elV2Sidebar || ((config) => {
        const base = window.elShellSidebar(config);
        const sign = () => (document.documentElement.dir === 'rtl' ? -1 : 1);
        return {
            ...base,
            startResize(e) {
                if (e.button !== 0) return;
                e.preventDefault();
                const startX = e.clientX;
                const start = this.width;
                const move = (m) => this.setWidth(start + sign() * (m.clientX - startX), false);
                const up = () => {
                    window.removeEventListener('pointermove', move);
                    window.removeEventListener('pointerup', up);
                    document.body.classList.remove('el-resizing');
                    this.setWidth(this.width, true);
                };
                document.body.classList.add('el-resizing');
                window.addEventListener('pointermove', move);
                window.addEventListener('pointerup', up);
            },
            resizeKey(e) {
                const step = (e.shiftKey ? 40 : 16) * sign();
                if (e.key === 'ArrowLeft') this.setWidth(this.width - step, true);
                else if (e.key === 'ArrowRight') this.setWidth(this.width + step, true);
                else if (e.key === 'Home') this.setWidth(config.min, true);
                else if (e.key === 'End') this.setWidth(config.max, true);
                else return;
                e.preventDefault();
            },
        };
    });
</script>
@includeWhen(($sheet ?? 'console') === 'console' && \App\Filament\Support\ConsoleV2::library(), 'filament.v2.library-keys')
{{-- UX-22: a Library row's right-click menu (and Shift+F10, the Menu key); since 3b the other objects' too. --}}
@includeWhen(($sheet ?? 'console') === 'console' && \App\Filament\Support\ConsoleV2::any(), 'filament.v2.context-menu-script')
{{-- Decision 18: the top bar and the Library's toolbar row make room as the desktop's title row does. --}}
@includeWhen(($sheet ?? 'console') === 'console' && \App\Filament\Support\ConsoleV2::shell(), 'filament.v2.header-fit')
{{-- The three levels of navigation (docs/PLAN_NAV_3_LEVELS.md): the rail, the panels, the flyout, the memory and their keys. --}}
@includeWhen(($sheet ?? 'console') === 'console' && \App\Filament\Support\ConsoleV2::frame(), 'filament.v2.frame-script')
@includeWhen(($sheet ?? 'console') === 'console' && \App\Filament\Support\ConsoleV2::frame() && \App\Filament\Support\NavFrame::sidebar() !== null, 'filament.v2.sidebar-custom-script')
{{-- Since 2.0.0-p: the filter panel (open, closed, a drawer) and the keys F, ⌘F / Ctrl+F, Esc and ⌘1…⌘9. --}}
@includeWhen(($sheet ?? 'console') === 'console' && \App\Filament\Support\ConsoleV2::library(), 'filament.v2.library-shell-script')
@includeWhen(($sheet ?? 'console') === 'console' && \App\Filament\Support\ConsoleV2::library(), 'filament.v2.copy')
@includeWhen(($sheet ?? 'console') === 'console' && \App\Filament\Support\ConsoleV2::library(), 'filament.v2.recording-markers')
@includeWhen(($sheet ?? 'console') === 'console' && \App\Filament\Support\ConsoleV2::library(), 'filament.v2.library-selection')
{{-- UX-25: the Library keeps your place coming back from a recording, and Back to top on the long lists. --}}
@includeWhen(($sheet ?? 'console') === 'console' && \App\Filament\Support\ConsoleV2::library(), 'filament.v2.keep-place')
@includeWhen(($sheet ?? 'console') === 'console' && \App\Filament\Support\ConsoleV2::library() && ! \App\Services\Workspaces\ConsoleAccess::readOnly(), 'filament.v2.library-swipe')
{{-- FIX-06: the keyboard and screen-reader help (a grouped list's headings, scrolling boxes, the rail's arrows), in the
     admin panel too: its list tables (Staff, Promo codes…) scroll sideways on a phone and need the focus as much. --}}
@include('filament.v2.a11y-script')
