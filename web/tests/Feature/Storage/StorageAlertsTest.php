<?php

declare(strict_types=1);

use App\Mail\StorageAlertMail;
use App\Models\User;
use App\Services\Accounts\EmailPreferences;
use App\Services\ActivityFeed;
use App\Services\SettingsRepository;
use App\Services\Storage\StorageAlerts;
use App\Services\Storage\StorageAlertSettings;
use App\Services\Storage\StorageReport;
use Filament\Facades\Filament;
use Illuminate\Mail\MailManager;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;
use Tests\Feature\Storage\Support\StorageFixtures as St;

require_once __DIR__.'/../../Support/alarm_mails.php';

/*
| STO-B (docs/PLAN_STORAGE.md §3): each level is told by push (the Activity item the apps turn into a notification) and
| by email no more than its counts, never in the quiet hours, and everything clears as soon as space is freed.
*/

uses(ApiClient::class);

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Filament::setCurrentPanel('app');
    Mail::fake();
});
afterEach(fn () => Fx::cleanupDisks());

/** A person with 100 MB of storage, [$usedMb] of it used. */
function stoPerson(int $usedMb): User
{
    $user = Fx::user();
    St::plan($user, 100 * St::MB);
    St::recording($user, $usedMb * St::MB);

    return $user->fresh();
}

function stoItem(User $user): ?DatabaseNotification
{
    return $user->notifications()->where('dedupe_key', 'storage_alert')->first();
}

/**
 * Runs the hourly job for [$hours] hours from [$start] (Pakistan time); returns the pushes and emails sent and the local
 * hours anything was sent at.
 *
 * @return array{push: int, email: int, hours: list<int>}
 */
function stoRunHourly(string $start, int $hours): array
{
    $sent = ['push' => 0, 'email' => 0, 'hours' => []];
    $at = Carbon::parse($start, 'Asia/Karachi');
    for ($i = 0; $i < $hours; $i++) {
        Carbon::setTestNow($at->copy()->addHours($i)->utc());
        $run = app(StorageAlerts::class)->run();
        $sent['push'] += $run['push'];
        $sent['email'] += $run['email'];
        if ($run['push'] + $run['email'] > 0) {
            $sent['hours'][] = (int) $at->copy()->addHours($i)->format('G');
        }
    }
    Carbon::setTestNow();

    return $sent;
}

it('sends each level no more than its counts over three days, outside the quiet hours', function (int $usedMb, string $level, int $pushes, int $emails) {
    $user = stoPerson($usedMb);

    $sent = stoRunHourly('2026-12-15 00:00', 72);

    expect($user->fresh()->alert_level)->toBe($level)
        ->and($sent['push'])->toBe($pushes)
        ->and($sent['email'])->toBe($emails)
        ->and((int) stoItem($user)->repeat_count)->toBe($pushes)
        ->and(stoItem($user)->data['viewData']['level'])->toBe($level)
        // Quiet hours 22:00 to 08:00, Pakistan time.
        ->and(collect($sent['hours'])->every(fn (int $h): bool => $h >= 8 && $h < 22))->toBeTrue();
    Mail::assertQueued(StorageAlertMail::class, $emails);
    Mail::assertQueued(StorageAlertMail::class, fn (StorageAlertMail $mail): bool => $mail->level === $level && $mail->hasTo($user->email));
})->with([
    'notice 80%: push once, email once' => [85, 'notice', 1, 1],
    'warning 90%: push once a day, email once' => [92, 'warning', 3, 1],
    'urgent 95%: push twice a day, email once a day' => [96, 'urgent', 6, 3],
    'full: push three times a day, email once a day' => [100, 'full', 9, 3],
]);

it('spreads a full account\'s three a day over morning, afternoon and evening', function () {
    stoPerson(100);

    $sent = stoRunHourly('2026-12-15 00:00', 24);

    // Separate emails and pushes go together in the first slot; the next two come later in the day.
    expect($sent['hours'])->toBe([8, 13, 18]);
});

