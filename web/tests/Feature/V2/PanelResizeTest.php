<?php

declare(strict_types=1);

use App\Filament\Support\NavFrame;
use App\Filament\Support\SettingsContext;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * UX-03 (docs/PLAN_V2_1_POLISH.md) on the web console: the place's panel has an edge that sets its width, 200 to 360
 * px (let go below 160 px it closes; a double click or Enter puts the usual width back; ← → move it 8 px, Shift 32 px,
 * mirrored right to left), kept in this browser for each place and put on the page before its first paint. The
 * Library's filters have the same edge, 280 to 420 px. The drag and the keys are decided in Node
 * (tests/js/frame-core.test.mjs, run by NavFrameTest); this checks what the page draws for each place, in English and
 * in Urdu.
 */

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    $this->owner = Fx::user(['name' => 'Bilal Qureshi']);
    Fx::client($this->owner, 'Acme');
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->page = function (string $url, string $language = 'en'): string {
        $this->owner->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
        app('auth')->forgetGuards();
        SettingsContext::forget();

        return (string) $this->actingAs($this->owner->fresh(), 'web')->get($url)->assertOk()->getContent();
    };
});

afterEach(function () {
    app()->setLocale('en');
});

/** The panel's edge as drawn: its opening tag. */
function panelEdgeTag(string $html): string
{
    expect(preg_match('~<div class="v2-panel-edge"[^>]*>~s', $html, $m))->toBe(1, 'no panel edge');

    return (string) preg_replace('/\s+/', ' ', $m[0]);
}

/** The filters' edge as drawn: its opening tag. */
function filtersEdgeTag(string $html): string
{
    expect(preg_match('~<div class="v2-lib-panel-edge"[^>]*>~s', $html, $m))->toBe(1, 'no filters edge');

    return (string) preg_replace('/\s+/', ' ', $m[0]);
}

/** The frame's script config (elV2Frame), as the page passes it (JSON.parse('…') of Js::from). */
function panelFrameConfig(string $html): array
{
    expect(preg_match("~x-data=\"elV2Frame\\(JSON\\.parse\\('(.*?)'\\)\\)\"~s", $html, $m))->toBe(1, 'no frame config');

    return (array) json_decode((string) json_decode('"'.html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5).'"'), true);
}

it('draws the panel\'s edge as a vertical separator that takes the focus, 200 to 360 px, named for each place', function () {
    foreach ([
        '/app/sessions' => 'Library',
        '/app/clients' => 'Projects',
        '/app/ask' => 'Ask',
        '/app/activity' => 'Activity',
        '/app/settings/appearance' => 'Settings',
    ] as $url => $place) {
        $html = ($this->page)($url);
        $edge = panelEdgeTag($html);
        expect($edge)->toContain('role="separator"')->toContain('aria-orientation="vertical"')->toContain('tabindex="0"')
            ->toContain('aria-controls="v2-panels"')
            ->toContain('aria-label="Resize the '.$place.' panel"')->toContain('x-bind:aria-label="edgeLabel()"')
            ->toContain('aria-valuemin="200"')->toContain('aria-valuemax="360"')->toContain('aria-valuenow="260"')
            ->toContain('x-bind:aria-valuenow="width ?? edge.usual"')
            ->toContain('title="Drag to resize. Double-click for the usual width."')
            ->toContain('x-on:pointerdown="edgeDown($event)"')->toContain('x-on:dblclick="setWidth(shown(), null)"')
            ->toContain('x-on:keydown="edgeKeys($event)"');
        // Beside the panels, not in one of them (a place's panel is a list of its own links).
        expect(strpos($html, 'class="v2-panel-edge"'))->toBeGreaterThan((int) strrpos($html, '<section class="v2-panel"'));
        // Each place's panel names its own edge (a flyout shows another place's panel).
        $config = panelFrameConfig($html);
        expect($config['edge'])->toBe(['min' => 200, 'max' => 360, 'close' => 160, 'usual' => 260])
            ->and($config['edges'][$config['place']])->toBe('Resize the '.$place.' panel')
            ->and(array_keys($config['edges']))->toBe($config['panels']);
    }
});

