<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Staff;
use App\Filament\Auth\Login;
use App\Filament\Auth\RequestPasswordReset;
use App\Mail\EmailCodeMail;
use App\Mail\ResetPasswordMail;
use App\Models\CaptureSession;
use App\Models\SentItem;
use App\Models\StaffRole;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use App\Services\Accounts\Invitations;
use App\Services\Accounts\SignUp;
use App\Services\Accounts\WebProof;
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
| An address picks an account only when it is that account's stored address (letters A to Z in either case count as
| the same). The production database compares text without accents or case, so these tests compare that way too.
*/

/** On SQLite, the database's comparison as production's: case and accents ignored, ß as ss. */
function foldingComparison(bool $on): void
{
    if (DB::connection()->getDriverName() !== 'sqlite') {
        return; // MariaDB and MySQL compare this way already.
    }
    $fold = static fn (string $s): string => mb_strtolower((string) preg_replace('/\p{Mn}/u', '', (string) Normalizer::normalize(str_replace('ß', 'ss', $s), Normalizer::FORM_D)));
    DB::connection()->getPdo()->sqliteCreateCollation('BINARY', $on ? static fn (string $a, string $b): int => strcmp($fold($a), $fold($b)) : static fn (string $a, string $b): int => strcmp($a, $b));
    // LOWER() too, for a query that compares LOWER(email): SQLite's own folds A to Z only, as the one put back does.
    DB::connection()->getPdo()->sqliteCreateFunction('LOWER', $on ? static fn (?string $s): ?string => $s === null ? null : $fold($s) : static fn (?string $s): ?string => $s === null ? null : strtolower($s), 1);
}

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Mail::fake();
    $this->owner = Fx::user(['email' => 'owner@gmail.com', 'password' => 'a-good-password-42']);
    app(SettingsRepository::class)->set('signup.mode', SignUp::ANYONE);
    if (DB::connection()->getDriverName() === 'sqlite') {
        // An index lookup would compare byte by byte: without it every comparison is the folding one (rolled back after).
        DB::statement('DROP INDEX IF EXISTS users_email_unique');
        DB::statement('DROP INDEX IF EXISTS workspace_invitations_email_index');
    }
    foldingComparison(true);
});

afterEach(fn () => foldingComparison(false));

it('compares like production here: another spelling finds the account in the database', function () {
    expect(User::query()->where('email', 'owner@gmäil.com')->exists())->toBeTrue()
        ->and(User::byEmail('owner@gmäil.com'))->toBeNull()
        ->and(User::byEmail('Owner@Gmail.com')?->id)->toBe($this->owner->id);
});

it('sends no sign-in code for another spelling of an account\'s address, and none to it', function () {
    $this->postJson('/api/auth/start', ['email' => 'owner@gmäil.com'])->assertStatus(422)->assertJsonPath('code', 'email_not_allowed');
    $this->postJson('/api/auth/code', ['email' => 'owner@gmäil.com'])->assertStatus(422)->assertJsonPath('code', 'email_not_allowed');

    Mail::assertNotQueued(EmailCodeMail::class);
});

it('mails an account\'s code to its stored address, and signs in with it', function () {
    $this->postJson('/api/auth/code', ['email' => 'OWNER@gmail.com'])->assertStatus(202);
    $emailed = null;
    Mail::assertQueued(EmailCodeMail::class, function (EmailCodeMail $m) use (&$emailed): bool {
        $emailed = $m->code;

        return $m->hasTo('owner@gmail.com');
    });

    $this->postJson('/api/auth/code/verify', ['email' => 'owner@gmail.com', 'code' => $emailed, 'name' => 'Phone', 'platform' => 'android'])
        ->assertCreated()->assertJsonStructure(['token']);
});

