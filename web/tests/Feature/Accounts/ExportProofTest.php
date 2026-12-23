<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Mail\EmailCodeMail;
use App\Models\AccountExport;
use App\Models\User;
use App\Services\Accounts\WebProof;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| A signed-in browser alone could take everything out of the account: Export my data asked nothing, and the console
| then showed the download link. Now the window asks "Confirm it's you" first, unless this browser confirmed in the last
| 10 minutes (WebProof), as adding a passkey does, and the link shows only after that.
*/

beforeEach(function () {
    Mail::fake();
    Filament::setCurrentPanel('app');
});

function exportProofUser(): User
{
    $user = Fx::user(['password' => 'a-long-password-1']);
    test()->actingAs($user->fresh(), 'web');

    return $user;
}

describe('Export my data', function () {
    it('starts no export until the person confirms it is them', function () {
        $user = exportProofUser();
        $page = Livewire::test(EditProfile::class, ['subpage' => 'privacy']);

        $page->callAction('exportData', ['proof' => 'not-my-password'])->assertHasActionErrors(['proof']);
        expect(AccountExport::query()->where('user_id', $user->id)->exists())->toBeFalse()
            ->and(WebProof::fresh())->toBeFalse();

        $page->fillForm(['proof' => 'a-long-password-1'])->callMountedAction()->assertHasNoActionErrors()->assertNotified('Making your export');
        expect(AccountExport::query()->where('user_id', $user->id)->count())->toBe(1)
            ->and(WebProof::fresh())->toBeTrue();
    });

    it('asks nothing more within 10 minutes of a proof', function () {
        $user = exportProofUser();
        WebProof::remember();

        Livewire::test(EditProfile::class, ['subpage' => 'privacy'])->callAction('exportData')->assertHasNoActionErrors()->assertNotified('Making your export');
        expect(AccountExport::query()->where('user_id', $user->id)->count())->toBe(1);
    });

    it('shows the ready export\'s link only after a proof, and the window downloads it without making another', function () {
        $user = exportProofUser();
        $export = AccountExport::query()->create(['user_id' => $user->id, 'status' => 'ready', 'path' => 'exports/x.zip', 'bytes' => 10, 'expires_at' => now()->addDay()]);
        // Each link is new (10 minutes, one use: ExportLinkTest), so the page and the window are checked for the export's.
        $url = url('/account/export/'.$export->id.'/download?');

        $page = Livewire::test(EditProfile::class, ['subpage' => 'privacy'])->assertSee('Ready until')->assertDontSeeHtml($url);
        $page->callAction('exportData', ['proof' => 'wrong-password-22'])->assertHasActionErrors(['proof'])->assertNoRedirect();
        $page->fillForm(['proof' => 'a-long-password-1'])->callMountedAction()->assertHasNoActionErrors()->assertRedirectContains($url);
        expect(AccountExport::query()->where('user_id', $user->id)->pluck('id')->all())->toBe([$export->id]);

        Livewire::test(EditProfile::class, ['subpage' => 'privacy'])->assertSeeHtml('href="'.e($url));
    });

    it('emails the code as the window opens for an account with no password and no two-step', function () {
        $user = Fx::user(['has_password' => false, 'google_id' => 'g-123']);
        $this->actingAs($user->fresh(), 'web');

        Livewire::test(EditProfile::class, ['subpage' => 'privacy'])->mountAction('exportData');
        Mail::assertQueued(EmailCodeMail::class, fn (EmailCodeMail $mail): bool => $mail->hasTo($user->email));
        expect(AccountExport::query()->where('user_id', $user->id)->exists())->toBeFalse();
    });
});
