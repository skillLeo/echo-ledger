<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;

require_once __DIR__.'/Support/golden.php';

/*
 * The public website stays exactly as it is while ui_v2.website is off: Home and Download, for a visitor at a fixed
 * time, are compared with the HTML saved in tests/Feature/V2/golden/ before the site was rebuilt (saved again in v2.1
 * for the frame's Pricing link and the footer's company pages, in 2.2 for the Interview coach's link and home
 * section, and at launch, 2.3, for the brand's teal, the logo left to right and the language switch's caption sizes).
 * UPDATE_GOLDEN=1 saves them again on purpose.
 */

dataset('classic site pages', [
    'home' => ['home', '/'],
    'downloads' => ['downloads', '/downloads'],
]);

it('renders the classic site page exactly as before the rebuild while ui_v2.website is off', function (string $name, string $path) {
    Carbon::setTestNow(Carbon::parse('2026-11-17 11:42:00', 'UTC'));
    // Livewire adds its own assets to any page once a test before this one in the same process rendered a component;
    // the site has none of its own, so they are left out.
    $page = (string) preg_replace('/<!-- Livewire Styles -->.*?<\/style>\n?|<script src="[^"]*livewire[^"]*"[^>]*><\/script>\n?|<!-- Livewire Scripts -->.*?<\/script>\n?/s', '', (string) $this->get($path)->assertOk()->getContent());
    $html = normaliseClassic($page);
    $file = __DIR__."/golden/site-{$name}.html";
    if (getenv('UPDATE_GOLDEN') === '1' && ! flagsOnRun()) {
        file_put_contents($file, $html);
    }
    // Saved with the assistant's old name (and its Interview coach link); with ca_names on for everyone, the new one.
    expect(file_exists($file))->toBeTrue("no saved copy of {$name}: run with UPDATE_GOLDEN=1 once")
        ->and($html)->toBe(oldNameNow((string) file_get_contents($file), site: true), "the classic site {$name} page changed");
})->with('classic site pages');

it('has the classic Pricing while ui_v2.website is off (since v2.1), and none when the site switch is off', function () {
    $this->get('/pricing')->assertOk()->assertDontSee('s-body', false);

    config(['echoledger.site.pricing' => false]);
    $this->get('/pricing')->assertNotFound();
});
