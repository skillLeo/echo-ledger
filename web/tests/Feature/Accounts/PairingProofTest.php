<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Filament\Resources\Devices\Pages\ListDevices;
use App\Models\Device;
use App\Models\DevicePairingCode;
use App\Models\User;
use App\Services\Accounts\WebProof;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| A signed-in browser alone could make a code that signs an app in for good (Sign in a device, Sign in again, in
| Settings and on the Devices page). Now each window asks "Confirm it's you" first, unless this browser confirmed in the
| last 10 minutes (WebProof), and makes the code only after it, in the same window.
*/

beforeEach(function () {
    Mail::fake();
    Filament::setCurrentPanel('app');
});

function pairingProofUser(): User
{
    $user = Fx::user(['password' => 'a-long-password-1']);
    test()->actingAs($user->fresh(), 'web');

    return $user;
}

function pairingCodes(): int
{
    return DevicePairingCode::query()->withoutGlobalScopes()->count();
}

function signedOutDevice(User $owner): Device
{
    $device = Fx::device($owner, ['platform' => 'android', 'name' => 'Work phone']);
    $device->signOut('self');

    return $device->fresh();
}

describe('codes that sign an app in', function () {
    it('makes no code in Settings › Devices before the proof, then shows it', function () {
        pairingProofUser();
        $page = Livewire::test(EditProfile::class, ['subpage' => 'devices'])->mountAction('signInDevice');
        expect(pairingCodes())->toBe(0)->and($page->get('mountedActions.0.data.pairing'))->toBeNull();

        $page->fillForm(['proof' => 'not-my-password'])->callMountedAction()->assertHasActionErrors(['proof']);
        expect(pairingCodes())->toBe(0);

        $page->fillForm(['proof' => 'a-long-password-1'])->callMountedAction()->assertHasNoActionErrors();
        expect(pairingCodes())->toBe(1)
            ->and($page->get('mountedActions.0.data.pairing.code'))->toMatch('/^[0-9A-Z]{4}-[0-9A-Z]{4}$/');
    });

    it('makes no Sign in again code in Settings › Devices before the proof', function () {
        $user = pairingProofUser();
        $device = signedOutDevice($user);
        $again = TestAction::make('signInAgain')->arguments(['device' => $device->id]);

        $page = Livewire::test(EditProfile::class, ['subpage' => 'devices'])->mountAction($again);
        expect(pairingCodes())->toBe(0);

        $page->fillForm(['proof' => 'a-long-password-1'])->callMountedAction()->assertHasNoActionErrors();
        expect(DevicePairingCode::query()->withoutGlobalScopes()->where('bound_device_id', $device->id)->count())->toBe(1);
    });

    it('makes no code on the Devices page before the proof, then shows it', function () {
        pairingProofUser();
        $page = Livewire::test(ListDevices::class)->mountAction('pair');
        expect(pairingCodes())->toBe(0);

        $page->fillForm(['proof' => 'a-long-password-1'])->callMountedAction()->assertHasNoActionErrors();
        expect(pairingCodes())->toBe(1)
            ->and($page->get('mountedActions.0.data.pairing.code'))->toMatch('/^[0-9A-Z]{4}-[0-9A-Z]{4}$/');
    });

    it('makes no code from a device row\'s Sign in again before the proof', function () {
        $user = pairingProofUser();
        $device = signedOutDevice($user);

        $page = Livewire::test(ListDevices::class)->filterTable('shown', 'signed_out')->mountAction(TestAction::make('signInAgain')->table($device));
        expect(pairingCodes())->toBe(0);

        $page->fillForm(['proof' => 'a-long-password-1'])->callMountedAction()->assertHasNoActionErrors();
        expect(DevicePairingCode::query()->withoutGlobalScopes()->where('bound_device_id', $device->id)->count())->toBe(1);
    });

    it('makes the code at once within 10 minutes of a proof', function () {
        pairingProofUser();
        WebProof::remember();

        Livewire::test(EditProfile::class, ['subpage' => 'devices'])->mountAction('signInDevice');
        Livewire::test(ListDevices::class)->mountAction('pair');
        expect(pairingCodes())->toBe(2);
    });
});
