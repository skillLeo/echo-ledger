<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Auth\EditProfile;
use App\Filament\Pages\RecentlyDeleted;
use App\Filament\Pages\WorkspaceSettings;
use App\Livewire\Shell\Sidebar;
use App\Models\CaptureSession;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\WebProof;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\Workspaces;
use Filament\Auth\Notifications\VerifyEmailChange;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\AssertionFailedError;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| SW-24: a few minutes with someone's open console must not be enough to hand over or erase a workspace, erase
| recordings for good (Empty trash, Free up space with Empty Trash, Delete now) or move the account to a new email while
| two-step is on. Each window asks "Confirm it's you" first (ConfirmItsYou): without a proof nothing happens; with one,
| typed in the window or given in this browser in the last 10 minutes (WebProof), it works as before.
*/

const FRESH_PROOF_PASSWORD = 'old-password-1234';

beforeEach(function () {
    Mail::fake();
    Notification::fake();
    Fx::fakeRecordingsDisk();
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
});
afterEach(fn () => Fx::cleanupDisks());

/** A person with a password (and two-step when [$twoStep]), signed in to the console, with a fresh proof when [$proof]. */
function freshProofPerson(object $test, bool $proof, bool $twoStep = false): User
{
    $person = Fx::user();
    $person->forceFill(['password' => Hash::make(FRESH_PROOF_PASSWORD), 'app_authentication_secret' => $twoStep ? Fx::STAFF_TOTP_SECRET : null])->save();
    $person = $person->fresh();
    $test->actingAs($person, 'web');
    if ($proof) {
        WebProof::remember();
    }

    return $person;
}

/** A recording of [$person]'s in Trash. */
function freshProofBinned(User $person): CaptureSession
{
    $binned = Fx::session($person, Fx::device($person));
    $binned->delete();

    return $binned;
}

function freshProofErased(CaptureSession $binned): bool
{
    return CaptureSession::withoutGlobalScopes()->whereKey($binned->id)->value('media_erased_at') !== null;
}

/** [$person]'s workspace with one more member, who can be handed it. */
function freshProofHandOver(User $person): array
{
    $workspace = Workspace::query()->findOrFail($person->current_workspace_id);
    $member = withoutWorkspace(Fx::user());
    app(Workspaces::class)->addMember($workspace, $member);

    return [$workspace, $member];
}

/** A second workspace of [$person]'s, open in the console. */
function freshProofTeam(object $test, User $person): Workspace
{
    $team = app(Workspaces::class)->createFor($person, 'Team');
    app(Workspaces::class)->switchTo($person, $team);
    $test->actingAs($person->fresh(), 'web');

    return $team;
}

/** Whether a new email's confirmation link went out. */
function freshProofEmailStarted(): bool
{
    try {
        Notification::assertSentOnDemand(VerifyEmailChange::class);

        return true;
    } catch (AssertionFailedError) {
        return false;
    }
}

/** Saves the profile with a new email and the password, plus [$extra]; whether the change was started. */
function freshProofEmailChange(array $extra = []): bool
{
    Livewire::test(EditProfile::class)
        ->fillForm(['email' => 'someone.new@example.test', 'currentPassword' => FRESH_PROOF_PASSWORD] + $extra)->call('save');

    return freshProofEmailStarted();
}

