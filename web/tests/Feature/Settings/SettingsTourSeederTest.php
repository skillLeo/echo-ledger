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
