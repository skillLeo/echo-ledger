<?php

declare(strict_types=1);

use App\Filament\Support\ConsoleV2;
use App\Filament\Support\SettingsContext;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Process;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * UX-02 (docs/PLAN_V2_1_POLISH.md) on the web console, behind v21_panel_flyout: the panel is docked from 1200 px, 240
 * wide; from 760 to 1199 px the rail stays and the panel is a flyout over a light scrim (sliding in over 200 ms, the page
 * behind it inert) unless pinned there; hidden, it leaves the rail alone and ⊟ shows at the start of the top bar; ⌃⌘S
 * hides or shows it as ⌘\ does. The widths and the keys are decided in Node (tests/js/frame-core.test.mjs, run by
 * NavFrameTest), and the frame's script runs there against Filament's sidebar store (tests/js/frame-script.test.mjs);
 * this checks what the page draws with the flag on, and that nothing of it is drawn with the flag off.
 */

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    $this->owner = Fx::user(['name' => 'Bilal Qureshi']);
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->flyouts = function (bool $on): void {
        app(InterfaceFlags::class)->set('v21_panel_flyout', $on, 0, [], [], $on ? 'everyone' : 'off');
    };
    $this->page = function (string $url, string $language = 'en', ?string $agent = null): string {
        $this->owner->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
        app('auth')->forgetGuards();
        SettingsContext::forget();
        $headers = $agent === null ? [] : ['User-Agent' => $agent];

        return (string) $this->actingAs($this->owner->fresh(), 'web')->get($url, $headers)->assertOk()->getContent();
    };
});

afterEach(function () {
    app()->setLocale('en');
});

/** The frame's script config (elV2Frame), as the page passes it (JSON.parse('…') of Js::from). */
function flyoutFrameConfig(string $html): array
{
    expect(preg_match("~x-data=\"elV2Frame\\(JSON\\.parse\\('(.*?)'\\)\\)\"~s", $html, $m))->toBe(1, 'no frame config');

    return (array) json_decode((string) json_decode('"'.html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5).'"'), true);
}

/**
 * Each selector of each rule in a piece of the stylesheet, at any depth (an @media's rules too), comments and the
 * keyframes' steps left out; a list split at its commas, not those inside :is() or :not().
 *
 * @return list<string>
 */
function flyoutSelectors(string $css): array
{
    $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
    preg_match_all('~([^{};]+)\{~', $css, $preludes);
    $selectors = [];
    foreach ($preludes[1] as $prelude) {
        $prelude = trim($prelude);
        if ($prelude === '' || str_starts_with($prelude, '@') || preg_match('~^(from|to|\d+%)$~', $prelude) === 1) {
            continue;
        }
        foreach (preg_split('~,(?![^()]*\))~', $prelude) ?: [] as $selector) {
            $selectors[] = trim((string) preg_replace('~\s+~', ' ', $selector));
        }
    }

    return $selectors;
}

/** The stylesheet's UX-02 part. */
function flyoutCss(): string
{
    $css = (string) file_get_contents(resource_path('css/v2/console.css'));
    $start = (int) strpos($css, '/* UX-02 (v21_panel_flyout)');
    $end = (int) strpos($css, "/* A page's top tabs", $start);

    return substr($css, $start, $end - $start);
}

it('is on only with the three levels and the flag', function () {
    ($this->flyouts)(true);
    $this->actingAs($this->owner->fresh(), 'web');
    expect(ConsoleV2::panelFlyout())->toBeTrue();
    app(InterfaceFlags::class)->set('ui_v2.library', false, 0, [], [], 'off');
    expect(ConsoleV2::panelFlyout())->toBeFalse();
    app(InterfaceFlags::class)->set('ui_v2.library', true, 0, [], [], 'everyone');
    ($this->flyouts)(false);
    expect(ConsoleV2::panelFlyout())->toBeFalse();
});

