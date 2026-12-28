<?php

declare(strict_types=1);

use App\Models\Plan;
use App\Services\Entitlements\Trials;
use App\Services\InterfaceFlags;
use App\Services\SettingsRepository;
use App\Support\SitePricing;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/../../Support/vendor_names.php';

/*
 * The public Pricing page (since v2.1): on for every visitor while the classic site is on (echoledger.site.pricing),
 * Free, Pro and Business from Admin › Plans with their limits, prices in rupees in Pakistan and US dollars elsewhere
 * (a manual switch wins and is kept), a monthly/yearly switch, Business by contact outside Pakistan, the student offer
 * and the trial (each left out while it is off, never "Coming soon"), a comparison table and an FAQ.
 */

beforeEach(function (): void {
    premiumEngineOn();
    config(['echoledger.country_header' => 'CF-IPCountry']);
    Plan::query()->where('key', 'free')->update(['monthly_minutes' => 120, 'practice_minutes' => 30]);
    Plan::query()->where('key', 'pro')->update(['monthly_minutes' => 600, 'price_pkr' => 2999]);
    Plan::query()->where('key', 'business')->update(['monthly_minutes' => 3000, 'seats' => 5, 'price_pkr' => 12499]);
});

/** The price shown (not hidden) for [$variant] ("pkr-month") on [$html]'s card of [$plan]. */
function shownPrice(string $html, string $plan, string $variant): ?string
{
    preg_match('/<section class="pr-card[^"]*" data-plan="'.preg_quote($plan, '/').'".*?<\/section>/s', $html, $card);
    if (! isset($card[0]) || preg_match('/data-show="'.$variant.'">\s*<p class="pr-amount">([^<]+)<\/p>/', $card[0], $m) !== 1) {
        return null;
    }

    return trim(html_entity_decode($m[1]));
}

it('is on for every visitor with the classic site, and off when the site switch is off', function () {
    expect(app(InterfaceFlags::class)->forEveryone('ui_v2.website'))->toBeFalse();

    $this->get('/pricing')->assertOk()->assertSee('Pricing')->assertDontSee('s-body', false);

    config(['echoledger.site.pricing' => false]);
    $this->get('/pricing')->assertNotFound();
    expect((string) $this->get('/')->getContent())->not->toContain('href="'.route('site.pricing').'"');
});

it('keeps the new design\'s Pricing when ui_v2.website is on', function () {
    app(InterfaceFlags::class)->set('ui_v2.website', true, 0, [], []);

    $html = (string) $this->get('/pricing')->assertOk()->getContent();

    expect($html)->toContain('s-body')->toContain('data-plan="pro"')->toContain('pr-compare');
});

it('shows Free, Pro and Business with their limits from Admin › Plans', function () {
    $html = (string) $this->get('/pricing', ['CF-IPCountry' => 'PK'])->assertOk()->getContent();

    expect($html)->toContain('data-plan="free"')->toContain('data-plan="pro"')->toContain('data-plan="business"')
        ->toContain('120 transcription minutes a month')->toContain('600 transcription minutes a month')
        ->toContain('3,000 transcription minutes a month, shared by the team')->toContain('A team of up to 5 people');

    // A change in Admin › Plans is on the page at once: nothing is written into the page itself.
    Plan::query()->where('key', 'pro')->update(['monthly_minutes' => 900]);
    expect((string) $this->get('/pricing')->getContent())->toContain('900 transcription minutes a month')->not->toContain('600 transcription minutes a month');
});

it('shows rupees in Pakistan and US dollars elsewhere', function () {
    $pk = (string) $this->get('/pricing', ['CF-IPCountry' => 'PK'])->getContent();
    expect(shownPrice($pk, 'pro', 'pkr-month'))->toBe('Rs 2,999')
        ->and(shownPrice($pk, 'business', 'pkr-month'))->toBe('Rs 12,499')
        ->and(shownPrice($pk, 'pro', 'usd-month'))->toBeNull()
        ->and($pk)->toContain('data-currency="pkr"');

    $us = (string) $this->get('/pricing', ['CF-IPCountry' => 'US'])->getContent();
    expect(shownPrice($us, 'pro', 'usd-month'))->toBe('$12')
        ->and(shownPrice($us, 'pro', 'pkr-month'))->toBeNull()
        ->and($us)->toContain('data-currency="usd"');
});