it('sends nothing in the quiet hours, then at their end', function () {
    $user = stoPerson(85);

    $night = stoRunHourly('2026-12-15 22:00', 10);
    expect($night['push'] + $night['email'])->toBe(0)->and($user->fresh()->alert_level)->toBe('notice');

    $morning = stoRunHourly('2026-12-16 08:00', 1);
    expect($morning['push'])->toBe(1)->and($morning['email'])->toBe(1);
});

it('follows the admin\'s levels, counts and quiet hours', function () {
    app(SettingsRepository::class)->setMany([
        StorageAlertSettings::KEY_PERCENTS => ['notice' => 50, 'warning' => 60, 'urgent' => 70],
        StorageAlertSettings::KEY_COUNTS => ['notice' => ['push' => ['times' => 2, 'per' => 'day'], 'email' => ['times' => 0, 'per' => 'once']]],
        StorageAlertSettings::KEY_QUIET => ['on' => false],
    ]);
    $user = stoPerson(55);

    $sent = stoRunHourly('2026-12-15 00:00', 48);

    expect($user->fresh()->alert_level)->toBe('notice')->and($sent['push'])->toBe(4)->and($sent['email'])->toBe(0);
    Mail::assertNothingQueued();
});

it('clears the level, its item and what was sent as soon as space is freed, and tells a new fill again', function () {
    $user = stoPerson(70);
    $big = St::recording($user, 30 * St::MB);
    stoRunHourly('2026-12-15 09:00', 1);
    expect($user->fresh()->alert_level)->toBe('full')->and(stoItem($user)->resolved_at)->toBeNull();

    // Freed: deleted, then erased from Trash (Trash still counts until then).
    $big->delete();
    expect($user->fresh()->alert_level)->toBe('full');
    emptyUndoBin();

    $fresh = $user->fresh();
    expect($fresh->alert_level)->toBeNull()->and($fresh->alert_sent_at)->toBeNull()
        ->and(stoItem($user)->resolved_at)->not->toBeNull()->and(stoItem($user)->read_at)->not->toBeNull();

    // A level that only goes down takes the fuller level's item away too.
    St::recording($user, 26 * St::MB);
    stoRunHourly('2026-12-15 10:00', 1);
    expect($user->fresh()->alert_level)->toBe('urgent')->and(stoItem($user)->resolved_at)->toBeNull();
    Mail::assertQueued(StorageAlertMail::class, 2);
});

it('emails in the person\'s language with the admin\'s words, and only when they want usage emails', function () {
    $urdu = stoPerson(96);
    $urdu->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    $quiet = stoPerson(96);
    EmailPreferences::set($quiet, EmailPreferences::USAGE, false);
    app(SettingsRepository::class)->set(StorageAlertSettings::KEY_TEMPLATES, ['en' => ['urgent' => ['subject' => 'Almost out of room: {used} of {total}']]]);
    $english = stoPerson(96);

    stoRunHourly('2026-12-15 09:00', 1);

    Mail::assertQueued(StorageAlertMail::class, fn (StorageAlertMail $m): bool => $m->hasTo($urdu->email) && $m->language === 'ur'
        && $m->subjectText === 'اسٹوریج تقریباً بھر چکی ہے' && $m->locale === 'ur');
    Mail::assertQueued(StorageAlertMail::class, fn (StorageAlertMail $m): bool => $m->hasTo($english->email) && $m->subjectText === 'Almost out of room: 96 MB of 100 MB');
    Mail::assertNotQueued(StorageAlertMail::class, fn (StorageAlertMail $m): bool => $m->hasTo($quiet->email));
    // The push goes to everyone.
    expect(stoItem($quiet))->not->toBeNull();
});

