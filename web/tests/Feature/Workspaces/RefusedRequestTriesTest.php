<?php

declare(strict_types=1);

use App\Filament\Pages\Storage\GetMoreStorage;
use App\Filament\Pages\Upgrade\ChoosePlan;
use App\Filament\Support\SettingsContext;
use App\Models\Plan;
use App\Models\StorageAddon;
use App\Models\UpgradeRequest;
use App\Models\Workspace;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\SettingsRepository;
use App\Services\Storage\StorageAddons;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Feature\Storage\Support\StorageFixtures as St;

/*
| The website lets a person ask for a plan or for storage five times a day (StorageAddons::REQUESTS_A_DAY), as each
| request reaches the staff by email. A try refused on the page (the box not ticked, another request waiting) made no
| request, so it does not use one of the five up.
*/

beforeEach(function () {
    Mail::fake();
    Filament::setCurrentPanel('app');
    $this->person = Fx::user(['name' => 'Nida', 'email' => 'nida@example.test']);
});

function triesPage(object $test): void
{
    SettingsContext::forget();
    $test->actingAs($test->person->fresh(), 'web');
}

/** Staff decline everything asked for, so the next request does not wait behind it. */
function triesDeclineAll(): void
{
    UpgradeRequest::query()->update(['status' => UpgradeRequest::DECLINED, 'decided_at' => now(), 'cancelled_at' => now()]);
}

it('keeps the day\'s tries for a plan request refused until the box is ticked', function () {
    // Business keeps recordings for a year here and Free for 30 days, so Free asks for the box.
    app(SettingsRepository::class)->set('retention_days', 365);
    Plan::query()->where('key', 'free')->update(['retention_from' => now()->subYear()]);
    Workspace::query()->findOrFail($this->person->current_workspace_id)
        ->forceFill(['plan_id' => Plan::query()->where('key', 'business')->value('id'), 'plan_expires_at' => now()->addDays(10)])->save();
    triesPage($this);
    $page = Livewire::withQueryParams(['plan' => 'free'])->test(ChoosePlan::class)->assertSet('plan', 'free');

    foreach (range(1, StorageAddons::REQUESTS_A_DAY) as $_) {
        $page->call('submit')->assertSet('error', 'Tick the box to say you have read what happens to older recordings.');
    }
    $page->set('confirmRetention', true)->call('submit')->assertSet('error', null);

    expect(UpgradeRequest::query()->sole())->status->toBe(UpgradeRequest::APPROVED)->approved_plan->toBe('free');
});

it('keeps the day\'s tries for a plan request refused because another one waits', function () {
    triesPage($this);
    $page = Livewire::test(ChoosePlan::class)->call('choose', 'pro');
    // Asked for on another device meanwhile.
    app(UpgradeRequests::class)->create($this->person, (int) $this->person->current_workspace_id, 'pro', null);

    foreach (range(1, StorageAddons::REQUESTS_A_DAY) as $_) {
        $page->call('submit')->assertRedirect();
    }
    expect(UpgradeRequest::query()->count())->toBe(1);
    triesDeclineAll();
    $page->call('submit')->assertSet('error', null);

    expect(UpgradeRequest::query()->count())->toBe(2);
});

it('keeps the day\'s tries for a storage request refused because another one waits', function () {
    St::plan($this->person, 2 * 1024 ** 3, ['addons_allowed' => true]);
    $pack = StorageAddon::query()->create(['name' => '+5 GB', 'bytes' => 5 * 1024 ** 3, 'price' => 500, 'currency' => 'PKR', 'active' => true]);
    triesPage($this);
    $page = Livewire::test(GetMoreStorage::class)->call('choose', $pack->id);
    app(StorageAddons::class)->request($this->person, (int) $this->person->current_workspace_id, $pack->id);

    foreach (range(1, StorageAddons::REQUESTS_A_DAY) as $_) {
        $page->call('submit')->assertRedirect();
    }
    expect(UpgradeRequest::query()->count())->toBe(1);
    triesDeclineAll();
    $page->call('submit')->assertSet('error', null);

    expect(UpgradeRequest::query()->count())->toBe(2);
});

it('still stops the sixth request made in a day', function () {
    foreach (range(1, StorageAddons::REQUESTS_A_DAY) as $_) {
        triesPage($this);
        Livewire::test(ChoosePlan::class)->call('choose', 'pro')->call('submit')->assertSet('error', null);
        triesDeclineAll();
    }
    triesPage($this);
    Livewire::test(ChoosePlan::class)->call('choose', 'pro')->call('submit')
        ->assertSet('error', 'Too many tries today. Please try again later.')->assertNoRedirect();

    expect(UpgradeRequest::query()->count())->toBe(StorageAddons::REQUESTS_A_DAY);
});
