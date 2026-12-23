<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Plans;
use App\Filament\Admin\Pages\Settings;
use App\Models\Plan;
use App\Services\Accounts\WebProof;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| What staff change in the admin panel that costs the owner money or gives customers paid features needs "Confirm it's
| you" from the last 10 minutes, as plans, promo codes and a customer's limits do: a feature box of a plan, and the
| server's monthly spend limit on Settings. Without the proof nothing changes; with it, the change is made.
*/

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs(Fx::superAdmin(), 'web');
});

it('changes no feature box of a plan without "Confirm it\'s you"', function (bool $proved) {
    if ($proved) {
        WebProof::remember();
    }
    $plan = Plan::query()->whereNull('archived_at')->firstOrFail();
    $feature = Plan::FEATURES[0];
    $before = $plan->featureMap()[$feature];

    try {
        Livewire::test(Plans::class)->call('toggleFeature', $plan->id, $feature);
    } catch (Throwable) {
        // Refused: what counts is that the plan did not change.
    }

    expect($plan->fresh()->featureMap()[$feature])->toBe($proved ? ! $before : $before);
})->with(['without the proof' => false, 'with the proof' => true]);

it('keeps the server\'s monthly spend limit without "Confirm it\'s you"', function (bool $proved) {
    app(SettingsRepository::class)->set('budget.monthly_usd', 50.0);
    if ($proved) {
        WebProof::remember();
    }

    try {
        Livewire::test(Settings::class)->set('data.monthly_usd', null)->call('save');
    } catch (Throwable) {
        // Refused: what counts is that the limit did not change.
    }

    expect(app(SettingsRepository::class)->get('budget.monthly_usd'))->toEqual($proved ? null : 50.0);
})->with(['without the proof' => false, 'with the proof' => true]);