it('keeps each place\'s width in this browser\'s places\' memory and puts it on the page before its first paint', function () {
    $html = ($this->page)('/app/clients');
    $scope = NavFrame::memoryScope();
    // The head's script: the place's kept width (in range) on the root before the frame is drawn.
    $head = (string) strstr($html, '</head>', true);
    expect($head)->toContain("core.memoryKey('{$scope}', 'width', 'projects')")
        ->toContain('core.keptWidth(kept, 200, 360)')
        ->toContain("document.documentElement.style.setProperty('--el-panel-width', width + 'px')")
        ->and(strpos($html, 'core.keptWidth(kept, 200, 360)'))->toBeLessThan((int) strpos($html, 'class="v2-panel-edge"'));
    // From then on the frame keeps it, for the shown panel's place (the flyout's too).
    expect($html)->toContain("this.width = key ? window.ElFrameCore.keptWidth(store.get(this.memory('width', key)), this.edge.min, this.edge.max) : null;")
        ->toContain("this.\$watch('flyout', () => this.applyWidth());")
        ->toContain("if (width === null) store.drop(this.memory('width', key)); else store.set(this.memory('width', key), String(width));");
    // Let go below 160 px: the flyout closes, the panel beside the page hides as ⊟ does (remembered for the place).
    expect($html)->toContain('if (done.close) this.edgeClose(); else if (done.width !== start) this.setWidth(key, done.width);')
        ->toContain("if (this.flyout !== null) this.closeFlyout('toggle'); else if (! this.folded()) this.togglePanel();");
});

it('sizes the sidebar and the panel by the kept width, the usual 260 otherwise, and draws the edge only while the panel shows', function () {
    $css = (string) file_get_contents(resource_path('css/v2/console.css'));
    expect($css)->toContain('--el-panel-usual: calc(var(--el-space-20) * 13);')
        ->toContain('--sidebar-width: calc(var(--el-space-24) * 3 + var(--el-panel-width, var(--el-panel-usual)));')
        ->toMatch('~\.v2-panels \{[^}]*width: var\(--el-panel-width, var\(--el-panel-usual\)\);~')
        ->toMatch('~\.v2-panel-edge \{[^}]*inset-inline-start: calc\(var\(--el-space-24\) \* 3 \+ var\(--el-panel-width, var\(--el-panel-usual\)\) - var\(--el-space-4\)\);[^}]*display: none;[^}]*cursor: col-resize;~')
        ->toContain(".v2-frame.fi-sidebar-open:not([data-place='home']) .v2-panel-edge,")
        ->toContain('.v2-frame .v2-frame-inner.is-flyout .v2-panel-edge {')
        ->toMatch('~\.v2-panels\[data-closing\] \{\s*opacity: var\(--el-edge-closing-opacity\);~')
        ->toMatch('~\.v2-lib-panel\[data-closing\] \{\s*opacity: var\(--el-edge-closing-opacity\);~')
        // The fade is the web's own name for the desktop's token (one value for both), set wherever the frame is.
        ->toMatch('~:root:has\(\.v2-frame\) \{\s*--el-edge-closing-opacity: var\(--el-desktop-resize-closing-opacity\);~')
        ->and(substr_count($css, '--el-desktop-resize-closing-opacity'))->toBe(1);
});

it('names the edge in Urdu and lets the page\'s direction mirror its arrows', function () {
    $html = ($this->page)('/app/sessions', 'ur');
    // The place's name is isolated in the sentence (B8): read without the invisible marks.
    $edge = (string) preg_replace('/[\x{2066}-\x{2069}]/u', '', panelEdgeTag($html));
    expect($html)->toMatch('~<html[^>]*dir="rtl"~')
        ->and($edge)->toContain('aria-label="لائبریری کے پینل کا سائز بدلیں"')->toContain('role="separator"')->toContain('aria-orientation="vertical"')
        ->toContain('aria-valuemin="200"')->toContain('aria-valuemax="360"')
        ->toContain('title="سائز بدلنے کے لیے کھینچیں۔ معمول کی چوڑائی کے لیے دو بار کلک کریں۔"');
    // The arrows and the drag follow the edge's own direction (right to left in Urdu): ElFrameCore mirrors them.
    expect($html)->toContain("rtl: getComputedStyle(e.currentTarget).direction === 'rtl', side: 'end' });")
        ->toContain("raw = core.dragWidth(start, from, m.clientX, rtl, 'end');");
    // Logical properties, so the edge sits on the panel's end on either side.
    expect((string) file_get_contents(resource_path('css/v2/console.css')))->not->toMatch('~\.v2-(lib-)?panel-edge \{[^}]*\b(left|right):~');
    $filters = filtersEdgeTag(($this->page)('/app/sessions', 'ur'));
    expect($filters)->toContain('aria-label="فلٹرز کا سائز بدلیں"');
});

