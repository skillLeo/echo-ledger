<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\Plan;
use App\Models\User;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\RetentionPolicy;
use App\Services\SettingsRepository;
use App\Services\Usage\StreamingGrants;
use App\Services\Usage\StreamingStarts;
use App\Services\Usage\SttGrants;
use App\Services\Workspaces\CurrentWorkspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Feature tests boot the Laravel app and get a fresh in-memory schema per test.
uses(TestCase::class, RefreshDatabase::class)->in('Feature');

// Unit tests are plain and fast (pure classes); they do not boot the framework.

/**
 * Retention as it ran before STO-A, for the tests of its rules: the run moves for real (no dry run) and moves whole
 * recordings (everyone's What to delete is Everything), and every owner was already told (retentionAlreadyWarned).
 */
function retentionMovesEverything(): void
{
    app(SettingsRepository::class)->set('retention.dry_run', false);
    User::query()->update(['retention_scope' => 'all']);
    retentionAlreadyWarned();
}

/**
 * Since STO-A nothing moves to Trash unless its owner was told 3 days before. For the tests of the rules (not of the
 * warning): every recording not warned yet (or whose warning no longer counts) counts as warned exactly that long ago.
 */
function retentionAlreadyWarned(): void
{
    CaptureSession::query()->withoutGlobalScopes()
        ->where(fn ($q) => $q->whereNull('retention_warned_at')->orWhere('retention_warned_at', '<=', now()->subDays(RetentionPolicy::WARNING_LASTS_DAYS)))
        ->update(['retention_warned_at' => now()->subDays(RetentionPolicy::WARN_DAYS)]);
}

/**
 * Ends the undo bin (B17; 7 days since STO-A) for everything deleted so far and erases it, as the daily retention run would.
 */
function emptyUndoBin(): void
{
    CaptureSession::onlyTrashed()->whereNull('media_erased_at')
        ->update(['deleted_at' => now()->subHours(CaptureSession::BIN_HOURS + 1)]);
    app(RetentionPolicy::class)->emptyBin();
}

/** [$sql] without its name quotes, for a test that watches the queries: SQLite writes "users", MariaDB `users`. */
function plainSql(string $sql): string
{
    return str_replace(['"', '`'], '', $sql);
}

/**
 * Whether these tests run on SQLite in memory (every normal run); the MariaDB tests (.github/workflows/web-mariadb.yml)
 * run them on the live site's database.
 */
function onSqlite(): bool
{
    return DB::connection()->getDriverName() === 'sqlite';
}

const SAVED_PAGES_ON_SQLITE = 'the saved pages hold row numbers counted from 1, and colours made from them; MariaDB never gives a used number out again';

/**
 * Reads the database as it is, across workspaces (B20): test code that checks what is stored must not be narrowed
 * by the workspace of whoever the last request authenticated.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function unscoped(Closure $callback): mixed
{
    return CurrentWorkspace::bypass($callback);
}

/** Takes away every workspace membership: a signed-in account that is neither a super admin nor a member (B20). */
function withoutWorkspace(User $user): User
{
    $user->workspaces()->detach();
    $user->forceFill(['current_workspace_id' => null])->save();

    return $user;
}

/**
 * A paid AssemblyAI account's new live sessions a minute (200), for tests that start more of them in a minute than its
 * Free plan's 5, the server's default since CA-A9 (tests/Feature/SttCapacityTest.php covers the limit itself).
 */
function paidStreamingStarts(): void
{
    app(SettingsRepository::class)->set(StreamingStarts::SETTING, 200);
}

/**
 * The most live sessions one person may have open with no usage report yet (since launch, 2.3: 6 by default), for the
 * tests of other limits that ask for many tokens and report none (tests/Feature/Usage/SttGrantsTest.php covers it).
 */
function manyOpenGrants(): void
{
    app(SettingsRepository::class)->setMany([SttGrants::SETTING => SttGrants::MAX_OPEN,
        SttGrants::HOUR_SETTING_FREE => SttGrants::MAX_HOUR, SttGrants::HOUR_SETTING_PAID => SttGrants::MAX_HOUR]);
}

/**
 * Gives the device a token [$hoursAgo] hours ago, as `stt/token` and `live-translate/token` do: its usage reports count
 * only for streaming it was granted, up to the time since then (docs/API.md `POST /api/usage`).
 */
function grantStreaming(Device $device, int $hoursAgo = 47): void
{
    $now = Carbon::getTestNow();
    Carbon::setTestNow(now()->subHours($hoursAgo));
    app(StreamingGrants::class)->note($device);
    Carbon::setTestNow($now);
}