it('gives the yearly prices behind the switch, with what a year saves', function () {
    $html = (string) $this->get('/pricing?period=year', ['CF-IPCountry' => 'PK'])->getContent();

    expect(shownPrice($html, 'pro', 'pkr-year'))->toBe('Rs 29,990')
        ->and($html)->toContain('data-period="year"')->toContain('Save 17%')
        // Rs 29,990 is not whole rupees a month: rounded, and said to be about that.
        ->toContain('About Rs 2,499 a month, paid once a year.');

    $usd = (string) $this->get('/pricing?period=year&currency=usd')->getContent();
    expect(shownPrice($usd, 'pro', 'usd-year'))->toBe('$108')->and($usd)->toContain('Save 25%')
        ->toContain('$9 a month, paid once a year.')->not->toContain('About $9');
});

it('lets the visitor switch the currency by hand, and keeps the choice', function () {
    // Anything but rupees or dollars is ignored.
    expect(shownPrice((string) $this->get('/pricing?currency=eur', ['CF-IPCountry' => 'PK'])->getContent(), 'pro', 'pkr-month'))->toBe('Rs 2,999');

    $response = $this->get('/pricing?currency=usd', ['CF-IPCountry' => 'PK']);
    expect(shownPrice((string) $response->getContent(), 'pro', 'usd-month'))->toBe('$12');
    $response->assertCookie(SitePricing::COOKIE, 'usd', false);

    $kept = (string) $this->withUnencryptedCookie(SitePricing::COOKIE, 'usd')->get('/pricing', ['CF-IPCountry' => 'PK'])->getContent();
    expect(shownPrice($kept, 'pro', 'usd-month'))->toBe('$12');

    $back = (string) $this->withUnencryptedCookie(SitePricing::COOKIE, 'usd')->get('/pricing?currency=pkr', ['CF-IPCountry' => 'US'])->getContent();
    expect(shownPrice($back, 'pro', 'pkr-month'))->toBe('Rs 2,999');
});

it('guesses rupees from the browser when no country is known, and US dollars otherwise', function () {
    config(['echoledger.country_header' => null]);

    expect($this->get('/pricing', ['Accept-Language' => 'en-PK,en;q=0.9'])->getContent())->toContain('data-currency="pkr"')
        ->and($this->get('/pricing', ['Accept-Language' => 'ur'])->getContent())->toContain('data-currency="pkr"')
        ->and($this->get('/pricing', ['Accept-Language' => 'en-GB'])->getContent())->toContain('data-currency="usd"')->toContain('data-guess="1"');
});

it('says Contact us for Business outside Pakistan', function () {
    $html = (string) $this->get('/pricing?currency=usd')->getContent();

    expect(shownPrice($html, 'business', 'usd-month'))->toBe('Contact us');
    preg_match('/<section class="pr-card[^"]*" data-plan="business".*?<\/section>/s', $html, $card);
    expect($card[0])->toContain('href="'.route('site.contact').'"');

    expect(shownPrice((string) $this->get('/pricing?currency=pkr')->getContent(), 'business', 'pkr-month'))->toBe('Rs 12,499');
});

it('lists the student offer and the 7-day trial only while each is on, never Coming soon', function () {
    config(['echoledger.site.trial.live' => false, 'echoledger.site.student_offer.live' => false]);
    $html = (string) $this->get('/pricing')->getContent();
    expect($html)->not->toContain('data-offer=')->not->toContain('class="pr-offers"')->not->toContain('30% off Pro')->not->toContain('Coming soon');

    // The trial is on by default (PR-H06), and Admin › Sign-up's switch wins over the config.
    config(['echoledger.site.trial.live' => true, 'echoledger.site.student_offer.live' => true]);
    $html = (string) $this->get('/pricing')->getContent();
    expect($html)->toContain('data-offer="student"')->toContain('30% off Pro')->toContain('university email')->toContain('30% off Pro with a university email, if you are 18 or older.')->toContain('Anyone 18 or older with a university email')
        ->toContain('data-offer="trial"')->toContain('7 days')->not->toContain('Coming soon');
    app(SettingsRepository::class)->set(Trials::SETTING, false);
    $html = (string) $this->get('/pricing')->getContent();
    expect($html)->toContain('data-offer="student"')->not->toContain('data-offer="trial"')->not->toContain('Coming soon');
});

