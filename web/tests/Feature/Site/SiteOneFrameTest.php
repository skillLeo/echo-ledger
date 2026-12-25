<?php

declare(strict_types=1);

use App\Services\InterfaceFlags;

/*
 * One frame for the whole public site: while the new website is on (ui_v2.website), the pages written for the classic
 * site (About, Contact, Security, Refund, the Terms, the Privacy Policy, Delete your account) come in the same header
 * and footer as Home, Pricing and Download, with their own styles kept; while it is off, all of them keep the classic
 * frame (site/frame.blade.php).
 */

dataset('classic pages', [
    'About' => ['/about', '.facts {'],
    'Contact' => ['/contact', '.ways {'],
    'Security' => ['/security', '.page .lead {'],
    'Refund' => ['/refund', '.callout {'],
    'Terms' => ['/terms', '.legal {'],
    'Privacy' => ['/privacy', '.legal {'],
    'Delete your account' => ['/account/delete', '.account {'],
]);

it('puts the classic site\'s pages in the new frame while the new website is on, with their own styles', function (string $path, string $ownStyle) {
    app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);
    $html = (string) $this->get($path)->assertOk()->getContent();

    expect($html)->toContain('<body class="s-body s-classic">')->toContain('<header class="s-header">')
        ->toContain('<footer class="s-footer">')->not->toContain('<header class="site">')
        ->toContain($ownStyle);
})->with('classic pages');

it('keeps them in the classic frame while the new website is off', function (string $path, string $ownStyle) {
    $html = (string) $this->get($path)->assertOk()->getContent();

    expect($html)->toContain('<header class="site">')->not->toContain('s-classic')->not->toContain('s-header')
        ->toContain($ownStyle);
})->with('classic pages');

it('puts a page\'s own head styles in the new frame\'s head, and leaves Home\'s frame as it was', function () {
    app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);
    $about = (string) $this->get('/about')->assertOk()->getContent();
    expect(strpos($about, '.facts {'))->toBeLessThan(strpos($about, '</head>'));

    expect((string) $this->get('/')->assertOk()->getContent())->toContain('<body class="s-body">')->not->toContain('s-classic');
});

it('reads About in Urdu right to left in the new frame, with its language switch', function () {
    app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);
    $html = (string) $this->get('/about?lang=ur')->assertOk()->getContent();

    expect($html)->toContain('<html lang="ur" dir="rtl">')->toContain('<body class="s-body s-classic">')
        ->toContain('class="s-footer-languages"');
});

it('puts the logo at the start of the classic frame\'s header in Urdu, on the right, and leaves the English one alone', function () {
    // Left to right in every language, the logo has its free space on its left in Urdu.
    $logo = 'header.site .brand { margin-inline: auto 0; }';

    expect((string) $this->get('/about?lang=ur')->assertOk()->getContent())->toContain('<html lang="ur" dir="rtl">')->toContain('<header class="site">')->toContain($logo);
    expect((string) $this->get('/about?lang=en')->assertOk()->getContent())->toContain('<header class="site">')->not->toContain($logo);
});

it('gives the account card Nastaliq\'s line height in Urdu only', function () {
    $urdu = '.account, .account .hint { line-height: 1.95; }';
    $english = view('auth.form-styles')->render();
    app()->setLocale('ur');

    expect($english)->not->toContain($urdu)->and(view('auth.form-styles')->render())->toBe($english."<style>\n    /* The card's own line heights are for Latin letters: Nastaliq needs the page's. */\n    {$urdu}\n</style>\n");
});

it('points the classic colour names at the tokens and gives the shared classes the new site\'s buttons and cards', function () {
    $css = (string) preg_replace('/\s+/', ' ', (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents(resource_path('css/v2/site.css'))));

    expect($css)->toContain('.s-classic { --text: var(--el-role-text-primary); --muted: var(--el-role-text-secondary);')
        ->toContain('--accent-soft: var(--el-role-accent-soft);')
        ->toContain(':where(.s-classic .s-main) .button { display: inline-flex;')
        ->toContain('border-radius: var(--el-component-button-radius); background-color: var(--el-role-accent-default);')
        ->toContain(':where(.s-classic .s-main) .card { padding: var(--el-space-20); border: var(--el-border-hairline) solid var(--el-role-border-default); border-radius: var(--el-component-card-radius);');
});
