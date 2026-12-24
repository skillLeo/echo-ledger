<?php

declare(strict_types=1);

use App\Filament\Pages\Security;
use App\Filament\Support\SettingsContext;
use App\Models\AuditEvent;
use App\Models\User;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Settings › Sign-in & security as it reads at launch. The password's row says what it does, Change (Not set without
 * one), as the apps' row does, so it never sits empty beside Two-step sign-in's On or Off. Sign-in activity: each event once, its name (a badge, in the
 * console's language) with under it only what the name doesn't already say (the device, the recording, the address:
 * the person's own words, in their own direction), when it was in the reader's order, who did it (a sign-in to the
 * console was the console, not EchoLedger) and, on a wide screen only, who did it and the IP address, so a phone shows
 * the time and the event without a sideways scroll.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->owner = Fx::user(['name' => 'Saif Hassam', 'email' => 'saif@example.com']);
    Carbon::setTestNow(Carbon::parse('2026-12-22 10:32:00', 'UTC'));
});

/** The activity page in the new console, in [$language], its words without the isolates around a value. */
function signInActivity(object $test, string $language = 'en'): string
{
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $test->owner->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $html = (string) $test->actingAs($test->owner->fresh(), 'web')->get('/app/settings/security/activity')->assertOk()->getContent();

    return str_replace(["\u{2068}", "\u{2069}"], '', html_entity_decode($html, ENT_QUOTES));
}

/** An audit event of the owner's, written as the log writes it. */
function signInEvent(User $user, string $event, string $actor, string $summary, int $minutesAgo): AuditEvent
{
    $row = AuditEvent::query()->create(['user_id' => $user->id, 'event' => $event, 'actor' => $actor, 'summary' => $summary, 'ip' => '127.0.0.1']);
    $row->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

    return $row;
}

/** "Dec 22, 2026 · 10:22 AM" as the page writes it: the day and the time each kept whole, a line may break at the dot. */
function signInDay(string $day, string $time): string
{
    return str_replace(' ', "\u{00A0}", $day).' · '.str_replace(' ', "\u{00A0}", $time);
}

/**
 * The table's rows as shown: each cell's words, by its column.
 *
 * @return list<array<string, string>>
 */
function signInRows(string $html): array
{
    preg_match_all('~<tr[^>]*class="[^"]*fi-ta-row[^"]*".*?</tr>~s', $html, $rows);

    return array_map(function (string $row): array {
        preg_match_all('~<td[^>]*class="[^"]*fi-ta-cell-([a-z-]+)[^"]*"[^>]*>(.*?)</td>~s', $row, $cells, PREG_SET_ORDER);
        $out = [];
        foreach ($cells as [, $column, $cell]) {
            // Only the markup's own white space is folded, so a no-break space the page means is still seen.
            $out[$column] = trim((string) preg_replace('/[ \t\r\n]+/', ' ', strip_tags($cell)));
        }

        return $out;
    }, $rows[0]);
}

it('says each event once: its name, and under it only what the name does not already say', function () {
    signInEvent($this->owner, 'login', 'system', 'Signed in', 30);
    signInEvent($this->owner, 'device_paired', 'system', 'Device signed in with a code: Galaxy S25 Ultra', 20);
    signInEvent($this->owner, 'share_created', 'web', 'Share link made for Acme kickoff', 10);
    $html = signInActivity($this);

    expect(signInRows($html))->toBe([
        ['created-at' => signInDay('Dec 22, 2026', '10:22 AM'), 'event' => 'Share link made Acme kickoff', 'actor' => 'Console', 'ip' => '127.0.0.1'],
        ['created-at' => signInDay('Dec 22, 2026', '10:12 AM'), 'event' => 'Device signed in with a code Galaxy S25 Ultra', 'actor' => 'EchoLedger', 'ip' => '127.0.0.1'],
        // A sign-in to the console is written before the browser holds the person, so its actor reads as the system:
        // it was the console.
        ['created-at' => signInDay('Dec 22, 2026', '10:02 AM'), 'event' => 'Signed in', 'actor' => 'Console', 'ip' => '127.0.0.1'],
    ])
        // No second column saying it again.
        ->and($html)->not->toContain('fi-ta-header-cell-summary')->not->toContain('Device signed in with a code: Galaxy S25 Ultra')->not->toContain('Share link made for')
        // The person's own words (a device's name, a recording's title) keep their own direction.
        ->and($html)->toContain('<bdi>Galaxy S25 Ultra</bdi>');
});

it('says Console only for a failed sign-in to the console, not for one in the apps', function () {
    signInEvent($this->owner, 'login_failed', 'system', 'Sign-in failed for saif@example.com', 30);
    signInEvent($this->owner, 'login_failed', 'system', 'Sign-in with a passkey failed', 25);
    // A wrong password in the desktop or phone app: written with nobody signed in yet, as the console's are, but not the console.
    $this->postJson('/api/auth/password', ['email' => 'saif@example.com', 'password' => 'not-the-password-1', 'name' => 'S25 Ultra', 'platform' => 'android'])
        ->assertStatus(422);

    expect(array_column(signInRows(signInActivity($this)), 'actor'))->toBe(['EchoLedger', 'Console', 'Console']);
});

