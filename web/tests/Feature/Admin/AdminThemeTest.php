<?php

declare(strict_types=1);

use App\Filament\Support\CommandPalette;
use App\Filament\Support\InitialsAvatarProvider;
use App\Filament\Support\LocalInterFontProvider;
use App\Filament\Support\Palette;
use Filament\Enums\ThemeMode;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use PHPUnit\Framework\Assert;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

beforeEach(function () {
    $this->panel = Filament::getPanel('app');
});

it('is mounted at /app as the default panel named EchoLedger (since v1.6; /admin is the staff panel)', function () {
    expect($this->panel->getId())->toBe('app')
        ->and($this->panel->getPath())->toBe('app')
        ->and($this->panel->isDefault())->toBeTrue()
        ->and($this->panel->getBrandName())->toBe('EchoLedger');
});

it('follows the visitor\'s system light or dark preference by default', function () {
    expect($this->panel->hasDarkMode())->toBeTrue()
        ->and($this->panel->getDefaultThemeMode())->toBe(ThemeMode::System);
});

it('lets the visitor choose light, dark or system from the account menu', function () {
    $this->signInAsAdmin();

    $html = $this->get('/app')->assertOk()->getContent();

    foreach (['light', 'dark', 'system'] as $mode) {
        expect($html)->toContain("new CustomEvent('theme-changed', { detail: '{$mode}' })");
    }
    expect($html)->toContain("localStorage.getItem('filament:theme:mode') || 'system'")->toContain('role="radiogroup" aria-labelledby="el-um-theme"');
});

it('applies the stored theme before first paint to avoid a flash of the wrong theme', function () {
    $html = $this->get('/app/login')->assertOk()->getContent();

    expect($html)->toMatch('/window\.theme\s*=\s*localStorage\.getItem\(\'filament:theme:mode\'\)\s*\?\?\s*\'system\'/')
        ->toContain("document.documentElement.classList.add('dark')");
    // The script runs in the head, ahead of the stylesheet-dependent body and the Livewire bundle (livewire.js, or
    // livewire.min.js with debug mode off as in production: W-004).
    expect(preg_match('/livewire(\.min)?\.js/', $html, $bundle, PREG_OFFSET_CAPTURE))->toBe(1)
        ->and(strpos($html, 'filament:theme:mode'))->toBeLessThan($bundle[0][1])
        ->and(strpos($html, 'filament:theme:mode'))->toBeLessThan(strpos($html, '<body'));
});

it('uses the brand\'s teal as the accent (since launch) and the phone\'s slate greys, with its red, amber, green and teal', function () {
    $colors = $this->panel->getColors();

    expect($colors)->toHaveKeys(['primary', 'gray', 'danger', 'warning', 'success', 'info']);
    $html = $this->get('/app/login')->assertOk()->getContent();
    $palettes = ['primary' => Palette::ACCENT, 'gray' => Palette::SLATE, 'danger' => Palette::RED, 'warning' => Palette::AMBER, 'success' => Palette::GREEN, 'info' => Palette::TEAL];
    foreach ($palettes as $name => $palette) {
        expect($html)->toContain("--{$name}-500:".Color::convertToOklch($palette[500]).';');
    }
    // The brand's accent (tokens/: accent default on light, on dark) and the background colours (docs/DESIGN_SYSTEM.md).
    expect(Palette::ACCENT[600])->toBe('#0F6E6A')
        ->and(Palette::ACCENT[400])->toBe('#3FB8AF')
        ->and(Palette::SLATE[50])->toBe('#F9F9FB')
        ->and(Palette::SLATE[950])->toBe('#111113');
});

it('declares the phone\'s colour tokens for both themes in the console theme', function () {
    $css = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));

    expect($css)->toContain('--bg: #f9f9fb;')->toContain('--accent: #0f6e6a;')->toContain('--text: #1c2024;')
        ->toContain('--bg: #111113;')->toContain('--accent-text: #3fb8af;')
        ->toContain("'Inter'")->not->toContain('#7c3aed');
});

it('uses the Inter font', function () {
    expect($this->panel->getFontFamily())->toBe('Inter');
});

it('has the command palette as global search on Ctrl or Cmd + K and a collapsible sidebar', function () {
    expect($this->panel->getGlobalSearchProvider())->toBeInstanceOf(CommandPalette::class)
        ->and($this->panel->getGlobalSearchKeyBindings())->toBe(['mod+k'])
        ->and($this->panel->isSidebarCollapsibleOnDesktop())->toBeTrue();
});

