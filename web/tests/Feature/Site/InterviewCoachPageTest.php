<?php

declare(strict_types=1);

use App\Models\Plan;
use App\Services\Entitlements\Trials;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;

require_once __DIR__.'/../../Support/vendor_names.php';

/*
 * PR-H01, with V23-04 and CA-A7: the assistant on the website, help in interviews and client calls: its own page
 * (/interview-coach) in three steps, what each plan gives from Admin › Plans, one FAQ answer on using it in a job
 * interview (the owner's D9: no warning line on the page), and a section on the home page, linked from the header and
 * footer of every site page. English and Urdu. "Live Assist" until the ca_names flag is on for everyone, then "Call
 * Assistant" (CallAssistantNameTest).
 */

beforeEach(function (): void {
    Plan::query()->where('key', 'free')->update(['assist_minutes' => 15, 'practice_minutes' => 30]);
    Plan::query()->where('key', 'pro')->update(['on_offer' => true, 'price_pkr' => 2999, 'assist_minutes' => 300]);
    Plan::query()->where('key', 'business')->update(['seats' => 5, 'price_pkr' => 12499, 'assist_minutes' => 180]);
});

it('serves the coach page to anyone, phone-sized, throttled with the site', function () {
    $this->get('/interview-coach')->assertOk()->assertSee(oldNameNow('Live Assist: help in interviews and client calls'))->assertSee('width=device-width', false);

    $route = app('router')->getRoutes()->match(request()->create('/interview-coach'));
    expect($route->gatherMiddleware())->toContain('throttle:site');
});

it('explains it in three steps, with no warning line, and answers whether it may be used in a job interview', function () {
    $html = (string) $this->get('/interview-coach')->getContent();

    expect($html)->not->toContain('data-honest-use')->not->toContain('Check the rules')
        ->toContain('>Prepare<')->toContain('>Practise<')->toContain('>Get help live<')
        // Marketing never says the card is kept out of a screen share: on an interview page that reads as hiding it.
        ->not->toContain('screen share')
        ->toContain('href="'.route('sign-up').'"')
        // The one FAQ answer (CA-A7).
        ->toContain('<summary>Can I use it in a job interview?</summary>')
        ->toContain('Use it only where it&#039;s allowed: follow each company&#039;s rules.');
});

it('lists what each plan gives from Admin › Plans, with the prices', function () {
    $html = (string) $this->get('/interview-coach')->getContent();

    preg_match('/<tr data-coach-plan="free">(.*?)<\/tr>/s', $html, $free);
    preg_match('/<tr data-coach-plan="pro">(.*?)<\/tr>/s', $html, $pro);
    preg_match('/<tr data-coach-plan="business">(.*?)<\/tr>/s', $html, $business);
    expect($free[1])->toContain('30 minutes a month')->toContain('15 minutes a month')
        ->and($pro[1])->toContain('5 hours a month')->toContain('Rs 2,999')->toContain('$12')
        ->and($business[1])->toContain('3 hours a month per person')->toContain('Rs 12,499')->toContain('Contact us');

    Plan::query()->where('key', 'pro')->update(['assist_minutes' => 600]);
    expect((string) $this->get('/interview-coach')->getContent())->toContain('10 hours a month');
});

it('mentions the free trial only while it is on', function () {
    expect((string) $this->get('/interview-coach')->getContent())->toContain('get Pro free for 7 days');

    app(SettingsRepository::class)->set(Trials::SETTING, false);
    expect((string) $this->get('/interview-coach')->getContent())->not->toContain('get Pro free for 7 days');
});

it('has its own section on both home pages, and a link in every site header and footer', function () {
    $home = (string) $this->get('/')->getContent();
    expect($home)->toContain('data-home-coach')->toContain(oldNameNow('Live Assist: help in interviews and client calls'))
        ->not->toContain('Check the rules')
        ->and(substr_count($home, 'href="'.route('site.interview-coach').'"'))->toBeGreaterThanOrEqual(3);
    // Right under the opening, before what else it does.
    expect(strpos($home, 'data-home-coach'))->toBeLessThan(strpos($home, 'Calls that don'));

    foreach (['/pricing', '/about', '/downloads'] as $page) {
        expect((string) $this->get($page)->getContent())->toContain('href="'.route('site.interview-coach').'"');
    }

    app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);
    $v2 = (string) $this->get('/')->getContent();
    expect($v2)->toContain('s-body')->toContain('data-home-coach')->toContain(oldNameNow('Live Assist: help in interviews and client calls'))->not->toContain('Check the rules')
        ->and($v2)->toContain('href="'.route('site.interview-coach').'"');
});

it('marks the home card\'s three steps with the coach page\'s icons, not numbered badges', function () {
    $home = (string) $this->get('/')->getContent();
    preg_match('/<section class="home-coach".*?<\/section>/s', $home, $section);

    expect(substr_count($section[0], 'class="v2-icon home-coach-icon"'))->toBe(3)
        ->and($home)->not->toContain('counter(coach)')->not->toContain('counter-reset: coach');
});

it('names no provider and none of the words we never use', function () {
    $page = (string) $this->get('/interview-coach')->getContent();
    // The home page names the AI assistants it connects to; its coach section names none.
    preg_match('/<section class="home-coach".*?<\/section>/s', (string) $this->get('/')->getContent(), $section);

    expect(vendorNamesIn($page))->toBe([])->and(vendorNamesIn($section[0]))->toBe([])
        ->and($page.$section[0])->not->toMatch('/undetectable|stealth|bypass|invisible|cheat|screen share/i');
});

it('reads in Urdu, right to left', function () {
    $html = (string) $this->get('/interview-coach?lang=ur')->assertOk()->getContent();

    expect($html)->toContain('lang="ur"')->toContain('dir="rtl"')
        ->not->toContain(oldNameNow('Live Assist: help in interviews and client calls'))->toContain(oldNameNow('لائیو اسسٹ'));
});

it('is one of the public pages: in sitemap.xml, with a canonical address and a link preview', function () {
    expect((string) $this->get('/sitemap.xml')->getContent())->toContain('<loc>'.route('site.interview-coach').'</loc>');

    config(['echoledger.site_indexable' => true]);
    $html = (string) $this->get('/interview-coach')->getContent();
    expect($html)->toContain('<link rel="canonical" href="'.route('site.interview-coach').'"')->toContain('property="og:title"')
        ->toContain('index, follow');
});
