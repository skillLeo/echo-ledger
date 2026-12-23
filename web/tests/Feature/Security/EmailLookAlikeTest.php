<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Admin\Pages\Staff;
use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordReset;
use App\Mail\EmailCodeMail;
use App\Mail\InvitationMail;
use App\Mail\ResetPasswordMail;
use App\Models\Device;
use App\Models\StaffRole;
use App\Models\Workspace;
use App\Services\Accounts\EmailCodes;
use App\Services\Accounts\Invitations;
use App\Services\Accounts\SignUp;
use App\Services\Accounts\WebProof;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/../Accounts/Support/account_helpers.php';

/*
| An address picks an account only when it is that account's address, letter for letter. A database whose comparison
| ignores accents (MariaDB's utf8mb4_unicode_ci: á = a, ß = ss) must not let a look-alike address someone else
| receives mail at stand in for it: not for a sign-in code, Google, an invitation or a password reset.
| Run these against MariaDB too; SQLite compares letter for letter and cannot show the problem.
*/

dataset('look-alikes', [
    'accent in the name' => 'álissa@example.test',
    'accent in the domain' => 'alissa@exämple.test',
    'ß for ss' => 'alißa@example.test',
]);

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Mail::fake();
    Http::preventStrayRequests();
    $this->owner = Fx::user(['email' => 'alissa@example.test', 'password' => 'a-good-password-42']);
});

/** The six-digit codes mailed to exactly this address so far. */
function codesMailedTo(string $email, ?string $purpose = null): array
{
    return Mail::queued(EmailCodeMail::class, fn (EmailCodeMail $m): bool => $m->hasTo($email) && ($purpose === null || $m->purpose === $purpose))
        ->map(fn (EmailCodeMail $m): string => $m->code)->values()->all();
}

/** "Email → Continue → Email me a code" in the console with the typed address, then every code that address got. */
function consoleEmailCodeAs(string $typed): void
{
    $page = Livewire::test(Login::class)->fillForm(['email' => $typed])->call('authenticate');
    if ($page->get('step') === Login::STEP_PASSWORD) {
        $page->call('emailCode');
    }
    foreach (codesMailedTo($typed) as $code) {
        if ($page->get('step') === Login::STEP_CODE) {
            $page->fillForm(['code' => $code])->call('authenticate');
        }
    }
}

it('never mails a sign-in code for an account to a look-alike address (console)', function (string $typed) {
    consoleEmailCodeAs($typed);

    expect(Auth::guard('web')->id())->not->toBe($this->owner->id)
        ->and(codesMailedTo($typed, EmailCodes::SIGN_IN))->toBe([]);
})->with('look-alikes');

it('never signs a look-alike address in to the account by an emailed code (apps)', function (string $typed) {
    $this->postJson('/api/auth/code', ['email' => $typed]);
    foreach (codesMailedTo($typed) as $code) {
        $this->postJson('/api/auth/code/verify', ['email' => $typed, 'code' => $code, 'name' => 'Phone', 'platform' => 'android'])
            ->assertJsonMissingPath('token');
    }

    expect(codesMailedTo($typed, EmailCodes::SIGN_IN))->toBe([])
        ->and(Device::query()->where('user_id', $this->owner->id)->exists())->toBeFalse();
})->with('look-alikes');

it('never lands the address owner in a look-alike account someone else made first', function (string $squatted) {
    $this->owner->delete();
    $squatter = Fx::user(['email' => $squatted, 'password' => 'squatter-knows-this-1']);

    consoleEmailCodeAs('alissa@example.test');

    expect(Auth::guard('web')->id())->not->toBe($squatter->id);
})->with('look-alikes');

it('never links Google for a look-alike address to the account', function (string $typed) {
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    fakeGoogle(id: 'google-look-alike', email: $typed, name: 'Look Alike');

    $this->get('/auth/google/callback');

    expect($this->owner->fresh()->google_id)->toBeNull()
        ->and(Auth::guard('web')->id())->not->toBe($this->owner->id);
})->with('look-alikes');

it('never lets a look-alike of an invited address past invite-only sign-up', function (string $typed) {
    app(SettingsRepository::class)->set('signup.mode', SignUp::INVITED);
    $this->owner->delete();
    $inviter = Fx::user();
    app(Invitations::class)->invite(Workspace::query()->findOrFail($inviter->current_workspace_id), $inviter, 'alissa@example.test', WorkspaceRole::Member);

    $this->postJson('/api/auth/code', ['email' => $typed]);

    expect(app(SignUp::class)->allows($typed))->toBeFalse()
        ->and(codesMailedTo($typed))->toBe([]);
})->with('look-alikes');

it('never lets a look-alike account accept the address owner\'s invitation', function (string $typed) {
    $inviter = Fx::user();
    $ws = Workspace::query()->findOrFail($inviter->current_workspace_id);
    $this->owner->delete();
    $other = Fx::user(['email' => $typed]);
    app(Invitations::class)->invite($ws, $inviter, 'alissa@example.test', WorkspaceRole::Member);
    $url = null;
    Mail::assertQueued(InvitationMail::class, function (InvitationMail $m) use (&$url): bool {
        $url = $m->url;

        return true;
    });

    parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);
    $token = $query['invite'] ?? basename((string) parse_url((string) $url, PHP_URL_PATH));
    $this->actingAs($other, 'web')->get((string) $url);
    $this->actingAs($other, 'web')->post(route('invitations.accept', ['token' => $token]));

    expect($ws->fresh()->roleOf($other->fresh()))->toBeNull();
})->with('look-alikes');

it('never mails a password reset link to a look-alike address', function (string $typed) {
    Livewire::test(RequestPasswordReset::class)->fillForm(['email' => $typed])->call('request');

    Mail::assertNotQueued(ResetPasswordMail::class, fn (ResetPasswordMail $m): bool => $m->hasTo($typed));
})->with('look-alikes');

it('never gives staff rights to a look-alike account of the address the admin typed', function (string $squatted) {
    $this->owner->delete();
    $squatter = Fx::user(['email' => $squatted]);
    $this->actingAs(Fx::superAdmin(), 'web');
    WebProof::remember(); // staff changes ask Confirm it's you (Admin/AdminProofTest)
    Filament::setCurrentPanel('admin');

    Livewire::test(Staff::class)->callTableAction('addStaff', null, ['email' => 'alissa@example.test', 'staff_role_id' => StaffRole::query()->where('key', 'support')->value('id')]);

    expect($squatter->fresh()->staff_role_id)->toBeNull();
})->with('look-alikes');