it('compares the plans in a table and answers the common questions', function () {
    $html = (string) $this->get('/pricing')->getContent();

    // A table to a screen reader on any screen: its roles stay when a phone shows it a feature at a time.
    expect($html)->toContain('<table class="pr-compare pr-compare-plans" role="table">')->toContain('<th scope="col" role="columnheader"')
        ->toContain('Transcription minutes a month')->toContain(oldNameNow('Live Assist during calls'))->toContain('Interview practice')
        ->toContain('Storage')->toContain('Recordings kept')
        ->and(substr_count($html, '<details class="pr-faq-item"'))->toBeGreaterThanOrEqual(6)
        ->and($html)->toContain('href="'.route('site.refund').'"')
        ->and($html)->toContain(oldNameNow('What is Live Assist?'))->not->toContain(otherNameNow());

    // The assistant's new name once ca_names is on for everyone (V23-04): the row, the plans' lines and the FAQ.
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_NAMES, true, 0, [], []);
    $html = html_entity_decode((string) $this->get('/pricing')->getContent(), ENT_QUOTES);
    expect($html)->toContain('Call Assistant during calls')->toContain('What is Call Assistant?')
        ->toContain('more minutes, Call Assistant or a team')->not->toContain('Live Assist');
});

/**
 * The comparison table's row [$label] on [$html]: each plan's cell, `true` for a mark, `false` for "Not included", else
 * its words. Null without the row.
 *
 * @return list<string|bool>|null
 */
function comparisonRow(string $html, string $label): ?array
{
    if (preg_match('/<th scope="row" role="rowheader">'.preg_quote(e($label), '/').'<\/th>(.*?)<\/tr>/s', $html, $row) !== 1) {
        return null;
    }
    preg_match_all('/<td role="cell" data-plan-name="[^"]+">(.*?)<\/td>/s', $row[1], $cells);

    return array_map(fn (string $cell): string|bool => match (true) {
        str_contains($cell, 'pr-yes') => true,
        str_contains($cell, 'pr-no') => false,
        default => trim(html_entity_decode(strip_tags($cell), ENT_QUOTES)),
    }, $cells[1]);
}