/**
 * The Free plan as it was before the launch's values (and as an admin may set it back, docs/ADMIN_GUIDE.md "Launch
 * values"): no minutes of the server's engines and no Transcription on EchoLedger, so transcripts come from the
 * person's own Groq key or the computer. For the tests of that path; a fresh install's Free has 120 minutes made on
 * the server (2027_01_29_000001).
 */
function freeOnOwnKey(): void
{
    $free = Plan::query()->where('key', Plan::FREE)->firstOrFail();
    $free->forceFill(['monthly_minutes' => 0, 'engines' => ['own_groq', 'on_device'], 'features' => [...(array) $free->features, 'platform_transcription' => false],
        'description' => 'Record, organise, search and share. Transcripts with your own free Groq key, or on your computer.'])->save();
}

/**
 * Whether this is the flags-on run (TEST_FLAGS_ON=ca_, tests/TestCase.php): every Call Assistant flag on for everyone,
 * as at launch. A test of the flags' own defaults skips in it: `->skip(fn (): bool => flagsOnRun(), FLAGS_ON_RUN)`.
 */
function flagsOnRun(): bool
{
    return in_array(InterfaceFlags::CA_NAMES, flagsOnInRun(), true);
}

/**
 * The flags this run turns on for everyone before each test (TEST_FLAGS_ON, a prefix: `ca_` is every Call Assistant
 * flag); none in a normal run.
 *
 * @return list<string>
 */
function flagsOnInRun(): array
{
    $prefix = (string) getenv('TEST_FLAGS_ON');

    return $prefix === '' ? [] : array_values(array_filter(InterfaceFlags::names(), fn (string $flag): bool => str_starts_with($flag, $prefix)));
}

const FLAGS_ON_RUN = 'a test of the flags\' defaults: every Call Assistant flag is on in the flags-on run';

/**
 * [$old], words written with the assistant's old name, as the page says them now: the same while ca_names is off, the
 * new name once the owner turns it on for everyone (the flags-on run, and launch): Live Assist → Call Assistant,
 * لائیو اسسٹ → کال اسسٹنٹ, and the website's link Interview coach → Call Assistant when [$site] (AssistName::site).
 */
function oldNameNow(string $old, bool $site = false): string
{
    if (! app(InterfaceFlags::class)->forEveryone(InterfaceFlags::CA_NAMES)) {
        return $old;
    }

    return strtr($old, ['Live Assist' => 'Call Assistant', 'لائیو اسسٹ' => 'کال اسسٹنٹ', ...($site ? ['Interview coach' => 'Call Assistant'] : [])]);
}

/** The name the pages must not say now: Call Assistant while ca_names is off for everyone, else Live Assist. */
function otherNameNow(): string
{
    return oldNameNow('Live Assist') === 'Live Assist' ? 'Call Assistant' : 'Live Assist';
}

/**
 * The rows a page shows now that only [$flag] adds: [$rows] once the owner turns it on for everyone (the flags-on run,
 * and launch), none before.
 *
 * @template T
 *
 * @param  list<T>  $rows
 * @return list<T>
 */
function rowsNow(string $flag, array $rows): array
{
    return app(InterfaceFlags::class)->forEveryone($flag) ? $rows : [];
}

/** Turns on the server's care for numbers (flag gt_numbers, App\Services\NumberChecks), which is off until the admin does. */
function checkNumbers(): void
{
    app(InterfaceFlags::class)->set(InterfaceFlags::GT_NUMBERS, true, 0, [], [], 'everyone');
}

/**
 * ElevenLabs may hear customers (since MX-70 off, and on no list, until staff switch it on), and stands on the lists as it
 * did before: for the tests of what happens with it while it is on. Without [$lists] only the switch.
 */
function elevenLabsHearsCustomers(bool $lists = true): void
{
    $settings = app(SettingsRepository::class);
    $settings->set(SettingsRepository::ELEVENLABS_HEARS, true);
    if ($lists) {
        $settings->set('routing.final', [
            'en' => ['groq', 'soniox', 'assemblyai', 'elevenlabs'],
            'ur' => ['groq', 'soniox', 'elevenlabs', 'assemblyai'],
            'ar' => ['elevenlabs', 'groq', 'soniox', 'assemblyai'],
            'other' => ['groq', 'soniox', 'elevenlabs', 'assemblyai'],
            'auto' => ['groq', 'soniox', 'assemblyai', 'elevenlabs'],
        ]);
    }
}

/** Google Gemini may hear customers (since MX-89 off, until staff switch it on): for the tests of what happens with it while it is on. */
function geminiHearsCustomers(): void
{
    app(SettingsRepository::class)->set(SettingsRepository::GEMINI_HEARS, true);
}

/** A premium engine is on here (MX-70): the plans speak of premium engines, as they always did before. */
function premiumEngineOn(): void
{
    app(CredentialVault::class)->put('gemini', 'api_key', 'gemini-test-key-1234567890');
    geminiHearsCustomers();
}
