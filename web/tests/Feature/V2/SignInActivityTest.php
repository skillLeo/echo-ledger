<?php

declare(strict_types=1);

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
            $out[$column] = trim((string) preg_replace('/\s+/u', ' ', strip_tags($cell)));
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
        ['created-at' => 'Dec 22, 2026 · 10:22 AM', 'event' => 'Share link made Acme kickoff', 'actor' => 'Console', 'ip' => '127.0.0.1'],
        ['created-at' => 'Dec 22, 2026 · 10:12 AM', 'event' => 'Device signed in with a code Galaxy S25 Ultra', 'actor' => 'EchoLedger', 'ip' => '127.0.0.1'],
        // A sign-in to the console is written before the browser holds the person, so its actor reads as the system:
        // it was the console.
        ['created-at' => 'Dec 22, 2026 · 10:02 AM', 'event' => 'Signed in', 'actor' => 'Console', 'ip' => '127.0.0.1'],
    ])
        // No second column saying it again.
        ->and($html)->not->toContain('fi-ta-header-cell-summary')->not->toContain('Device signed in with a code: Galaxy S25 Ultra')->not->toContain('Share link made for')
        // The person's own words (a device's name, a recording's title) keep their own direction.
        ->and($html)->toContain('<bdi>Galaxy S25 Ultra</bdi>');
});

it('says it in Urdu: the event\'s name, the day in Urdu order and the console', function () {
    signInEvent($this->owner, 'login', 'system', 'Signed in', 30);
    signInEvent($this->owner, 'device_paired', 'system', 'Device signed in with a code: Galaxy S25 Ultra', 20);
    $html = signInActivity($this, 'ur');

    expect(signInRows($html))->toBe([
        ['created-at' => '22 دسمبر 2026 · 10:12 صبح', 'event' => 'ڈیوائس کوڈ سے سائن اِن ہوئی Galaxy S25 Ultra', 'actor' => 'EchoLedger', 'ip' => '127.0.0.1'],
        ['created-at' => '22 دسمبر 2026 · 10:02 صبح', 'event' => 'سائن اِن', 'actor' => 'کنسول', 'ip' => '127.0.0.1'],
    ])
        ->and($html)->not->toContain('Signed in')->not->toContain('Device signed in with a code');
});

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
