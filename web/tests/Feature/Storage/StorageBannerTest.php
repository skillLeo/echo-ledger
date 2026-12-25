<?php

declare(strict_types=1);

use App\Filament\Support\SettingsContext;
use App\Models\Plan;
use App\Services\Storage\StorageAccount;
use App\Services\Storage\StorageBanners;
use App\Services\Storage\StorageMeter;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Feature\Storage\Support\StorageFixtures as St;

/*
 * The person's storage on every console page, as the apps show it (PARITY): a banner from the warning level (amber,
 * closed for a day; red at urgent and full, back on the next visit) with Free up space and Get more storage (Upgrade
 * when the plan takes no add-ons), and once a day while full the "Storage full" sheet. Nothing below the warning level
 * or with unlimited storage.
 */

const BANNER_GB = 1024 ** 3;

beforeEach(function () {
    $this->person = Fx::user();
});

/** The person on a plan of [$total] bytes (null: Unlimited) with [$used] bytes counted. */
function bannerWorld(object $test, ?int $total, int $used, array $plan = []): Plan
{
    $made = St::plan($test->person, $total, $plan);
    DB::table('users')->where('id', $test->person->id)->update(['used_bytes' => $used]);

    return $made;
}

/** A console page as the person sees it, in [$language]. */
function bannerPage(object $test, string $url = '/app', string $language = 'en'): string
{
    $user = $test->person->fresh();
    $prefs = is_array($user->console_preferences) ? $user->console_preferences : [];
    $prefs['shell'] = ['app_language' => $language];
    $user->forceFill(['console_preferences' => $prefs])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();
    app()->setLocale($language);

    return html_entity_decode((string) $test->actingAs($user->fresh(), 'web')->get($url)->assertOk()->getContent(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** The banner as drawn, or '' without one. */
function storageBannerOf(string $html): string
{
    return preg_match('~class="el-notice el-notice-box"[^>]*data-storage-banner="[a-z]+".*?el-notice-close~s', $html, $m) === 1 ? $m[0] : '';
}

it('shows nothing below the warning level or with unlimited storage', function () {
    bannerWorld($this, 10 * BANNER_GB, (int) (5 * BANNER_GB));
    expect(storageBannerOf(bannerPage($this)))->toBe('')->and(bannerPage($this))->not->toContain('data-storage-full-sheet');

    bannerWorld($this, null, 900 * BANNER_GB);
    expect(storageBannerOf(bannerPage($this)))->toBe('')
        ->and(app(StorageAccount::class)->banner(null))->toBeNull();
});

it('warns in amber from the warning level, closed for a day, with both ways out', function () {
    bannerWorld($this, 10 * BANNER_GB, (int) (9.2 * BANNER_GB), ['addons_allowed' => true]);

    $banner = storageBannerOf(bannerPage($this));

    expect($banner)->toContain('data-storage-banner="warning"')->toContain('var(--warning-50)')->toContain('data-remember="day"')
        ->toContain('Storage almost full: 9.2 GB of 10 GB. New calls won\'t be saved when it\'s full.')
        ->toContain('Free up space')->toContain('Get more storage')->toContain('role="status"');
});

it('turns red when full, closed only until the next visit, says what happens to new calls, and offers Upgrade without add-ons', function () {
    bannerWorld($this, 10 * BANNER_GB, 10 * BANNER_GB, ['addons_allowed' => false, 'full_device_days' => 7]);
    $html = bannerPage($this);
    $banner = storageBannerOf($html);

    expect($banner)->toContain('data-storage-banner="full"')->toContain('var(--danger-50)')->toContain('data-remember="visit"')->toContain('role="alert"')
        ->toContain('Storage full. New recordings can\'t be saved to your account. Free up space or get more storage.')
        ->toContain('Upgrade')->not->toContain('Get more storage')
        // The sheet, once a day for this person in this browser.
        ->and($html)->toContain('data-storage-full-sheet')->toContain("key: 'el-storage-full-sheet-{$this->person->id}'")
        ->toContain('New recordings stay on your phone or computer and upload once you free up space or get more storage.')
        ->toContain('Not now');

    // With the safety net off the apps don't record calls at all.
    bannerWorld($this, 10 * BANNER_GB, 11 * BANNER_GB, ['full_device_days' => 0]);
    $html = bannerPage($this);
    expect(storageBannerOf($html))->toContain('Storage full: new calls aren\'t recorded until there\'s space.')
        ->and($html)->toContain('New calls aren\'t recorded until you free up space or get more storage.');
});

it('is on every console page, in the console\'s language', function () {
    bannerWorld($this, 10 * BANNER_GB, (int) (9.7 * BANNER_GB));

    foreach (['/app', '/app/settings/storage'] as $url) {
        expect(storageBannerOf(bannerPage($this, $url)))->toContain('data-storage-banner="urgent"');
    }
    app()->setLocale('ur');
    $urdu = app(StorageAccount::class)->banner($this->person->fresh());
    // The sizes are kept left to right inside the Urdu sentence (isolates), read here without them.
    expect(preg_replace('/[\x{2066}-\x{2069}]/u', '', (string) $urdu['text']))->toBe('اسٹوریج تقریباً بھر چکی ہے: 10 GB میں سے 9.7 GB۔ بھر جانے پر نئی کالز محفوظ نہیں ہوں گی۔')
        ->and($urdu['get_more_label'])->toBe('مزید اسٹوریج لیں');
});

it('is worked out once for a page that shows it in the banner and in the sheet', function () {
    bannerWorld($this, 10 * BANNER_GB, 10 * BANNER_GB);
    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        $reads += str_starts_with(plainSql($query->sql), 'select used_bytes from users') ? 1 : 0;
    });

    $html = bannerPage($this, '/app/activity');

    expect(storageBannerOf($html))->toContain('data-storage-banner="full"')->and($html)->toContain('data-storage-full-sheet')
        ->and($reads)->toBe(1);
});

it('is worked out again once the storage was counted again in the same request, and each time outside one', function () {
    bannerWorld($this, 10 * BANNER_GB, 10 * BANNER_GB);
    $person = $this->person->fresh();
    $kept = app()->instance(StorageBanners::class, (new StorageBanners)->forRequest());
    expect($kept->of($person)['level'] ?? null)->toBe('full')->and($kept->of(null))->toBeNull();

    // The person has no recordings: counted again, nothing is used.
    app(StorageMeter::class)->refresh($person->id);
    expect($kept->of($person))->toBeNull();
    app()->forgetInstance(StorageBanners::class);

    $afresh = app(StorageBanners::class);
    expect($afresh->of($person))->toBeNull();
    DB::table('users')->where('id', $person->id)->update(['used_bytes' => 10 * BANNER_GB]);
    expect($afresh->of($person)['level'] ?? null)->toBe('full');
});
