<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Enums\SourceDevice;
use App\Mail\DeletionScheduledMail;
use App\Mail\LoginAlertMail;
use App\Services\Accounts\AccountDeletion;
use App\Services\Accounts\LoginAlerts;
use App\Services\SettingsRepository;
use App\Services\TranscriptExporter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Emails say their times in the zone of the person they go to, and exports and PDFs print theirs in the zone of the
 * person who asked (console, app or AI app), named; an account's own export in the account's. Else the site's.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-23 16:00:00', 'UTC'));
    app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
    Mail::fake();
    $this->person = Fx::user(['timezone' => 'America/New_York']);
    $this->call = Fx::session($this->person, null, ['title' => 'Summer call', 'source_app' => SourceApp::Zoom, 'source_device' => SourceDevice::Desktop,
        'started_at' => Carbon::parse('2026-07-01 16:00:00', 'UTC'), 'ended_at' => Carbon::parse('2026-07-01 16:30:00', 'UTC'), 'duration_ms' => 1_800_000]);
    $this->transcript = Fx::transcript($this->call, 'Assalam o alaikum, the proforma is ready.');
});

it('writes a sign-in alert\'s time in the person\'s zone, named', function () {
    app(LoginAlerts::class)->browserSignedIn($this->person, 'Chrome on Windows', '203.0.113.7', 'PK');
    Mail::assertQueued(LoginAlertMail::class, fn (LoginAlertMail $mail): bool => $mail->when === 'Dec 23, 2026 at 11:00 AM EST');

    // Someone with no zone of their own reads the site's.
    app(LoginAlerts::class)->browserSignedIn(Fx::user(), 'Chrome on Windows', '203.0.113.7', 'PK');
    Mail::assertQueued(LoginAlertMail::class, fn (LoginAlertMail $mail): bool => $mail->when === 'Dec 23, 2026 at 9:00 PM PKT');
});

it('dates the account deletion email in the person\'s own day', function () {
    // 03:00 UTC on 1 January is still 31 December in New York.
    $this->person->forceFill(['deletes_at' => Carbon::parse('2027-01-01 03:00:00', 'UTC')])->save();
    app(AccountDeletion::class)->schedule($this->person->fresh());

    Mail::assertQueued(DeletionScheduledMail::class, fn (DeletionScheduledMail $mail): bool => $mail->date === 'Dec 31, 2026');
});

it('prints an export\'s time in the zone of the person who asked for it, summer time included', function () {
    $md = fn (): string => app(TranscriptExporter::class)->export($this->transcript->fresh(), 'md')['body'];

    $this->actingAs($this->person, 'web');
    expect($md())->toContain('1 Jul 2026, 12:00 EDT');

    // From an app (its token's person), the same.
    $this->actingAs($this->person->fresh(), 'sanctum');
    expect($md())->toContain('1 Jul 2026, 12:00 EDT');

    // Nobody signed in (a shared link's visitor): the site's.
    app('auth')->forgetGuards();
    expect($md())->toContain('1 Jul 2026, 21:00 PKT');
});

it('prints an account\'s own export in the account\'s zone', function () {
    $body = app(TranscriptExporter::class)->export($this->transcript->fresh(), 'html', ['zone' => 'America/New_York'])['body'];

    expect($body)->toContain('1 Jul 2026, 12:00 EDT');
});
