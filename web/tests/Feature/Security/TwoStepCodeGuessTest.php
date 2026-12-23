<?php

declare(strict_types=1);

use App\Filament\Auth\Login;
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/*
| The authenticator code is the second lock on an account whose password someone else may know, and the only second
| lock in front of the staff panel. On the console's sign-in page it must hold as the apps' sign-in does: a few wrong
| codes close the address for a while, and only a code of about now is taken.
*/

/** @return array{0: User, 1: string} a staff member with the authenticator app on, and its secret */
function secTwoStepPerson(): array
{
    Filament::setCurrentPanel('app');
    $user = User::factory()->create(['email' => 'staff-two-step@example.test']);
    $user->forceFill(['is_super_admin' => true])->save();
    $provider = AppAuthentication::make();
    $secret = $provider->generateSecret();
    $provider->saveSecret($user, $secret);

    return [$user->fresh(), $secret];
}

/** The panel's own authenticator provider, as the sign-in page uses it. */
function secPanelAuthenticator(): AppAuthentication
{
    $provider = collect(Filament::getPanel('app')->getMultiFactorAuthenticationProviders())
        ->first(fn (mixed $p): bool => $p instanceof AppAuthentication);
    expect($provider)->toBeInstanceOf(AppAuthentication::class);

    return $provider;
}

it('signs in with the right authenticator code when nobody guessed', function () {
    [$user, $secret] = secTwoStepPerson();

    Livewire::test(Login::class)
        ->fillForm(['email' => 'staff-two-step@example.test', 'password' => 'password'])
        ->call('authenticate')
        ->set('data.multiFactor.app.code', secPanelAuthenticator()->getCurrentCode($user, $secret))
        ->call('authenticate');

    $this->assertAuthenticatedAs($user, 'web');
});

it('takes only an authenticator code of about now at the console sign-in', function () {
    [, $secret] = secTwoStepPerson();
    $totp = app(Google2FA::class);
    $threeMinutesAgo = $totp->oathTotp($secret, $totp->getTimestamp() - 6);

    expect(secPanelAuthenticator()->verifyCode($threeMinutesAgo, $secret))->toBeFalse();
});