it('has sign-in, profile, revealable passwords, sign-up (switched in Settings), a password reset and a required email confirmation', function () {
    expect($this->panel->hasLogin())->toBeTrue()
        ->and($this->panel->hasProfile())->toBeTrue()
        ->and($this->panel->isProfilePageSimple())->toBeFalse()
        ->and($this->panel->arePasswordsRevealable())->toBeTrue()
        // Since v1.5 Phase 4: the sign-up page answers 404 until Settings → "Who can sign up" opens it (SignUpTest).
        ->and($this->panel->hasRegistration())->toBeTrue()
        ->and($this->panel->hasPasswordReset())->toBeTrue()
        // An unconfirmed account is kept out of the console and the apps' sign-in.
        ->and($this->panel->hasEmailVerification())->toBeTrue()
        ->and($this->panel->isEmailVerificationRequired())->toBeTrue();
});

it('titles console pages "Page - EchoLedger" and declares the language', function () {
    $this->signInAsAdmin();

    $html = $this->get('/admin/settings')->assertOk()->getContent();

    expect($html)->toMatch('/<title>\s*Settings\s*-\s*EchoLedger admin\s*<\/title>/')
        ->and($html)->toMatch('/<html\s+lang="en"/');
});

it('titles the sign-in page "Login - EchoLedger" with a "Sign in or create an account" heading (since v1.6)', function () {
    $html = $this->get('/app/login')->assertOk()->getContent();

    expect($html)->toMatch('/<title>\s*Login\s*-\s*EchoLedger\s*<\/title>/')
        ->and($html)->toMatch('/<h1[^>]*>\s*Sign in or create an account\s*<\/h1>/');
});

it('loads the console assets from the app itself', function () {
    $html = $this->get('/app/login')->assertOk()->getContent();

    expect($html)->toContain(config('app.url').'/css/filament/filament/app.css')
        ->toContain(config('app.url').'/js/filament/filament/app.js')
        ->toContain('/livewire');
});

it('does not load fonts, avatars or scripts from third-party hosts', function () {
    $this->signInAsAdmin(['name' => 'Farah Khan']);

    $html = $this->get('/app')->assertOk()->getContent();
    preg_match_all('#(?:src|href)=["\'](https?://[^"\']+)["\']#i', $html, $matches);
    $hosts = collect($matches[1])->map(fn (string $url) => parse_url($url, PHP_URL_HOST))->filter()->unique()->values()->all();

    $own = parse_url((string) config('app.url'), PHP_URL_HOST);
    Assert::assertSame([], array_values(array_diff($hosts, [$own])), 'the console page asks the browser to contact third-party hosts');
});

it('names no font or avatar service anywhere in the console page (A6.W27)', function () {
    $this->signInAsAdmin(['name' => 'Farah Khan']);

    $html = $this->get('/app')->assertOk()->getContent();

    expect($html)->not->toContain('fonts.bunny.net')->not->toContain('ui-avatars.com')->not->toContain('fonts.googleapis.com');
    expect($this->panel->getFontProvider())->toBe(LocalInterFontProvider::class)
        ->and($this->panel->getDefaultAvatarProvider())->toBe(InitialsAvatarProvider::class);
});

it('draws the account avatar locally from the initials', function () {
    $admin = $this->signInAsAdmin(['name' => 'Farah Khan']);

    $url = Filament::getUserAvatarUrl($admin);
    $svg = base64_decode(substr($url, strlen('data:image/svg+xml;base64,')), true);

    expect($url)->toStartWith('data:image/svg+xml;base64,')
        ->and($svg)->toContain('>FK</text>')
        ->and(InitialsAvatarProvider::initials('farah  ali khan'))->toBe('FK')
        ->and(InitialsAvatarProvider::initials('[SYSTEM] admin'))->toBe('SA')
        ->and(InitialsAvatarProvider::initials('  '))->toBe('');
    expect(base64_decode(substr(InitialsAvatarProvider::dataUri('<script>&'), 26), true))->not->toContain('<script>');
});

it('declares the Inter font from the published files on this server', function () {
    $css = LocalInterFontProvider::css('Inter');

    if (! is_file(public_path(LocalInterFontProvider::PUBLISHED_DIR.'/index.css'))) {
        expect($css)->toBe(''); // assets not published: the theme falls back to the system font stack
    } else {
        preg_match_all('/url\(["\']?([^"\')]+)/', $css, $urls);
        expect($css)->toContain("font-family:'Inter'")->not->toContain('Inter Variable')
            ->and($urls[1])->not->toBeEmpty();
        foreach ($urls[1] as $url) {
            expect($url)->toStartWith(asset(LocalInterFontProvider::PUBLISHED_DIR).'/')->toEndWith('.woff2');
        }
    }
    expect(LocalInterFontProvider::css('Inter;}body{x'))->toBe('');
});
