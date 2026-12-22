<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Filament\Auth\Login;
use App\Mail\EmailCodeMail;
use App\Models\CaptureSession;
use App\Models\EmailCode;
use App\Models\SentItem;
use App\Models\User;
use App\Services\Accounts\EmailChange;
use App\Services\Accounts\EmailCodes;
use App\Services\Accounts\SignInGuard;
use App\Services\Accounts\SignUp;
use App\Services\SettingsRepository;
use App\Services\Sharing\Teammates;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/account_helpers.php';

/*
| One spelling per address (EmailAddress): a domain beyond A to Z is saved and looked up in ASCII, a new account's
| address has only ASCII before the @, and codes and the sign-in lock are kept under the account's stored address.
| Here the database compares as production's does (ExactEmailTest's foldingComparison(): accents and case ignored).
*/

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Mail::fake();
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    if (DB::connection()->getDriverName() === 'sqlite') {
        DB::statement('DROP INDEX IF EXISTS users_email_unique');
        DB::statement('DROP INDEX IF EXISTS email_codes_email_index');
    }
    foldingComparison(true);
    $this->owner = Fx::user(['email' => 'owner@gmail.com', 'password' => 'a-good-password-42']);
});

afterEach(fn () => foldingComparison(false));

/** The code last mailed to exactly [$email]. */
function codeMailedTo(string $email): ?string
{
    return Mail::queued(EmailCodeMail::class, fn (EmailCodeMail $m): bool => $m->hasTo($email))->last()?->code;
}

it('keeps a domain beyond A to Z in ASCII, and finds the account by either spelling of it', function () {
    $ana = Fx::user(['email' => 'ana@exämple.test', 'password' => 'a-good-password-42']);

    expect($ana->fresh()->email)->toBe('ana@xn--exmple-cua.test')
        ->and(User::byEmail('Ana@Exämple.test')?->id)->toBe($ana->id)
        ->and(User::byEmail('ana@xn--exmple-cua.test')?->id)->toBe($ana->id);

    $this->postJson('/api/auth/code', ['email' => 'ana@exämple.test'])->assertStatus(202);
    expect(codeMailedTo('ana@xn--exmple-cua.test'))->not->toBeNull();

    Livewire::test(Login::class)->fillForm(['email' => 'ana@exämple.test'])->call('authenticate')
        ->fillForm(['password' => 'a-good-password-42'])->call('authenticate');
    $this->assertAuthenticatedAs($ana, 'web');
});

it('takes an address whose domain only looks like an account\'s for its own, never for that account', function () {
    $this->postJson('/api/auth/code', ['email' => 'owner@gmäil.com'])->assertStatus(202);

    expect(codeMailedTo('owner@xn--gmil-moa.com'))->not->toBeNull()
        ->and(codeMailedTo('owner@gmail.com'))->toBeNull()
        ->and(EmailCode::query()->latest('id')->value('purpose'))->toBe('sign_up');
});

it('refuses a new account whose address has letters beyond A to Z before the @', function () {
    $this->postJson('/api/auth/code', ['email' => 'zoë@example.test'])->assertStatus(422)->assertJsonPath('code', 'email_not_allowed');

    fakeGoogle(id: 'google-sub-zoe', email: 'zoë@example.test');
    $this->get('/auth/google/callback');

    Mail::assertNotQueued(EmailCodeMail::class);
    expect(User::query()->where('email', 'zoë@example.test')->get()->contains(fn (User $u): bool => $u->email === 'zoë@example.test'))->toBeFalse();
});

it('leaves an account\'s code alone when another spelling is tried with wrong codes', function () {
    $this->postJson('/api/auth/code', ['email' => 'owner@gmail.com'])->assertStatus(202);
    $code = codeMailedTo('owner@gmail.com');

    foreach (range(1, EmailCodes::MAX_ATTEMPTS) as $_) {
        expect(fn () => app(EmailCodes::class)->check('ówner@gmail.com', '000000'))->toThrow(ApiError::class);
        $this->postJson('/api/auth/code/verify', ['email' => 'ówner@gmail.com', 'code' => '000000', 'name' => 'Phone', 'platform' => 'android'])->assertStatus(422);
    }

    $this->postJson('/api/auth/code/verify', ['email' => 'owner@gmail.com', 'code' => $code, 'name' => 'Phone', 'platform' => 'android'])
        ->assertCreated()->assertJsonStructure(['token']);
});

it('counts failed sign-ins under the account\'s stored address, whatever the spelling', function () {
    $guard = app(SignInGuard::class);
    foreach (range(1, SignInGuard::MAX_FAILURES) as $_) {
        $guard->fail('ówner@gmail.com', $this->owner->id);
    }

    expect($guard->lockedFor('owner@gmail.com'))->toBeGreaterThan(0);
});

// The database's own comparison is needed to show this one (MariaDB): SQLite's LOWER() IN (…) compares byte by byte.
it('sends a recording only to the account whose address was typed', function () {
    $other = Fx::user(['email' => 'bób@gmail.com', 'email_verified_at' => now()]);
    $session = CaptureSession::acrossPeople()->create([
        'workspace_id' => $this->owner->current_workspace_id, 'user_id' => $this->owner->id, 'client_ref' => (string) Str::uuid(),
        'source_device' => 'phone', 'source_app' => 'phone_call', 'title' => 'A call', 'started_at' => now(), 'status' => 'completed',
    ]);

    app(Teammates::class)->send($this->owner, $session, ['bob@gmail.com'], null);

    expect(SentItem::query()->where('to_user_id', $other->id)->exists())->toBeFalse();
});

it('keeps an address reserved for a restore window under either spelling of its domain', function () {
    $this->owner->forceFill(['email_restore_address' => 'old@exämple.test', 'email_restore_until' => now()->addDay()])->saveQuietly();

    expect(EmailChange::isReserved('old@xn--exmple-cua.test'))->toBeTrue()
        ->and(EmailChange::isReserved('Old@Exämple.test'))->toBeTrue()
        ->and(EmailChange::isReserved('new@exämple.test'))->toBeFalse();
});