it('signs no one in with the account\'s password under another spelling', function () {
    $this->postJson('/api/auth/password', ['email' => 'owner@gmäil.com', 'password' => 'a-good-password-42', 'name' => 'Phone', 'platform' => 'android'])
        ->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');

    Livewire::test(Login::class)->fillForm(['email' => 'owner@gmäil.com', 'password' => 'a-good-password-42'])->call('authenticate');
    $this->assertGuest('web');
});

it('takes another spelling at the console\'s first step as an address that cannot be used', function () {
    Livewire::test(Login::class)->fillForm(['email' => 'owner@gmäil.com'])->call('authenticate')->assertHasErrors(['data.email']);

    Mail::assertNotQueued(EmailCodeMail::class);
    $this->assertGuest('web');
});

it('neither links nor makes an account for a Google address spelled like an account\'s', function () {
    fakeGoogle(id: 'google-sub-9', email: 'owner@gmäil.com');

    $this->get('/auth/google/callback')->assertStatus(422)->assertSee('This address cannot be used');
    $this->assertGuest('web');
    expect($this->owner->fresh()->google_id)->toBeNull()->and(User::query()->count())->toBe(1);
});

it('sends a new-password link only for the account\'s own address', function () {
    Livewire::test(RequestPasswordReset::class)->fillForm(['email' => 'owner@gmäil.com'])->call('request');
    Mail::assertNotQueued(ResetPasswordMail::class);

    Livewire::test(RequestPasswordReset::class)->fillForm(['email' => 'owner@gmail.com'])->call('request');
    Mail::assertQueued(ResetPasswordMail::class, fn (ResetPasswordMail $m): bool => $m->hasTo('owner@gmail.com'));
});

it('lets an invitation count only for its own address', function () {
    $invitation = WorkspaceInvitation::query()->create([
        'workspace_id' => $this->owner->current_workspace_id, 'email' => 'guest@gmail.com', 'role' => 'member',
        'token_hash' => hash('sha256', 'invite-token'), 'invited_by' => $this->owner->id, 'expires_at' => now()->addDays(7),
    ]);

    expect(app(Invitations::class)->pendingFor('guest@gmäil.com'))->toBeNull()
        ->and(app(Invitations::class)->pendingFor('guest@gmail.com')?->id)->toBe($invitation->id);
});

it('gives staff rights only to the account whose address the admin typed', function () {
    $this->actingAs(Fx::superAdmin(), 'web');
    WebProof::remember(); // staff changes ask Confirm it's you (Admin/AdminProofTest)
    Filament::setCurrentPanel('admin');
    $support = StaffRole::query()->where('key', 'support')->firstOrFail();

    Livewire::test(Staff::class)->callTableAction('addStaff', null, ['email' => 'owner@gmäil.com', 'staff_role_id' => $support->id]);
    expect($this->owner->fresh()->staff_role_id)->toBeNull();

    Livewire::test(Staff::class)->callTableAction('addStaff', null, ['email' => 'Owner@gmail.com', 'staff_role_id' => $support->id]);
    expect($this->owner->fresh()->staff_role_id)->toBe($support->id);
});

it('sends a recording only to the account whose address was typed', function () {
    $other = Fx::user(['email' => 'guest@gmäil.com', 'email_verified_at' => now()]);
    $session = CaptureSession::acrossPeople()->create([
        'workspace_id' => $this->owner->current_workspace_id, 'user_id' => $this->owner->id, 'client_ref' => (string) Str::uuid(),
        'source_device' => 'phone', 'source_app' => 'phone_call', 'title' => 'A call', 'started_at' => now(), 'status' => 'completed',
    ]);

    app(Teammates::class)->send($this->owner, $session, ['guest@gmail.com'], null);
    expect(SentItem::query()->where('to_user_id', $other->id)->exists())->toBeFalse();

    // Its own address still reaches it (SQLite's comparison again: the folding LOWER() above folds one side only).
    foldingComparison(false);
    app(Teammates::class)->send($this->owner, $session, ['Guest@gmäil.com'], null);
    expect(SentItem::query()->where('to_user_id', $other->id)->exists())->toBeTrue();
});
