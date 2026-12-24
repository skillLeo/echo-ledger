<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Admin\Pages\UpgradeRequestsPage;
use App\Mail\DeletionScheduledMail;
use App\Mail\ExportReadyMail;
use App\Mail\InvitationMail;
use App\Mail\LoginAlertMail;
use App\Mail\PlanChangeMovedMail;
use App\Mail\UpgradeDecidedMail;
use App\Models\AuditEvent;
use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\AccountDeletion;
use App\Services\Accounts\Invitations;
use App\Services\Accounts\LoginAlerts;
use App\Services\SettingsRepository;
use App\Services\Staff\Customers;
use App\Support\MailDates;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Dates and times inside an email read as the person it is for reads them in the console: in Urdu, "24 دسمبر 2026"
 * with the digits 0–9, in English as before; in their time zone (the site's when they have none) and on their 12- or
 * 24-hour clock, with the zone named. The invitation, the new sign-in, the deletion, the export and the plan emails.
 */

uses(ApiClient::class);

beforeEach(function () {
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (Admin/AdminProofTest)
    Mail::fake();
    // 21:05 in Pakistan.
    $this->travelTo(Carbon::parse('2026-12-24 16:05:00', 'UTC'));
});

/** A person in Pakistan's time zone with [$language] and [$clock] chosen in the console. */
function mailDatesUser(?string $language, string $clock = '12h', array $attributes = []): User
{
    $user = Fx::user($attributes);
    $user->forceFill(['timezone' => 'Asia/Karachi', 'console_preferences' => ['shell' => array_filter(['app_language' => $language, 'clock' => $clock])]])->save();

    return $user->fresh();
}

it('writes a date and a time in the person\'s language, clock and time zone, the zone named', function (?string $language, string $clock, string $date, string $dateTime) {
    $user = mailDatesUser($language, $clock);
    $at = Carbon::parse('2026-12-24 16:05:00', 'UTC');

    expect(MailDates::date($at, $user))->toBe($date)
        ->and(MailDates::dateTime($at, $user))->toBe($dateTime);
})->with([
    'English' => ['en', '12h', 'Dec 24, 2026', 'Dec 24, 2026 at 9:05 PM PKT'],
    'English, 24-hour clock' => ['en', '24h', 'Dec 24, 2026', 'Dec 24, 2026 at 21:05 PKT'],
    'Urdu' => ['ur', '12h', '24 دسمبر 2026', '24 دسمبر 2026 · 9:05 شام PKT'],
    'Urdu, 24-hour clock' => ['ur', '24h', '24 دسمبر 2026', '24 دسمبر 2026 · 21:05 PKT'],
    'nothing chosen' => [null, '12h', 'Dec 24, 2026', 'Dec 24, 2026 at 9:05 PM PKT'],
]);

it('uses the site\'s time zone, named, for a person who has none', function () {
    $user = mailDatesUser('ur');
    $user->forceFill(['timezone' => null])->save();
    $zone = app(SettingsRepository::class)->displayTimezone();

    expect(MailDates::dateTime(now(), $user->fresh()))->toEndWith(' '.now()->setTimezone($zone)->format('T'))
        ->toContain(now()->setTimezone($zone)->format('i'));
});

it('dates the new sign-in, the deletion and the invitation in the person\'s language', function (string $language, string $date, string $when) {
    $user = mailDatesUser($language);

    app(LoginAlerts::class)->browserSignedIn($user, 'Safari on macOS', '203.0.113.9', 'PK');
    app(AccountDeletion::class)->schedule($user);
    app(Invitations::class)->invite(Workspace::query()->findOrFail($user->current_workspace_id), $user, 'nobody-yet@example.test', WorkspaceRole::Member);

    Mail::assertQueued(LoginAlertMail::class, fn (LoginAlertMail $mail): bool => $mail->when === $when);
    Mail::assertQueued(DeletionScheduledMail::class, fn (DeletionScheduledMail $mail): bool => $mail->date === $date);
    Mail::assertQueued(InvitationMail::class, fn (InvitationMail $mail): bool => $mail->hasTo('nobody-yet@example.test') && $mail->expires === $date);
    // The account's own record keeps its English date.
    expect(AuditEvent::query()->where('event', 'account_deletion_requested')->sole()->summary)->toContain('erased on Dec 31, 2026');
})->with([
    'Urdu' => ['ur', '31 دسمبر 2026', '24 دسمبر 2026 · 9:05 شام PKT'],
    'English' => ['en', 'Dec 31, 2026', 'Dec 24, 2026 at 9:05 PM PKT'],
]);

it('dates an invitation to an account in that person\'s language, not the inviter\'s', function () {
    $inviter = mailDatesUser('ur');
    mailDatesUser('en', attributes: ['email' => 'english@example.test']);

    app(Invitations::class)->invite(Workspace::query()->findOrFail($inviter->current_workspace_id), $inviter, 'english@example.test', WorkspaceRole::Member);

    Mail::assertQueued(InvitationMail::class, fn (InvitationMail $mail): bool => $mail->hasTo('english@example.test') && $mail->expires === 'Dec 31, 2026');
});

it('dates the export\'s end in the person\'s language and clock', function (string $language, string $clock, string $expires) {
    Fx::fakeRecordingsDisk();
    $user = mailDatesUser($language, $clock);

    $this->api(Fx::token(Fx::device($user)))->postJson('/api/account/export')->assertStatus(202);

    Mail::assertQueued(ExportReadyMail::class, fn (ExportReadyMail $mail): bool => $mail->expires === $expires);
    Fx::cleanupDisks();
})->with([
    'Urdu' => ['ur', '12h', '25 دسمبر 2026 · 9:05 شام PKT'],
    'Urdu, 24-hour clock' => ['ur', '24h', '25 دسمبر 2026 · 21:05 PKT'],
    'English' => ['en', '12h', 'Dec 25, 2026 at 9:05 PM PKT'],
]);

it('dates the plan emails in the person\'s language', function (string $language, string $starts, string $until, string $moved) {
    $person = mailDatesUser($language, attributes: ['email' => 'nida@example.test']);
    $workspace = Workspace::query()->findOrFail($person->current_workspace_id);
    $end = Carbon::parse('2027-01-04 07:00:00', 'UTC');
    $workspace->forceFill(['plan_id' => Plan::query()->where('key', 'business')->value('id'), 'plan_expires_at' => $end])->save();
    $request = UpgradeRequest::query()->findOrFail($this->api(Fx::token(Fx::device($person)))->postJson('/api/upgrade-requests', ['plan' => 'pro'])->assertCreated()->json('id'));

    $this->actingAs(Fx::superAdmin(), 'web');
    Filament::setCurrentPanel('admin');
    Livewire::test(UpgradeRequestsPage::class)
        ->callTableAction('approve', $request, data: ['plan' => 'pro', 'until' => '2027-02-04 07:00'])
        ->assertHasNoTableActionErrors();
    app(Customers::class)->changePlan($person, Plan::query()->where('key', 'business')->firstOrFail(), $end->copy()->addDays(14), Fx::superAdmin());

    // Approved in Admin › Upgrade requests, whose table loads only part of each person: the email still has their language.
    Mail::assertQueued(UpgradeDecidedMail::class, fn (UpgradeDecidedMail $mail): bool => $mail->startsOn === $starts && $mail->until === $until && $mail->locale === $language);
    Mail::assertQueued(PlanChangeMovedMail::class, fn (PlanChangeMovedMail $mail): bool => $mail->startsOn === $moved && $mail->locale === $language);
})->with([
    'Urdu' => ['ur', '4 جنوری 2027', '4 فروری 2027', '18 جنوری 2027'],
    'English' => ['en', 'Jan 4, 2027', 'Feb 4, 2027', 'Jan 18, 2027'],
]);

it('sends the security emails with English dates whatever the language setting holds', function (mixed $preferences) {
    $user = Fx::user();
    $user->forceFill(['timezone' => 'Asia/Karachi', 'console_preferences' => $preferences])->save();
    $user = $user->fresh();

    app(LoginAlerts::class)->browserSignedIn($user, 'Safari on macOS', '203.0.113.9', 'PK');
    app(AccountDeletion::class)->schedule($user);

    Mail::assertQueued(LoginAlertMail::class, fn (LoginAlertMail $mail): bool => $mail->when === 'Dec 24, 2026 at 9:05 PM PKT');
    Mail::assertQueued(DeletionScheduledMail::class, fn (DeletionScheduledMail $mail): bool => $mail->date === 'Dec 31, 2026');
})->with([
    'nothing chosen' => [null],
    'a language the server has no words for' => [['shell' => ['app_language' => 'fr', 'clock' => 'sundial']]],
    'a broken setting' => [['shell' => 'ur']],
]);