describe('Call Assistant\'s counts in the comparison (V23-15, the ca_tiers flag, contract 2.0.0-aw)', function () {
    $labels = ['Get ready (prepare from your files and voice notes)', 'Go deeper (fuller answers from a stronger model)',
        'Screen help (looks a month)', 'Best model', 'Project folder'];

    it('keeps the table as it was while ca_tiers is off, or on only for the admin\'s lists', function () use ($labels) {
        app(InterfaceFlags::class)->set(InterfaceFlags::CA_TIERS, false, 0, [], [], 'off');
        $before = (string) $this->get('/pricing')->assertOk()->getContent();
        foreach ($labels as $label) {
            expect(comparisonRow($before, $label))->toBeNull();
        }
        expect(substr_count($before, '<th scope="row" role="rowheader">'))->toBe(23);

        // On for one person (and their workspace) only: the public page is everyone's, so it stays as it was.
        $user = Fx::user();
        app(InterfaceFlags::class)->set(InterfaceFlags::CA_TIERS, false, 0, [(int) $user->current_workspace_id], [$user->id]);
        $this->actingAs($user);
        $table = fn (string $html): string => preg_match('/<table class="pr-compare pr-compare-plans".*?<\/table>/s', $html, $m) === 1 ? $m[0] : '';
        expect($table((string) $this->get('/pricing')->assertOk()->getContent()))->toBe($table($before))->not->toBe('');
    });

    it('shows each plan\'s Get ready, Go deeper, looks, Best model and project folder once it is on for everyone', function () use ($labels) {
        app(InterfaceFlags::class)->set(InterfaceFlags::CA_TIERS, true, 0, [], []);
        // With Screen help and the project folder on for everyone too (without them, the next test).
        app(InterfaceFlags::class)->set(InterfaceFlags::CA_SCREEN_HELP, true, 0, [], []);
        app(InterfaceFlags::class)->set('ca_project_folder', true, 0, [], []);
        $html = (string) $this->get('/pricing')->assertOk()->getContent();

        // Free, Pro and Business (shared by a team: each person their own), right after Interview practice.
        expect(array_map(fn (string $label): ?array => comparisonRow($html, $label), $labels))->toBe([
            ['3', '30', '100 per person'],
            [false, '30', '100 per person'],
            ['5', '60', '200 per person'],
            [false, false, true],
            [false, false, true],
        ])->and(substr_count($html, '<th scope="row" role="rowheader">'))->toBe(28)
            ->and(strpos($html, '>Interview practice<'))->toBeLessThan(strpos($html, '>Get ready (prepare from your files and voice notes)<'))
            ->and(strpos($html, '>Project folder<'))->toBeLessThan(strpos($html, '>People<'));
        // None reads "Not included" to a screen reader, as the other rows' gaps.
        preg_match('/<th scope="row" role="rowheader">Go deeper \(fuller answers from a stronger model\)<\/th>\s*<td role="cell" data-plan-name="Free">(.*?)<\/td>/s', $html, $free);
        expect($free[1])->toContain('Not included')->toContain('aria-hidden="true">—<');

        // Admin › Plans' own counts and features win.
        $pro = Plan::query()->where('key', 'pro')->firstOrFail();
        $pro->forceFill(['deeper_units' => 0, 'prep_builds' => 12, 'features' => [...(array) $pro->features, 'project_folder' => true]])->save();
        $html = (string) $this->get('/pricing')->getContent();
        expect(comparisonRow($html, 'Go deeper (fuller answers from a stronger model)'))->toBe([false, false, '100 per person'])
            ->and(comparisonRow($html, 'Get ready (prepare from your files and voice notes)'))->toBe(['3', '12', '100 per person'])
            ->and(comparisonRow($html, 'Project folder'))->toBe([false, true, true]);
    });

    it('leaves out Screen help and the project folder until their own flags are on for everyone', function () {
        $flags = app(InterfaceFlags::class);
        $flags->set(InterfaceFlags::CA_TIERS, true, 0, [], []);
        $flags->set(InterfaceFlags::CA_SCREEN_HELP, false, 0, [], [], 'off');
        $flags->set('ca_project_folder', false, 0, [], [], 'off');
        $html = (string) $this->get('/pricing')->assertOk()->getContent();
        expect(comparisonRow($html, 'Screen help (looks a month)'))->toBeNull()->and(comparisonRow($html, 'Project folder'))->toBeNull()
            ->and(comparisonRow($html, 'Best model'))->toBe([false, false, true])
            ->and(substr_count($html, '<th scope="row" role="rowheader">'))->toBe(26);

        // On for one person (and their workspace) only: the public page is everyone's, so they stay out.
        $user = Fx::user();
        $flags->set(InterfaceFlags::CA_SCREEN_HELP, false, 0, [(int) $user->current_workspace_id], [$user->id]);
        $flags->set('ca_project_folder', false, 0, [(int) $user->current_workspace_id], [$user->id]);
        $this->actingAs($user);
        $html = (string) $this->get('/pricing')->assertOk()->getContent();
        expect(comparisonRow($html, 'Screen help (looks a month)'))->toBeNull()->and(comparisonRow($html, 'Project folder'))->toBeNull();

        // Each on for everyone: its own row.
        $flags->set(InterfaceFlags::CA_SCREEN_HELP, true, 0, [], []);
        $html = (string) $this->get('/pricing')->assertOk()->getContent();
        expect(comparisonRow($html, 'Screen help (looks a month)'))->toBe(['5', '60', '200 per person'])->and(comparisonRow($html, 'Project folder'))->toBeNull();
        $flags->set('ca_project_folder', true, 0, [], []);
        $html = (string) $this->get('/pricing')->assertOk()->getContent();
        expect(comparisonRow($html, 'Project folder'))->toBe([false, false, true])->and(substr_count($html, '<th scope="row" role="rowheader">'))->toBe(28);
    });
});

it('names no provider and uses none of the banned words', function () {
    $html = (string) $this->get('/pricing')->getContent();

    expect(vendorNamesIn($html))->toBe([])
        ->and($html)->not->toMatch('/undetectable|stealth|bypass/i');
});

it('reads in Urdu, right to left, for a visitor who picked Urdu', function () {
    $html = (string) $this->get('/pricing?lang=ur')->assertOk()->getContent();

    expect($html)->toContain('lang="ur"')->toContain('dir="rtl"')->toContain('قیمتیں')
        ->not->toContain('>Pricing<');
});

it('leads a paid plan in US dollars to Contact until card payments exist', function () {
    $html = (string) $this->get('/pricing?currency=usd')->getContent();
    preg_match('/<section class="pr-card[^"]*" data-plan="pro".*?<\/section>/s', $html, $card);
    preg_match('/<div class="pr-cta" data-show-currency="usd">(.*?)<\/div>/s', $card[0], $usd);
    preg_match('/<div class="pr-cta" data-show-currency="pkr" hidden>(.*?)<\/div>/s', $card[0], $pkr);

    expect($usd[1])->toContain('href="'.route('site.contact').'"')->toContain('Get Pro')->toContain('Write to us and we’ll help you pay.')
        ->and($pkr[1])->toContain('href="'.route('sign-up').'"')->not->toContain('Write to us and we’ll help you pay.');

    config(['echoledger.site.card_payments' => true]);
    $later = (string) $this->get('/pricing?currency=usd')->getContent();
    expect($later)->not->toContain('Write to us and we’ll help you pay.');
});

