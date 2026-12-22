<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Accounts\TwoFactorCodes;
use Filament\Facades\Filament;
use PragmaRX\Google2FA\Google2FA;

require_once __DIR__.'/Support/account_helpers.php';

/*
| The apps' sign-in and proofs check the authenticator code with the console's own provider (TwoFactorCodes), so they
| take only a code of about now as well: 30 seconds either side, never one from minutes ago.
*/

beforeEach(fn () => Filament::setCurrentPanel('app'));

it('takes a code of now and refuses one from three minutes ago in the apps\' checks', function () {
    $user = User::factory()->create();
    [$secret] = accountsEnrolTotp($user);
    $user = $user->fresh();
    $totp = app(Google2FA::class);
    $codes = app(TwoFactorCodes::class);

    expect($codes->peek($user, $totp->oathTotp($secret, $totp->getTimestamp() - 6)))->toBeFalse()
        ->and($codes->peek($user, $totp->oathTotp($secret, $totp->getTimestamp() - 2)))->toBeFalse()
        ->and($codes->peek($user, accountsTotp($user, $secret)))->toBeTrue();
});