dataset('console risky actions', [
    'hand over a workspace' => [function (object $test, bool $proof, array $typed = []): bool {
        [$workspace, $member] = freshProofHandOver(freshProofPerson($test, $proof));
        Livewire::test(WorkspaceSettings::class)->callAction('transfer', ['user_id' => $member->id] + $typed);

        return $workspace->fresh()?->roleOf($member) === WorkspaceRole::Owner;
    }],
    'delete a workspace' => [function (object $test, bool $proof, array $typed = []): bool {
        $team = freshProofTeam($test, freshProofPerson($test, $proof));
        Livewire::test(WorkspaceSettings::class)->callAction('deleteWorkspace', $typed);

        return Workspace::query()->find($team->id) === null;
    }],
    'empty trash from its menu' => [function (object $test, bool $proof, array $typed = []): bool {
        $binned = freshProofBinned(freshProofPerson($test, $proof));
        Livewire::test(Sidebar::class)->mountAction('emptyTrash')->fillForm($typed)->callMountedAction();

        return freshProofErased($binned);
    }],
    'empty trash on its page' => [function (object $test, bool $proof, array $typed = []): bool {
        $binned = freshProofBinned(freshProofPerson($test, $proof));
        Livewire::test(RecentlyDeleted::class)->callAction('emptyTrash', $typed);

        return freshProofErased($binned);
    }],
    'free up space with Empty Trash' => [function (object $test, bool $proof, array $typed = []): bool {
        $binned = freshProofBinned(freshProofPerson($test, $proof));
        Livewire::test(EditProfile::class, ['subpage' => 'storage'])->set('freeUpTrash', true)->call('previewFreeUp')
            ->mountAction('freeUp')->assertActionMounted('freeUp')->fillForm($typed)->callMountedAction();

        return freshProofErased($binned);
    }],
    'delete now' => [function (object $test, bool $proof, array $typed = []): bool {
        $binned = freshProofBinned(freshProofPerson($test, $proof));
        Livewire::test(RecentlyDeleted::class)->callTableAction('eraseNow', $binned, $typed);

        return freshProofErased($binned);
    }],
]);

it('does nothing for good without "Confirm it\'s you" (SW-24)', function (Closure $act) {
    expect($act($this, false))->toBeFalse();
})->with('console risky actions');

it('goes on after "Confirm it\'s you" in this browser in the last 10 minutes (SW-24)', function (Closure $act) {
    expect($act($this, true))->toBeTrue();
})->with('console risky actions');

it('goes on with the password typed in the window, and remembers the proof (SW-24)', function (Closure $act) {
    expect($act($this, false, ['proof' => FRESH_PROOF_PASSWORD]))->toBeTrue()
        ->and(WebProof::fresh())->toBeTrue();
})->with('console risky actions');

it('says what it needs in the window, and refuses a wrong password there (SW-24)', function () {
    [$workspace, $member] = freshProofHandOver(freshProofPerson($this, false));

    Livewire::test(WorkspaceSettings::class)->mountAction('transfer')
        ->assertMountedActionModalSee('To go on, enter your password.')
        ->fillForm(['user_id' => $member->id, 'proof' => 'not-the-password'])->callMountedAction()
        ->assertHasFormErrors(['proof']);

    expect($workspace->fresh()?->roleOf($member))->not->toBe(WorkspaceRole::Owner)
        ->and(WebProof::fresh())->toBeFalse();
});

describe('a new email with two-step on', function () {
    it('needs the authenticator code too: the password alone changes nothing (SW-24)', function () {
        freshProofPerson($this, false, twoStep: true);

        Livewire::test(EditProfile::class)->fillForm(['email' => 'someone.new@example.test', 'currentPassword' => FRESH_PROOF_PASSWORD])
            ->assertFormFieldIsVisible('proof')->call('save')->assertHasFormErrors(['proof']);
        expect(freshProofEmailStarted())->toBeFalse();
    });

    it('goes on with the code from the authenticator app (SW-24)', function () {
        freshProofPerson($this, false, twoStep: true);

        expect(freshProofEmailChange(['proof' => app(Google2FA::class)->getCurrentOtp(Fx::STAFF_TOTP_SECRET)]))->toBeTrue();
    });

    it('goes on after "Confirm it\'s you" in the last 10 minutes, and asks nothing more without two-step (SW-24)', function (bool $twoStep, bool $proof) {
        freshProofPerson($this, $proof, twoStep: $twoStep);

        expect(freshProofEmailChange())->toBeTrue();
    })->with([
        'two-step on, proof fresh' => [true, true],
        'two-step off' => [false, false],
    ]);

    it('asks no code while the email stays the same (SW-24)', function () {
        $person = freshProofPerson($this, false, twoStep: true);

        Livewire::test(EditProfile::class)->fillForm(['name' => 'New Name'])->assertFormFieldIsHidden('proof')->call('save')->assertHasNoFormErrors();
        expect($person->fresh()->name)->toBe('New Name');
    });
});