it('matches the prices the owner set: Pro Rs 2,999 / $12 a month, Rs 29,990 / $108 a year, Business Rs 12,499 a month', function () {
    $html = (string) $this->get('/pricing')->getContent();

    expect(shownPriceAny($html, 'pro', 'pkr-month'))->toBe('Rs 2,999')
        ->and(shownPriceAny($html, 'pro', 'usd-month'))->toBe('$12')
        ->and(shownPriceAny($html, 'pro', 'pkr-year'))->toBe('Rs 29,990')
        ->and(shownPriceAny($html, 'pro', 'usd-year'))->toBe('$108')
        ->and(shownPriceAny($html, 'business', 'pkr-month'))->toBe('Rs 12,499')
        ->and(shownPriceAny($html, 'business', 'usd-month'))->toBe('Contact us')
        ->and(shownPriceAny($html, 'business', 'usd-year'))->toBe('Contact us')
        ->and(shownPriceAny($html, 'free', 'pkr-month'))->toBe('Rs 0');
});

it('shows the student price under Pro\'s, in each currency and period, and nowhere else', function () {
    $html = (string) $this->get('/pricing')->getContent();
    preg_match('/<section class="pr-card[^"]*" data-plan="pro".*?<\/section>/s', $html, $pro);
    preg_match('/<section class="pr-card[^"]*" data-plan="business".*?<\/section>/s', $html, $business);

    expect($pro[0])->toContain('Students: Rs 2,099 a month')->toContain('Students: $8.40 a month')
        ->toContain('Students: Rs 20,993 a year')->toContain('Students: $75.60 a year')
        ->and($business[0])->not->toContain('data-student-price')
        // The settings page by the name the console gives it (Plan & usage in the classic console).
        ->and($html)->toContain('Sign up, then add it in Settings › Plan &amp; usage.')
        ->toContain('data-faq="student"');

    config(['echoledger.site.student_offer.live' => false]);
    expect((string) $this->get('/pricing')->getContent())->not->toContain('data-student-price')->not->toContain('data-faq="student"');
});

it('offers the free trial on Pro\'s card and in the questions while it is on', function () {
    $html = (string) $this->get('/pricing')->getContent();
    preg_match('/<section class="pr-card[^"]*" data-plan="pro".*?<\/section>/s', $html, $pro);

    expect($pro[0])->toContain('data-trial-link')->toContain('Try it free for 7 days')->toContain('No card needed')
        ->toContain('href="'.route('sign-up').'"')
        ->and($html)->toContain('data-faq="trial"')->toContain('It starts when you sign up and ends by itself.');

    app(SettingsRepository::class)->set(Trials::SETTING, false);
    expect((string) $this->get('/pricing')->getContent())->not->toContain('data-trial-link')->not->toContain('data-faq="trial"');
});

it('reads the trial and student lines in Urdu', function () {
    $html = (string) $this->get('/pricing?lang=ur')->getContent();

    expect($html)->not->toContain('Try it free for')->not->toContain('Students: Rs')->not->toContain('How does the free trial work?');
});

/** The price of [$variant] on [$plan]'s card, shown or hidden. */
function shownPriceAny(string $html, string $plan, string $variant): ?string
{
    preg_match('/<section class="pr-card[^"]*" data-plan="'.preg_quote($plan, '/').'".*?<\/section>/s', $html, $card);
    if (! isset($card[0]) || preg_match('/data-show="'.$variant.'"(?: hidden)?>\s*<p class="pr-amount">([^<]+)<\/p>/', $card[0], $m) !== 1) {
        return null;
    }

    return trim(html_entity_decode($m[1]));
}

it('says Call Assistant, never Live Assist nor Coming soon, once the launch flags are on for everyone, in English and Urdu, on both site designs', function () {
    foreach ([InterfaceFlags::CA_NAMES, InterfaceFlags::CA_TIERS] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], []);
    }
    foreach ([false, true] as $v2) {
        app(InterfaceFlags::class)->set('ui_v2.website', $v2, 0, [], []);
        $english = (string) $this->get('/pricing?lang=en')->assertOk()->getContent();
        $urdu = (string) $this->get('/pricing?lang=ur')->assertOk()->getContent();

        expect($english)->toContain('Call Assistant')->not->toContain('Live Assist')->not->toContain('Coming soon')->not->toContain('coming soon')
            ->and($urdu)->toContain(__('Call Assistant', [], 'ur'))->not->toContain(__('Live Assist', [], 'ur'))->not->toContain(__('Coming soon', [], 'ur'))->not->toContain(__('Card payments coming soon', [], 'ur'));
    }
});
