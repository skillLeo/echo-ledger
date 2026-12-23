<?php

declare(strict_types=1);

use App\Mail\EmailCodeMail;
use App\Models\AccountExport;
use App\Models\User;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/account_helpers.php';

/*
 * Export my data from the apps (POST /api/account/export, contract 2.0.0-bq, SW-24): the whole account in one ZIP asks
 * who it is, as deleting the account does (the password, an authenticator or recovery code, or an emailed code). Behind
 * export_proof, off until the apps that send the proof are out; a proof that is sent is checked either way.
 */

uses(InteractsWithDeviceApi::class);

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Mail::fake();
});

function apiExportProofOn(): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::EXPORT_PROOF, true, 0, [], []);
    app(InterfaceFlags::class)->forget();
}

/** Whether the person has an export (one is made per start; the next start returns it while it is making). */
function apiExportMade(User $user): bool
{
    return AccountExport::query()->where('user_id', $user->id)->exists();
}

it('is off by default: an export without a proof starts as before, but a proof that is sent is checked', function () {
    expect(InterfaceFlags::names())->toContain(InterfaceFlags::EXPORT_PROOF)
        ->and(InterfaceFlags::defaultAvailability(InterfaceFlags::EXPORT_PROOF))->toBe('off');

    $wrong = Fx::user();
    [, $token] = $this->enroll($wrong);
    $this->asToken($token)->postJson('/api/account/export', ['password' => 'not-the-password'])->assertStatus(422)->assertJsonPath('code', 'wrong_password');
    expect(apiExportMade($wrong))->toBeFalse();
    $this->asToken($token)->postJson('/api/account/export', ['otp' => '000000'])->assertStatus(422)->assertJsonPath('code', 'invalid_otp');
    expect(apiExportMade($wrong))->toBeFalse();
    $this->asToken($token)->postJson('/api/account/export', ['password' => 'password'])->assertStatus(202);
    expect(apiExportMade($wrong))->toBeTrue();

    // Today's apps send nothing: their export still starts (and the flag says false in ui_flags).
    $today = Fx::user();
    [, $old] = $this->enroll($today);
    $this->asToken($old)->getJson('/api/config')->assertOk()->assertJsonPath('ui_flags.'.InterfaceFlags::EXPORT_PROOF, false);
    $this->asToken($old)->postJson('/api/account/export')->assertStatus(202);
    expect(apiExportMade($today))->toBeTrue();
});

it('asks for a proof once it is on, and starts with the password', function () {
    apiExportProofOn();
    $user = Fx::user();
    [, $token] = $this->enroll($user);
    $this->asToken($token)->getJson('/api/config')->assertOk()->assertJsonPath('ui_flags.'.InterfaceFlags::EXPORT_PROOF, true);

    $this->asToken($token)->postJson('/api/account/export')->assertStatus(422)
        ->assertJsonPath('code', 'proof_required')->assertJsonPath('accepts', ['password']);
    $this->asToken($token)->postJson('/api/account/export', ['password' => ''])->assertStatus(422)->assertJsonPath('code', 'proof_required');
    $this->asToken($token)->postJson('/api/account/export', ['password' => 'not-the-password'])->assertStatus(422)->assertJsonPath('code', 'wrong_password');
    expect(apiExportMade($user))->toBeFalse();

    $this->asToken($token)->postJson('/api/account/export', ['password' => 'password'])->assertStatus(202);
    expect(apiExportMade($user))->toBeTrue();
});

it('needs an authenticator or recovery code with two-step on, and an emailed code for an account with neither', function () {
    apiExportProofOn();
    $guarded = Fx::user();
    [, $codes] = accountsEnrolTotp($guarded);
    [, $token] = $this->enroll($guarded->fresh());
    // The password alone is never enough with two-step on.
    $this->asToken($token)->postJson('/api/account/export', ['password' => 'password'])->assertStatus(422)
        ->assertJsonPath('code', 'invalid_otp')->assertJsonPath('accepts', ['otp']);
    $this->asToken($token)->postJson('/api/account/export')->assertStatus(422)->assertJsonPath('accepts', ['otp']);
    expect(apiExportMade($guarded))->toBeFalse();
    $this->asToken($token)->postJson('/api/account/export', ['otp' => $codes[0]])->assertStatus(202);
    expect(apiExportMade($guarded))->toBeTrue();

    // Made with Google, no password and no two-step: a 6-digit code sent to its address.
    $google = Fx::user();
    $google->forceFill(['google_id' => 'google-sub-export', 'has_password' => false])->save();
    [, $mine] = $this->enroll($google->fresh());
    $this->asToken($mine)->postJson('/api/account/export')->assertStatus(422)->assertJsonPath('accepts', ['email_code']);
    $this->asToken($mine)->postJson('/api/account/proof-code')->assertStatus(202);
    $code = (string) Mail::queued(EmailCodeMail::class)->last()->code;
    $this->asToken($mine)->postJson('/api/account/export', ['email_code' => $code === '000000' ? '111111' : '000000'])->assertStatus(422)->assertJsonPath('code', 'invalid_code');
    $this->asToken($mine)->postJson('/api/account/export', ['email_code' => $code])->assertStatus(202);
    expect(apiExportMade($google))->toBeTrue();
});

it('counts wrong proofs as failed sign-ins: after 5 even the right one waits', function () {
    apiExportProofOn();
    $user = Fx::user();
    [, $token] = $this->enroll($user);
    foreach (range(1, 5) as $try) {
        $this->asToken($token)->postJson('/api/account/export', ['password' => 'wrong-'.$try])->assertStatus(422)->assertJsonPath('code', 'wrong_password');
    }
    $this->asToken($token)->postJson('/api/account/export', ['password' => 'password'])->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');
    expect(apiExportMade($user))->toBeFalse();
});

it('passes the security check: without a fresh proof no ZIP, with one as before', function () {
    apiExportProofOn();
    foreach ([false, true] as $proof) {
        $person = Fx::user();
        [, $token] = $this->enroll($person);
        $this->asToken($token)->postJson('/api/account/export', $proof ? ['password' => 'password'] : []);
        expect(apiExportMade($person))->toBe($proof);
    }
});
