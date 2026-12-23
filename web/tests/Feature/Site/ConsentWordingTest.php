<?php

declare(strict_types=1);

use App\Support\RecordingConsent;

/*
 * The public pages speak of recording your own calls with the other people told, in words a card-payment provider's
 * review accepts: none of the words their rules name.
 */

it('says on the security page that you choose what is recorded and tell the people in the call', function () {
    $html = (string) $this->get(route('site.security'))->assertOk()->getContent();

    expect($html)->toContain('Recording and consent')
        ->toContain('You choose what EchoLedger records, on your own phone and computer.')
        ->toContain(htmlspecialchars(RecordingConsent::TEXT, ENT_QUOTES))
        ->toContain('The simplest way is to say so at the start of the call.')
        ->not->toContain('Only you can see it');

    // In Urdu, every sentence of it is Urdu.
    $ur = (string) $this->get(route('site.security').'?lang=ur')->assertOk()->getContent();
    expect($ur)->toContain('ریکارڈنگ اور رضامندی')->toContain(__(RecordingConsent::TEXT, [], 'ur'))
        ->toContain('سب سے آسان طریقہ یہ ہے کہ کال کے شروع میں بتا دیں۔')->not->toContain(RecordingConsent::TEXT);
});

it('keeps the words payment providers refuse off the public pages', function () {
    $pages = ['site.home', 'site.pricing', 'downloads', 'site.about', 'site.security', 'site.contact', 'site.refund', 'site.interview-coach', 'legal.privacy'];
    foreach ($pages as $page) {
        $text = strip_tags((string) $this->get(route($page))->assertOk()->getContent());
        expect($text)->not->toMatch('/\b(spy|spying|secretly|stealth|undetectable|invisible to others|never know|wiretap|intercept|cheat|cheating|interview answers|proctor\w*|voice clon\w*|copilots?)\b/i', $page);
    }
    expect(strip_tags((string) $this->get(route('site.home'))->getContent()))->toContain('records your own calls and meetings');
});