it('gives the Library\'s filters the same edge, 280 to 420 px, kept in this browser', function () {
    $html = ($this->page)('/app/sessions');
    $edge = filtersEdgeTag($html);
    expect($edge)->toContain('role="separator"')->toContain('aria-orientation="vertical"')->toContain('tabindex="0"')
        ->toContain('aria-controls="v2-lib-filters"')->toContain('aria-label="Resize the filters"')
        ->toContain('aria-valuemin="280"')->toContain('aria-valuemax="420"')->toContain('aria-valuenow="320"')
        ->toContain('x-bind:aria-valuenow="filtersWidth ?? 320"')
        ->toContain('x-on:pointerdown="filtersEdgeDown($event)"')->toContain('x-on:dblclick="setFiltersWidth(null)"')
        ->toContain('x-on:keydown="filtersEdgeKeys($event)"');
    // In the filters' panel, which takes its width from it; the shell is told the widths.
    $panel = (string) preg_replace('~^.*?(<aside class="v2-lib-panel".*?</aside>).*$~s', '$1', $html);
    expect($panel)->toContain('class="v2-lib-panel-edge"')
        ->toContain("x-bind:style=\"{ '--el-filters-width': filtersWidth === null ? null : filtersWidth + 'px' }\"")
        ->and(html_entity_decode($html, ENT_QUOTES | ENT_HTML5))->toContain("elV2LibraryShell({ compose: false, edit: false, side: '--el-breakpoint-wide', widths: JSON.parse('{\\u0022min\\u0022:280,\\u0022max\\u0022:420,\\u0022close\\u0022:160,\\u0022usual\\u0022:320}'), scope: '".NavFrame::memoryScope()."' })")
        ->and($html)->toContain('window.ElFrameCore.keptWidth(keptWidth(this.widthKey()), widths.min, widths.max)')
        // Kept with the places' memory (one person's in one workspace, forgotten on signing out), not for everyone.
        ->toContain("widthKey() { return window.ElFrameCore.memoryKey(config.scope, 'width', 'filters'); },")
        ->toContain('keepWidth(this.widthKey(), width);')->not->toContain("localStorage.setItem('el-lib-filters-width'")
        ->toContain("rtl: getComputedStyle(e.currentTarget).direction === 'rtl', side: 'start' });")
        ->toContain('if (done.close) this.closeFilters(); else if (done.width !== start) this.setFiltersWidth(done.width);');
    $css = (string) file_get_contents(resource_path('css/v2/console.css'));
    expect($css)->toMatch('~\.v2-lib-shell\.is-right \.v2-lib-panel \{\s*inline-size: var\(--el-filters-width, calc\(var\(--el-space-40\) \* 8\)\);~')
        ->toMatch('~\.v2-lib-panel-edge \{[^}]*inset-inline-start: calc\(-1 \* var\(--el-space-4\)\);~');
});

it('keeps the earlier sidebar\'s own edge, and draws neither new edge, without the three levels', function () {
    app(InterfaceFlags::class)->set('ui_v2.library', false, 0, [], [], 'off');
    $html = ($this->page)('/app/sessions');
    expect($html)->toContain('class="v2-sb-resize" role="separator"')->not->toContain('class="v2-panel-edge"')->not->toContain('data-filters-edge');
    // The new Library alone keeps its filters as they were (280 at the start of the list, no edge).
    app(InterfaceFlags::class)->set('ui_v2.library', true, 0, [], [], 'everyone');
    app(InterfaceFlags::class)->set('ui_v2.shell', false, 0, [], [], 'off');
    expect(($this->page)('/app/sessions'))->not->toContain('data-filters-edge')->not->toContain('widths:');
});
