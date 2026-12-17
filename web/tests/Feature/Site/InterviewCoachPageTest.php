<?php

declare(strict_types=1);

use App\Models\Plan;
use App\Services\Entitlements\Trials;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;

require_once __DIR__.'/../../Support/vendor_names.php';

/*
 * PR-H01: Live Assist, the interview and meeting coach, on the website: its own page (/interview-coach) in three steps
 * with the honest-use note, what each plan gives from Admin › Plans, and a section on the home page, linked from the
 * header and footer of every site page. English and Urdu.
 */

beforeEach(function (): void {
    Plan::query()->where('key', 'free')->update(['assist_minutes' => 15, 'practice_minutes' => 30]);
    Plan::query()->where('key', 'pro')->update(['on_offer' => true, 'price_pkr' => 2999, 'assist_minutes' => 300]);
    Plan::query()->where('key', 'business')->update(['seats' => 5, 'price_pkr' => 12499, 'assist_minutes' => 180]);
});

it('serves the coach page to anyone, phone-sized, throttled with the site', function () {
    $this->get('/interview-coach')->assertOk()->assertSee('Your interview and meeting coach')->assertSee('width=device-width', false);

    $route = app('router')->getRoutes()->match(request()->create('/interview-coach'));
    expect($route->gatherMiddleware())->toContain('throttle:site');
});

it('explains it in three steps and says plainly that some interviews do not allow AI help', function () {
    $html = (string) $this->get('/interview-coach')->getContent();

    expect($html)->toContain('data-honest-use')->toContain('Some interviews don&#039;t allow AI help. Check the rules.')
        ->toContain('>Prepare<')->toContain('>Practise<')->toContain('>Get help live<')
        // Marketing never says the card is kept out of a screen share: on an interview page that reads as hiding it.
        ->not->toContain('screen share')
        ->toContain('href="'.route('sign-up').'"');
    // The note comes before the steps: nobody reads how it works without reading it.
    expect(strpos($html, 'data-honest-use'))->toBeLessThan(strpos($html, '>How it works<'));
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
    expect($home)->toContain('data-home-coach')->toContain('Your interview and meeting coach')
        ->toContain('Some interviews don&#039;t allow AI help. Check the rules.')
        ->and(substr_count($home, 'href="'.route('site.interview-coach').'"'))->toBeGreaterThanOrEqual(3);
    // Right under the opening, before what else it does.
    expect(strpos($home, 'data-home-coach'))->toBeLessThan(strpos($home, 'Calls that don'));

    foreach (['/pricing', '/about', '/downloads'] as $page) {
        expect((string) $this->get($page)->getContent())->toContain('href="'.route('site.interview-coach').'"');
    }

    app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);
    $v2 = (string) $this->get('/')->getContent();
    expect($v2)->toContain('s-body')->toContain('data-home-coach')->toContain('Check the rules.')
        ->and($v2)->toContain('href="'.route('site.interview-coach').'"');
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
        ->not->toContain('Your interview and meeting coach')
        ->not->toContain('Some interviews don&#039;t allow AI help');
});

it('is one of the public pages: in sitemap.xml, with a canonical address and a link preview', function () {
    expect((string) $this->get('/sitemap.xml')->getContent())->toContain('<loc>'.route('site.interview-coach').'</loc>');

    config(['echoledger.site_indexable' => true]);
    $html = (string) $this->get('/interview-coach')->getContent();
    expect($html)->toContain('<link rel="canonical" href="'.route('site.interview-coach').'"')->toContain('property="og:title"')
        ->toContain('index, follow');
});