it('renders each level\'s email with the bar, what happens next and both buttons, in English and Urdu', function (string $level, int $usedMb) {
    foreach (['en', 'ur'] as $language) {
        $user = stoPerson($usedMb);
        $user->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
        $html = app(StorageAlerts::class)->mail($user, $level, $usedMb * St::MB, 100 * St::MB)->render();

        // Where to turn these emails off, by the names on the Urdu menu.
        expect($html)->not->toContain('سیٹنگز ›')->not->toContain('› نوٹیفیکیشنز');
        expect($html)->toContain('data-storage-bar')
            ->and($html)->toContain('/app/settings/storage')
            ->and($html)->toContain('/app/settings/plan')
            ->and($html)->toContain($language === 'ur' ? 'جگہ خالی کریں' : 'Free up space')
            ->and($html)->toContain($language === 'ur' ? 'dir="rtl"' : 'Get more storage')
            ->and($html)->not->toContain('{used}');
    }
})->with([['notice', 85], ['warning', 92], ['urgent', 96], ['full', 100]]);

it('keeps the sizes of an Urdu email in their own direction, and names its footer\'s pages in Urdu', function () {
    $user = stoPerson(96);
    $user->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    $mail = app(StorageAlerts::class)->mail($user, 'urgent', 96 * St::MB, 100 * St::MB);
    $html = $mail->render();

    // First Strong Isolate … Pop Directional Isolate: "96 MB" reads as written inside the Urdu sentence, not "MB 96".
    expect($mail->intro)->toContain("\u{2068}96 MB\u{2069}")->toContain("\u{2068}100 MB\u{2069}")
        ->and($mail->usedLine)->toContain("\u{2068}96 MB\u{2069}")->not->toContain("\u{2068}\u{2068}")
        ->and($html)->toContain('>رازداری</a>')->toContain('>شرائط</a>')->not->toContain('>Privacy</a>')
        // The footer line runs right to left too: the name first, on the right, then the two pages.
        ->and($html)->toMatch('/<span dir="rtl"[^>]*>EchoLedger · <a [^>]*>رازداری<\/a> · <a [^>]*>شرائط<\/a><\/span>/u');

    $english = stoPerson(96);
    $mail = app(StorageAlerts::class)->mail($english, 'urgent', 96 * St::MB, 100 * St::MB);
    expect($mail->intro)->toContain(' 96 MB of 100 MB')->not->toContain("\u{2068}")
        ->and($mail->render())->toContain('>Privacy</a>')->toContain('>Terms</a>')->not->toContain('dir="rtl"');
});

it('shows the storage item in Activity with its level and the storage page to open', function () {
    $user = stoPerson(100);
    stoRunHourly('2026-12-15 09:00', 1);

    $item = collect($this->api(Fx::token(Fx::device($user)))->getJson('/api/activity')->assertOk()->json('data'))->firstWhere('kind', ActivityFeed::STORAGE_ALERT);
    expect($item)->not->toBeNull()->and($item['level'])->toBe('full')->and($item['title'])->toBe('Storage full')->and($item['read'])->toBeFalse();
});

it('sends the super admins one mail when the server disk passes the alert, and one when there is room again', function () {
    Mail::swap(new MailManager(app()));
    $admin = Fx::superAdmin();
    $percent = (int) floor((float) app(StorageReport::class)->disk()['percent']);
    // The disk stays as it is and its limit moves: [$points] is how far the disk is over the limit.
    $run = function (int $points) use ($percent): int {
        app(SettingsRepository::class)->set(StorageAlertSettings::KEY_DISK_PERCENT, $percent - $points);
        app(StorageAlerts::class)->checkDisk();
        $this->travel(1)->days();

        return count(alarmMails());
    };

    expect($run(-2))->toBe(0)->and($run(1))->toBe(1)->and($run(9))->toBe(1)
        // At the limit it does not go to and fro: it is over 5 points under it.
        ->and($run(-1))->toBe(1)->and($run(0))->toBe(1)->and($run(-7))->toBe(2)->and($run(-9))->toBe(2);
    expectThreeLines(alarmMails()[0]);
    expectThreeLines(alarmMails()[1]);
    expect(alarmMails()[0]['to'])->toBe($admin->email)->and(alarmMails()[0]['lines'][0])->toBe("What is broken: The disk of the server is {$percent}% full.");
});
