<?php

declare(strict_types=1);

use App\Services\InterfaceFlags;
use App\Support\RecordingConsent;

/*
 * The company's public pages (since v2.1): Refund, Contact and About, the company's identity in the Terms and the
 * Privacy Policy, and links to all of them in the footer of every site page. The support address is one config value
 * (echoledger.site.support_email), so moving it to the product's own domain changes every page at once.
 */

it('serves Refund, Contact and About to anyone, phone-sized, throttled with the site', function (string $url, string $heading) {
    $this->get($url)->assertOk()->assertSee($heading)->assertSee('width=device-width', false);

    $route = app('router')->getRoutes()->match(request()->create($url));
    expect($route->gatherMiddleware())->toContain('throttle:site');
})->with([
    'refund' => ['/refund', 'Refund policy'],
    'contact' => ['/contact', 'Contact us'],
    'about' => ['/about', 'About'],
]);

it('sends the old refund address to the Refund policy', function () {
    $this->get('/refund-policy')->assertRedirect(route('site.refund'))->assertStatus(301);
});

it('gives 14 days on the first payment, how to ask and how long it takes', function () {
    $html = (string) $this->get('/refund')->getContent();

    expect($html)->toContain('14 days')->toContain('first payment')->toContain('How to ask')->toContain('How long it takes')
        ->toContain('mailto:contact@skillleo.com')->toContain('working days');
});

it('says under the heading when the refund policy last changed, the date in the page\'s language', function (string $url, string $line) {
    expect((string) $this->get($url)->assertOk()->getContent())->toMatch('#</h1>\s*<p class="muted">'.$line.'</p>\s*<p class="lead">#u');
})->with([
    'English' => ['/refund', 'Last changed December 18, 2026'],
    // The date stands in direction marks (First Strong Isolate … Pop Directional Isolate), as every filled-in word.
    'Urdu' => ['/refund?lang=ur', 'آخری تبدیلی \x{2068}18 دسمبر 2026\x{2069}'],
]);

it('names the company, its address, the support email and WhatsApp on Contact', function () {
    $html = (string) $this->get('/contact')->getContent();

    expect($html)->toContain('SKILLLEO (SMC-PRIVATE) LIMITED')->toContain('Istaqlalabad Colony')->toContain('Sargodha 40100')
        ->toContain('mailto:contact@skillleo.com')->toContain('https://wa.me/923101111571')->toContain('+92 310 1111571');
});

it('gives the company, its SECP number, NTN, PSEB number and city on About', function () {
    $html = (string) $this->get('/about')->getContent();

    expect($html)->toContain('SKILLLEO (SMC-PRIVATE) LIMITED')->toContain('0330718')->toContain('I750441')
        ->toContain('Z-25-19355/26')->toContain('Sargodha')->toContain('Securities and Exchange Commission of Pakistan');
});

it('moves every page to the new support address with one config value', function () {
    config(['echoledger.site.support_email' => 'support@echoledger.app']);

    foreach (['/contact', '/refund', '/terms', '/privacy', '/pricing'] as $url) {
        $html = (string) $this->get($url)->assertOk()->getContent();
        expect($html)->toContain('support@echoledger.app')->not->toContain('contact@skillleo.com')->not->toContain('hassam.dev.571@gmail.com');
    }
});

it('puts the company\'s identity, refunds and recording consent in the Terms', function () {
    $html = (string) $this->get('/terms')->getContent();

    expect($html)->toContain('SKILLLEO (SMC-PRIVATE) LIMITED')->toContain('0330718')->toContain('Istaqlalabad Colony')
        ->toContain('href="'.route('site.refund').'"')->toContain('14 days')
        ->toContain('everyone on a call must agree to be recorded')->toContain('I\'m recording this call to take notes')
        ->toContain(RecordingConsent::TEXT)
        // QA-H07: no promise that a recording is never lost on Free; Free's keeping time is said instead.
        ->not->toContain('Nothing you recorded is lost')->toContain('30 days')
        ->not->toContain('Ultra')
        ->toContain('in Pakistani rupees, or in US dollars where the Pricing page offers them')
        ->toContain('Business has no yearly price yet');

    config(['echoledger.site.prices.business.pkr.year' => 124990]);
    expect((string) $this->get('/terms')->getContent())->not->toContain('Business has no yearly price yet');
});

it('names the company and every AI processor in the Privacy Policy, Live Assist included (Call Assistant with ca_names)', function () {
    $html = (string) $this->get('/privacy')->getContent();

    expect($html)->toContain('SKILLLEO (SMC-PRIVATE) LIMITED')->toContain('Istaqlalabad Colony')
        ->toContain(oldNameNow('Live Assist'))->toContain('Cloudflare Turnstile')->toContain('Hostinger')
        ->toContain('Your rights')->toContain('outside Pakistan')->toContain('Cookies')->toContain('Children')->toContain('Backups')
        ->toContain('everyone on a call must agree to be recorded');
    preg_match('/<tr><td>Anthropic.*?<\/tr>/s', $html, $anthropic);
    preg_match('/<tr><td>Groq<\/td>.*?<\/tr>/s', $html, $groq);
    expect($anthropic[0])->toContain(oldNameNow('Live Assist'))->and($groq[0])->toContain(oldNameNow('Live Assist'));
});

it('never uses the banned words on the new pages', function () {
    foreach (['/refund', '/contact', '/about', '/terms', '/privacy'] as $url) {
        expect((string) $this->get($url)->getContent())->not->toMatch('/undetectable|stealth|bypass/i');
    }
});

it('links Pricing, Refund, Contact, About, Terms and Privacy from the footer of every site page', function (bool $v2) {
    if ($v2) {
        app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);
    }
    $links = ['site.pricing', 'site.refund', 'site.contact', 'site.about', 'legal.terms', 'legal.privacy'];

    foreach (['/', '/downloads', '/pricing', '/refund', '/contact', '/about', '/terms', '/privacy', '/account/delete'] as $url) {
        $html = (string) $this->get($url)->assertOk()->getContent();
        preg_match('/<footer[^>]*>.*?<\/footer>/s', $html, $footer);
        expect($footer)->not->toBe([], "{$url} has no footer");
        foreach ($links as $route) {
            expect(str_contains($footer[0], 'href="'.route($route).'"'))->toBeTrue("{$url}: the footer has no link to {$route}");
        }
        expect($footer[0])->toContain('SKILLLEO (SMC-PRIVATE) LIMITED');
    }
})->with(['classic site' => false, 'new design' => true]);

it('reads Refund, Contact and About in Urdu, right to left, for a visitor who picked Urdu', function (string $url, string $words) {
    $html = (string) $this->get($url.'?lang=ur')->assertOk()->getContent();

    expect($html)->toContain('lang="ur"')->toContain('dir="rtl"')->toContain($words);
})->with([
    'refund' => ['/refund', 'رقم کی واپسی'],
    'contact' => ['/contact', 'ہم سے رابطہ کریں'],
    'about' => ['/about', 'ہمارے بارے میں'],
]);
