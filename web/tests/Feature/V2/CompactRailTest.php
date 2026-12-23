<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\Shell;
use App\Models\User;
use App\Services\Accounts\SettingsIndex;
use App\Services\Accounts\SettingsRegistry;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
 * Settings › Appearance › Compact rail (icons only), the apps' setting (settingsRegistry.ts appearance.compact_rail), in
 * the new frame: saved for the account and followed at once; the rail then shows its icons without their names, each
 * keeping its name in its tooltip and for assistive tools, and the rail stays as wide.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->admin = $this->signInAsAdmin(['name' => 'Bilal Qureshi']);
    $this->isolatedStorage();
});

/** Turns the rail on for [$user]: the new frame and the new Library together (ConsoleV2::frame). */
function compactRailFrame(User $user, array $flags = ['ui_v2.shell', 'ui_v2.library']): void
{
    foreach ($flags as $flag) {
        app(InterfaceFlags::class)->set($flag, false, 0, [], [$user->id]);
    }
}

/** @return array<string, string> one console.css rule's declarations, comments left out */
function compactRailRule(string $selector): array
{
    $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(resource_path('css/v2/console.css')));
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $blocks, PREG_SET_ORDER);
    $declarations = [];
    foreach ($blocks as [, $selectors, $body]) {
        if (! in_array($selector, array_map(fn (string $s): string => (string) preg_replace('/\s+/', ' ', trim($s)), explode(',', $selectors)), true)) {
            continue;
        }
        foreach (array_filter(array_map('trim', explode(';', $body))) as $line) {
            [$property, $value] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
            $declarations[$property] = $value;
        }
    }

    return $declarations;
}

it('offers Compact rail under Appearance in the new frame only, and draws the rail with its icons only once it is on', function () {
    // The classic console and the new frame's sidebar have no rail: no row, and nothing is saved.
    $this->get(EditProfile::settingsUrl('appearance'))->assertOk()->assertDontSee('setting-appearance.compact_rail', false);
    compactRailFrame($this->admin, ['ui_v2.shell']);
    $this->get(EditProfile::settingsUrl('appearance'))->assertOk()->assertDontSee('setting-appearance.compact_rail', false);
    $this->panelComponent(EditProfile::class, ['subpage' => 'appearance'])->call('setCompactRail', true)->assertReturned(false);
    expect(Shell::preferences($this->admin->fresh())['compact_rail'])->toBeFalse();

    compactRailFrame($this->admin);
    $this->get(EditProfile::settingsUrl('appearance'))->assertOk()
        ->assertSee('setting-appearance.compact_rail', false)->assertSee('Compact rail (icons only)')
        ->assertSee('The rail shows its icons without their names. Point at an icon to see its name.');
    $html = (string) $this->get('/app/sessions')->assertOk()->getContent();
    expect($html)->not->toContain('data-compact-rail');

    // Saved at once and followed at once, without drawing the page again.
    $page = $this->panelComponent(EditProfile::class, ['subpage' => 'appearance'])->call('setCompactRail', true)->assertReturned(true);
    expect(Shell::preferences($this->admin->fresh())['compact_rail'])->toBeTrue()
        ->and(json_encode($page->effects['xjs'] ?? []))->toContain('toggleAttribute(\"data-compact-rail\", true)');

    $html = (string) $this->actingAs($this->admin->fresh(), 'web')->get('/app/sessions')->assertOk()->getContent();
    preg_match('/<div\b[^>]*\bid="fi-main-sidebar"[^>]*>/s', $html, $frame);
    expect($frame[0] ?? '')->toContain(' data-compact-rail');
    // Each place keeps its name (hidden by the style sheet only) and its tooltip.
    expect($html)->toContain('<span class="v2-rail-label">Library</span>')->toContain('title="Library (');

    $this->panelComponent(EditProfile::class, ['subpage' => 'appearance'])->call('setCompactRail', false)->assertReturned(true);
    expect((string) $this->actingAs($this->admin->fresh(), 'web')->get('/app/sessions')->getContent())->not->toContain('data-compact-rail');
});

