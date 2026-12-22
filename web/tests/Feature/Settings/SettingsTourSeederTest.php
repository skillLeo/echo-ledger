<?php

declare(strict_types=1);

use App\Models\Plan;
use App\Models\User;
use Database\Seeders\SettingsTourSeeder;

/*
 * The sample accounts for the Settings and Plan & usage pictures (web/scripts/screenshots.mjs): the plans keep the
 * names people buy, so the pictures say Pro and Business, never the old Ultra.
 */

it('makes the picture accounts on the plans as they are named, Business with its own account', function () {
    $names = Plan::query()->pluck('name', 'key')->all();
    app()->detectEnvironment(fn () => 'local');
    try {
        (new SettingsTourSeeder)->run();
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }

    expect(Plan::query()->pluck('name', 'key')->all())->toBe($names)
        ->and(Plan::query()->where('key', 'business')->value('name'))->toBe('Business')
        ->and(User::query()->where('email', 'business@echoledger.local')->first()?->currentWorkspace?->plan?->key)->toBe('business')
        ->and(User::query()->where('email', 'ultra@echoledger.local')->exists())->toBeFalse();
});

it('gives Business its name back on a machine where the old seeder had called it Ultra', function () {
    // Before launch the seeder renamed Business to Ultra for the pictures; a local database it ran on keeps that name.
    Plan::query()->where('key', 'business')->update(['name' => 'Ultra']);
    Plan::query()->where('key', 'pro')->update(['name' => 'Pro (own)']);
    app()->detectEnvironment(fn () => 'local');
    try {
        (new SettingsTourSeeder)->run();
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }

    // Only that rename is undone: a name given by hand stays.
    expect(Plan::query()->where('key', 'business')->value('name'))->toBe('Business')
        ->and(Plan::query()->where('key', 'pro')->value('name'))->toBe('Pro (own)');
});

it('names the Business account\'s pictures after Business, and the manual checks link them so', function () {
    $pictures = base_path('../docs/design/screens/web');
    expect(glob($pictures.'/web-settings-*-ultra-*.png'))->toBe([])
        ->and(glob($pictures.'/web-settings-plan-business-*.png'))->toHaveCount(4)
        ->and(glob($pictures.'/web-settings-overview-business-*.png'))->toHaveCount(4);
    $checks = (string) file_get_contents(base_path('../docs/MANUAL_QA.md'));
    expect($checks)->toContain('web-settings-plan-business-*')->not->toMatch('/web-settings-[a-z-]*ultra/');
});