it('names the app that connected and the device that signed in with a code, not EchoLedger', function () {
    Fx::device($this->owner, ['name' => 'Galaxy S25 Ultra']); // logged as it happens: Device signed in with a code
    $connected = signInEvent($this->owner, 'connector_connected', 'system', 'Claude connected to read your recordings', 0);
    $connected->forceFill(['meta' => ['client' => 'Claude', 'client_id' => 'client-1']])->save();

    expect(array_column(signInRows(signInActivity($this)), 'actor', 'event'))->toBe([
        'App connected Claude connected to read your recordings' => 'Claude',
        'Device signed in with a code Galaxy S25 Ultra' => 'Galaxy S25 Ultra',
    ]);
});

it('says it in Urdu: the event\'s name, the day in Urdu order and the console', function () {
    signInEvent($this->owner, 'login', 'system', 'Signed in', 30);
    signInEvent($this->owner, 'device_paired', 'system', 'Device signed in with a code: Galaxy S25 Ultra', 20);
    $html = signInActivity($this, 'ur');

    expect(signInRows($html))->toBe([
        ['created-at' => signInDay('22 دسمبر 2026', 'صبح 10:12'), 'event' => 'ڈیوائس کوڈ سے سائن اِن ہوئی Galaxy S25 Ultra', 'actor' => 'EchoLedger', 'ip' => '127.0.0.1'],
        ['created-at' => signInDay('22 دسمبر 2026', 'صبح 10:02'), 'event' => 'سائن اِن', 'actor' => 'کنسول', 'ip' => '127.0.0.1'],
    ])
        ->and($html)->not->toContain('Signed in')->not->toContain('Device signed in with a code');
});

it('keeps under the name only what a line says beyond it, also when the line says the name in other words', function (string $event, string $summary, ?string $details) {
    expect(Security::details(signInEvent($this->owner, $event, 'system', $summary, 1)))->toBe($details);
})->with([
    'a sign-in on a device' => ['device_signed_in', 'Signed in on Work laptop (Windows) with a password', 'Work laptop (Windows) with a password'],
    'an export, its format as the export menu writes it' => ['transcript_exported', 'Transcript exported as pdf', 'PDF'],
    'an app sign-in that failed' => ['login_failed', 'App sign-in failed for saif@example.com', 'saif@example.com'],
    'a Google sign-in not confirmed' => ['login_failed', 'Google sign-in not confirmed for saif@example.com', 'saif@example.com'],
    'an upgrade asked for' => ['upgrade_requested', 'Asked for the Pro plan (EL-ABC123)', 'Pro plan (EL-ABC123)'],
    'a receipt sent' => ['upgrade_paid', 'Receipt sent for Pro (EL-ABC123)', 'Pro (EL-ABC123)'],
    'a new receipt asked for by staff' => ['upgrade_receipt_requested', 'New receipt asked for EL-ABC123 of saif@example.com', 'EL-ABC123 of saif@example.com'],
    // As before: the name and what follows it, the name alone, and a line in other words with nothing to take off.
    'a device by its name' => ['device_paired', 'Device signed in with a code: Galaxy S25 Ultra', 'Galaxy S25 Ultra'],
    'a failed sign-in to the console' => ['login_failed', 'Sign-in failed for saif@example.com', 'saif@example.com'],
    'a sign-in' => ['login', 'Signed in', null],
    'a connected app' => ['connector_tool_call', 'Claude used search', 'Claude used search'],
]);

it('shows who did it and the IP address on a wide screen only, so a phone has the time and the event side by side', function () {
    signInEvent($this->owner, 'login', 'web', 'Signed in', 5);
    $html = signInActivity($this);

    foreach (['actor', 'ip'] as $column) {
        expect($html)->toMatch('~<th[^>]*class="[^"]*fi-ta-header-cell-'.$column.'\b[^"]*\bmd:fi-visible~')
            ->toMatch('~<td[^>]*class="[^"]*fi-ta-cell-'.$column.'\b[^"]*\bmd:fi-visible~');
    }
    foreach (['created-at', 'event'] as $column) {
        expect($html)->not->toMatch('~<th[^>]*class="[^"]*fi-ta-header-cell-'.$column.'\b[^"]*fi-visible~');
    }
    // And the two take a second line there rather than push the table past the screen's edge: the day wraps, and so
    // does the event's name (a badge, cut short elsewhere).
    $theme = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));
    expect($html)->toMatch('~class="[^"]*\bel-sign-in-activity\b~')
        ->toMatch('~<td[^>]*class="fi-ta-cell fi-ta-cell-created-at[^"]*"[^>]*>\s*<div\s+class="fi-ta-col"\s*>\s*<div class="fi-ta-text[^"]*\bfi-wrapped\b~')
        ->and($theme)->toContain("@media (max-width: 639.98px) {\n    .el-sign-in-activity .fi-ta-cell-event .fi-badge {\n        overflow: visible;\n        white-space: normal;");
});

it('says Change on the password\'s row, as the apps do, and Not set without a password, in English and Urdu', function (string $language, string $change, string $notSet) {
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->owner->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    $row = function (): string {
        app('auth')->forgetGuards();
        SettingsContext::forget();
        $html = (string) $this->actingAs($this->owner->fresh(), 'web')->get('/app/settings/security')->assertOk()->getContent();

        return preg_match('~<button[^>]*id="setting-security.password".*?</button>~s', $html, $m) === 1 ? trim((string) preg_replace('/\s+/u', ' ', strip_tags($m[0]))) : '';
    };

    expect($row())->toEndWith($change);
    // An account made with Google has no password of its own.
    $this->owner->forceFill(['has_password' => false])->save();
    expect($row())->toEndWith($notSet);
})->with([['en', 'Password Change', 'Password Not set'], ['ur', 'پاس ورڈ بدلیں', 'پاس ورڈ نہیں رکھا']]);