it('draws nothing of it with the flag off: the frame, its config and the top bar as before', function () {
    ($this->flyouts)(false);
    $html = ($this->page)('/app/sessions');
    $config = flyoutFrameConfig($html);
    // The markup (the frame's script, the same with the flag on or off, names the parts it looks for).
    $markup = (string) preg_replace('~<script\b.*?</script>~s', '', $html);
    expect($config)->not->toHaveKey('flyouts')->not->toHaveKey('show')
        ->and($config['edge'])->toBe(['min' => 200, 'max' => 360, 'close' => 160, 'usual' => 260])
        ->and($markup)->not->toContain('data-flyouts')->not->toContain('data-panel-scrim')->not->toContain('data-panel-pin')
        ->not->toContain('data-panel-row-toggle')->not->toContain('v2-panel-scrim')->not->toContain('v2-tb-panel')
        ->and($html)->not->toContain('dataset.elPanel = core.panelMode')
        ->toContain('aria-valuenow="260"')
        ->toContain("x-bind:class=\"{ 'is-flyout': flyout !== null, 'is-narrow': narrow }\"")
        ->toContain('x-on:el-nav-show-panel.window="showPanel($event)">');
    // The way it folds without the flag: docked from the flyout width (1100), a flyout down to 1024, as before.
    expect($html)->toContain("const flyoutAt = window.matchMedia('(min-width: ' + token('--el-breakpoint-flyout', '--el-breakpoint-medium') + ')');")
        ->toContain('if (this.flyouts) {');
    // A Mac's shortcuts list ⌘\ alone.
    expect(($this->page)('/app/settings/shortcuts', 'en', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0)'))->toContain('⌘ \\  [')->not->toContain('⌃⌘ S');
});

it('docks the panel at 240 px with the flag on, and tells the frame the flyouts and the top bar\'s ⊟ name', function () {
    ($this->flyouts)(true);
    $html = ($this->page)('/app/clients');
    $config = flyoutFrameConfig($html);
    expect($config['flyouts'])->toBeTrue()
        ->and($config['show'])->toBe('Show the Projects panel')
        ->and($config['edge'])->toBe(['min' => 200, 'max' => 360, 'close' => 160, 'usual' => 240])
        ->and($html)->toContain('aria-valuenow="240"')
        ->toContain('data-flyouts="on" x-effect="syncRowToggle()" x-on:el-nav-row-toggle.window="rowToggle($event)"');
    // Home has no panel of its own: the ⊟ has no place to name.
    expect(flyoutFrameConfig(($this->page)('/app'))['show'])->toBeNull();
    // 240 wide (ten of space-24) with the flag; the root says how the panel shows before the first paint.
    expect(flyoutCss())->toContain(":root[data-el-panel]:has(.v2-frame) {\n    --el-panel-usual: calc(var(--el-space-24) * 10);");
    $head = (string) strstr($html, '</head>', true);
    expect($head)->toContain('document.documentElement.dataset.elPanel = core.panelMode(window.innerWidth, { pinned });')
        ->toContain("'pinned', 'small')) === '1'");
});

it('keeps the rail from 760 px with a flyout over a light scrim, sliding in over 200 ms, the page behind it inert', function () {
    ($this->flyouts)(true);
    $html = ($this->page)('/app/sessions');
    expect($html)->toContain('<div class="v2-panel-scrim" x-show="flyout !== null && mode === \'flyout\'" x-cloak x-on:click="closeFlyout(\'outside\')" aria-hidden="true" data-panel-scrim></div>')
        ->toContain("this.\$watch('flyout', (key) => document.querySelector('.fi-main')?.toggleAttribute('inert', key !== null && this.mode === 'flyout'));")
        // From 760 px Filament's sidebar is not the phone's drawer (it would make the rail inert and close it).
        ->toContain('sidebar.isMobile = false;')
        ->toContain('const mode = core.panelMode(window.innerWidth, { pinned: this.pinned });');
    $css = flyoutCss();
    expect($css)->toContain('@media not all and (min-width: 1024px) {')
        ->toContain(":root:is([data-el-panel='dock'], [data-el-panel='flyout']) .fi-sidebar.v2-frame {\n        position: sticky;")
        ->toContain(":root:is([data-el-panel='dock'], [data-el-panel='flyout']) .v2-tb .v2-tb-menu {\n        display: none;")
        ->toContain('animation: v2-panel-in var(--el-motion-base) var(--el-motion-ease-out);')
        ->toMatch('~@media \(prefers-reduced-motion: reduce\) \{\s*:root\[data-el-panel\] \.v2-frame \.v2-frame-inner\.is-flyout \.v2-panels \{\s*animation: none;~')
        ->toContain('background-color: color-mix(in srgb, var(--el-role-scrim-default) 30%, transparent);')
        ->toContain("[dir='rtl'][data-el-panel] .v2-frame .v2-frame-inner.is-flyout .v2-panels {\n    animation-name: v2-panel-in-rtl;");
    // Every rule of it is under the flag, those inside an @media too: each selector of each rule names the root's mark
    // (set only with it) or a part drawn only with it.
    $selectors = flyoutSelectors($css);
    expect($selectors)->toContain(":root:is([data-el-panel='dock'], [data-el-panel='flyout']) .fi-sidebar.v2-frame")
        ->toContain(":root:is([data-el-panel='dock'], [data-el-panel='flyout']) .v2-frame .v2-frame-inner.is-flyout .v2-panel-edge")
        ->toContain(':root[data-el-panel] .v2-frame .v2-frame-inner.is-flyout .v2-panels')
        ->toContain('.v2-panel-scrim');
    foreach ($selectors as $selector) {
        expect(preg_match('~data-el-panel|\.v2-panel-scrim|\.v2-panel-pin|\.v2-tb-panel~', $selector))->toBe(1, $selector);
    }
    // A rule of no flag is caught wherever it is.
    expect(flyoutSelectors("@media (min-width: 1px) {\n    .v2-panels,\n    :root[data-el-panel] .v2-rail {\n        color: red;\n    }\n}"))
        ->toBe(['.v2-panels', ':root[data-el-panel] .v2-rail']);
});

it('keeps a pinned panel open on each page under 1024 px and listens once per frame, as the Node test says', function () {
    ($this->flyouts)(true);
    $html = ($this->page)('/app/sessions');
    // Filament's sidebar store closes the sidebar under 1024 px on each livewire:navigated (the first one too): the frame
    // puts its way back at once, without closing an open flyout, and focus left on the body goes back.
    expect($html)->toContain("this.listen(document, 'livewire:navigated', () => {")
        ->toContain('this.applySidebar();')->toContain('this.keepFocus(had);')
        // A new way closes an open flyout as the toggle does (focus back to what opened it).
        ->toContain("if (mode !== this.mode && this.flyout !== null) this.closeFlyout('toggle');")
        // Outside the drawer, the sidebar Filament makes the phone's drawer is put back from a watch, never a timer.
        ->toContain("this.\$watch('\$store.sidebar.isMobile', (mobile) => {")
        ->not->toMatch('~setTimeout\(\(\) => \{\s*this\.decideFlyouts\(\)~')
        // What it listens to outside itself goes with it (a page reached by wire:navigate starts a new frame).
        ->toContain('this.offs.splice(0).forEach((off) => off());')
        ->toContain("this.listen(window, 'pagehide', save);")->toContain("this.listen(window, 'popstate', save);")
        ->toContain("if (typeof unhook === 'function') this.offs.push(unhook);")
        ->toContain("this.listen(flyoutAt, 'change', decide);")
        ->not->toContain('.addEventListener(\'change\', () => setTimeout(() => this.decideFlyouts()))');
    $result = Process::path(base_path())->timeout(60)->run(['node', '--test', 'tests/js/frame-script.test.mjs']);
    expect($result->exitCode())->toBe(0, $result->output().$result->errorOutput());
})->skip(fn (): bool => trim((string) shell_exec('command -v node')) === '', 'Node is not installed here');

it('puts a pin in each panel\'s head for a small window, kept for small windows', function () {
    ($this->flyouts)(true);
    $html = ($this->page)('/app/sessions');
    foreach (['library', 'projects', 'live', 'ask', 'activity', 'settings'] as $place) {
        $section = (string) preg_replace('~^.*?(<section class="v2-panel" data-panel="'.$place.'".*?</header>).*$~s', '$1', $html);
        expect($section)->toContain('class="v2-icon-btn v2-panel-pin" x-show="small" x-cloak x-on:click="togglePin()" data-panel-pin')
            ->toContain('aria-pressed="false" x-bind:aria-pressed="pinned ? \'true\' : \'false\'"')->toContain('aria-label="Pin the panel"')
            ->and(strpos($section, 'data-panel-pin'))->toBeLessThan((int) strpos($section, 'data-panel-toggle'));
    }
    expect($html)->toContain("store.set(this.memory('pinned', 'small'), this.pinned ? '1' : '0');")
        ->toContain("this.pinned = store.get(this.memory('pinned', 'small')) === '1';");
});

it('shows ⊟ at the start of the top bar while the panel is off the screen, and takes ⌃⌘S on a Mac', function () {
    ($this->flyouts)(true);
    $html = ($this->page)('/app/sessions');
    $bar = (string) preg_replace('~^.*?(<nav class="fi-topbar v2-tb".*?</nav>).*$~s', '$1', $html);
    expect($bar)->toContain('data-panel-row-toggle')->toContain('aria-label="Show the panel"')->toContain('aria-controls="v2-panels"')
        ->toContain("x-on:click=\"\$dispatch('el-nav-row-toggle', { button: \$el })\"")
        ->toContain('x-show="$store.elPanel?.show"')->toContain('title="Show the panel (Ctrl \\)"')
        // First in the bar after the phone's menu button (hidden wherever the rail shows).
        ->and(strpos($bar, 'data-panel-row-toggle'))->toBeLessThan((int) strpos($bar, 'el-workspace-switcher'))
        ->and(strpos($bar, 'v2-tb-menu'))->toBeLessThan((int) strpos($bar, 'data-panel-row-toggle'));
    expect($html)->toContain("window.Alpine.store('elPanel', { show: false, expanded: null, label: null });")
        ->toContain("flyouts: frame.dataset.flyouts === 'on',");
    $mac = ($this->page)('/app/settings/shortcuts', 'en', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0)');
    expect($mac)->toContain('⌘ \\  ⌃⌘ S  [');
});

it('says it all in Urdu', function () {
    ($this->flyouts)(true);
    $html = (string) preg_replace('/[\x{2066}-\x{2069}]/u', '', ($this->page)('/app/clients', 'ur'));
    expect(flyoutFrameConfig($html)['show'])->toBe('پروجیکٹس کا پینل دکھائیں')
        ->and($html)->toContain('aria-label="پینل پن کریں"')->toContain('aria-label="پینل دکھائیں"');
});