it('hides the names the way the screen-reader-only text is hidden, and keeps the rail as wide', function () {
    $hidden = compactRailRule('.v2-frame[data-compact-rail] .v2-rail-label');
    expect($hidden)->not->toBeEmpty()->toBe(compactRailRule('.v2-sr'))
        ->and($hidden)->not->toHaveKey('display')
        ->and(compactRailRule('.v2-frame[data-compact-rail] .v2-rail-item'))->toMatchArray(['min-height' => 'var(--el-space-40)', 'justify-content' => 'center']);
    expect((string) file_get_contents(resource_path('css/v2/console.css')))->not->toMatch('/\[data-compact-rail\][^{]*\.v2-rail\s*[,{]/');
});

it('keeps every name in the menu\'s drawer on a phone, where nothing can be pointed at', function () {
    $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(resource_path('css/v2/console.css')));
    $hiding = '[data-compact-rail] .v2-rail-label';
    preg_match_all('/@media([^{]+)\{((?:[^{}]*\{[^{}]*\})*)\s*\}/', $css, $media, PREG_SET_ORDER);
    $outside = $css;
    $beside = [];
    foreach ($media as [$block, $query, $body]) {
        $outside = str_replace($block, '', $outside);
        if (! str_contains($body, $hiding)) {
            continue;
        }
        $query = trim((string) preg_replace('/\s+/', ' ', $query));
        $beside[] = $query;
        // Under 1024 px Filament makes the sidebar the drawer: there only a rail the frame script keeps beside the page.
        if ($query === 'not all and (min-width: 1024px)') {
            preg_match_all('/([^{}]+)\{[^{}]*\}/', $body, $rules);
            foreach (array_filter($rules[1], fn (string $selector): bool => str_contains($selector, $hiding)) as $selector) {
                expect($selector)->toContain(":root:is([data-el-panel='dock'], [data-el-panel='flyout'])");
            }
        }
    }
    expect($outside)->not->toContain($hiding)
        ->and($beside)->toBe(['(min-width: 1024px)', 'not all and (min-width: 1024px)']);
});

it('says On or Off in Settings search, is found by its words, and goes back to the names on Reset', function () {
    compactRailFrame($this->admin);
    $ids = fn (string $query): array => array_map(fn (array $hit): string => (string) $hit['entry']['id'], (new SettingsIndex(SettingsRegistry::entries()))->search($query)['settings']);
    expect($ids('icons only')[0] ?? null)->toBe('appearance.compact_rail')
        ->and($ids('compact rail')[0] ?? null)->toBe('appearance.compact_rail');

    $entry = SettingsRegistry::byId()['appearance.compact_rail'];
    expect(SettingsContext::current()?->value($entry))->toBe('Off');
    $this->panelComponent(EditProfile::class, ['subpage' => 'appearance'])->call('setCompactRail', true);
    $this->actingAs($this->admin->fresh(), 'web');
    SettingsContext::forget();
    expect(SettingsContext::current()?->value($entry))->toBe('On');

    $page = $this->panelComponent(EditProfile::class, ['subpage' => 'appearance'])->callAction('resetPage');
    expect(Shell::preferences($this->admin->fresh())['compact_rail'])->toBeFalse()
        ->and(json_encode($page->effects['xjs'] ?? []))->toContain('toggleAttribute(\"data-compact-rail\", false)');
});

it('words the row in Urdu, as the apps do', function () {
    compactRailFrame($this->admin);
    Shell::remember($this->admin, 'app_language', 'ur');
    $this->actingAs($this->admin->fresh(), 'web')->get(EditProfile::settingsUrl('appearance'))->assertOk()
        ->assertSee('مختصر ریل (صرف آئیکنز)')->assertSee('ریل اپنے آئیکنز ناموں کے بغیر دکھاتی ہے۔ نام دیکھنے کے لیے آئیکن پر پوائنٹر لے جائیں۔');
});
