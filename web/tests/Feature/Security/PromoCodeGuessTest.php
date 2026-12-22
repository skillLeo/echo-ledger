<?php

declare(strict_types=1);

use App\Filament\Pages\Upgrade\ChoosePlan;
use App\Filament\Support\SettingsContext;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\UpgradeRequest;
use App\Models\Workspace;
use App\Services\Entitlements\PromoCodes;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| A promo code is a secret: the console checks at most PromoCodes::PER_MINUTE codes a minute for one person. Request on
| the Upgrade page must not be a way around that limit, whatever the browser sends as the applied code: once the limit
| is reached, even the right code switches nothing on.
*/

it('keeps Request on the Upgrade page from guessing promo codes past the limit', function () {
    Mail::fake();
    Filament::setCurrentPanel('app');
    $person = Fx::user();
    Workspace::query()->whereKey($person->current_workspace_id)->update(['plan_id' => Plan::free()->id]);
    $this->actingAs($person, 'web');
    PromoCode::query()->create(['code' => 'FREEPRO100', 'plan' => 'pro', 'percent' => 100, 'months' => 3, 'one_per_person' => true, 'active' => true]);

    $page = Livewire::test(ChoosePlan::class)->set('plan', 'pro');
    $try = function (string $code) use ($page): void {
        SettingsContext::forget();
        try {
            // What a browser can send: the applied code as page state, straight to Request.
            $page->set('promoApplied', ['code' => $code, 'plan' => 'pro', 'plan_name' => 'Pro', 'percent' => 0, 'free' => false, 'months' => 1]);
        } catch (CannotUpdateLockedPropertyException) {
            // A locked applied code: the only way is the code box and Apply.
            $page->set('promo', $code)->call('applyPromo');
        }
        $page->call('submit');
    };

    for ($i = 0; $i <= PromoCodes::PER_MINUTE; $i++) {
        $try('GUESS'.str_pad((string) $i, 4, '0', STR_PAD_LEFT));
    }
    $try('FREEPRO100');

    expect(Workspace::query()->find($person->current_workspace_id)?->plan?->key)->toBe('free')
        ->and(UpgradeRequest::query()->where('user_id', $person->id)->where('status', UpgradeRequest::APPROVED)->exists())->toBeFalse();
});
