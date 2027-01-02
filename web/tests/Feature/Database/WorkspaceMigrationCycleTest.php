<?php

declare(strict_types=1);

use App\Enums\TranscriptErrorCode;
use App\Models\User;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\ClientAi\ClientWorkspace;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
| B20 migrations (docs/ARCHITECTURE.md "Workspaces in detail"): up → down → up on a database that already holds a
| realistic library, on the test driver (SQLite here, MariaDB in the MariaDB run). Uses its own connection `cycle`
| so the test transaction of the default connection is not involved.
*/

const CYCLE_SCOPED = ['devices', 'device_pairing_codes', 'clients', 'capture_sessions', 'usage_ledger'];
const CYCLE_CHILDREN = ['recordings', 'transcripts', 'session_markers', 'session_labels', 'share_links', 'share_link_views', 'client_keyterms'];

function cycleConnection(): Connection
{
    $default = config('database.default');
    $config = config("database.connections.{$default}");
    if ($config['driver'] === 'sqlite') {
        $file = storage_path('framework/testing/cycle-'.getmypid().'.sqlite');
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, '');
        $config['database'] = $file;
    } else {
        $name = DB::connection($default)->getDatabaseName().'_cycle';
        DB::connection($default)->statement("CREATE DATABASE IF NOT EXISTS `{$name}`");
        $config['database'] = $name;
    }
    $config['foreign_key_constraints'] = true;
    config(['database.connections.cycle' => $config]);
    DB::purge('cycle');

    return DB::connection('cycle');
}

function cycleArtisan(string $command, array $options = []): void
{
    $code = Artisan::call($command, ['--database' => 'cycle', '--force' => true, ...$options]);
    expect($code)->toBe(0, Artisan::output());
}

/**
 * How many steps back it is to before [$migration]: the file itself and every newer one. Counted in the files, so a new
 * migration changes no line of this test; name the first migration a test rolls back.
 */
function cycleStepsFrom(string $migration): int
{
    $all = array_keys(app('migrator')->getMigrationFiles([database_path('migrations'), ...app('migrator')->paths()]));
    $at = array_search($migration, $all, true);

    return $at === false ? throw new LogicException("There is no migration {$migration}.") : count($all) - $at;
}

/** Every migration up to this one has run and none after it, so that a test sees what this one alone does. */
function cycleUpTo(string $migration): void
{
    cycleArtisan('migrate');
    $after = cycleStepsFrom($migration) - 1;
    if ($after > 0) {
        cycleArtisan('migrate:rollback', ['--step' => $after]);
    }
}

/** Three users (two super admins, one plain user), each with a small library. Returns the ids per user. */
function seedPreWorkspaceLibrary(Connection $db): array
{
    $now = now();
    $owned = [];
    foreach ([['Owner', true], ['Second admin', true], ['Plain user', false]] as $i => [$name, $admin]) {
        $userId = $db->table('users')->insertGetId([
            'name' => $name, 'email' => "user{$i}@example.test", 'password' => 'x', 'is_super_admin' => $admin,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $device = (string) Str::ulid();
        $db->table('devices')->insert(['id' => $device, 'user_id' => $userId, 'name' => "Phone {$i}", 'platform' => 'android', 'created_at' => $now, 'updated_at' => $now]);
        $db->table('device_pairing_codes')->insert(['user_id' => $userId, 'code_hash' => hash('sha256', "code{$i}"), 'expires_at' => $now->copy()->addMinutes(10), 'device_id' => $device, 'created_at' => $now, 'updated_at' => $now]);
        $client = (string) Str::ulid();
        $db->table('clients')->insert(['id' => $client, 'user_id' => $userId, 'name' => 'Acme', 'created_at' => $now, 'updated_at' => $now]);
        $db->table('client_keyterms')->insert(['client_id' => $client, 'term' => 'EchoLedger', 'created_at' => $now, 'updated_at' => $now]);
        $sessions = [];
        foreach (range(1, 7) as $n) {
            $session = (string) Str::ulid();
            $sessions[] = $session;
            $db->table('capture_sessions')->insert([
                'id' => $session, 'user_id' => $userId, 'device_id' => $device, 'client_id' => $client, 'client_ref' => (string) Str::uuid(),
                'source_device' => 'phone', 'source_app' => 'whatsapp', 'started_at' => $now, 'status' => 'completed',
                'created_at' => $now, 'updated_at' => $now, 'deleted_at' => $n === 7 ? $now : null,
            ]);
            $db->table('recordings')->insert([
                'id' => (string) Str::ulid(), 'capture_session_id' => $session, 'role' => 'primary', 'mime' => 'audio/ogg',
                'declared_size_bytes' => 1000, 'sha256' => str_repeat('a', 64), 'chunk_size_bytes' => 1000, 'total_chunks' => 1,
                'received_chunks' => '[0]', 'upload_status' => 'ready', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $db->table('transcripts')->insert(['id' => (string) Str::ulid(), 'capture_session_id' => $session, 'kind' => 'final', 'provider' => 'assemblyai', 'status' => 'completed', 'created_at' => $now, 'updated_at' => $now]);
            $db->table('session_markers')->insert(['id' => (string) Str::ulid(), 'capture_session_id' => $session, 'at_ms' => 1000, 'created_at' => $now, 'updated_at' => $now]);
            $db->table('session_labels')->insert(['capture_session_id' => $session, 'label' => 'work']);
            $link = (string) Str::ulid();
            $db->table('share_links')->insert(['id' => $link, 'capture_session_id' => $session, 'token_hash' => hash('sha256', $session), 'created_at' => $now, 'updated_at' => $now]);
            $db->table('share_link_views')->insert(['share_link_id' => $link, 'outcome' => 'viewed', 'viewed_at' => $now]);
            $db->table('usage_ledger')->insert([
                'id' => (string) Str::ulid(), 'user_id' => $userId, 'device_id' => $device, 'capture_session_id' => $session,
                'source' => 'server', 'report_id' => "final/{$session}/a1", 'use_case' => 'final', 'provider' => 'assemblyai',
                'duration_ms' => 60000, 'channels' => 2, 'billed_ms' => 120000, 'unit_price_usd' => 0.15, 'cost_usd' => 0.005,
                'billable' => true, 'occurred_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $owned[$userId] = ['device' => $device, 'client' => $client, 'sessions' => $sessions];
    }

    return $owned;
}

/** @return array<string, int> */
function cycleCounts(Connection $db): array
{
    return collect([...CYCLE_SCOPED, ...CYCLE_CHILDREN, 'users'])->mapWithKeys(fn (string $t): array => [$t => $db->table($t)->count()])->all();
}

function assertBackfilled(Connection $db, array $owned): void
{
    $schema = $db->getSchemaBuilder();
    expect($schema->hasTable('workspaces'))->toBeTrue()
        ->and($db->table('plans')->where('key', 'personal')->count())->toBe(1)
        ->and($db->table('workspaces')->count())->toBe(3);

    $firstAdmin = array_key_first($owned);
    foreach (array_keys($owned) as $userId) {
        $workspace = (int) $db->table('users')->where('id', $userId)->value('current_workspace_id');
        expect($workspace)->toBeGreaterThan(0)
            ->and($db->table('workspace_user')->where(['user_id' => $userId, 'workspace_id' => $workspace, 'role' => 'owner'])->count())->toBe(1);
        if ($userId === $firstAdmin) {
            expect($db->table('workspaces')->where('id', $workspace)->value('name'))->toBe('Personal');
        }
        foreach (CYCLE_SCOPED as $table) {
            $rows = $db->table($table)->where('user_id', $userId)->pluck('workspace_id')->map(fn ($v): int => (int) $v)->unique()->values()->all();
            expect($rows)->toBe([$workspace], "{$table} of user {$userId}");
        }
    }
    foreach (CYCLE_SCOPED as $table) {
        expect($db->table($table)->whereNull('workspace_id')->count())->toBe(0, $table);
    }
}

it('counts the steps back in the migration files, never by hand', function () {
    $all = array_map(fn (string $file): string => basename($file, '.php'), glob(database_path('migrations/*.php')));

    expect(cycleStepsFrom(end($all)))->toBe(1)->and(cycleStepsFrom($all[0]))->toBe(count($all))
        ->and(fn () => cycleStepsFrom('2026_01_01_000001_no_such_migration'))->toThrow(LogicException::class)
        // A number in place of a name would have to be raised with every new migration, and two branches would raise it to the same one.
        ->and(preg_match_all('/^const \w+ = \d+;|--step\W+\d{2}/m', (string) file_get_contents(__FILE__)))->toBe(0);
});

/** The three B20 migrations: the workspaces, their backfill, then no row without one. */
const CYCLE_WORKSPACES = '2026_11_01_000001_create_workspaces_tables';

it('runs the workspace migrations up, down and up again without losing or mixing data', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_WORKSPACES)]);
    expect($db->getSchemaBuilder()->hasTable('workspaces'))->toBeFalse();

    $owned = seedPreWorkspaceLibrary($db);
    $before = cycleCounts($db);

    cycleArtisan('migrate');
    assertBackfilled($db, $owned);
    expect(cycleCounts($db))->toBe($before);

    // NOT NULL + foreign key are in force after step 3.
    expect(fn () => $db->table('clients')->insert(['id' => (string) Str::ulid(), 'user_id' => array_key_first($owned), 'name' => 'No workspace', 'created_at' => now(), 'updated_at' => now()]))
        ->toThrow(QueryException::class);
    expect(fn () => $db->table('clients')->insert(['id' => (string) Str::ulid(), 'user_id' => array_key_first($owned), 'workspace_id' => 999999, 'name' => 'Ghost', 'created_at' => now(), 'updated_at' => now()]))
        ->toThrow(QueryException::class);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_WORKSPACES)]);
    $schema = $db->getSchemaBuilder();
    expect($schema->hasTable('workspaces'))->toBeFalse()
        ->and($schema->hasTable('plans'))->toBeFalse()
        ->and($schema->hasColumn('users', 'current_workspace_id'))->toBeFalse();
    foreach (CYCLE_SCOPED as $table) {
        expect($schema->hasColumn($table, 'workspace_id'))->toBeFalse($table);
    }
    expect(cycleCounts($db))->toBe($before);

    cycleArtisan('migrate');
    assertBackfilled($db, $owned);
    expect(cycleCounts($db))->toBe($before);

    // Running the backfill again changes nothing (no second workspace, no moved rows).
    $snapshot = $db->table('capture_sessions')->orderBy('id')->pluck('workspace_id', 'id')->all();
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('cycle');
    try {
        (require database_path('migrations/2026_11_01_000002_backfill_workspaces.php'))->up();
    } finally {
        DB::setDefaultConnection($default);
    }
    expect($db->table('workspaces')->count())->toBe(3)
        ->and($db->table('capture_sessions')->orderBy('id')->pluck('workspace_id', 'id')->all())->toBe($snapshot);
})->after(function () {
    if (config('database.connections.cycle.driver') === 'sqlite') {
        DB::disconnect('cycle');
        @unlink((string) config('database.connections.cycle.database'));
    }
});

it('refuses step 3 while a row has no workspace and changes nothing', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_WORKSPACES) - 2]);
    $now = now();
    $userId = $db->table('users')->insertGetId(['name' => 'Late', 'email' => 'late@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('clients')->insert(['id' => (string) Str::ulid(), 'user_id' => $userId, 'name' => 'Orphan', 'created_at' => $now, 'updated_at' => $now]);

    expect(fn () => Artisan::call('migrate', ['--database' => 'cycle', '--force' => true]))
        ->toThrow(RuntimeException::class, 'have no workspace_id');
    expect(collect(Schema::connection('cycle')->getColumns('clients'))->firstWhere('name', 'workspace_id')['nullable'])->toBeTrue()
        ->and($db->table('migrations')->where('migration', '2026_11_01_000003_require_workspace_id')->exists())->toBeFalse();
})->after(function () {
    if (config('database.connections.cycle.driver') === 'sqlite') {
        DB::disconnect('cycle');
        @unlink((string) config('database.connections.cycle.database'));
    }
});

/** The v1.5 Phase 2 migrations (projects, filing rules, share audiences, sent items, request links). */
const CYCLE_PHASE2 = '2026_11_14_000001_add_projects_to_clients';

/** A workspace's library as v1.5 Phase 2 leaves it: subfolders, filing, rules, project and people links, a send, a request link. */
function seedPhase2Library(Connection $db): array
{
    $now = now();
    $userId = $db->table('users')->insertGetId(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $friend = $db->table('users')->insertGetId(['name' => 'Friend', 'email' => 'friend@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $planId = (int) $db->table('plans')->value('id');
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Personal', 'plan_id' => $planId, 'created_at' => $now, 'updated_at' => $now]);
    $db->table('workspace_user')->insert(['workspace_id' => $workspace, 'user_id' => $userId, 'role' => 'owner', 'created_at' => $now, 'updated_at' => $now]);
    [$acme, $site] = [(string) Str::ulid(), (string) Str::ulid()];
    $db->table('clients')->insert(['id' => $acme, 'workspace_id' => $workspace, 'user_id' => $userId, 'name' => 'Acme', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('clients')->insert(['id' => $site, 'workspace_id' => $workspace, 'user_id' => $userId, 'parent_id' => $acme, 'name' => 'Website', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('client_keyterms')->insert(['client_id' => $site, 'term' => 'Falcon', 'created_at' => $now, 'updated_at' => $now]);
    $session = (string) Str::ulid();
    $db->table('capture_sessions')->insert(['id' => $session, 'workspace_id' => $workspace, 'user_id' => $userId, 'client_id' => $site, 'filed_by' => 'rule',
        'origin' => 'requested', 'client_ref' => (string) Str::uuid(), 'source_device' => 'web', 'source_app' => 'voice_note', 'started_at' => $now, 'status' => 'completed',
        'created_at' => $now, 'updated_at' => $now]);
    $db->table('filing_rules')->insert(['workspace_id' => $workspace, 'client_id' => $site, 'kind' => 'app', 'value' => 'zoom', 'match_value' => 'zoom', 'created_at' => $now, 'updated_at' => $now]);
    $links = ['session' => (string) Str::ulid(), 'people' => (string) Str::ulid(), 'project' => (string) Str::ulid()];
    $db->table('share_links')->insert(['id' => $links['session'], 'capture_session_id' => $session, 'token_hash' => hash('sha256', 'a'), 'audience' => 'password', 'password_hash' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('share_links')->insert(['id' => $links['people'], 'capture_session_id' => $session, 'token_hash' => hash('sha256', 'b'), 'audience' => 'people', 'people' => '["ana@example.test"]', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('share_links')->insert(['id' => $links['project'], 'client_id' => $acme, 'token_hash' => hash('sha256', 'c'), 'created_at' => $now, 'updated_at' => $now]);
    $db->table('share_link_views')->insert(['share_link_id' => $links['project'], 'outcome' => 'viewed', 'viewed_at' => $now]);
    $db->table('sent_items')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'from_user_id' => $userId, 'to_user_id' => $friend, 'kind' => 'session',
        'capture_session_id' => $session, 'title' => 'Call', 'sent_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    $db->table('request_links')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'user_id' => $userId, 'client_id' => $site, 'token_hash' => hash('sha256', 'd'),
        'title' => 'Files', 'created_at' => $now, 'updated_at' => $now]);

    return ['user' => $userId, 'acme' => $acme, 'site' => $site, 'session' => $session, 'links' => $links];
}

it('runs the v1.5 Phase 2 migrations down and up again on a library that uses them', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $seeded = seedPhase2Library($db);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PHASE2)]);
    $schema = $db->getSchemaBuilder();
    expect($schema->hasColumn('clients', 'parent_id'))->toBeFalse()
        ->and($schema->hasColumn('capture_sessions', 'filed_by'))->toBeFalse()
        ->and($schema->hasColumn('share_links', 'audience'))->toBeFalse()
        ->and($schema->hasTable('filing_rules'))->toBeFalse()
        ->and($schema->hasTable('sent_items'))->toBeFalse()
        ->and($schema->hasTable('request_links'))->toBeFalse()
        // Nothing of the library is lost: the subfolder is a top-level project, the recording stays in it.
        ->and($db->table('clients')->count())->toBe(2)
        ->and($db->table('client_keyterms')->count())->toBe(1)
        ->and($db->table('capture_sessions')->where('id', $seeded['session'])->value('client_id'))->toBe($seeded['site'])
        // A project link cannot live in the old table; a people-only link would open for anyone, so it is revoked.
        ->and($db->table('share_links')->pluck('id')->sort()->values()->all())->toBe(collect([$seeded['links']['session'], $seeded['links']['people']])->sort()->values()->all())
        ->and($db->table('share_links')->where('id', $seeded['links']['people'])->value('revoked_at'))->not->toBeNull()
        ->and($db->table('share_links')->where('id', $seeded['links']['session'])->value('password_hash'))->toBe('x')
        ->and($db->table('share_link_views')->count())->toBe(0);
    expect(collect(Schema::connection('cycle')->getColumns('share_links'))->firstWhere('name', 'capture_session_id')['nullable'])->toBeFalse();

    cycleArtisan('migrate');
    expect($schema->hasColumn('clients', 'parent_id'))->toBeTrue()
        ->and($schema->hasTable('request_links'))->toBeTrue()
        ->and($db->table('capture_sessions')->where('id', $seeded['session'])->value('filed_by'))->toBe('user')
        ->and($db->table('share_links')->where('id', $seeded['links']['session'])->value('audience'))->toBe('password');
    // Names are unique per folder again: the same name under two parents is fine, twice in one folder is not.
    $now = now();
    $db->table('clients')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $db->table('clients')->value('workspace_id'), 'user_id' => $seeded['user'], 'parent_id' => $seeded['acme'], 'name' => 'Notes', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('clients')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $db->table('clients')->value('workspace_id'), 'user_id' => $seeded['user'], 'parent_id' => $seeded['site'], 'name' => 'Notes', 'created_at' => $now, 'updated_at' => $now]);
    expect(fn () => $db->table('clients')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $db->table('clients')->value('workspace_id'), 'user_id' => $seeded['user'], 'parent_id' => $seeded['site'], 'name' => 'Notes', 'created_at' => $now, 'updated_at' => $now]))
        ->toThrow(QueryException::class);
})->after(function () {
    if (config('database.connections.cycle.driver') === 'sqlite') {
        DB::disconnect('cycle');
        @unlink((string) config('database.connections.cycle.database'));
    }
});

it('refuses to roll projects back while one person has two projects of the same name, and changes nothing', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $seeded = seedPhase2Library($db);
    $now = now();
    // "Website" twice: once under Acme (seeded), once at the top. The old unique index could not hold both.
    $db->table('clients')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $db->table('clients')->value('workspace_id'), 'user_id' => $seeded['user'], 'name' => 'Website', 'created_at' => $now, 'updated_at' => $now]);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PHASE2) - 1]);

    expect(fn () => Artisan::call('migrate:rollback', ['--database' => 'cycle', '--force' => true, '--step' => 1]))
        ->toThrow(RuntimeException::class, 'rename one of them before rolling back');
    expect($db->getSchemaBuilder()->hasColumn('clients', 'parent_id'))->toBeTrue()
        ->and($db->table('migrations')->where('migration', '2026_11_14_000001_add_projects_to_clients')->exists())->toBeTrue();
})->after(function () {
    if (config('database.connections.cycle.driver') === 'sqlite') {
        DB::disconnect('cycle');
        @unlink((string) config('database.connections.cycle.database'));
    }
});

/** The v1.5 Phase 3 migration (screen moments). */
const CYCLE_PHASE3 = '2026_11_20_000001_add_screen_moments';

it('runs the v1.5 Phase 3 migration down and up again on a library with screen moments', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $seeded = seedPhase2Library($db);
    $now = now();
    $db->table('screens')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $db->table('clients')->value('workspace_id'), 'capture_session_id' => $seeded['session'],
        'at_ms' => 872000, 'width' => 1920, 'height' => 1080, 'trigger' => 'change', 'sha256' => str_repeat('b', 64), 'mime' => 'image/webp', 'bytes' => 10,
        'created_at' => $now, 'updated_at' => $now]);
    $db->table('usage_ledger')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $db->table('clients')->value('workspace_id'), 'user_id' => $seeded['user'],
        'source' => 'server', 'report_id' => 'screens/x', 'use_case' => 'screen_describe', 'provider' => 'anthropic', 'duration_ms' => 0, 'channels' => 1,
        'billed_ms' => 0, 'input_tokens' => 1200, 'output_tokens' => 80, 'unit_price_usd' => 0, 'cost_usd' => 0.00016, 'billable' => true, 'occurred_at' => $now,
        'created_at' => $now, 'updated_at' => $now]);
    $db->table('clients')->where('id', $seeded['site'])->update(['screens' => false]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PHASE3)]);
    $schema = $db->getSchemaBuilder();
    expect($schema->hasTable('screens'))->toBeFalse()
        ->and($schema->hasColumn('clients', 'screens'))->toBeFalse()
        ->and($schema->hasColumn('usage_ledger', 'input_tokens'))->toBeFalse()
        // Nothing else is lost: the recording, its projects and the spend stay.
        ->and($db->table('capture_sessions')->count())->toBe(1)
        ->and($db->table('clients')->count())->toBe(2)
        ->and($db->table('usage_ledger')->count())->toBe(1);

    cycleArtisan('migrate');
    expect($schema->hasTable('screens'))->toBeTrue()
        ->and($db->table('screens')->count())->toBe(0)
        // Projects capture screens again by default.
        ->and((bool) $db->table('clients')->where('id', $seeded['site'])->value('screens'))->toBeTrue()
        ->and($db->table('usage_ledger')->value('input_tokens'))->toBeNull();
    // One picture per recording and SHA-256.
    $row = ['workspace_id' => $db->table('clients')->value('workspace_id'), 'capture_session_id' => $seeded['session'], 'at_ms' => 1, 'width' => 1, 'height' => 1,
        'trigger' => 'manual', 'sha256' => str_repeat('c', 64), 'mime' => 'image/png', 'bytes' => 1, 'created_at' => $now, 'updated_at' => $now];
    $db->table('screens')->insert(['id' => (string) Str::ulid(), ...$row]);
    expect(fn () => $db->table('screens')->insert(['id' => (string) Str::ulid(), ...$row]))->toThrow(QueryException::class);
})->after(function () {
    if (config('database.connections.cycle.driver') === 'sqlite') {
        DB::disconnect('cycle');
        @unlink((string) config('database.connections.cycle.database'));
    }
});

/** The v1.5 account migrations (accounts, data exports). */
const CYCLE_ACCOUNTS = '2026_11_21_000001_add_accounts';

it('runs the v1.5 account migrations down and up again without touching the library', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $seeded = seedPhase2Library($db);
    $now = now();
    $workspace = (int) $db->table('workspaces')->value('id');
    $db->table('users')->where('id', $seeded['user'])->update(['google_id' => 'google-1', 'deletion_requested_at' => $now, 'deletes_at' => $now->copy()->addDays(7), 'notify_transcript_ready' => true]);
    $db->table('device_sign_in_codes')->insert(['user_id' => $seeded['user'], 'workspace_id' => $workspace, 'code_hash' => str_repeat('a', 64), 'code_challenge' => str_repeat('b', 43),
        'name' => 'Pixel', 'platform' => 'android', 'expires_at' => $now->copy()->addMinutes(5), 'created_at' => $now, 'updated_at' => $now]);
    $db->table('known_browsers')->insert(['user_id' => $seeded['user'], 'token_hash' => str_repeat('c', 64), 'label' => 'Chrome on Windows', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('workspace_invitations')->insert(['workspace_id' => $workspace, 'email' => 'new@example.test', 'role' => 'member', 'token_hash' => str_repeat('d', 64),
        'invited_by' => $seeded['user'], 'expires_at' => $now->copy()->addDays(7), 'created_at' => $now, 'updated_at' => $now]);
    $db->table('account_exports')->insert(['id' => (string) Str::ulid(), 'user_id' => $seeded['user'], 'status' => 'ready', 'path' => 'exports/x.zip.elr', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ACCOUNTS)]);
    $schema = $db->getSchemaBuilder();
    foreach (['device_sign_in_codes', 'known_browsers', 'workspace_invitations', 'account_exports'] as $table) {
        expect($schema->hasTable($table))->toBeFalse($table);
    }
    foreach (['google_id', 'deletion_requested_at', 'deletes_at', 'consent_seen_at', 'notify_transcript_ready'] as $column) {
        expect($schema->hasColumn('users', $column))->toBeFalse($column);
    }
    expect($schema->hasColumn('devices', 'last_country'))->toBeFalse()
        // Nothing else is lost: the people, their workspace, the library and its links.
        ->and($db->table('users')->count())->toBe(2)
        ->and($db->table('workspace_user')->count())->toBe(1)
        ->and($db->table('capture_sessions')->count())->toBe(1)
        ->and($db->table('clients')->count())->toBe(2)
        ->and($db->table('share_links')->count())->toBe(3)
        ->and($db->table('sent_items')->count())->toBe(1)
        ->and($db->table('request_links')->count())->toBe(1);

    cycleArtisan('migrate');
    foreach (['device_sign_in_codes', 'known_browsers', 'workspace_invitations', 'account_exports'] as $table) {
        expect($schema->hasTable($table))->toBeTrue($table)->and($db->table($table)->count())->toBe(0);
    }
    $owner = $db->table('users')->find($seeded['user']);
    // Accounts that exist are past their sign-up: no consent notice for them, nothing being deleted, no Google link.
    expect($owner->consent_seen_at)->not->toBeNull()
        ->and($owner->deletes_at)->toBeNull()
        ->and($owner->google_id)->toBeNull()
        ->and((bool) $owner->notify_transcript_ready)->toBeFalse()
        ->and($db->table('users')->whereNull('consent_seen_at')->count())->toBe(0);
    // One Google account links to one account only.
    $db->table('users')->where('id', $seeded['user'])->update(['google_id' => 'google-2']);
    expect(fn () => $db->table('users')->where('id', '!=', $seeded['user'])->update(['google_id' => 'google-2']))->toThrow(QueryException::class);
})->after(function () {
    if (config('database.connections.cycle.driver') === 'sqlite') {
        DB::disconnect('cycle');
        @unlink((string) config('database.connections.cycle.database'));
    }
});

/** The v1.5 plans, roles and privacy migration. */
const CYCLE_PLANS = '2026_11_22_000001_add_plan_features_and_roles';

/** Passport's four tables and Connected apps (v1.5, the Claude and ChatGPT connector). */
const CYCLE_CONNECTOR = '2026_11_23_000001_create_oauth_auth_codes_table';

const CONNECTOR_TABLES = ['oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_clients', 'connected_apps'];

it('runs the v1.5 connector migrations down and up again without touching the library', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $seeded = seedPhase2Library($db);
    $now = now();
    $client = (string) Str::uuid();
    $db->table('oauth_clients')->insert(['id' => $client, 'name' => 'Claude', 'redirect_uris' => '["https://claude.ai/api/mcp/auth_callback"]', 'grant_types' => '["authorization_code","refresh_token"]', 'revoked' => false, 'created_at' => $now, 'updated_at' => $now]);
    $db->table('oauth_auth_codes')->insert(['id' => str_repeat('a', 80), 'user_id' => $seeded['user'], 'client_id' => $client, 'scopes' => '["mcp:use"]', 'revoked' => false, 'expires_at' => $now->copy()->addMinutes(10)]);
    $db->table('oauth_access_tokens')->insert(['id' => str_repeat('b', 80), 'user_id' => $seeded['user'], 'client_id' => $client, 'scopes' => '["mcp:use"]', 'revoked' => false, 'created_at' => $now, 'updated_at' => $now, 'expires_at' => $now->copy()->addHour()]);
    $db->table('oauth_refresh_tokens')->insert(['id' => str_repeat('c', 80), 'access_token_id' => str_repeat('b', 80), 'revoked' => false, 'expires_at' => $now->copy()->addDays(30)]);
    $db->table('connected_apps')->insert(['user_id' => $seeded['user'], 'client_id' => $client]);
    expect($db->table('connected_apps')->value('created_at'))->not->toBeNull();
    // One row per person and app.
    expect(fn () => $db->table('connected_apps')->insert(['user_id' => $seeded['user'], 'client_id' => $client]))->toThrow(QueryException::class);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_CONNECTOR)]);
    $schema = $db->getSchemaBuilder();
    foreach (CONNECTOR_TABLES as $table) {
        expect($schema->hasTable($table))->toBeFalse($table);
    }
    // Nothing else is lost.
    expect($db->table('users')->count())->toBe(2)
        ->and($db->table('capture_sessions')->count())->toBe(1)
        ->and($db->table('clients')->count())->toBe(2)
        ->and($db->table('share_links')->count())->toBe(3);

    cycleArtisan('migrate');
    foreach (CONNECTOR_TABLES as $table) {
        expect($schema->hasTable($table))->toBeTrue($table)->and($db->table($table)->count())->toBe(0);
    }
    // An account's connections go with it.
    $db->table('connected_apps')->insert(['user_id' => $seeded['user'], 'client_id' => $client]);
    $db->table('capture_sessions')->delete();
    $db->table('request_links')->delete();
    $db->table('users')->where('id', $seeded['user'])->delete();
    expect($db->table('connected_apps')->count())->toBe(0);
})->after(function () {
    if (config('database.connections.cycle.driver') === 'sqlite') {
        DB::disconnect('cycle');
        @unlink((string) config('database.connections.cycle.database'));
    }
});

it('runs the v1.5 plans and roles migration down and up again without touching the library', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $seeded = seedPhase2Library($db);
    $now = now();
    $workspace = (int) $db->table('workspaces')->value('id');
    $free = (int) $db->table('plans')->where('key', 'free')->value('id');
    expect($free)->toBeGreaterThan(0)
        // Every feature and no limits on Personal; the placeholders on Free.
        ->and($db->table('plans')->where('key', 'personal')->value('monthly_minutes'))->toBeNull()
        ->and(json_decode((string) $db->table('plans')->where('key', 'personal')->value('features'), true))->toBe(['live_translate' => true, 'screen_moments' => true, 'ai_notes' => true, 'connector' => true])
        // Since v1.6 the default plans' migration gives Free its own limits; a fresh install has the launch's 120 minutes
        // of the server's engines (2027_01_29).
        ->and((int) $db->table('plans')->where('key', 'free')->value('monthly_minutes'))->toBe(120)
        ->and((int) $db->table('plans')->where('key', 'free')->value('seats'))->toBe(1);
    // A rule made before the migration was back-filled to its project's maker when the seed ran after it; do it by hand here.
    $db->table('filing_rules')->update(['user_id' => $seeded['user']]);
    $viewer = $db->table('users')->where('email', 'friend@example.test')->value('id');
    $db->table('workspace_user')->insert(['workspace_id' => $workspace, 'user_id' => $viewer, 'role' => 'viewer', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('workspaces')->where('id', $workspace)->update(['plan_id' => $free]);
    $db->table('screens')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'capture_session_id' => $seeded['session'], 'at_ms' => 1, 'width' => 1, 'height' => 1,
        'trigger' => 'manual', 'sha256' => str_repeat('e', 64), 'mime' => 'image/png', 'bytes' => 10, 'stored_bytes' => 40, 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PLANS)]);
    $schema = $db->getSchemaBuilder();
    foreach (['price_usd', 'retention_days', 'seats', 'ai_credits_usd', 'features'] as $column) {
        expect($schema->hasColumn('plans', $column))->toBeFalse($column);
    }
    expect($schema->hasColumn('filing_rules', 'user_id'))->toBeFalse()
        ->and($schema->hasColumn('screens', 'stored_bytes'))->toBeFalse()
        // Free is gone and its workspaces are on Personal, with the B20 limits back; the viewer acts as a member.
        ->and($db->table('plans')->where('key', 'free')->exists())->toBeFalse()
        ->and((int) $db->table('workspaces')->where('id', $workspace)->value('plan_id'))->toBe((int) $db->table('plans')->where('key', 'personal')->value('id'))
        ->and((int) $db->table('plans')->where('key', 'personal')->value('monthly_minutes'))->toBe(30000)
        ->and($db->table('workspace_user')->where('user_id', $viewer)->value('role'))->toBe('member')
        // Nothing else is lost.
        ->and($db->table('capture_sessions')->count())->toBe(1)
        ->and($db->table('clients')->count())->toBe(2)
        ->and($db->table('screens')->count())->toBe(1)
        ->and($db->table('filing_rules')->count())->toBe(1);
    // The B20 rule again: one rule per workspace.
    $rule = ['workspace_id' => $workspace, 'client_id' => $seeded['acme'], 'kind' => 'app', 'value' => 'zoom', 'match_value' => 'zoom', 'created_at' => $now, 'updated_at' => $now];
    expect(fn () => $db->table('filing_rules')->insert($rule))->toThrow(QueryException::class);

    cycleArtisan('migrate');
    expect($db->table('plans')->where('key', 'free')->exists())->toBeTrue()
        ->and($db->table('plans')->where('key', 'personal')->value('monthly_minutes'))->toBeNull()
        // The rule went back to its project's maker, and the same person cannot have it twice.
        ->and((int) $db->table('filing_rules')->value('user_id'))->toBe($seeded['user'])
        ->and(fn () => $db->table('filing_rules')->insert([...$rule, 'user_id' => $seeded['user']]))->toThrow(QueryException::class);
    // Another person may have the same rule; then the rollback refuses to pick one of them and changes nothing.
    $db->table('filing_rules')->insert([...$rule, 'user_id' => $viewer]);
    expect(fn () => cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PLANS)]))->toThrow(RuntimeException::class, 'remove one of them');
    expect($schema->hasColumn('filing_rules', 'user_id'))->toBeTrue();
})->after(function () {
    if (config('database.connections.cycle.driver') === 'sqlite') {
        DB::disconnect('cycle');
        @unlink((string) config('database.connections.cycle.database'));
    }
});

it('gives each person a project of their own for what they filed or nested in someone else\'s before v1.5', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $seeded = seedPhase2Library($db);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PLANS)]);
    $now = now();
    $owner = $seeded['user'];
    $friend = (int) $db->table('users')->where('email', 'friend@example.test')->value('id');
    $workspace = (int) $db->table('workspaces')->value('id');
    $db->table('workspace_user')->insert(['workspace_id' => $workspace, 'user_id' => $friend, 'role' => 'member', 'created_at' => $now, 'updated_at' => $now]);
    $project = fn (int $user, string $name, ?string $parent = null): string => tap((string) Str::ulid(), fn (string $id) => $db->table('clients')->insert(
        ['id' => $id, 'workspace_id' => $workspace, 'user_id' => $user, 'parent_id' => $parent, 'name' => $name, 'color' => '#123456', 'ai_notes' => true, 'created_at' => $now, 'updated_at' => $now]));
    $call = fn (int $user, ?string $client): string => tap((string) Str::ulid(), fn (string $id) => $db->table('capture_sessions')->insert(['id' => $id, 'workspace_id' => $workspace,
        'user_id' => $user, 'client_id' => $client, 'filed_by' => $client === null ? null : 'user', 'client_ref' => (string) Str::uuid(), 'source_device' => 'phone',
        'source_app' => 'whatsapp', 'started_at' => $now, 'status' => 'completed', 'created_at' => $now, 'updated_at' => $now]));
    $note = fn (string $client, string $session): string => tap((string) Str::ulid(), fn (string $id) => $db->table('call_notes')->insert(['id' => $id, 'workspace_id' => $workspace,
        'client_id' => $client, 'capture_session_id' => $session, 'status' => 'ready', 'sections' => '{}', 'created_at' => $now, 'updated_at' => $now]));
    $line = fn (string $client, string $type, ?string $source, bool $pinned = false): string => tap((string) Str::ulid(), fn (string $id) => $db->table('client_memory_items')->insert(['id' => $id,
        'workspace_id' => $workspace, 'client_id' => $client, 'kind' => 'decision', 'text' => 'A decision', 'pinned' => $pinned, 'source_type' => $type, 'source_id' => $source,
        'created_at' => $now, 'updated_at' => $now]));

    // The friend's folder inside the owner's Acme, and an owner's folder inside that one.
    $friendFolder = $project($friend, 'Friend calls', $seeded['acme']);
    $ownerFolder = $project($owner, 'Owner inside', $friendFolder);
    // The friend's own top-level Website, so their copy of the owner's Website is "Website (2)".
    $friendWebsite = $project($friend, 'Website');
    // A friend's call filed under Acme with its notes and memory lines; another one moved to the Inbox since.
    $filed = $call($friend, $seeded['acme']);
    $filedNote = $note($seeded['acme'], $filed);
    $filedLine = $line($seeded['acme'], 'call', $filed, true);
    $moved = $call($friend, null);
    $movedNote = $note($seeded['acme'], $moved);
    // The owner's own notes and lines stay where they are.
    $ownNote = $note($seeded['site'], $seeded['session']);
    $ownLine = $line($seeded['site'], 'call', $seeded['session']);
    $handLine = $line($seeded['acme'], 'user', null);
    $link = (string) Str::ulid();
    $db->table('request_links')->insert(['id' => $link, 'workspace_id' => $workspace, 'user_id' => $friend, 'client_id' => $seeded['site'], 'token_hash' => hash('sha256', 'friend'),
        'title' => 'Files', 'created_at' => $now, 'updated_at' => $now]);
    $before = ['clients' => $db->table('clients')->count(), 'capture_sessions' => $db->table('capture_sessions')->count(), 'call_notes' => $db->table('call_notes')->count(), 'client_memory_items' => $db->table('client_memory_items')->count()];

    cycleArtisan('migrate');
    $copy = fn (int $user, string $name): ?object => $db->table('clients')->where('user_id', $user)->whereNull('parent_id')->where('name', $name)->first();
    $friendAcme = $copy($friend, 'Acme');
    $ownerFriendCalls = $copy($owner, 'Friend calls');
    $friendSite = $copy($friend, 'Website (2)');
    expect($friendAcme)->not->toBeNull()->and($ownerFriendCalls)->not->toBeNull()->and($friendSite)->not->toBeNull()
        ->and($ownerFriendCalls->color)->toBe('#123456')->and((int) $friendAcme->workspace_id)->toBe($workspace)
        // Folders sit in a project of their own maker.
        ->and($db->table('clients')->where('id', $friendFolder)->value('parent_id'))->toBe($friendAcme->id)
        ->and($db->table('clients')->where('id', $ownerFolder)->value('parent_id'))->toBe($ownerFriendCalls->id)
        ->and($db->table('clients')->where('id', $friendWebsite)->value('parent_id'))->toBeNull()
        // The friend's call, its notes and its (still pinned) line moved together; the moved one's notes followed it.
        ->and($db->table('capture_sessions')->where('id', $filed)->value('client_id'))->toBe($friendAcme->id)
        ->and($db->table('call_notes')->where('id', $filedNote)->value('client_id'))->toBe($friendAcme->id)
        ->and($db->table('client_memory_items')->where('id', $filedLine)->value('client_id'))->toBe($friendAcme->id)
        ->and((bool) $db->table('client_memory_items')->where('id', $filedLine)->value('pinned'))->toBeTrue()
        ->and($db->table('capture_sessions')->where('id', $moved)->value('client_id'))->toBeNull()
        ->and($db->table('call_notes')->where('id', $movedNote)->value('client_id'))->toBe($friendAcme->id)
        ->and($db->table('request_links')->where('id', $link)->value('client_id'))->toBe($friendSite->id)
        // The owner's own things stay.
        ->and($db->table('capture_sessions')->where('id', $seeded['session'])->value('client_id'))->toBe($seeded['site'])
        ->and($db->table('call_notes')->where('id', $ownNote)->value('client_id'))->toBe($seeded['site'])
        ->and($db->table('client_memory_items')->where('id', $ownLine)->value('client_id'))->toBe($seeded['site'])
        ->and($db->table('client_memory_items')->where('id', $handLine)->value('client_id'))->toBe($seeded['acme'])
        // Nothing is lost, and nothing is left across people.
        ->and($db->table('clients')->count())->toBe($before['clients'] + 3)
        ->and($db->table('capture_sessions')->count())->toBe($before['capture_sessions'])
        ->and($db->table('call_notes')->count())->toBe($before['call_notes'])
        ->and($db->table('client_memory_items')->count())->toBe($before['client_memory_items'])
        ->and($db->table('clients as c')->join('clients as p', 'p.id', '=', 'c.parent_id')->whereColumn('c.user_id', '!=', 'p.user_id')->count())->toBe(0)
        ->and($db->table('capture_sessions as s')->join('clients as c', 'c.id', '=', 's.client_id')->whereColumn('s.user_id', '!=', 'c.user_id')->count())->toBe(0);

    // The rollback keeps the copies and what is in them.
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PLANS)]);
    expect($db->table('clients')->count())->toBe($before['clients'] + 3)
        ->and($db->table('capture_sessions')->where('id', $filed)->value('client_id'))->toBe($friendAcme->id);
    cycleArtisan('migrate');
    expect($db->table('clients')->count())->toBe($before['clients'] + 3);
})->after(function () {
    if (config('database.connections.cycle.driver') === 'sqlite') {
        DB::disconnect('cycle');
        @unlink((string) config('database.connections.cycle.database'));
    }
});

/** What a sent project held (sent_items.session_ids). */
const CYCLE_SENT_ITEMS = '2026_11_25_000001_add_session_ids_to_sent_items';

it('fills what a project sent before this release holds, keeps every row and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    // The session_ids migration and the ones after it.
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SENT_ITEMS)]);
    expect($db->getSchemaBuilder()->hasColumn('sent_items', 'session_ids'))->toBeFalse();

    $now = now();
    $plan = $db->table('plans')->value('id');
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Team', 'plan_id' => $plan, 'created_at' => $now, 'updated_at' => $now]);
    $person = fn (string $email): int => $db->table('users')->insertGetId(['name' => $email, 'email' => $email, 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    [$maker, $other, $recipient] = [$person('maker@example.test'), $person('other@example.test'), $person('to@example.test')];
    $project = function (int $owner, ?string $parent = null) use ($db, $workspace, $now): string {
        $id = (string) Str::ulid();
        $db->table('clients')->insert(['id' => $id, 'workspace_id' => $workspace, 'user_id' => $owner, 'parent_id' => $parent, 'name' => $id, 'created_at' => $now, 'updated_at' => $now]);

        return $id;
    };
    $call = function (int $owner, ?string $client, string $status = 'completed', mixed $deleted = null) use ($db, $workspace, $now): string {
        $id = (string) Str::ulid();
        $db->table('capture_sessions')->insert(['id' => $id, 'workspace_id' => $workspace, 'user_id' => $owner, 'client_id' => $client, 'client_ref' => (string) Str::uuid(),
            'source_device' => 'phone', 'source_app' => 'whatsapp', 'started_at' => $now, 'status' => $status, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => $deleted]);

        return $id;
    };
    $sent = function (string $kind, ?string $session, ?string $client) use ($db, $workspace, $maker, $recipient, $now): string {
        $id = (string) Str::ulid();
        $db->table('sent_items')->insert(['id' => $id, 'workspace_id' => $workspace, 'from_user_id' => $maker, 'to_user_id' => $recipient, 'kind' => $kind,
            'capture_session_id' => $session, 'client_id' => $client, 'title' => 'T', 'sent_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

        return $id;
    };

    $top = $project($maker);
    $sub = $project($maker, $top);
    $below = $project($maker, $sub);
    $inTop = $call($maker, $top);
    $inSub = $call($maker, $sub);
    $inBelow = $call($maker, $below);
    $call($maker, $top, 'recording');
    $call($maker, $top, 'completed', $now);
    $call($maker, $project($maker));
    $call($other, $top);
    $single = $call($maker, null);
    $projectItem = $sent('project', null, $top);
    $empty = $sent('project', null, $project($maker));
    $sessionItem = $sent('session', $single, null);

    cycleArtisan('migrate', ['--step' => 1]);

    $held = fn (string $item): ?array => json_decode((string) $db->table('sent_items')->where('id', $item)->value('session_ids'), true);
    expect(collect($held($projectItem))->sort()->values()->all())->toBe(collect([$inTop, $inSub, $inBelow])->sort()->values()->all())
        ->and($held($empty))->toBe([])
        ->and($db->table('sent_items')->where('id', $sessionItem)->value('session_ids'))->toBeNull()
        ->and($db->table('sent_items')->count())->toBe(3);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SENT_ITEMS)]);
    expect($db->getSchemaBuilder()->hasColumn('sent_items', 'session_ids'))->toBeFalse()
        ->and($db->table('sent_items')->count())->toBe(3);
    cycleArtisan('migrate', ['--step' => 1]);
    expect(collect($held($projectItem))->sort()->values()->all())->toBe(collect([$inTop, $inSub, $inBelow])->sort()->values()->all());
});

/** Automatic titles (capture_sessions.title_auto). */
const CYCLE_TITLE_AUTO = '2026_11_26_000001_add_title_auto_to_capture_sessions';

it('marks automatic titles with a flag that starts false for every recording and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_TITLE_AUTO)]);
    expect($db->getSchemaBuilder()->hasColumn('capture_sessions', 'title_auto'))->toBeFalse();

    $now = now();
    $plan = $db->table('plans')->value('id');
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Team', 'plan_id' => $plan, 'created_at' => $now, 'updated_at' => $now]);
    $user = $db->table('users')->insertGetId(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    foreach (['Budget review', null] as $title) {
        $db->table('capture_sessions')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $workspace, 'user_id' => $user, 'client_ref' => (string) Str::uuid(),
            'source_device' => 'phone', 'source_app' => 'voice_note', 'title' => $title, 'started_at' => $now, 'status' => 'completed', 'created_at' => $now, 'updated_at' => $now]);
    }

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->table('capture_sessions')->where('title_auto', false)->count())->toBe(2)
        ->and($db->table('capture_sessions')->whereNotNull('title')->value('title'))->toBe('Budget review');

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_TITLE_AUTO)]);
    expect($db->getSchemaBuilder()->hasColumn('capture_sessions', 'title_auto'))->toBeFalse()
        ->and($db->table('capture_sessions')->count())->toBe(2);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumn('capture_sessions', 'title_auto'))->toBeTrue();
});

/** The email and Library choices (users.preferences). */
const CYCLE_PREFERENCES = '2026_11_26_000002_add_preferences_to_users';

it('adds the email and Library choices empty for everyone and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PREFERENCES)]);
    $now = now();
    $db->table('users')->insert(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->table('users')->whereNull('email_preferences')->whereNull('console_preferences')->count())->toBe(1);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PREFERENCES)]);
    expect($db->getSchemaBuilder()->hasColumns('users', ['email_preferences']))->toBeFalse()
        ->and($db->table('users')->count())->toBe(1);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumns('users', ['email_preferences', 'console_preferences']))->toBeTrue();
});

/** v1.6's email codes (P1.1). */
const CYCLE_EMAIL_CODES = '2026_11_28_000001_add_email_codes';

it('adds the email codes and keeps every older account\'s password, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_EMAIL_CODES)]);
    expect($db->getSchemaBuilder()->hasTable('email_codes'))->toBeFalse();
    $now = now();
    $db->table('users')->insert(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->table('users')->where('has_password', true)->whereNull('terms_accepted_at')->count())->toBe(1);
    $db->table('email_codes')->insert(['email' => 'a@example.test', 'purpose' => 'sign_in', 'code_hash' => str_repeat('a', 64), 'expires_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_EMAIL_CODES)]);
    expect($db->getSchemaBuilder()->hasTable('email_codes'))->toBeFalse()
        ->and($db->getSchemaBuilder()->hasColumn('users', 'has_password'))->toBeFalse()
        ->and($db->table('users')->count())->toBe(1);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumns('users', ['has_password', 'terms_accepted_at']))->toBeTrue();
});

/** v1.6's entitlements (P1.2). */
const CYCLE_ENTITLEMENTS = '2026_11_28_000002_add_entitlements';

it('adds what plans show and limit, plan end dates and a person\'s overrides, changing no workspace, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ENTITLEMENTS)]);
    expect($db->getSchemaBuilder()->hasColumn('plans', 'badge'))->toBeFalse();
    $now = now();
    // A plan the admin made: the later default plans' migration leaves its workspaces where they are.
    $plan = $db->table('plans')->insertGetId(['key' => 'team', 'name' => 'Team', 'created_at' => $now, 'updated_at' => $now]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Team', 'plan_id' => $plan, 'created_at' => $now, 'updated_at' => $now]);
    $db->table('users')->insert(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate', ['--step' => 1]);
    expect((int) $db->table('workspaces')->where('id', $workspace)->value('plan_id'))->toBe($plan)
        ->and($db->table('workspaces')->where('id', $workspace)->value('plan_expires_at'))->toBeNull()
        ->and($db->table('users')->whereNull('entitlement_overrides')->count())->toBe(1)
        // (`migrate --step` runs every later migration too: the default plans then put three plans on offer.)
        ->and($db->table('plans')->where('on_offer', true)->pluck('key')->sort()->values()->all())->toBe(['business', 'free', 'pro'])
        ->and((int) $db->table('plans')->where('id', $plan)->value('trial_minutes'))->toBe(0)
        ->and($db->table('plans')->where('id', $plan)->value('retention_from'))->toBeNull();
    $db->table('users')->update(['entitlement_overrides' => json_encode(['limits' => ['devices' => 9]])]);
    $db->table('workspaces')->update(['plan_expires_at' => $now]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ENTITLEMENTS)]);
    expect($db->getSchemaBuilder()->hasColumn('users', 'entitlement_overrides'))->toBeFalse()
        ->and($db->getSchemaBuilder()->hasColumn('workspaces', 'plan_expires_at'))->toBeFalse()
        ->and($db->table('workspaces')->where('id', $workspace)->exists())->toBeTrue();
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumns('plans', ['badge', 'color', 'engines', 'retention_from']))->toBeTrue();
});

/** v1.6's own transcription keys (P1.3). */
const CYCLE_TRANSCRIPTION_KEYS = '2026_11_28_000003_add_transcription_keys';

it('adds a person\'s own transcription key, empty for everyone, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_TRANSCRIPTION_KEYS)]);
    $now = now();
    $db->table('users')->insert(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->table('users')->whereNull('transcription_key')->whereNull('transcription_key_last4')->count())->toBe(1);
    $db->table('users')->update(['transcription_key' => 'encrypted-value', 'transcription_key_provider' => 'groq', 'transcription_key_last4' => 'ab12']);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_TRANSCRIPTION_KEYS)]);
    expect($db->getSchemaBuilder()->hasColumn('users', 'transcription_key'))->toBeFalse()->and($db->table('users')->count())->toBe(1);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumns('users', ['transcription_key', 'transcription_key_provider', 'transcription_key_last4', 'transcription_key_checked_at']))->toBeTrue();
});

/** v1.6's default plans (P1.3). */
const CYCLE_DEFAULT_PLANS = '2026_11_28_000004_default_plans';

it('makes Free, Pro and Business, moves Personal and v1.5 Free workspaces to Business, frees the super admins, and puts it all back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_DEFAULT_PLANS)]);
    $now = now();
    $personal = (int) $db->table('plans')->where('key', 'personal')->value('id');
    $oldFree = (int) $db->table('plans')->where('key', 'free')->value('id');
    $custom = $db->table('plans')->insertGetId(['key' => 'team', 'name' => 'Team', 'monthly_minutes' => 100, 'retention_days' => 90, 'created_at' => $now, 'updated_at' => $now]);
    $workspaces = [];
    foreach (['admin' => $personal, 'friend' => $oldFree, 'custom' => $custom] as $name => $plan) {
        $workspaces[$name] = $db->table('workspaces')->insertGetId(['name' => $name, 'plan_id' => $plan, 'created_at' => $now, 'updated_at' => $now]);
    }
    $admin = $db->table('users')->insertGetId(['name' => 'Op', 'email' => 'op@example.test', 'password' => 'x', 'is_super_admin' => true, 'created_at' => $now, 'updated_at' => $now]);
    $plain = $db->table('users')->insertGetId(['name' => 'P', 'email' => 'p@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $session = (string) Str::ulid();
    $db->table('capture_sessions')->insert(['id' => $session, 'workspace_id' => $workspaces['friend'], 'user_id' => $plain, 'client_ref' => 'r1', 'source_device' => 'phone',
        'source_app' => 'whatsapp', 'started_at' => $now->copy()->subYears(2), 'status' => 'completed', 'created_at' => $now->copy()->subYears(2), 'updated_at' => $now]);

    cycleArtisan('migrate', ['--step' => 1]);
    $plans = $db->table('plans')->whereIn('key', ['free', 'pro', 'business'])->get()->keyBy('key');
    $business = (int) $plans['business']->id;
    expect($plans->keys()->sort()->values()->all())->toBe(['business', 'free', 'pro'])
        ->and((bool) $plans['free']->is_default)->toBeTrue()
        ->and((int) $plans['free']->max_devices)->toBe(2)
        // `migrate` runs the later ones again too: since STO-B Free has 2 GB (v1.6 gave it 1 GB); Pro keeps 20 GB.
        ->and((int) $plans['free']->storage_bytes)->toBe(2 * 1024 ** 3)
        ->and((int) $plans['free']->retention_days)->toBe(30)
        ->and((int) $plans['free']->trial_minutes)->toBe(0)
        // The launch's values (2027_01_29, run again by `migrate`) switch Transcription on EchoLedger on for Free; nothing else.
        ->and(json_decode((string) $plans['free']->features, true))->toMatchArray(['platform_transcription' => true])
        ->and(array_diff_key(json_decode((string) $plans['free']->features, true), ['platform_transcription' => true]))->each->toBeFalse()
        ->and(json_decode((string) $plans['pro']->features, true))->toMatchArray(['platform_transcription' => true, 'views' => true, 'double_check' => true, 'screen_moments' => true, 'connector' => true, 'team' => false])
        ->and((int) $plans['pro']->storage_bytes)->toBe(20 * 1024 ** 3)
        ->and((int) $plans['pro']->retention_days)->toBe(365)
        ->and(json_decode((string) $plans['business']->features, true))->each->toBeTrue()
        ->and((int) $plans['business']->storage_bytes)->toBe(100 * 1024 ** 3)
        ->and($plans['business']->retention_from)->not->toBeNull()
        ->and($db->table('plans')->where('is_default', true)->count())->toBe(1)
        // Nobody loses what they have: Personal and the old Free go to Business; a plan the admin made stays.
        ->and((int) $db->table('workspaces')->where('id', $workspaces['admin'])->value('plan_id'))->toBe($business)
        ->and((int) $db->table('workspaces')->where('id', $workspaces['friend'])->value('plan_id'))->toBe($business)
        ->and((int) $db->table('workspaces')->where('id', $workspaces['custom'])->value('plan_id'))->toBe($custom)
        ->and($db->table('plans')->where('id', $custom)->value('retention_from'))->toBeNull()
        ->and(json_decode((string) $db->table('users')->where('id', $admin)->value('entitlement_overrides'), true)['limits'])->each->toBeNull()
        ->and($db->table('users')->where('id', $plain)->value('entitlement_overrides'))->toBeNull()
        // The two-year-old recording is untouched.
        ->and($db->table('capture_sessions')->where('id', $session)->whereNull('deleted_at')->exists())->toBeTrue();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_DEFAULT_PLANS)]);
    expect((int) $db->table('workspaces')->where('id', $workspaces['admin'])->value('plan_id'))->toBe($personal)
        ->and((int) $db->table('workspaces')->where('id', $workspaces['friend'])->value('plan_id'))->toBe($oldFree)
        ->and((int) $db->table('plans')->where('key', 'free')->value('max_devices'))->toBe(3)
        ->and((int) $db->table('plans')->where('key', 'free')->value('monthly_minutes'))->toBe(300)
        ->and($db->table('plans')->whereIn('key', ['pro', 'business'])->exists())->toBeFalse()
        ->and($db->table('users')->where('id', $admin)->value('entitlement_overrides'))->toBeNull()
        ->and($db->getSchemaBuilder()->hasTable('plans_before_v16'))->toBeFalse();
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->table('plans')->whereIn('key', ['free', 'pro', 'business'])->count())->toBe(3);
});

/** v1.6's upgrade requests (P1.4). */
const CYCLE_UPGRADE_REQUESTS = '2026_11_28_000005_create_upgrade_requests_table';

it('adds the upgrade requests, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'A', 'plan_id' => $db->table('plans')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $db->table('upgrade_requests')->insert(['id' => (string) Str::ulid(), 'user_id' => $user, 'workspace_id' => $workspace, 'plan' => 'pro', 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_UPGRADE_REQUESTS)]);
    expect($db->getSchemaBuilder()->hasTable('upgrade_requests'))->toBeFalse()->and($db->table('users')->count())->toBe(1);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasTable('upgrade_requests'))->toBeTrue();
    // A person's requests go with their account.
    $db->table('upgrade_requests')->insert(['id' => (string) Str::ulid(), 'user_id' => $user, 'workspace_id' => $workspace, 'plan' => 'pro', 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('users')->where('id', $user)->delete();
    expect($db->table('upgrade_requests')->count())->toBe(0);
});

/** v1.6's suspend switch (P1.5). */
const CYCLE_SUSPENSION = '2026_11_28_000006_add_suspension_to_users';

it('adds the suspend switch, off for everyone, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SUSPENSION)]);
    $now = now();
    $db->table('users')->insert(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->table('users')->whereNull('suspended_at')->count())->toBe(1);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SUSPENSION)]);
    expect($db->getSchemaBuilder()->hasColumn('users', 'suspended_at'))->toBeFalse()->and($db->table('users')->count())->toBe(1);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumns('users', ['suspended_at', 'suspended_reason']))->toBeTrue();
});

/** v1.6's device identity (P3). */
const CYCLE_DEVICE_IDENTITY = '2026_11_28_000007_add_device_identity';

it('merges one person\'s duplicate devices into the newest, moving what they hold, and puts them back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_DEVICE_IDENTITY)]);
    $now = now();
    $plan = $db->table('plans')->value('id');
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'A', 'plan_id' => $plan, 'created_at' => $now, 'updated_at' => $now]);
    $user = $db->table('users')->insertGetId(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $other = $db->table('users')->insertGetId(['name' => 'B', 'email' => 'b@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $device = function (int $owner, string $name, string $seen, string $platform = 'android') use ($db, $workspace, $now): string {
        $id = strtolower((string) Str::ulid());
        $db->table('devices')->insert(['id' => $id, 'workspace_id' => $workspace, 'user_id' => $owner, 'name' => $name, 'platform' => $platform, 'last_seen_at' => $seen, 'created_at' => $now, 'updated_at' => $now]);
        $db->table('personal_access_tokens')->insert(['tokenable_type' => 'App\\Models\\Device', 'tokenable_id' => $id, 'name' => 'device', 'token' => hash('sha256', $id), 'abilities' => '[]', 'created_at' => $now, 'updated_at' => $now]);

        return $id;
    };
    $old = $device($user, 'samsung SM-S938B', '2026-10-01 10:00:00');
    $newest = $device($user, 'samsung SM-S938B', '2026-11-01 10:00:00');
    $laptop = $device($user, 'samsung SM-S938B', '2026-09-01 10:00:00', 'windows'); // another platform: not a duplicate
    $theirs = $device($other, 'samsung SM-S938B', '2026-08-01 10:00:00');         // another person: not a duplicate
    $session = (string) Str::ulid();
    $db->table('capture_sessions')->insert(['id' => $session, 'workspace_id' => $workspace, 'user_id' => $user, 'device_id' => $old, 'client_ref' => 'r-1', 'source_device' => 'phone',
        'source_app' => 'whatsapp', 'started_at' => $now, 'status' => 'completed', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->table('devices')->where('user_id', $user)->where('platform', 'android')->pluck('id')->all())->toBe([$newest])
        ->and($db->table('devices')->whereIn('id', [$laptop, $theirs])->count())->toBe(2)
        ->and($db->table('capture_sessions')->where('id', $session)->value('device_id'))->toBe($newest)
        ->and($db->table('personal_access_tokens')->where('tokenable_id', $old)->count())->toBe(0)
        ->and($db->table('personal_access_tokens')->where('tokenable_id', $newest)->count())->toBe(1)
        ->and($db->table('device_merges')->count())->toBe(1);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_DEVICE_IDENTITY)]);
    expect($db->table('devices')->where('id', $old)->exists())->toBeTrue()
        ->and($db->table('capture_sessions')->where('id', $session)->value('device_id'))->toBe($old)
        ->and($db->getSchemaBuilder()->hasColumn('devices', 'install_id'))->toBeFalse()
        ->and($db->getSchemaBuilder()->hasTable('device_merges'))->toBeFalse();
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumns('devices', ['install_id', 'name_chosen', 'signed_out_at', 'signed_out_by']))->toBeTrue();
});

/** v1.6's staff notes and Support access (P2.2). */
const CYCLE_ADMIN_NOTES = '2026_11_29_000001_add_admin_notes_and_support_access';

it('adds staff notes and the Support access switch, off for everyone, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ADMIN_NOTES)]);
    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->table('users')->whereNull('support_access_until')->count())->toBe(1)->and($db->table('admin_notes')->count())->toBe(0);
    $db->table('admin_notes')->insert(['user_id' => $user, 'author_id' => null, 'body' => 'Note', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ADMIN_NOTES)]);
    expect($db->getSchemaBuilder()->hasTable('admin_notes'))->toBeFalse()
        ->and($db->getSchemaBuilder()->hasColumn('users', 'support_access_until'))->toBeFalse()
        ->and($db->table('users')->count())->toBe(1);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasTable('admin_notes'))->toBeTrue()->and($db->getSchemaBuilder()->hasColumn('users', 'support_access_until'))->toBeTrue();
    // A person's notes go with their account.
    $db->table('admin_notes')->insert(['user_id' => $user, 'author_id' => null, 'body' => 'Note', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('users')->where('id', $user)->delete();
    expect($db->table('admin_notes')->count())->toBe(0);
});

/** v1.6's plan archive and currency (P2.3). */
const CYCLE_PLAN_ARCHIVE = '2026_11_29_000002_add_archive_and_currency_to_plans';

it('adds the plan archive and the display price in a currency, empty for every plan, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $plans = $db->table('plans')->orderBy('id')->get()->map(fn ($p) => (array) $p)->all();
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PLAN_ARCHIVE)]);
    expect($db->getSchemaBuilder()->hasColumns('plans', ['archived_at', 'price_amount', 'currency']))->toBeFalse()
        ->and($db->table('plans')->count())->toBe(count($plans));
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->table('plans')->whereNotNull('archived_at')->orWhereNotNull('price_amount')->orWhereNotNull('currency')->count())->toBe(0)
        ->and($db->table('plans')->orderBy('id')->get()->map(fn ($p) => (array) $p)->all())->toBe($plans);
});

/** v1.6's staff roles (P2.5). */
const CYCLE_STAFF_ROLES = '2026_11_29_000003_create_staff_roles';

it('adds the four staff roles, gives nobody one, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_STAFF_ROLES)]);
    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'is_super_admin' => true, 'created_at' => $now, 'updated_at' => $now]);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->table('staff_roles')->orderBy('id')->pluck('key')->all())->toBe(['admin', 'support', 'billing', 'read_only'])
        ->and(json_decode((string) $db->table('staff_roles')->where('key', 'admin')->value('permissions'), true))->not->toContain('credentials.manage')
        ->and($db->table('users')->whereNotNull('staff_role_id')->count())->toBe(0)
        ->and((bool) $db->table('users')->where('id', $user)->value('is_super_admin'))->toBeTrue();
    $db->table('users')->where('id', $user)->update(['staff_role_id' => $db->table('staff_roles')->where('key', 'support')->value('id')]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_STAFF_ROLES)]);
    expect($db->getSchemaBuilder()->hasTable('staff_roles'))->toBeFalse()
        ->and($db->getSchemaBuilder()->hasColumn('users', 'staff_role_id'))->toBeFalse()
        ->and($db->table('users')->count())->toBe(1);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->table('staff_roles')->count())->toBe(4);
    // Deleting a role leaves its people as customers, never with a dangling role.
    $custom = $db->table('staff_roles')->insertGetId(['key' => 'x', 'name' => 'X', 'permissions' => '[]', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now]);
    $db->table('users')->where('id', $user)->update(['staff_role_id' => $custom]);
    $db->table('staff_roles')->where('id', $custom)->delete();
    expect($db->table('users')->where('id', $user)->value('staff_role_id'))->toBeNull();
});

/** v1.6's bound pairing codes (P3 Sign in again). */
const CYCLE_BOUND_CODES = '2026_11_29_000004_add_bound_device_to_pairing_codes';

it('adds the device a pairing code signs in again, empty for every code, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_BOUND_CODES)]);
    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'A', 'plan_id' => $db->table('plans')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $db->table('device_pairing_codes')->insert(['workspace_id' => $workspace, 'user_id' => $user, 'code_hash' => hash('sha256', 'X'), 'expires_at' => $now->copy()->addMinutes(10), 'created_at' => $now, 'updated_at' => $now]);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->table('device_pairing_codes')->whereNull('bound_device_id')->count())->toBe(1);
    $device = strtolower((string) Str::ulid());
    $db->table('devices')->insert(['id' => $device, 'workspace_id' => $workspace, 'user_id' => $user, 'name' => 'P', 'platform' => 'android', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('device_pairing_codes')->insert(['workspace_id' => $workspace, 'user_id' => $user, 'code_hash' => hash('sha256', 'Y'), 'expires_at' => $now->copy()->addMinutes(10), 'bound_device_id' => $device, 'created_at' => $now, 'updated_at' => $now]);
    // Removing the row takes its bound codes with it; other codes stay.
    $db->table('devices')->where('id', $device)->delete();
    expect($db->table('device_pairing_codes')->count())->toBe(1);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_BOUND_CODES)]);
    expect($db->getSchemaBuilder()->hasColumn('device_pairing_codes', 'bound_device_id'))->toBeFalse()->and($db->table('device_pairing_codes')->count())->toBe(1);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumn('device_pairing_codes', 'bound_device_id'))->toBeTrue();
});

/** v1.8.1's Share Check results. */
const CYCLE_SHARE_CHECKS = '2026_12_02_000001_create_share_check_results_table';

it('adds the Share Check results, keeps them when their device goes and drops them with their person, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SHARE_CHECKS)]);
    expect($db->getSchemaBuilder()->hasTable('share_check_results'))->toBeFalse();
    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'A', 'plan_id' => $db->table('plans')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $device = strtolower((string) Str::ulid());
    $db->table('devices')->insert(['id' => $device, 'workspace_id' => $workspace, 'user_id' => $user, 'name' => 'Laptop', 'platform' => 'windows', 'created_at' => $now, 'updated_at' => $now]);
    $devices = $db->table('devices')->count();

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumns('share_check_results', ['id', 'user_id', 'device_id', 'platform', 'os_build', 'app_version', 'method', 'result', 'reason', 'meeting_app', 'meeting_app_version', 'share_mode', 'created_at']))->toBeTrue()
        ->and($db->getSchemaBuilder()->hasColumn('share_check_results', 'updated_at'))->toBeFalse();
    $row = ['user_id' => $user, 'device_id' => $device, 'platform' => 'windows', 'os_build' => '10.0.26100', 'app_version' => '1.8.1', 'method' => 'wgc', 'result' => 'pass', 'created_at' => $now];
    $db->table('share_check_results')->insert([$row, ['result' => 'fail'] + $row]);
    // A removed device leaves its results to the matrix, without the device.
    $db->table('devices')->where('id', $device)->delete();
    expect($db->table('share_check_results')->count())->toBe(2)->and($db->table('share_check_results')->whereNotNull('device_id')->count())->toBe(0);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SHARE_CHECKS)]);
    expect($db->getSchemaBuilder()->hasTable('share_check_results'))->toBeFalse()->and($db->table('users')->count())->toBe(1)->and($db->table('devices')->count())->toBe($devices - 1);
    cycleArtisan('migrate', ['--step' => 1]);
    $db->table('share_check_results')->insert(['device_id' => null] + $row);
    $db->table('users')->where('id', $user)->delete();
    expect($db->table('share_check_results')->count())->toBe(0);
});

/** v1.8's missed recordings (P0 0.2). */
const CYCLE_MISSED_RECORDINGS = '2026_12_03_000001_create_missed_recordings_table';

it('adds the missed recordings, one row per event of a device, kept when the device goes and dropped with the person or workspace, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_MISSED_RECORDINGS)]);
    expect($db->getSchemaBuilder()->hasTable('missed_recordings'))->toBeFalse();
    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'A', 'plan_id' => $db->table('plans')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $phone = strtolower((string) Str::ulid());
    $laptop = strtolower((string) Str::ulid());
    foreach ([$phone => 'android', $laptop => 'windows'] as $id => $platform) {
        $db->table('devices')->insert(['id' => $id, 'workspace_id' => $workspace, 'user_id' => $user, 'name' => $platform, 'platform' => $platform, 'created_at' => $now, 'updated_at' => $now]);
    }
    $devices = $db->table('devices')->count();

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumns('missed_recordings', ['id', 'user_id', 'device_id', 'workspace_id', 'client_ref', 'platform', 'app_version', 'source_app', 'call_started_at', 'call_duration_s', 'reason', 'created_at']))->toBeTrue()
        // Contract 1.8.0-c: no free text is kept.
        ->and($db->getSchemaBuilder()->hasColumn('missed_recordings', 'detail'))->toBeFalse()
        ->and($db->getSchemaBuilder()->hasColumn('missed_recordings', 'updated_at'))->toBeFalse();
    $row = fn (string $device, string $ref, array $more = []): array => [
        'id' => strtolower((string) Str::ulid()), 'user_id' => $user, 'device_id' => $device, 'workspace_id' => $workspace, 'client_ref' => $ref, 'platform' => 'android',
        'source_app' => 'whatsapp', 'call_started_at' => $now, 'call_duration_s' => 312, 'reason' => 'helper_not_armed', 'created_at' => $now, ...$more,
    ];
    $db->table('missed_recordings')->insert([$row($phone, 'a'), $row($phone, 'b'), $row($laptop, 'a')]);
    // One row per event of a device: the phone's "a" again is refused, another device's "a" was its own.
    expect(fn () => $db->table('missed_recordings')->insert($row($phone, 'a')))->toThrow(QueryException::class);
    // A removed device leaves its rows to the counts, without the device.
    $db->table('devices')->where('id', $phone)->delete();
    expect($db->table('missed_recordings')->count())->toBe(3)->and($db->table('missed_recordings')->whereNull('device_id')->count())->toBe(2);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_MISSED_RECORDINGS)]);
    expect($db->getSchemaBuilder()->hasTable('missed_recordings'))->toBeFalse()
        ->and($db->table('users')->count())->toBe(1)->and($db->table('devices')->count())->toBe($devices - 1);
    cycleArtisan('migrate', ['--step' => 1]);
    $other = $db->table('workspaces')->insertGetId(['name' => 'B', 'plan_id' => $db->table('plans')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $db->table('missed_recordings')->insert([$row($laptop, 'c'), $row($laptop, 'd', ['workspace_id' => $other, 'device_id' => null])]);
    // A workspace takes its rows with it; the person takes the rest.
    $db->table('workspaces')->where('id', $other)->delete();
    expect($db->table('missed_recordings')->pluck('client_ref')->all())->toBe(['c']);
    $db->table('users')->where('id', $user)->delete();
    expect($db->table('missed_recordings')->count())->toBe(0);
});

/** The v1.8.1 audit's index on the Share Check results (R26). */
const CYCLE_SHARE_CHECK_INDEX = '2026_12_04_000001_add_matrix_index_to_share_check_results';

it('adds one index on what the screen-share matrix groups by, keeps every result, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SHARE_CHECK_INDEX)]);
    $indexes = fn (): array => array_column($db->getSchemaBuilder()->getIndexes('share_check_results'), 'name');
    expect($db->getSchemaBuilder()->hasTable('share_check_results'))->toBeTrue()->and($indexes())->not->toContain('share_check_results_group_index');
    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $row = ['user_id' => $user, 'device_id' => null, 'platform' => 'windows', 'os_build' => '10.0.26100', 'app_version' => '1.8.1', 'method' => 'wgc', 'result' => 'pass', 'created_at' => $now];
    foreach ([$row, ['result' => 'fail'] + $row, ['platform' => 'macos', 'os_build' => '27.3', 'method' => 'guided', 'meeting_app' => 'zoom', 'meeting_app_version' => '6.4.1', 'share_mode' => 'screen'] + $row] as $one) {
        $db->table('share_check_results')->insert($one);
    }
    $rows = fn (): array => $db->table('share_check_results')->orderBy('id')->get()->map(fn (object $r): array => (array) $r)->all();
    $before = $rows();

    // The first migration's three narrower indexes, as it made them (none unique).
    $original = ['share_check_results_matrix_index' => ['platform', 'os_build', 'app_version', 'method'],
        'share_check_results_meeting_index' => ['meeting_app', 'meeting_app_version', 'share_mode'],
        'share_check_results_result_index' => ['result']];
    $narrow = array_keys($original);
    $described = fn (): array => collect($db->getSchemaBuilder()->getIndexes('share_check_results'))->mapWithKeys(fn (array $i): array => [$i['name'] => $i])->all();
    $asMade = function () use ($described, $original): void {
        $now = array_intersect_key($described(), $original);
        expect(array_map(fn (array $i): array => $i['columns'], $now))->toEqual($original)
            ->and(array_filter($now, fn (array $i): bool => (bool) $i['unique']))->toBe([]);
    };
    $asMade();

    cycleArtisan('migrate', ['--step' => 1]);
    $index = collect($db->getSchemaBuilder()->getIndexes('share_check_results'))->firstWhere('name', 'share_check_results_group_index');
    expect($index)->not->toBeNull()
        ->and($index['columns'])->toBe(['platform', 'os_build', 'app_version', 'method', 'meeting_app', 'meeting_app_version', 'share_mode', 'result', 'created_at'])
        ->and($index['unique'])->toBeFalse()
        // It takes the place of the three narrower ones; the date's own index stays for pruning.
        ->and(array_intersect($indexes(), $narrow))->toBe([])
        ->and($indexes())->toContain('share_check_results_created_at_index')
        ->and($rows())->toBe($before);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SHARE_CHECK_INDEX)]);
    expect($indexes())->not->toContain('share_check_results_group_index')->and($rows())->toBe($before);
    $asMade();
    cycleArtisan('migrate', ['--step' => 1]);
    expect($indexes())->toContain('share_check_results_group_index')->and(array_intersect($indexes(), $narrow))->toBe([]);
});

/** v1.8.1's plain words in the Pro plan's description (D-129). */
const CYCLE_PRO_PLAIN_WORDS = '2026_12_05_000001_plain_words_in_the_pro_plan_description';

it('says the Pro plan in plain words where its description is still v1.6\'s, leaves one the operator edited, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $v16 = 'Transcripts made for you, Roman Urdu and English views, double-check, screen moments and Claude or ChatGPT.';
    $plain = 'Transcripts made for you, Roman Urdu and English views, double-check, screen moments and asking an AI assistant.';
    $description = fn (string $key): ?string => $db->table('plans')->where('key', $key)->value('description');
    // Every plan as stored, the Pro plan's words left out: nothing else changes either way, not even updated_at.
    // (Live Assist's limits, the storage fields, Keep recordings for's and Screen help's looks, the pages after a call, and the
    // launch's plan values with Free's description, later migrations rolled back with it, are left out too.)
    $rest = fn (): array => $db->table('plans')->orderBy('id')->get()->map(fn (object $p): array => array_diff_key((array) $p, ['description' => true,
        'assist_minutes' => true, 'assist_usd' => true, 'practice_minutes' => true, 'practice_usd' => true,
        'storage_bytes' => true, 'addons_allowed' => true, 'full_device_days' => true,
        'max_retention_days' => true, 'default_retention_days' => true, 'never_delete_allowed' => true, 'screen_looks' => true,
        'prep_builds' => true, 'deeper_units' => true, 'prep_usd' => true, 'monthly_minutes' => true, 'engines' => true, 'features' => true, 'seats' => true, 'pages_a_month' => true]))->all();
    $others = fn (): array => $db->table('plans')->whereNotIn('key', ['pro', 'free'])->orderBy('key')->pluck('description', 'key')->all();
    expect($description('pro'))->toBe($plain);
    $before = [$others(), $rest()];

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PRO_PLAIN_WORDS)]);
    expect($description('pro'))->toBe($v16)->and([$others(), $rest()])->toBe($before);
    sleep(1);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($description('pro'))->toBe($plain)->and([$others(), $rest()])->toBe($before);

    // A description the operator wrote on the Plans page is theirs: neither way changes it.
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PRO_PLAIN_WORDS)]);
    $edited = 'Everything in Free, and transcripts made for you. Ask Claude about your calls.';
    $db->table('plans')->where('key', 'pro')->update(['description' => $edited]);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($description('pro'))->toBe($edited);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PRO_PLAIN_WORDS)]);
    expect($description('pro'))->toBe($edited);
    cycleArtisan('migrate', ['--step' => 1]);
});

/** v1.8.1's plain words in the "Transcription failed" notifications already sent (D-131). */
const CYCLE_FAILED_WORDS = '2026_12_05_000002_plain_words_in_transcription_failed_notifications';

it('rewrites the "Transcription failed" notifications already sent in plain words, leaves the others, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_FAILED_WORDS)]);
    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $notification = fn (string $id, string $kind, string $body) => $db->table('notifications')->insert(['id' => $id, 'type' => 'Filament\\Notifications\\DatabaseNotification',
        'notifiable_type' => 'App\\Models\\User', 'notifiable_id' => $user, 'created_at' => $now, 'updated_at' => $now,
        'data' => json_encode(['title' => 'x', 'body' => $body, 'viewData' => ['kind' => $kind, 'session_id' => '01JZZZZZZZZZZZZZZZZZZZZZZZ', 'escaped' => true]])]);
    $notification('00000000-0000-4000-8000-000000000001', 'transcript_failed', 'Call: Gemini could not read the audio.');
    $notification('00000000-0000-4000-8000-000000000002', 'transcript_ready', 'Call');
    $body = fn (string $id): string => (string) json_decode((string) $db->table('notifications')->where('id', $id)->value('data'), true)['body'];

    cycleArtisan('migrate', ['--step' => 1]);
    // Its recording is gone: the plain reason alone.
    expect($body('00000000-0000-4000-8000-000000000001'))->toBe(e(TranscriptErrorCode::plainWords(null)))
        ->and($body('00000000-0000-4000-8000-000000000002'))->toBe('Call');

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_FAILED_WORDS)]);
    expect($body('00000000-0000-4000-8000-000000000001'))->not->toContain('Gemini')->and($db->table('notifications')->count())->toBe(2);
    cycleArtisan('migrate', ['--step' => 1]);
});

/** v1.8.1's plain words in the AI's stored reasons. */
const CYCLE_AI_REASONS = '2026_12_05_000003_plain_words_in_stored_ai_errors';

it('says the AI\'s stored reasons that name a provider in plain words, leaves plain ones, and can go back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_AI_REASONS)]);
    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'A', 'plan_id' => $db->table('plans')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $client = (string) Str::ulid();
    $db->table('clients')->insert(['id' => $client, 'workspace_id' => $workspace, 'user_id' => $user, 'name' => 'Acme', 'created_at' => $now, 'updated_at' => $now]);
    $session = (string) Str::ulid();
    $db->table('capture_sessions')->insert(['id' => $session, 'workspace_id' => $workspace, 'user_id' => $user, 'client_ref' => 'r1', 'source_device' => 'phone',
        'source_app' => 'whatsapp', 'started_at' => $now, 'status' => 'completed', 'created_at' => $now, 'updated_at' => $now]);
    $note = fn (string $id, string $session, ?string $error) => $db->table('call_notes')->insert(['id' => $id, 'workspace_id' => $workspace, 'client_id' => $client,
        'capture_session_id' => $session, 'status' => 'failed', 'error' => $error, 'created_at' => $now, 'updated_at' => $now]);
    $other = (string) Str::ulid();
    $db->table('capture_sessions')->insert(['id' => $other, 'workspace_id' => $workspace, 'user_id' => $user, 'client_ref' => 'r2', 'source_device' => 'phone',
        'source_app' => 'whatsapp', 'started_at' => $now, 'status' => 'completed', 'created_at' => $now, 'updated_at' => $now]);
    $note($named = (string) Str::ulid(), $session, 'Claude did not return the notes in the expected form.');
    $note($plain = (string) Str::ulid(), $other, 'The transcript is not ready yet.');
    $db->table('client_briefs')->insert(['id' => $brief = (string) Str::ulid(), 'workspace_id' => $workspace, 'client_id' => $client, 'sections' => '{}',
        'status' => 'failed', 'error' => 'Missing credential anthropic.api_key. Add it on Admin → API Credentials.', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('client_files')->insert(['id' => $file = (string) Str::ulid(), 'workspace_id' => $workspace, 'user_id' => $user, 'client_id' => $client, 'name' => 'Scope.pdf',
        // The SDK's JSON for a 529, with no model name in it.
        'mime' => 'application/pdf', 'size_bytes' => 10, 'status' => 'failed', 'error' => "{\n    \"status\": 529,\n    \"body\": {\n        \"type\": \"error\",\n        \"error\": {\n            \"type\": \"overloaded_error\",\n            \"message\": \"Overloaded\"\n        }\n    }\n}",
        'created_at' => $now, 'updated_at' => $now]);
    $views = fn (string $error): string => (string) json_encode(['views' => ['status' => 'failed', 'error' => $error, 'fingerprint' => 'f'], 'model' => 'x']);
    $db->table('transcripts')->insert(['id' => $declined = (string) Str::ulid(), 'capture_session_id' => $session, 'kind' => 'final', 'provider' => 'groq',
        'status' => 'completed', 'meta' => $views('Claude declined to convert this transcript.'), 'created_at' => $now, 'updated_at' => $now]);
    $db->table('transcripts')->insert(['id' => $kept = (string) Str::ulid(), 'capture_session_id' => $other, 'kind' => 'final', 'provider' => 'groq',
        'status' => 'completed', 'meta' => $views('The views could not be made.'), 'created_at' => $now, 'updated_at' => $now]);
    $error = fn (string $table, string $id): ?string => $db->table($table)->where('id', $id)->value('error');
    $viewsError = fn (string $id): ?string => json_decode((string) $db->table('transcripts')->where('id', $id)->value('meta'), true)['views']['error'] ?? null;

    cycleArtisan('migrate', ['--step' => 1]);
    $unavailable = ClaudeClientAi::UNAVAILABLE;
    expect($error('call_notes', $named))->toBe($unavailable)
        ->and($error('call_notes', $plain))->toBe('The transcript is not ready yet.')
        ->and($error('client_briefs', $brief))->toBe(ClientWorkspace::NOT_SET_UP)
        ->and($error('client_files', $file))->toBe($unavailable)
        ->and($viewsError($declined))->toBe($unavailable)
        ->and($viewsError($kept))->toBe('The views could not be made.')
        ->and(json_decode((string) $db->table('transcripts')->where('id', $declined)->value('meta'), true)['model'])->toBe('x');

    // down() leaves them plain; up() again changes nothing.
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_AI_REASONS)]);
    expect($error('call_notes', $named))->toBe($unavailable);
    cycleArtisan('migrate', ['--step' => 1]);
    expect($error('call_notes', $named))->toBe($unavailable)->and($viewsError($declined))->toBe($unavailable);
});

/** 2.0.0-a's interface flags. */
const CYCLE_INTERFACE_FLAGS = '2026_12_10_000001_create_interface_flags_table';

it('adds the interface flags and Switch back to classic, and takes them away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_INTERFACE_FLAGS)]);
    expect($db->getSchemaBuilder()->hasTable('interface_flags'))->toBeFalse()
        ->and($db->getSchemaBuilder()->hasColumn('users', 'ui_classic'))->toBeFalse();

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasTable('interface_flags'))->toBeTrue()
        ->and($db->getSchemaBuilder()->hasColumn('users', 'ui_classic'))->toBeTrue();
    // (Since 2.0.0-g the design switch, run with the later ones, has made a row for every ui_v2 flag already.)
    $db->table('interface_flags')->updateOrInsert(['flag' => 'ui_v2.home'], ['everyone' => true, 'percent' => 0, 'created_at' => now(), 'updated_at' => now()]);

    // `migrate --step` runs every pending migration, each in its own batch: the later ones go back first.
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_INTERFACE_FLAGS)]);
    expect($db->getSchemaBuilder()->hasTable('interface_flags'))->toBeFalse();
    cycleArtisan('migrate', ['--step' => 1]);
    // Only the design switch's opt-in rows: the one saved before is gone with its table.
    expect($db->table('interface_flags')->where('everyone', true)->count())->toBe(0)
        ->and($db->table('interface_flags')->count())->toBe(11);
});

/** Live Assist's tables (v1.9 L1). */
const CYCLE_ASSIST = '2026_12_10_000002_create_assist_tables';

it('adds Live Assist\'s tables and takes them away again', function () {
    $db = cycleConnection();
    $tables = ['assist_preps', 'assist_prep_documents', 'assist_sessions', 'assist_turns', 'assist_suggestions', 'assist_usage'];
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ASSIST)]);
    foreach ($tables as $table) {
        expect($db->getSchemaBuilder()->hasTable($table))->toBeFalse($table);
    }
    cycleArtisan('migrate', ['--step' => 1]);
    foreach ($tables as $table) {
        expect($db->getSchemaBuilder()->hasTable($table))->toBeTrue($table);
    }
});

/** Live Assist's report columns (v1.9 L7). */
const CYCLE_ASSIST_REPORTS = '2026_12_10_000003_assist_reports';

it('adds the memory lines\' link to a Live Assist report and the plans its numbers ran on, and takes them away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ASSIST_REPORTS)]);
    expect($db->getSchemaBuilder()->hasColumn('client_memory_items', 'assist_session_id'))->toBeFalse()
        ->and($db->getSchemaBuilder()->hasColumn('assist_sessions', 'plan'))->toBeFalse()
        ->and($db->getSchemaBuilder()->hasColumn('assist_usage', 'plan'))->toBeFalse()
        ->and($db->getSchemaBuilder()->hasTable('assist_sessions'))->toBeTrue();

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumn('client_memory_items', 'assist_session_id'))->toBeTrue()
        ->and($db->getSchemaBuilder()->hasColumn('assist_sessions', 'plan'))->toBeTrue()
        ->and($db->getSchemaBuilder()->hasColumn('assist_usage', 'plan'))->toBeTrue();
});

/** Live Assist's settings (v1.9 L8). */
const CYCLE_ASSIST_SETTINGS = '2026_12_10_000004_add_assist_settings_to_users';

it('adds Live Assist\'s settings to people, and takes them away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ASSIST_SETTINGS)]);
    expect($db->getSchemaBuilder()->hasColumn('users', 'assist_settings'))->toBeFalse();

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumn('users', 'assist_settings'))->toBeTrue();
});

/** Live Assist's claims (v1.9). */
const CYCLE_ASSIST_CLAIMS = '2026_12_10_000005_add_claims_to_assist_sessions';

it('adds the relay\'s claims and the report\'s requeue to Live Assist sessions, and takes them away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ASSIST_CLAIMS)]);
    expect($db->getSchemaBuilder()->hasColumns('assist_sessions', ['claimed_cents', 'claimed_at', 'report_requeued_at']))->toBeFalse();

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumns('assist_sessions', ['claimed_cents', 'claimed_at', 'report_requeued_at']))->toBeTrue();
});

/** Invite links (v1.8 P6.3). */
const CYCLE_INVITE_LINKS = '2026_12_10_000006_create_workspace_invite_links';

it('adds the invite links, and takes them away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_INVITE_LINKS)]);
    expect($db->getSchemaBuilder()->hasTable('workspace_invite_links'))->toBeFalse();

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasTable('workspace_invite_links'))->toBeTrue();
});

/** Live Assist's limits on the plans (v2.0). */
const CYCLE_ASSIST_PLAN_LIMITS = '2026_12_17_000001_add_live_assist_limits_to_plans';

it('adds Live Assist\'s limits to the plans with the owner\'s values, and takes them away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    expect((int) $db->table('plans')->where('key', 'pro')->value('assist_minutes'))->toBe(300)
        // Business's seeded $60 is $3 since the 16 Dec values (2027_01_15_000001, checked at the end of this file).
        ->and((float) $db->table('plans')->where('key', 'business')->value('assist_usd'))->toBe(3.0)
        ->and((int) $db->table('plans')->where('key', 'free')->value('practice_minutes'))->toBe(30);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ASSIST_PLAN_LIMITS)]);
    expect($db->getSchemaBuilder()->hasColumns('plans', ['assist_minutes', 'assist_usd', 'practice_minutes', 'practice_usd']))->toBeFalse()
        ->and($db->table('plans')->where('key', 'pro')->exists())->toBeTrue();

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumns('plans', ['assist_minutes', 'assist_usd', 'practice_minutes', 'practice_usd']))->toBeTrue();
});

/** Live Assist's transport on the sessions (1.9.0-q). */
const CYCLE_ASSIST_TRANSPORT = '2026_12_18_000001_add_transport_to_assist_sessions';

it('adds the transport to Live Assist sessions as the relay\'s for those before, and takes it away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ASSIST_TRANSPORT)]);
    expect($db->getSchemaBuilder()->hasColumn('assist_sessions', 'transport'))->toBeFalse();

    cycleArtisan('migrate', ['--step' => 1]);
    $transport = collect($db->getSchemaBuilder()->getColumns('assist_sessions'))->firstWhere('name', 'transport');
    expect($transport)->not->toBeNull()->and((string) $transport['default'])->toContain('relay');
});

/** The design switch (2.0.0-g): two migrations, the columns, then their values. */
const CYCLE_DESIGN_SWITCH = '2026_12_19_000001_add_design_switch_columns';

/** Runs the design switch's two migrations' up() again on the cycle database, as a deploy that stopped half-way would. */
function rerunDesignSwitch(): void
{
    $default = config('database.default');
    config(['database.default' => 'cycle']);
    try {
        (require base_path('database/migrations/2026_12_19_000001_add_design_switch_columns.php'))->up();
        (require base_path('database/migrations/2026_12_19_000002_fill_design_switch.php'))->up();
    } finally {
        config(['database.default' => $default]);
    }
}

it('maps classic to the design choice, opens the new screens on opt-in, and goes back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_DESIGN_SWITCH)]);
    $db->table('interface_flags')->delete(); // the rows the fresh migrate made: start from a 2.0.0-a server's own
    $now = now();
    $classic = $db->table('users')->insertGetId(['name' => 'Classic', 'email' => 'classic@example.test', 'password' => 'x', 'ui_classic' => true, 'created_at' => $now, 'updated_at' => $now]);
    $plain = $db->table('users')->insertGetId(['name' => 'Plain', 'email' => 'plain@example.test', 'password' => 'x', 'ui_classic' => false, 'created_at' => $now, 'updated_at' => $now]);
    $row = fn (string $flag, bool $everyone = false, int $percent = 0, string $workspaces = '[]', string $people = '[]'): array => ['flag' => $flag, 'everyone' => $everyone,
        'percent' => $percent, 'workspace_ids' => $workspaces, 'user_ids' => $people, 'created_at' => $now, 'updated_at' => $now];
    $db->table('interface_flags')->insert([
        $row('ui_v2.home', everyone: true),
        $row('ui_v2.library', people: '[7]'),
        $row('ui_v2.ask', workspaces: '[3,4]'),
        $row('ui_v2.live', percent: 25, people: '[9]'),
        $row('live_assist', people: '[5,6]'),
    ]);

    cycleArtisan('migrate', ['--step' => 1]);
    $availability = fn (string $flag): ?string => $db->table('interface_flags')->where('flag', $flag)->value('availability');
    $column = fn (string $flag, string $name): mixed => $db->table('interface_flags')->where('flag', $flag)->value($name);
    expect($db->table('users')->where('id', $classic)->value('ui_design'))->toBe('classic')
        ->and($db->table('users')->where('id', $plain)->value('ui_design'))->toBeNull()
        ->and($availability('ui_v2.home'))->toBe('everyone')
        ->and($availability('ui_v2.library'))->toBe('opt_in')->and($column('ui_v2.library', 'user_ids'))->toBe('[7]')
        ->and($availability('ui_v2.ask'))->toBe('opt_in')->and($column('ui_v2.ask', 'workspace_ids'))->toBe('[3,4]')
        ->and($availability('ui_v2.live'))->toBe('opt_in')->and((int) $column('ui_v2.live', 'percent'))->toBe(25)->and($column('ui_v2.live', 'user_ids'))->toBe('[9]')
        ->and($availability('live_assist'))->toBe('off')->and($column('live_assist', 'user_ids'))->toBe('[5,6]')
        ->and($availability('ui_v2.shell'))->toBe('opt_in')
        ->and($db->table('interface_flags')->whereIn('flag', ['ui_v2.shell', 'ui_v2.website', 'ui_v2.admin'])->count())->toBe(3);

    // Changes made after the deploy, on purpose: an admin's choices (one of them "off") and a person's own.
    $db->table('interface_flags')->where('flag', 'ui_v2.settings')->update(['availability' => 'everyone', 'everyone' => true]);
    $db->table('interface_flags')->where('flag', 'ui_v2.shell')->update(['availability' => 'off']);
    $db->table('interface_flags')->where('flag', 'ui_v2.library')->update(['user_ids' => '[7,8]']);
    $db->table('users')->where('id', $plain)->update(['ui_design' => 'v2']);
    $snapshot = fn (): array => [
        $db->table('interface_flags')->orderBy('flag')->get()->map(fn (object $r): array => (array) $r)->all(),
        $db->table('users')->orderBy('id')->get(['id', 'ui_classic', 'ui_design'])->map(fn (object $r): array => (array) $r)->all(),
    ];
    $before = $snapshot();

    // Run both again (a deploy that stopped half-way): every row and every choice stays as it is.
    rerunDesignSwitch();
    expect($snapshot())->toBe($before)
        ->and($availability('ui_v2.shell'))->toBe('off')->and($availability('ui_v2.settings'))->toBe('everyone')
        ->and($db->table('users')->where('id', $plain)->value('ui_design'))->toBe('v2');

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_DESIGN_SWITCH)]);
    expect($db->getSchemaBuilder()->hasColumn('users', 'ui_design'))->toBeFalse()
        ->and($db->getSchemaBuilder()->hasColumn('interface_flags', 'availability'))->toBeFalse()
        ->and((bool) $db->table('users')->where('id', $classic)->value('ui_classic'))->toBeTrue()
        ->and((bool) $db->table('interface_flags')->where('flag', 'ui_v2.home')->value('everyone'))->toBeTrue()
        ->and($column('live_assist', 'user_ids'))->toBe('[5,6]');

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumn('users', 'ui_design'))->toBeTrue();
});

/** The initials' colour (BE-06, 2.0.0-r §6). */
const CYCLE_AVATAR_COLOR = '2027_01_02_000001_add_avatar_color_to_users';

it('adds the initials\' colour with every earlier person left null and coloured by their id, and takes it away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_AVATAR_COLOR)]);
    expect($db->getSchemaBuilder()->hasColumn('users', 'avatar_color'))->toBeFalse();
    $now = now();
    $ids = collect(range(1, 9))->map(fn (int $i): int => (int) $db->table('users')->insertGetId(['name' => "Person {$i}", 'email' => "person{$i}@example.test", 'password' => 'x',
        'created_at' => $now, 'updated_at' => $now]))->all();

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumn('users', 'avatar_color'))->toBeTrue();
    foreach ($ids as $id) {
        $row = (array) $db->table('users')->where('id', $id)->first();
        // Nothing is filled in: each earlier person's colour is their id's, the same on every device.
        expect($row['avatar_color'])->toBeNull()
            ->and((new User)->newFromBuilder($row)->avatarColor())->toBe($id % 8);
    }

    // Down drops the column; up again brings it back, empty.
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_AVATAR_COLOR)]);
    expect($db->getSchemaBuilder()->hasColumn('users', 'avatar_color'))->toBeFalse();
    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumn('users', 'avatar_color'))->toBeTrue()
        ->and($db->table('users')->whereNotNull('avatar_color')->count())->toBe(0);
});

/** Call rules (B5, 2.0.0-w). */
const CYCLE_CALL_RULES = '2027_01_03_000001_create_call_rules';

it('adds the call rules table and the settings column empty, and takes both away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_CALL_RULES)]);
    expect($db->getSchemaBuilder()->hasTable('call_rules'))->toBeFalse()
        ->and($db->getSchemaBuilder()->hasColumn('users', 'call_settings'))->toBeFalse();
    $now = now();
    $id = (int) $db->table('users')->insertGetId(['name' => 'Person', 'email' => 'person@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasTable('call_rules'))->toBeTrue()
        ->and($db->getSchemaBuilder()->hasTable('call_declined_offers'))->toBeTrue()
        ->and($db->table('users')->where('id', $id)->value('call_settings'))->toBeNull()
        ->and($db->table('call_rules')->count())->toBe(0);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_CALL_RULES)]);
    expect($db->getSchemaBuilder()->hasTable('call_rules'))->toBeFalse()
        ->and($db->getSchemaBuilder()->hasTable('call_declined_offers'))->toBeFalse()
        ->and($db->table('users')->where('id', $id)->value('name'))->toBe('Person');
});

/** Improve's jobs (RTX-01, 2.0.0-ab). */
const CYCLE_RETRANSCRIBE_JOBS = '2027_01_04_000001_create_retranscribe_jobs';

it('takes Improve\'s jobs away again, and leaves no earlier version the release before cannot read', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $now = now();
    $plan = $db->table('plans')->value('id');
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Team', 'plan_id' => $plan, 'created_at' => $now, 'updated_at' => $now]);
    $user = $db->table('users')->insertGetId(['name' => 'A', 'email' => 'a@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $session = function () use ($db, $workspace, $user, $now): string {
        $id = (string) Str::ulid();
        $db->table('capture_sessions')->insert(['id' => $id, 'workspace_id' => $workspace, 'user_id' => $user, 'client_ref' => (string) Str::uuid(),
            'source_device' => 'phone', 'source_app' => 'whatsapp', 'started_at' => $now, 'status' => 'completed', 'created_at' => $now, 'updated_at' => $now]);

        return $id;
    };
    $transcript = function (string $session, string $kind, string $provider, int $daysAgo, ?string $job = null, string $status = 'completed') use ($db, $now): string {
        $id = (string) Str::ulid();
        $db->table('transcripts')->insert(['id' => $id, 'capture_session_id' => $session, 'kind' => $kind, 'provider' => $provider, 'status' => $status,
            'provider_job_id' => $job, 'completed_at' => $now->copy()->subDays($daysAgo), 'created_at' => $now, 'updated_at' => $now]);

        return $id;
    };
    // Improved twice: two earlier versions (two engines). The newest becomes the second version again, the older goes.
    $twice = $session();
    $final = $transcript($twice, 'final', 'elevenlabs', 0);
    $newer = $transcript($twice, 'previous', 'groq', 1);
    $older = $transcript($twice, 'previous', 'assemblyai', 5, 'aai_job_1');
    // A second version already there stays the one; the earlier version goes.
    $both = $session();
    $transcript($both, 'final', 'elevenlabs', 0);
    $alternate = $transcript($both, 'alternate', 'assemblyai', 2);
    $gone = $transcript($both, 'previous', 'groq', 1);
    // A second version that failed does not count: it goes (with the engine's copy), and the earlier version takes its place.
    $failedOne = $session();
    $transcript($failedOne, 'final', 'elevenlabs', 0);
    $failed = $transcript($failedOne, 'alternate', 'groq', 0, 'groq_job_1', 'failed');
    $restored = $transcript($failedOne, 'previous', 'assemblyai', 3);
    $db->table('retranscribe_jobs')->insert(['id' => (string) Str::ulid(), 'capture_session_id' => $twice, 'user_id' => $user, 'transcript_id' => $final,
        'status' => 'done', 'progress' => 100, 'minutes' => 2, 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_RETRANSCRIBE_JOBS)]);
    $kind = fn (string $id): ?string => $db->table('transcripts')->where('id', $id)->value('kind');
    expect($db->getSchemaBuilder()->hasTable('retranscribe_jobs'))->toBeFalse()
        ->and($db->table('transcripts')->where('kind', 'previous')->count())->toBe(0)
        ->and($kind($final))->toBe('final')
        ->and($kind($newer))->toBe('alternate')
        ->and($kind($older))->toBeNull()
        ->and($kind($alternate))->toBe('alternate')
        ->and($kind($gone))->toBeNull()
        ->and($kind($failed))->toBeNull()
        ->and($kind($restored))->toBe('alternate')
        // The engine's copy of a removed one is deleted as Re-transcribe deletes it.
        ->and($db->table('provider_deletions')->where('provider', 'assemblyai')->where('provider_job_id', 'aai_job_1')->exists())->toBeTrue()
        ->and($db->table('provider_deletions')->where('provider', 'groq')->where('provider_job_id', 'groq_job_1')->exists())->toBeTrue();

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasTable('retranscribe_jobs'))->toBeTrue()
        ->and($db->getSchemaBuilder()->hasColumn('retranscribe_jobs', 'minutes'))->toBeTrue()
        ->and($db->table('transcripts')->where('capture_session_id', $twice)->count())->toBe(2);
});

/** Refused live sessions' counts (ADM-01, 2.0.0-ad). */
const CYCLE_STT_REFUSALS = '2027_01_05_000001_create_stt_refusals';

it('adds the refused live sessions\' counts empty, and takes them away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_STT_REFUSALS)]);
    expect($db->getSchemaBuilder()->hasTable('stt_refusals'))->toBeFalse();

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasTable('stt_refusals'))->toBeTrue()
        ->and($db->table('stt_refusals')->count())->toBe(0);
    $db->table('stt_refusals')->insert(['day' => now()->toDateString(), 'kind' => 'no_credit', 'source' => 'captions', 'reporter' => 'app', 'total' => 1,
        'last_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_STT_REFUSALS)]);
    expect($db->getSchemaBuilder()->hasTable('stt_refusals'))->toBeFalse();
});

/** When a project was archived (UX-09, 2.0.0-ai). */
const CYCLE_PROJECT_ARCHIVE = '2027_01_06_000001_add_archived_at_to_clients';

it('adds when a project was archived, empty for every project, and takes it away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PROJECT_ARCHIVE)]);
    expect($db->getSchemaBuilder()->hasColumn('clients', 'archived_at'))->toBeFalse();
    $now = now();
    $user = (int) $db->table('users')->insertGetId(['name' => 'Person', 'email' => 'person@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $workspace = (int) $db->table('workspaces')->insertGetId(['name' => 'Person', 'plan_id' => (int) $db->table('plans')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $db->table('clients')->insert(['id' => '01JB0000000000000000000001', 'workspace_id' => $workspace, 'user_id' => $user, 'name' => 'Acme', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumn('clients', 'archived_at'))->toBeTrue()
        ->and($db->table('clients')->value('archived_at'))->toBeNull();
    $db->table('clients')->update(['archived_at' => $now]);

    // Going back shows the project again, as the release before lists every project.
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PROJECT_ARCHIVE)]);
    expect($db->getSchemaBuilder()->hasColumn('clients', 'archived_at'))->toBeFalse()
        ->and($db->table('clients')->value('name'))->toBe('Acme');
})->after(function () {
    if (config('database.connections.cycle.driver') === 'sqlite') {
        DB::disconnect('cycle');
        @unlink((string) config('database.connections.cycle.database'));
    }
});

/** A recording's mode (REC-02, 2.0.0-ag). */
const CYCLE_RECORDING_MODE = '2027_01_07_000001_add_recording_mode_to_capture_sessions';

it('adds a recording\'s mode empty, and takes it away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    expect($db->getSchemaBuilder()->hasColumn('capture_sessions', 'recording_mode'))->toBeTrue();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_RECORDING_MODE)]);
    expect($db->getSchemaBuilder()->hasColumn('capture_sessions', 'recording_mode'))->toBeFalse();

    cycleArtisan('migrate', ['--step' => 1]);
    expect($db->getSchemaBuilder()->hasColumn('capture_sessions', 'recording_mode'))->toBeTrue();
});

/** The storage limits migrations (STO-B): the audio's own Trash time, the counters, the alert level, the plans' storage fields and bonus storage. */
const CYCLE_STORAGE = '2027_01_09_000001_add_audio_deleted_at_to_capture_sessions';

it('adds storage counting, alerts, plan storage and bonus storage, keeps every row, and puts the plans back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $schema = $db->getSchemaBuilder();
    expect($schema->hasColumns('users', ['used_bytes', 'storage_counted_at', 'alert_level', 'alert_sent_at']))->toBeTrue()
        ->and($schema->hasColumns('capture_sessions', ['size_bytes', 'audio_deleted_at']))->toBeTrue()
        ->and($schema->hasColumns('plans', ['addons_allowed', 'full_device_days']))->toBeTrue()
        ->and($schema->hasTable('storage_bonuses'))->toBeTrue()
        ->and((int) $db->table('plans')->where('key', 'free')->value('storage_bytes'))->toBe(2 * 1024 ** 3)
        ->and((bool) $db->table('plans')->where('key', 'free')->value('addons_allowed'))->toBeFalse()
        // Paid storage is never cut on deploy: Pro keeps its 20 GB.
        ->and((int) $db->table('plans')->where('key', 'pro')->value('storage_bytes'))->toBe(20 * 1024 ** 3)
        ->and((int) $db->table('plans')->where('key', 'pro')->value('full_device_days'))->toBe(7)
        ->and((int) $db->table('plans')->where('key', 'business')->value('storage_bytes'))->toBe(100 * 1024 ** 3);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_STORAGE)]);
    expect($schema->hasColumn('users', 'used_bytes'))->toBeFalse()
        ->and($schema->hasColumn('users', 'alert_level'))->toBeFalse()
        ->and($schema->hasColumn('capture_sessions', 'size_bytes'))->toBeFalse()
        ->and($schema->hasColumn('capture_sessions', 'audio_deleted_at'))->toBeFalse()
        ->and($schema->hasColumn('plans', 'addons_allowed'))->toBeFalse()
        ->and($schema->hasTable('storage_bonuses'))->toBeFalse()
        ->and($schema->hasTable('plans_before_storage'))->toBeFalse()
        ->and((int) $db->table('plans')->where('key', 'free')->value('storage_bytes'))->toBe(1024 ** 3)
        ->and((int) $db->table('plans')->where('key', 'pro')->value('storage_bytes'))->toBe(20 * 1024 ** 3);

    // A library made before: the counters start right, and a Pro the admin already changed keeps its size.
    $now = now();
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Home', 'plan_id' => (int) $db->table('plans')->where('key', 'free')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $user = $db->table('users')->insertGetId(['name' => 'P', 'email' => 'p@example.test', 'password' => 'x', 'current_workspace_id' => $workspace, 'created_at' => $now, 'updated_at' => $now]);
    $session = (string) Str::ulid();
    $db->table('capture_sessions')->insert(['id' => $session, 'workspace_id' => $workspace, 'user_id' => $user, 'client_ref' => 'r1', 'source_device' => 'phone',
        'source_app' => 'whatsapp', 'started_at' => $now, 'status' => 'completed', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('recordings')->insert(['id' => (string) Str::ulid(), 'capture_session_id' => $session, 'role' => 'primary', 'mime' => 'audio/ogg', 'declared_size_bytes' => 5 * 1024 * 1024,
        'sha256' => str_repeat('a', 64), 'chunk_size_bytes' => 1000, 'total_chunks' => 1, 'received_chunks' => '[0]', 'upload_status' => 'ready',
        'stored_path' => 'a.ogg', 'stored_size_bytes' => 5 * 1024 * 1024, 'created_at' => $now, 'updated_at' => $now]);
    $db->table('plans')->where('key', 'pro')->update(['storage_bytes' => 30 * 1024 ** 3]);

    cycleArtisan('migrate');
    expect((int) $db->table('users')->where('id', $user)->value('used_bytes'))->toBe(5 * 1024 * 1024)
        ->and((int) $db->table('capture_sessions')->where('id', $session)->value('size_bytes'))->toBe(5 * 1024 * 1024)
        ->and($db->table('recordings')->where('capture_session_id', $session)->count())->toBe(1)
        ->and((int) $db->table('plans')->where('key', 'free')->value('storage_bytes'))->toBe(2 * 1024 ** 3)
        ->and((int) $db->table('plans')->where('key', 'pro')->value('storage_bytes'))->toBe(30 * 1024 ** 3);

    // The retention work made audio_deleted_at first: these migrations leave it, and its data, on the way back.
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_STORAGE)]);
    $schema->table('capture_sessions', fn (Blueprint $table) => $table->timestamp('audio_deleted_at')->nullable());
    $db->table('capture_sessions')->where('id', $session)->update(['audio_deleted_at' => $now]);
    cycleArtisan('migrate');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_STORAGE)]);
    expect($schema->hasColumn('capture_sessions', 'audio_deleted_at'))->toBeTrue()
        ->and($db->table('capture_sessions')->where('id', $session)->value('audio_deleted_at'))->not->toBeNull()
        ->and($schema->hasColumn('capture_sessions', 'size_bytes'))->toBeFalse();
    cycleArtisan('migrate');
});

/** For AI exports, and a screen's app and window (AIX-01). */
const CYCLE_AI_EXPORTS = '2027_01_10_000001_add_ai_exports';

it('adds For AI exports and a screen\'s app and window empty, and takes them away again (AIX-01)', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $schema = $db->getSchemaBuilder();
    expect($schema->hasTable('ai_exports'))->toBeTrue()
        ->and($schema->hasColumn('screens', 'app'))->toBeTrue()
        ->and($schema->hasColumn('screens', 'window_title'))->toBeTrue();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_AI_EXPORTS)]);
    expect($schema->hasTable('ai_exports'))->toBeFalse()
        ->and($schema->hasColumn('screens', 'app'))->toBeFalse()
        ->and($schema->hasColumn('screens', 'window_title'))->toBeFalse();

    cycleArtisan('migrate');
    expect($schema->hasTable('ai_exports'))->toBeTrue()->and($schema->hasColumn('screens', 'window_title'))->toBeTrue();
});

/** Keep recordings for (STO-A, 2.0.0-am). */
const CYCLE_RETENTION_CHOICE = '2027_01_10_000002_add_retention_choice';

it('adds Keep recordings for empty, takes it away again, and never touches the audio\'s Trash time', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $schema = $db->getSchemaBuilder();
    expect($schema->hasColumns('users', ['retention_days', 'retention_scope']))->toBeTrue()
        ->and($schema->hasColumns('plans', ['max_retention_days', 'default_retention_days', 'never_delete_allowed']))->toBeTrue()
        ->and($schema->hasColumn('clients', 'keep_forever'))->toBeTrue()
        ->and($schema->hasColumns('capture_sessions', ['restored_at', 'retention_warned_at']))->toBeTrue()
        ->and($schema->hasColumn('capture_sessions', 'audio_deleted_at'))->toBeTrue()
        ->and($schema->hasTable('audio_deleted_at_made_by_storage'))->toBeTrue();
    // Every plan keeps today's values: the new fields start empty.
    expect($db->table('plans')->whereNotNull('max_retention_days')->orWhereNotNull('default_retention_days')->orWhereNotNull('never_delete_allowed')->count())->toBe(0);

    // A recording whose audio is in Trash: its time stays through the rollback and back.
    $now = now()->startOfSecond();
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Home', 'plan_id' => (int) $db->table('plans')->where('key', 'free')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $user = $db->table('users')->insertGetId(['name' => 'P', 'email' => 'p@example.test', 'password' => 'x', 'current_workspace_id' => $workspace, 'created_at' => $now, 'updated_at' => $now]);
    $session = (string) Str::ulid();
    $db->table('capture_sessions')->insert(['id' => $session, 'workspace_id' => $workspace, 'user_id' => $user, 'client_ref' => 'r1', 'source_device' => 'phone',
        'source_app' => 'whatsapp', 'started_at' => $now, 'status' => 'completed', 'audio_deleted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_RETENTION_CHOICE)]);
    expect($schema->hasColumn('users', 'retention_days'))->toBeFalse()
        ->and($schema->hasColumn('users', 'retention_scope'))->toBeFalse()
        ->and($schema->hasColumn('clients', 'keep_forever'))->toBeFalse()
        ->and($schema->hasColumn('plans', 'max_retention_days'))->toBeFalse()
        ->and($schema->hasColumn('capture_sessions', 'restored_at'))->toBeFalse()
        ->and($schema->hasColumn('capture_sessions', 'retention_warned_at'))->toBeFalse()
        ->and($schema->hasColumn('capture_sessions', 'audio_deleted_at'))->toBeTrue()
        ->and($schema->hasTable('audio_deleted_at_made_by_storage'))->toBeTrue()
        ->and($db->table('capture_sessions')->where('id', $session)->value('audio_deleted_at'))->not->toBeNull();

    cycleArtisan('migrate', ['--step' => 1]);
    expect($schema->hasColumns('users', ['retention_days', 'retention_scope']))->toBeTrue()
        ->and($schema->hasColumns('capture_sessions', ['restored_at', 'retention_warned_at']))->toBeTrue()
        ->and($schema->hasColumns('plans', ['max_retention_days', 'default_retention_days', 'never_delete_allowed']))->toBeTrue()
        ->and($schema->hasColumn('clients', 'keep_forever'))->toBeTrue()
        ->and($db->table('capture_sessions')->where('id', $session)->value('audio_deleted_at'))->not->toBeNull();
});

/** The storage add-on migrations (STO-D): the packs, what each person bought, and the storage fields on upgrade requests. */
const CYCLE_ADDONS = '2027_01_11_000001_create_storage_addons';

it('adds storage add-ons and storage requests, keeps every upgrade request, and takes them away again (STO-D)', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $schema = $db->getSchemaBuilder();
    expect($schema->hasTable('storage_addons'))->toBeTrue()
        ->and($schema->hasTable('user_addons'))->toBeTrue()
        ->and($schema->hasColumns('upgrade_requests', ['kind', 'storage_addon_id', 'addon_bytes', 'addon_period']))->toBeTrue();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ADDONS)]);
    expect($schema->hasTable('storage_addons'))->toBeFalse()
        ->and($schema->hasTable('user_addons'))->toBeFalse()
        ->and($schema->hasColumn('upgrade_requests', 'kind'))->toBeFalse()
        ->and($schema->hasColumn('upgrade_requests', 'storage_addon_id'))->toBeFalse();

    // A plan request made before the add-ons stays, and reads as a plan request afterwards.
    $now = now();
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Home', 'plan_id' => (int) $db->table('plans')->where('key', 'free')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $user = $db->table('users')->insertGetId(['name' => 'P', 'email' => 'p@example.test', 'password' => 'x', 'current_workspace_id' => $workspace, 'created_at' => $now, 'updated_at' => $now]);
    $request = (string) Str::ulid();
    $db->table('upgrade_requests')->insert(['id' => $request, 'user_id' => $user, 'workspace_id' => $workspace, 'plan' => 'pro', 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate');
    expect($db->table('upgrade_requests')->where('id', $request)->value('kind'))->toBe('plan')
        ->and($db->table('upgrade_requests')->count())->toBe(1)
        ->and($schema->hasColumn('upgrade_requests', 'currency'))->toBeTrue()
        ->and($schema->hasColumns('user_addons', ['ending_notice_at', 'ended_notice_at']))->toBeTrue();

    // A storage request still waiting is cancelled on the way back (it would read as a plan request for the plan the
    // person is on); a decided one stays as history, and the plan request is untouched.
    $waiting = (string) Str::ulid();
    $decided = (string) Str::ulid();
    foreach ([$waiting => 'pending', $decided => 'approved'] as $id => $status) {
        $db->table('upgrade_requests')->insert(['id' => $id, 'user_id' => $user, 'workspace_id' => $workspace, 'plan' => 'pro', 'kind' => 'storage', 'addon_bytes' => 5 * 1024 ** 3,
            'addon_period' => 'month', 'currency' => 'PKR', 'status' => $status, 'created_at' => $now, 'updated_at' => $now]);
    }
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ADDONS)]);
    $rows = $db->table('upgrade_requests')->get()->keyBy('id');
    expect($rows)->toHaveCount(3)
        ->and($rows[$waiting]->status)->toBe('declined')->and($rows[$waiting]->cancelled_at)->not->toBeNull()
        ->and($rows[$decided]->status)->toBe('approved')->and($rows[$decided]->cancelled_at)->toBeNull()
        ->and($rows[$request]->status)->toBe('pending')->and($rows[$request]->cancelled_at)->toBeNull();
    cycleArtisan('migrate');
});

/** A stored copy that several recordings of one person read (STO-E). */
const CYCLE_SHARED_FILE = '2027_01_12_000001_add_shared_file_to_recordings';

it('lets recordings read the same person\'s stored copy of a file, and refuses to go back while one does (STO-E)', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $schema = $db->getSchemaBuilder();
    expect($schema->hasColumn('recordings', 'shared_file_of'))->toBeTrue();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SHARED_FILE)]);
    expect($schema->hasColumn('recordings', 'shared_file_of'))->toBeFalse();
    cycleArtisan('migrate');
    expect($schema->hasColumn('recordings', 'shared_file_of'))->toBeTrue();

    // A recording reading another's file: going back would leave its audio undecryptable, so it is refused.
    $now = now();
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Home', 'plan_id' => (int) $db->table('plans')->where('key', 'free')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $user = $db->table('users')->insertGetId(['name' => 'P', 'email' => 'p@example.test', 'password' => 'x', 'current_workspace_id' => $workspace, 'created_at' => $now, 'updated_at' => $now]);
    $session = (string) Str::ulid();
    $db->table('capture_sessions')->insert(['id' => $session, 'user_id' => $user, 'workspace_id' => $workspace, 'client_ref' => 'r', 'source_app' => 'whatsapp', 'source_device' => 'desktop',
        'status' => 'completed', 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    $db->table('recordings')->insert(['id' => (string) Str::ulid(), 'capture_session_id' => $session, 'role' => 'primary', 'mime' => 'audio/ogg', 'declared_size_bytes' => 10,
        'sha256' => str_repeat('a', 64), 'chunk_size_bytes' => 10, 'total_chunks' => 1, 'received_chunks' => '[0]', 'upload_status' => 'ready', 'stored_path' => 'files/a.elr',
        'stored_size_bytes' => 0, 'shared_file_of' => (string) Str::ulid(), 'created_at' => $now, 'updated_at' => $now]);
    // The answer tells the operator what to run first.
    expect(fn () => cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SHARED_FILE)]))->toThrow(RuntimeException::class, 'php artisan recordings:unshare');
    expect($schema->hasColumn('recordings', 'shared_file_of'))->toBeTrue();
});

/** The plan change migration (2.0.0-ap): which way a plan request went, and when an approved lower plan starts. */
const CYCLE_PLAN_CHANGE = '2027_01_12_000002_add_plan_change_to_upgrade_requests';

it('adds the plan change fields, keeps every request, and on the way back keeps a waiting lower plan\'s time (2.0.0-ap)', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $schema = $db->getSchemaBuilder();
    expect($schema->hasColumns('upgrade_requests', ['direction', 'starts_at', 'started_at']))->toBeTrue();

    $now = now();
    $business = (int) $db->table('plans')->where('key', 'business')->value('id');
    $end = $now->copy()->addDays(10)->startOfSecond();
    $until = $end->copy()->addMonth();
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Home', 'plan_id' => $business, 'plan_expires_at' => $end, 'created_at' => $now, 'updated_at' => $now]);
    $user = $db->table('users')->insertGetId(['name' => 'P', 'email' => 'p@example.test', 'password' => 'x', 'current_workspace_id' => $workspace, 'created_at' => $now, 'updated_at' => $now]);
    $older = (string) Str::ulid();
    $waiting = (string) Str::ulid();
    $db->table('upgrade_requests')->insert(['id' => $older, 'user_id' => $user, 'workspace_id' => $workspace, 'plan' => 'business', 'status' => 'approved', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('plans')->where('key', 'pro')->update(['price_pkr' => 2999]);
    $db->table('upgrade_requests')->insert(['id' => $waiting, 'user_id' => $user, 'workspace_id' => $workspace, 'plan' => 'pro', 'status' => 'approved', 'approved_plan' => 'pro',
        'approved_until' => $until, 'direction' => 'lower', 'starts_at' => $end, 'created_at' => $now, 'updated_at' => $now]);
    // A move to Free (no price, no end) and a priced plan with no end: nothing paid ahead, so nothing is kept for them.
    $toFree = $db->table('workspaces')->insertGetId(['name' => 'Shop', 'plan_id' => $business, 'plan_expires_at' => $end, 'created_at' => $now, 'updated_at' => $now]);
    $noEnd = $db->table('workspaces')->insertGetId(['name' => 'Office', 'plan_id' => $business, 'plan_expires_at' => $end, 'created_at' => $now, 'updated_at' => $now]);
    $db->table('upgrade_requests')->insert(['id' => (string) Str::ulid(), 'user_id' => $user, 'workspace_id' => $toFree, 'plan' => 'free', 'status' => 'approved', 'approved_plan' => 'free',
        'approved_until' => null, 'direction' => 'lower', 'starts_at' => $end, 'created_at' => $now, 'updated_at' => $now]);
    $db->table('upgrade_requests')->insert(['id' => (string) Str::ulid(), 'user_id' => $user, 'workspace_id' => $noEnd, 'plan' => 'pro', 'status' => 'approved', 'approved_plan' => 'pro',
        'approved_until' => null, 'direction' => 'lower', 'starts_at' => $end, 'created_at' => $now, 'updated_at' => $now]);

    // Back: the waiting lower plan can't be kept, so the workspace keeps its plan until the end of the time paid for.
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PLAN_CHANGE)]);
    expect($schema->hasColumn('upgrade_requests', 'direction'))->toBeFalse()
        ->and($schema->hasColumn('upgrade_requests', 'starts_at'))->toBeFalse()
        ->and($db->table('upgrade_requests')->count())->toBe(4)
        ->and((int) $db->table('workspaces')->where('id', $workspace)->value('plan_id'))->toBe($business)
        ->and(Carbon::parse((string) $db->table('workspaces')->where('id', $workspace)->value('plan_expires_at'))->equalTo($until))->toBeTrue()
        ->and(Carbon::parse((string) $db->table('workspaces')->where('id', $toFree)->value('plan_expires_at'))->equalTo($end))->toBeTrue()
        ->and(Carbon::parse((string) $db->table('workspaces')->where('id', $noEnd)->value('plan_expires_at'))->equalTo($end))->toBeTrue();

    cycleArtisan('migrate');
    expect($schema->hasColumns('upgrade_requests', ['direction', 'starts_at', 'started_at']))->toBeTrue()
        ->and($db->table('upgrade_requests')->whereNull('direction')->count())->toBe(4);
});

/** Free's live Live Assist session (the owner's decision of 2026-12-16). */
const CYCLE_FREE_LIVE = '2027_01_13_000001_give_free_a_live_assist_session';

it('gives Free its 15 live minutes and $0.25 where it still had none, leaves values an admin chose, and can go back', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    $free = fn (): array => array_map(fn (mixed $value): float => (float) $value,
        (array) $db->table('plans')->where('key', 'free')->first(['assist_minutes', 'assist_usd', 'practice_minutes', 'practice_usd']));
    $stamp = $db->table('plans')->where('key', 'free')->value('updated_at');
    expect($free())->toBe(['assist_minutes' => 15.0, 'assist_usd' => 0.25, 'practice_minutes' => 30.0, 'practice_usd' => 1.0]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_FREE_LIVE)]);
    expect($free())->toBe(['assist_minutes' => 0.0, 'assist_usd' => 0.0, 'practice_minutes' => 30.0, 'practice_usd' => 1.0])
        ->and($schema->hasTable('free_live_assist_given'))->toBeFalse();
    cycleArtisan('migrate');
    // Only the two values: the plan's own settings did not change, so neither does updated_at.
    expect($free())->toMatchArray(['assist_minutes' => 15.0, 'assist_usd' => 0.25])
        ->and($db->table('plans')->where('key', 'free')->value('updated_at'))->toBe($stamp);

    // Changed in Admin › Plans since: the way back leaves it.
    $db->table('plans')->where('key', 'free')->update(['assist_minutes' => 20]);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_FREE_LIVE)]);
    expect($free())->toMatchArray(['assist_minutes' => 20.0, 'assist_usd' => 0.25]);
    cycleArtisan('migrate');
    expect($free())->toMatchArray(['assist_minutes' => 20.0, 'assist_usd' => 0.25]);

    // A server whose admin had set them already (the production server had 15 and $0.25): nothing changes either way.
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_FREE_LIVE)]);
    $db->table('plans')->where('key', 'free')->update(['assist_minutes' => 15, 'assist_usd' => 0.25]);
    cycleArtisan('migrate');
    expect($schema->hasTable('free_live_assist_given'))->toBeFalse();
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_FREE_LIVE)]);
    expect($free())->toMatchArray(['assist_minutes' => 15.0, 'assist_usd' => 0.25]);
    cycleArtisan('migrate');
});

/** PR-H08: ratings and reports of AI answers. */
const CYCLE_AI_FEEDBACK = '2027_01_14_000001_create_ai_feedback';

it('makes the AI answer reports table and takes it away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    expect($schema->hasColumns('ai_feedback', ['id', 'user_id', 'surface', 'rating', 'reason', 'note', 'answer_excerpt', 'client', 'reviewed_at', 'reviewed_by', 'created_at']))->toBeTrue();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_AI_FEEDBACK)]);
    expect($schema->hasTable('ai_feedback'))->toBeFalse();
    cycleArtisan('migrate');
    expect($schema->hasTable('ai_feedback'))->toBeTrue();
});

/** Live Assist's 16 Dec values on plans still at the seeded ones. */
const CYCLE_LAUNCH_VALUES = '2027_01_15_000001_live_assist_launch_values_on_plans';

it('moves Pro and Business at the seeded values to the 16 Dec Live Assist values and back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $row = fn (string $key): array => array_map(fn (mixed $v): float => (float) $v,
        (array) $db->table('plans')->where('key', $key)->first(['assist_minutes', 'assist_usd', 'practice_minutes', 'practice_usd']));
    expect($row('pro'))->toBe(['assist_minutes' => 300.0, 'assist_usd' => 3.0, 'practice_minutes' => 300.0, 'practice_usd' => 1.0])
        ->and($row('business'))->toBe(['assist_minutes' => 180.0, 'assist_usd' => 3.0, 'practice_minutes' => 600.0, 'practice_usd' => 1.0]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_LAUNCH_VALUES)]);
    expect($row('pro'))->toBe(['assist_minutes' => 300.0, 'assist_usd' => 15.0, 'practice_minutes' => 300.0, 'practice_usd' => 5.0])
        ->and($row('business'))->toBe(['assist_minutes' => 600.0, 'assist_usd' => 60.0, 'practice_minutes' => 600.0, 'practice_usd' => 10.0]);

    // Set by hand in between: left alone both ways.
    $db->table('plans')->where('key', 'pro')->update(['assist_usd' => 4.0]);
    cycleArtisan('migrate');
    expect($row('pro'))->toMatchArray(['assist_usd' => 4.0, 'practice_usd' => 5.0])
        ->and($row('business'))->toMatchArray(['assist_minutes' => 180.0, 'assist_usd' => 3.0]);
});

/** The free Pro trial (PR-H06). */
const CYCLE_PRO_TRIALS = '2027_01_23_000031_create_pro_trials';

it('adds the free trial to workspaces and its claims, empty for everyone, and can go back', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    expect($schema->hasColumns('workspaces', ['trial_started_at', 'trial_ends_at', 'trial_ended_at']))->toBeTrue()
        ->and($schema->hasTable('trial_claims'))->toBeTrue();

    $now = now();
    $free = (int) $db->table('plans')->where('key', 'free')->value('id');
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Personal', 'plan_id' => $free, 'trial_started_at' => $now, 'trial_ends_at' => $now->copy()->addDays(7),
        'created_at' => $now, 'updated_at' => $now]);
    $db->table('trial_claims')->insert(['kind' => 'email', 'digest' => str_repeat('a', 64), 'created_at' => $now]);

    // Back: the trial ends, the workspace stays on its own plan.
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PRO_TRIALS)]);
    expect($schema->hasColumn('workspaces', 'trial_ends_at'))->toBeFalse()
        ->and($schema->hasTable('trial_claims'))->toBeFalse()
        ->and((int) $db->table('workspaces')->where('id', $workspace)->value('plan_id'))->toBe($free);

    cycleArtisan('migrate');
    expect($db->table('workspaces')->where('id', $workspace)->value('trial_ends_at'))->toBeNull()
        ->and($db->table('trial_claims')->count())->toBe(0);
});

/** The student offer (PR-H06). */
const CYCLE_STUDENT_OFFER = '2027_01_23_000032_add_student_offer';

it('adds the student offer to people and requests, empty for everyone, and can go back', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    expect($schema->hasColumns('users', ['student_email', 'student_pending_email', 'student_sent_at', 'student_verified_at']))->toBeTrue()
        ->and($schema->hasColumn('upgrade_requests', 'offer'))->toBeTrue();

    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'S', 'email' => 's@example.test', 'password' => 'x', 'student_email' => 's@mit.edu', 'student_verified_at' => $now,
        'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_STUDENT_OFFER)]);
    expect($schema->hasColumn('users', 'student_email'))->toBeFalse()
        ->and($schema->hasColumn('upgrade_requests', 'offer'))->toBeFalse()
        ->and($db->table('users')->where('id', $user)->value('email'))->toBe('s@example.test');

    cycleArtisan('migrate');
    expect($db->table('users')->where('id', $user)->value('student_email'))->toBeNull();
});

/** PR-H09: Send feedback. */
const CYCLE_APP_FEEDBACK = '2027_01_23_000033_create_app_feedback';

it('makes the feedback table and takes it away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    expect($schema->hasColumns('app_feedback', ['id', 'user_id', 'workspace_id', 'device_id', 'platform', 'app_version', 'kind', 'message', 'read_at', 'created_at', 'updated_at']))->toBeTrue();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_APP_FEEDBACK)]);
    expect($schema->hasTable('app_feedback'))->toBeFalse()->and($schema->hasColumn('users', 'student_email'))->toBeTrue();
    cycleArtisan('migrate');
    expect($schema->hasTable('app_feedback'))->toBeTrue();
});

/** CA-A10: screen help's looks a month on the plans. */
const CYCLE_SCREEN_LOOKS = '2027_01_24_000001_add_screen_looks_to_plans';

it('adds screen help\'s looks to the plans with the defaults, Free 5, Pro 60 and Business 200, and takes them away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    expect($db->table('plans')->whereIn('key', ['free', 'pro', 'business'])->orderBy('key')->pluck('screen_looks', 'key')->map(fn (mixed $v): int => (int) $v)->all())
        ->toBe(['business' => 200, 'free' => 5, 'pro' => 60]);
    $stamp = $db->table('plans')->where('key', 'pro')->value('updated_at');
    $plans = $db->table('plans')->count();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SCREEN_LOOKS)]);
    expect($schema->hasColumn('plans', 'screen_looks'))->toBeFalse()
        ->and($db->table('plans')->count())->toBe($plans)
        ->and($schema->hasTable('app_feedback'))->toBeTrue();

    cycleArtisan('migrate');
    expect((int) $db->table('plans')->where('key', 'pro')->value('screen_looks'))->toBe(60)
        ->and($db->table('plans')->where('key', 'pro')->value('updated_at'))->toBe($stamp);
});

/** V23-14: Get ready's bubbles, saved CVs, the preparation on the prep, prep usage. */
const CYCLE_PREP_ITEMS = '2027_01_25_000001_call_assistant_prep_items';

it('adds Get ready\'s tables and prep columns, lets usage belong to a prep, and takes them away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    expect($schema->hasTable('assist_prep_items'))->toBeTrue()->and($schema->hasTable('assist_library_files'))->toBeTrue()
        ->and($schema->hasColumns('assist_preps', ['my_name', 'prep_status', 'prep_result', 'prep_pack', 'keep', 'delete_after', 'corrections_used']))->toBeTrue()
        ->and($schema->hasColumn('assist_usage', 'assist_prep_id'))->toBeTrue();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PREP_ITEMS)]);
    expect($schema->hasTable('assist_prep_items'))->toBeFalse()->and($schema->hasTable('assist_library_files'))->toBeFalse()
        ->and($schema->hasColumn('assist_preps', 'prep_result'))->toBeFalse()->and($schema->hasColumn('assist_usage', 'assist_prep_id'))->toBeFalse()
        ->and($schema->hasColumn('plans', 'screen_looks'))->toBeTrue();

    cycleArtisan('migrate');
    expect($schema->hasTable('assist_prep_items'))->toBeTrue()->and($schema->hasColumn('assist_usage', 'assist_prep_id'))->toBeTrue();
});

/** V23-15: Call Assistant's counts on the plans, the usage records' grace and the seconds not charged. */
const CYCLE_CALL_ASSISTANT_COUNTS = '2027_01_27_000001_add_call_assistant_counts_to_plans';

it('adds the counts to the plans with the defaults, the usage records\' grace and the uncharged seconds, and takes them away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    $row = fn (string $key): array => array_map(fn (mixed $v): float => (float) $v, (array) $db->table('plans')->where('key', $key)->first(['prep_builds', 'deeper_units', 'prep_usd']));
    expect($row('free'))->toBe(['prep_builds' => 3.0, 'deeper_units' => 0.0, 'prep_usd' => 0.15])
        ->and($row('pro'))->toBe(['prep_builds' => 30.0, 'deeper_units' => 30.0, 'prep_usd' => 1.5])
        ->and($row('business'))->toBe(['prep_builds' => 100.0, 'deeper_units' => 100.0, 'prep_usd' => 2.0])
        ->and($schema->hasColumn('assist_usage', 'grace'))->toBeTrue()
        ->and($schema->hasTable('assist_uncharged'))->toBeTrue();
    $stamp = $db->table('plans')->where('key', 'pro')->value('updated_at');
    $plans = $db->table('plans')->count();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_CALL_ASSISTANT_COUNTS)]);
    expect($schema->hasColumn('plans', 'prep_builds'))->toBeFalse()->and($schema->hasColumn('assist_usage', 'grace'))->toBeFalse()
        ->and($schema->hasTable('assist_uncharged'))->toBeFalse()->and($db->table('plans')->count())->toBe($plans)
        ->and($schema->hasColumn('plans', 'screen_looks'))->toBeTrue()
        // V23-31's route and Go deeper units are its own migration's (2027_01_26_000002), and stay.
        ->and($schema->hasColumns('assist_usage', ['deeper_units', 'route']))->toBeTrue();

    cycleArtisan('migrate');
    expect($row('pro'))->toBe(['prep_builds' => 30.0, 'deeper_units' => 30.0, 'prep_usd' => 1.5])
        ->and($db->table('plans')->where('key', 'pro')->value('updated_at'))->toBe($stamp);
});

/** V23-08: a practice's speech grants. */
const CYCLE_PRACTICE_SPEECH_GRANTS = '2027_01_27_000002_create_practice_speech_grants';

it('adds the practice speech grants and takes them away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    expect($schema->hasColumns('practice_speech_grants', ['id', 'user_id', 'device_id', 'assist_session_id', 'provider', 'minted_at', 'lifetime_ms', 'open_until', 'used_ms']))->toBeTrue();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PRACTICE_SPEECH_GRANTS)]);
    expect($schema->hasTable('practice_speech_grants'))->toBeFalse()->and($schema->hasColumn('plans', 'prep_builds'))->toBeTrue();

    cycleArtisan('migrate');
    expect($schema->hasTable('practice_speech_grants'))->toBeTrue();
});

/** The index of the shown prepared answers and openings. */
const CYCLE_SHOWN_INDEX = '2027_01_28_000001_add_shown_index_to_assist_suggestions';

it('adds the index of the shown prepared answers and openings and takes it away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    expect($schema->hasIndex('assist_suggestions', ['model', 'kind', 'shown_at']))->toBeTrue();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SHOWN_INDEX)]);
    expect($schema->hasIndex('assist_suggestions', ['model', 'kind', 'shown_at']))->toBeFalse()->and($schema->hasTable('practice_speech_grants'))->toBeTrue();

    cycleArtisan('migrate');
    expect($schema->hasIndex('assist_suggestions', ['model', 'kind', 'shown_at']))->toBeTrue();
});

/** The launch's plans on a fresh install, then Free's description. */
const CYCLE_FRESH_INSTALL_PLANS = '2027_01_29_000001_launch_plan_values_on_a_fresh_install';

it('gives a fresh install the launch\'s Free and Business and Free\'s new description, and takes them back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $free = fn (): array => (array) $db->table('plans')->where('key', 'free')->first(['monthly_minutes', 'engines', 'description']);
    expect($free())->toMatchArray(['monthly_minutes' => 120, 'engines' => '["own_groq","on_device","groq"]', 'description' => 'Record, organise, search and share. Transcription on {brand}: 120 minutes a month.'])
        ->and((int) $db->table('plans')->where('key', 'business')->value('seats'))->toBe(5);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_FRESH_INSTALL_PLANS)]);
    expect($free())->toMatchArray(['monthly_minutes' => 0, 'engines' => '["own_groq","on_device"]', 'description' => 'Record, organise, search and share. Transcripts with your own free Groq key, or on your computer.'])
        ->and((int) $db->table('plans')->where('key', 'business')->value('seats'))->toBe(10)
        ->and($db->getSchemaBuilder()->hasIndex('assist_suggestions', ['model', 'kind', 'shown_at']))->toBeTrue();

    cycleArtisan('migrate');
    expect($free())->toMatchArray(['monthly_minutes' => 120, 'description' => 'Record, organise, search and share. Transcription on {brand}: 120 minutes a month.'])
        ->and((int) $db->table('plans')->where('key', 'business')->value('seats'))->toBe(5);
});

/** The live sessions' grants (their lengths, reports and charges). */
const CYCLE_STT_GRANTS = '2027_01_30_000001_create_stt_grants';

it('adds the live sessions\' grants and takes them away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    expect($schema->hasColumns('stt_grants', ['id', 'user_id', 'workspace_id', 'device_id', 'kind', 'use_case', 'provider', 'channels', 'length_seconds', 'minted_at', 'open_until', 'reported_at', 'reported_ms', 'charged_at', 'charged_ms']))->toBeTrue()
        ->and($schema->hasIndex('stt_grants', ['user_id', 'open_until']))->toBeTrue();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_STT_GRANTS)]);
    expect($schema->hasTable('stt_grants'))->toBeFalse()
        // The launch's Free stays as the migration before left it.
        ->and((int) $db->table('plans')->where('key', 'free')->value('monthly_minutes'))->toBe(120);

    cycleArtisan('migrate');
    expect($schema->hasTable('stt_grants'))->toBeTrue()->and($schema->hasIndex('stt_grants', ['device_id', 'kind', 'minted_at']))->toBeTrue();
});

/** The pre-launch audit: an email code remembers whether its sign-up passed the anti-bot check. */
const CYCLE_ANTI_BOT_CHECK = '2027_01_30_000002_email_codes_remember_the_anti_bot_check';

it('remembers on each email code whether its sign-up passed the anti-bot check, and forgets it again keeping the codes', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    expect($schema->hasColumn('email_codes', 'human_checked_at'))->toBeTrue();
    $db->table('email_codes')->insert(['email' => 'new.person@example.test', 'purpose' => 'sign_up', 'code_hash' => str_repeat('a', 64), 'attempts' => 0,
        'expires_at' => now()->addMinutes(10), 'ip' => '203.0.113.7', 'human_checked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ANTI_BOT_CHECK)]);
    expect($schema->hasColumn('email_codes', 'human_checked_at'))->toBeFalse()
        ->and($db->table('email_codes')->where('email', 'new.person@example.test')->value('ip'))->toBe('203.0.113.7')
        ->and($db->table('plans')->where('key', 'free')->value('monthly_minutes'))->toBe(120);

    cycleArtisan('migrate');
    expect($schema->hasColumn('email_codes', 'human_checked_at'))->toBeTrue()
        ->and($db->table('email_codes')->where('email', 'new.person@example.test')->value('human_checked_at'))->toBeNull();
});

/** A workspace's owner can turn AI apps off for the others. */
const CYCLE_AI_APPS = '2027_01_31_000001_workspaces_can_turn_off_ai_apps';

it('adds the AI apps switch on for every workspace, and takes it away again keeping the workspaces', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_AI_APPS)]);
    expect($schema->hasColumn('workspaces', 'ai_apps'))->toBeFalse();
    $planId = $db->table('plans')->where('key', 'free')->value('id');
    $workspaceId = $db->table('workspaces')->insertGetId(['name' => 'Qureshi Textiles', 'plan_id' => $planId, 'created_at' => now(), 'updated_at' => now()]);

    cycleArtisan('migrate');
    expect($schema->hasColumn('workspaces', 'ai_apps'))->toBeTrue()
        ->and((bool) $db->table('workspaces')->where('id', $workspaceId)->value('ai_apps'))->toBeTrue();

    $db->table('workspaces')->where('id', $workspaceId)->update(['ai_apps' => false]);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_AI_APPS)]);
    expect($schema->hasColumn('workspaces', 'ai_apps'))->toBeFalse()
        ->and($db->table('workspaces')->where('id', $workspaceId)->value('name'))->toBe('Qureshi Textiles');
});

/** A person's own time zone. */
const CYCLE_PERSON_TIMEZONE = '2027_02_01_000001_users_have_a_time_zone';

it('adds a person\'s time zone, empty for everyone, and takes it away again keeping the people', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PERSON_TIMEZONE)]);
    expect($schema->hasColumn('users', 'timezone'))->toBeFalse();
    $userId = $db->table('users')->insertGetId(['name' => 'Ayesha Malik', 'email' => 'ayesha@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);

    cycleArtisan('migrate');
    expect($schema->hasColumn('users', 'timezone'))->toBeTrue()
        ->and($db->table('users')->where('id', $userId)->value('timezone'))->toBeNull();

    $db->table('users')->where('id', $userId)->update(['timezone' => 'Asia/Karachi']);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PERSON_TIMEZONE)]);
    expect($schema->hasColumn('users', 'timezone'))->toBeFalse()
        ->and($db->table('users')->where('id', $userId)->value('email'))->toBe('ayesha@example.test');
});

/** Since 2.0.0-bx: whether the app that asked for a live grant reports every grant, and the hourly index. */
const CYCLE_STT_REPORTS_ALL = '2027_02_01_000002_stt_grants_know_apps_that_report_all';

it('adds reports_all to the live grants, off for those already given, and takes it away again keeping the grants', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    expect($schema->hasColumn('stt_grants', 'reports_all'))->toBeTrue()
        ->and($schema->hasIndex('stt_grants', ['user_id', 'minted_at']))->toBeTrue();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_STT_REPORTS_ALL)]);
    expect($schema->hasColumn('stt_grants', 'reports_all'))->toBeFalse()
        ->and($schema->hasIndex('stt_grants', ['user_id', 'minted_at']))->toBeFalse();
    $userId = $db->table('users')->insertGetId(['name' => 'Ayesha Malik', 'email' => 'ayesha@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    $planId = $db->table('plans')->where('key', 'free')->value('id');
    $workspaceId = $db->table('workspaces')->insertGetId(['name' => 'Qureshi Textiles', 'plan_id' => $planId, 'created_at' => now(), 'updated_at' => now()]);
    $grantId = (string) Str::ulid();
    $db->table('stt_grants')->insert(['id' => $grantId, 'user_id' => $userId, 'workspace_id' => $workspaceId, 'kind' => 'captions', 'use_case' => 'captions',
        'provider' => 'assemblyai', 'channels' => 2, 'length_seconds' => 900, 'minted_at' => now(), 'open_until' => now()->addMinutes(20)]);

    cycleArtisan('migrate');
    expect($schema->hasColumn('stt_grants', 'reports_all'))->toBeTrue()
        ->and((bool) $db->table('stt_grants')->where('id', $grantId)->value('reports_all'))->toBeFalse();

    $db->table('stt_grants')->where('id', $grantId)->update(['reports_all' => true]);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_STT_REPORTS_ALL)]);
    expect($schema->hasColumn('stt_grants', 'reports_all'))->toBeFalse()
        ->and((int) $db->table('stt_grants')->where('id', $grantId)->value('length_seconds'))->toBe(900);
});

/** Card payments: what a plan request remembers of its card checkout. */
const CYCLE_CARD_CHECKOUT = '2027_02_04_000001_upgrade_requests_remember_card_checkout';

it('adds the card checkout of a plan request, empty for every request, and takes it away again keeping the requests', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_CARD_CHECKOUT)]);
    expect($schema->hasColumn('upgrade_requests', 'card_plan_id'))->toBeFalse();
    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $id = (string) Str::ulid();
    $db->table('upgrade_requests')->insert(['id' => $id, 'user_id' => $user, 'workspace_id' => $workspace, 'plan' => 'pro', 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate');
    expect($schema->hasColumn('upgrade_requests', 'card_plan_id'))->toBeTrue()->and($schema->hasColumn('upgrade_requests', 'card_started_at'))->toBeTrue()
        ->and($db->table('upgrade_requests')->where('id', $id)->value('card_plan_id'))->toBeNull()
        ->and((bool) $db->table('upgrade_requests')->where('id', $id)->value('card_sandbox'))->toBeFalse();

    $db->table('upgrade_requests')->where('id', $id)->update(['card_plan_id' => '31001', 'card_started_at' => $now]);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_CARD_CHECKOUT)]);
    expect($schema->hasColumn('upgrade_requests', 'card_plan_id'))->toBeFalse()->and($schema->hasColumn('upgrade_requests', 'card_started_at'))->toBeFalse()
        ->and($schema->hasColumn('upgrade_requests', 'card_sandbox'))->toBeFalse()
        ->and($db->table('upgrade_requests')->where('id', $id)->value('plan'))->toBe('pro');
});

/** Card payments: the Freemius licenses paid by card. */
const CYCLE_CARD_LICENSES = '2027_02_04_000002_create_freemius_licenses';

it('adds the card licenses, which go with their account, and takes them away again keeping the requests', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_CARD_LICENSES)]);
    expect($schema->hasTable('freemius_licenses'))->toBeFalse();

    cycleArtisan('migrate');
    expect($schema->hasTable('freemius_licenses'))->toBeTrue();
    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $request = (string) Str::ulid();
    $db->table('upgrade_requests')->insert(['id' => $request, 'user_id' => $user, 'workspace_id' => $workspace, 'plan' => 'pro', 'status' => 'approved', 'created_at' => $now, 'updated_at' => $now]);
    $license = ['user_id' => $user, 'workspace_id' => $workspace, 'upgrade_request_id' => $request, 'plan_key' => 'pro', 'fs_plan_id' => '31001', 'created_at' => $now, 'updated_at' => $now];
    $db->table('freemius_licenses')->insert(['fs_license_id' => '5001', ...$license]);
    expect(fn () => $db->table('freemius_licenses')->insert(['fs_license_id' => '5001', ...$license]))->toThrow(QueryException::class);
    expect((bool) $db->table('freemius_licenses')->value('is_cancelled'))->toBeFalse()
        ->and($db->table('freemius_licenses')->value('ended_at'))->toBeNull()->and($db->table('freemius_licenses')->value('applied_plan_key'))->toBeNull()
        ->and((bool) $db->table('freemius_licenses')->value('sandbox'))->toBeFalse()->and($db->table('freemius_licenses')->value('last_payment_id'))->toBeNull();
    // A license Freemius told of before it was matched (its end, or its last payment): no account, workspace or plan yet.
    $db->table('freemius_licenses')->insert(['fs_license_id' => '5002', 'ended_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
    expect($db->table('freemius_licenses')->where('fs_license_id', '5002')->value('user_id'))->toBeNull();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_CARD_LICENSES)]);
    expect($schema->hasTable('freemius_licenses'))->toBeFalse()->and($db->table('upgrade_requests')->where('id', $request)->value('plan'))->toBe('pro');
});

/** Release-day monitoring: the answers to live sessions' keys. */
const CYCLE_LIVE_TOKEN_ANSWERS = '2027_02_05_000001_create_live_token_answers';

it('adds the answers to live sessions\' keys, with no person in them, and takes them away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_LIVE_TOKEN_ANSWERS)]);
    expect($schema->hasTable('live_token_answers'))->toBeFalse()->and($schema->hasTable('stt_grants'))->toBeTrue();

    cycleArtisan('migrate');
    expect($schema->getColumnListing('live_token_answers'))->toEqualCanonicalizing(['id', 'answered_at', 'kind', 'outcome', 'platform', 'app_version', 'account', 'paid']);
    $db->table('live_token_answers')->insert(['answered_at' => now(), 'kind' => 'captions', 'outcome' => 'granted', 'account' => str_repeat('a', 16)]);
    expect((bool) $db->table('live_token_answers')->value('paid'))->toBeFalse()->and($db->table('live_token_answers')->value('app_version'))->toBeNull();

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_LIVE_TOKEN_ANSWERS)]);
    expect($schema->hasTable('live_token_answers'))->toBeFalse();
});

/** Request messages (2.0.0-cc): sends, submissions and the link's message settings. */
const CYCLE_REQUEST_SUBMISSIONS = '2027_02_07_000001_create_request_submissions';

it('adds request messages to the links there are, and takes them away again without losing a link or an upload', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_REQUEST_SUBMISSIONS)]);
    expect($schema->hasTable('request_submissions'))->toBeFalse()->and($schema->hasColumn('request_links', 'message_max_chars'))->toBeFalse();
    $now = now();
    $userId = $db->table('users')->insertGetId(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Personal', 'plan_id' => (int) $db->table('plans')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    [$link, $upload] = [(string) Str::ulid(), (string) Str::ulid()];
    $db->table('request_links')->insert(['id' => $link, 'workspace_id' => $workspace, 'user_id' => $userId, 'token_hash' => str_repeat('a', 64), 'title' => 'Send me',
        'max_files' => 20, 'max_mb' => 100, 'received' => 1, 'created_at' => $now, 'updated_at' => $now]);
    $db->table('request_uploads')->insert(['id' => $upload, 'request_link_id' => $link, 'kind' => 'file', 'name' => 'a.pdf', 'size_bytes' => 10, 'sha256' => str_repeat('b', 64),
        'status' => 'ready', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate');
    expect((array) $db->table('request_links')->where('id', $link)->first(['message_max_chars', 'voice_note_max_minutes', 'name_required', 'email_required', 'submissions']))
        ->toEqual(['message_max_chars' => 20000, 'voice_note_max_minutes' => 30, 'name_required' => 0, 'email_required' => 0, 'submissions' => 0])
        ->and($schema->hasColumns('request_uploads', ['request_send_id', 'request_submission_id', 'part', 'path', 'mime', 'removed_at']))->toBeTrue()
        ->and($schema->hasColumn('capture_sessions', 'request_submission_id'))->toBeTrue()->and($schema->hasColumn('client_files', 'request_submission_id'))->toBeTrue();
    [$send, $submission] = [(string) Str::ulid(), (string) Str::ulid()];
    $db->table('request_sends')->insert(['id' => $send, 'request_link_id' => $link, 'token_hash' => str_repeat('c', 64), 'expires_at' => $now->copy()->addDay(), 'created_at' => $now, 'updated_at' => $now]);
    $db->table('request_submissions')->insert(['id' => $submission, 'request_link_id' => $link, 'request_send_id' => $send, 'workspace_id' => $workspace, 'user_id' => $userId,
        'message_text' => 'Hello', 'message_chars' => 5, 'files' => 1, 'created_at' => $now, 'updated_at' => $now]);
    $db->table('request_uploads')->where('id', $upload)->update(['request_send_id' => $send, 'request_submission_id' => $submission]);
    expect(fn () => $db->table('request_submissions')->insert(['id' => (string) Str::ulid(), 'request_link_id' => $link, 'request_send_id' => $send,
        'workspace_id' => $workspace, 'user_id' => $userId, 'created_at' => $now, 'updated_at' => $now]))->toThrow(QueryException::class);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_REQUEST_SUBMISSIONS)]);
    expect($schema->hasTable('request_submissions'))->toBeFalse()->and($schema->hasTable('request_sends'))->toBeFalse()
        ->and($schema->hasColumn('request_links', 'submissions'))->toBeFalse()->and($schema->hasColumn('request_uploads', 'part'))->toBeFalse()
        ->and($schema->hasColumn('capture_sessions', 'request_submission_id'))->toBeFalse()->and($schema->hasColumn('client_files', 'request_submission_id'))->toBeFalse()
        ->and($db->table('request_links')->where('id', $link)->value('received'))->toBe(1)
        ->and($db->table('request_uploads')->where('id', $upload)->value('status'))->toBe('ready');
});

/** Customizing the sidebar: what each person keeps of it. */
const CYCLE_SIDEBAR = '2027_02_07_000002_users_keep_their_sidebar';

it('adds the sidebar each person keeps, empty for everyone, and takes it away again keeping the people', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SIDEBAR)]);
    expect($schema->hasColumn('users', 'sidebar'))->toBeFalse();
    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate');
    expect($schema->hasColumn('users', 'sidebar'))->toBeTrue()->and($schema->hasColumn('users', 'sidebar_updated_at'))->toBeTrue()
        ->and($db->table('users')->where('id', $user)->value('sidebar'))->toBeNull()
        ->and((int) $db->table('users')->where('id', $user)->value('sidebar_version'))->toBe(0)
        ->and($db->table('users')->where('id', $user)->value('sidebar_updated_at'))->toBeNull();

    $db->table('users')->where('id', $user)->update(['sidebar' => json_encode(['hidden' => ['help']]), 'sidebar_version' => 1, 'sidebar_updated_at' => $now]);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SIDEBAR)]);
    expect($schema->hasColumn('users', 'sidebar'))->toBeFalse()->and($schema->hasColumn('users', 'sidebar_version'))->toBeFalse()
        ->and($schema->hasColumn('users', 'sidebar_updated_at'))->toBeFalse()
        ->and($db->table('users')->where('id', $user)->value('email'))->toBe('nida@example.test');
});

/** A project's look: its icon, colour token and description. */
const CYCLE_PROJECT_LOOKS = '2027_02_08_000001_projects_keep_their_looks';

it('adds a project\'s icon, colour and description, empty for every project, and takes them away again keeping the projects', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PROJECT_LOOKS)]);
    expect($schema->hasColumns('clients', ['icon', 'color_token', 'description']))->toBeFalse();
    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $project = (string) Str::ulid();
    $db->table('clients')->insert(['id' => $project, 'workspace_id' => $workspace, 'user_id' => $user, 'name' => 'Acme Holdings', 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate');
    $row = $db->table('clients')->where('id', $project)->first();
    expect($row->icon)->toBeNull()->and($row->color_token)->toBeNull()->and($row->description)->toBeNull();
    $db->table('clients')->where('id', $project)->update(['icon' => 'building-store', 'color_token' => 'teal', 'description' => str_repeat('a', 140)]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PROJECT_LOOKS)]);
    expect($schema->hasColumn('clients', 'icon'))->toBeFalse()->and($schema->hasColumn('clients', 'color_token'))->toBeFalse()
        ->and($schema->hasColumn('clients', 'description'))->toBeFalse()->and($db->table('clients')->where('id', $project)->value('name'))->toBe('Acme Holdings');
});

/** Labels v2 (2.0.0-ce): a list's icon, a deleted list kept a minute for Undo, and when an account got the default labels. */
const CYCLE_LABELS_V2 = '2027_02_09_000001_labels_keep_an_icon_and_an_undo';

it('gives lists an icon, keeps deleted ones for Undo and marks accounts given the default labels, and takes it all away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_LABELS_V2)]);
    expect($schema->hasColumn('label_lists', 'icon'))->toBeFalse()->and($schema->hasTable('label_list_undos'))->toBeFalse()
        ->and($schema->hasColumn('users', 'default_labels_at'))->toBeFalse();
    $now = now();
    $userId = $db->table('users')->insertGetId(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Personal', 'plan_id' => (int) $db->table('plans')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $list = $db->table('label_lists')->insertGetId(['workspace_id' => $workspace, 'user_id' => $userId, 'label_key' => 'clients', 'name' => 'Clients', 'color' => '#e15f56',
        'position' => 0, 'created_at' => $now, 'updated_at' => $now]);

    cycleArtisan('migrate');
    // The lists there are keep their name and colour, with no icon (the dot); nobody has had the default labels yet.
    expect((array) $db->table('label_lists')->where('id', $list)->first(['name', 'color', 'icon']))->toEqual(['name' => 'Clients', 'color' => '#e15f56', 'icon' => null])
        ->and($db->table('users')->where('id', $userId)->value('default_labels_at'))->toBeNull()
        ->and($schema->getColumnListing('label_list_undos'))->toEqualCanonicalizing(['id', 'workspace_id', 'user_id', 'label_key', 'name', 'color', 'icon', 'position', 'labels',
            'restore_until', 'created_at', 'updated_at']);
    $undo = ['workspace_id' => $workspace, 'user_id' => $userId, 'label_key' => 'home', 'name' => 'Home', 'position' => 1, 'labels' => '{"Home":[]}',
        'restore_until' => $now->copy()->addMinute(), 'created_at' => $now, 'updated_at' => $now];
    $db->table('label_list_undos')->insert($undo);
    // One Undo per deleted list of a person.
    expect(fn () => $db->table('label_list_undos')->insert($undo))->toThrow(QueryException::class);
    $db->table('label_lists')->where('id', $list)->update(['icon' => 'briefcase']);
    $db->table('users')->where('id', $userId)->update(['default_labels_at' => $now]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_LABELS_V2)]);
    expect($schema->hasTable('label_list_undos'))->toBeFalse()->and($schema->hasColumn('label_lists', 'icon'))->toBeFalse()
        ->and($schema->hasColumn('users', 'default_labels_at'))->toBeFalse()
        ->and((array) $db->table('label_lists')->where('id', $list)->first(['name', 'color', 'position']))->toEqual(['name' => 'Clients', 'color' => '#e15f56', 'position' => 0])
        ->and($db->table('users')->where('id', $userId)->value('email'))->toBe('owner@example.test');
});

/** The paid feature Translated captions named in the plans (Madad). */
const CYCLE_TRANSLATED_CAPTIONS = '2027_02_11_000001_plans_name_translated_captions';

it('names Translated captions in the plans, on for Pro and Business and off for Free, and takes only that away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $features = fn (): array => $db->table('plans')->orderBy('id')->pluck('features', 'key')->map(fn (?string $f): mixed => json_decode((string) $f, true))->all();
    $rest = fn (): array => $db->table('plans')->orderBy('id')->get()->map(fn (object $row): array => array_diff_key((array) $row, ['features' => 1]))->all();
    $plans = $rest();
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_TRANSLATED_CAPTIONS)]);
    $before = $features();
    expect(array_filter($before, fn (mixed $f): bool => is_array($f) && array_key_exists('call_translate', $f)))->toBe([]);

    cycleArtisan('migrate');
    $after = $features();
    expect($after['pro'])->toBe([...$before['pro'], 'call_translate' => true])
        ->and($after['business'])->toBe([...$before['business'], 'call_translate' => true])
        ->and($after['free'])->toBe([...$before['free'], 'call_translate' => false])
        ->and($rest())->toBe($plans);
});

/** The client's links to an agreement and what was answered through them (Madad). */
const CYCLE_AGREEMENT_LINKS = '2027_03_03_000001_create_client_agreement_links';

it('adds the links of an agreement and their answers, and takes only these two away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    // This database's own tables: without its name MariaDB lists those of every database of the server.
    $tables = fn (): array => collect($schema->getTables($schema->getCurrentSchemaListing()))->pluck('name')->sort()->values()->all();
    cycleArtisan('migrate:fresh');
    $everything = $tables();
    if (($newer = cycleStepsFrom(CYCLE_AGREEMENT_LINKS) - 1) > 0) {
        cycleArtisan('migrate:rollback', ['--step' => $newer]);
    }
    $before = $tables();

    $made = ['created_at' => now(), 'updated_at' => now()];
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', ...$made]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), ...$made]);
    $owner = ['workspace_id' => $workspace, 'user_id' => $user];
    [$project, $link, $agreement] = [(string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid()];
    $db->table('clients')->insert(['id' => $project, 'name' => 'Ahmed', ...$owner, ...$made]);
    $db->table('client_agreement_links')->insert(['id' => $link, 'client_id' => $project, 'agreement_id' => $agreement, 'token_hash' => str_repeat('a', 64), ...$owner, ...$made]);
    $answer = ['link_id' => $link, 'agreement_id' => $agreement, 'version' => 1, 'fingerprint' => str_repeat('b', 64), 'answer' => 'yes', 'code_hash' => str_repeat('c', 64)];
    $db->table('client_agreement_answers')->insert(['id' => (string) Str::ulid(), ...$answer]);
    // One press of an opened page is one answer.
    expect(fn () => $db->table('client_agreement_answers')->insert(['id' => (string) Str::ulid(), ...$answer]))->toThrow(QueryException::class);

    cycleArtisan('migrate:rollback', ['--step' => 1]);
    expect(array_values(array_diff($before, $tables())))->toBe(['client_agreement_answers', 'client_agreement_links'])
        ->and($db->table('clients')->pluck('id')->all())->toBe([$project]);

    cycleArtisan('migrate');
    expect($tables())->toBe($everything)->and($db->table('client_agreement_links')->count())->toBe(0);

    // The answers go with their link, and the links with their project.
    $db->table('client_agreement_links')->insert(['id' => $link, 'client_id' => $project, 'agreement_id' => $agreement, 'token_hash' => str_repeat('a', 64), ...$owner, ...$made]);
    $db->table('client_agreement_answers')->insert(['id' => (string) Str::ulid(), ...$answer]);
    $db->table('clients')->where('id', $project)->delete();
    expect($db->table('client_agreement_links')->count())->toBe(0)->and($db->table('client_agreement_answers')->count())->toBe(0);
});

/** The page both sides answer after a call: its presses, its kind and one link for each person (Madad). */
const CYCLE_PAGE_PRESSES = '2027_03_16_000001_a_page_keeps_every_press';

it('adds the presses of a page and changes no agreement, and takes only that away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    if (($newer = cycleStepsFrom(CYCLE_PAGE_PRESSES) - 1) > 0) {
        cycleArtisan('migrate:rollback', ['--step' => $newer]);
    }
    cycleArtisan('migrate:rollback', ['--step' => 1]);
    $columns = fn (): array => [$schema->getColumnListing('client_agreements'), $schema->getColumnListing('client_agreement_links')];
    $before = $columns();

    [$owner, $project] = cycleProjectWithPaper($db);
    $made = ['created_at' => now(), 'updated_at' => now()];
    [$agreement, $link] = [(string) Str::ulid(), (string) Str::ulid()];
    $db->table('client_agreements')->insert(['id' => $agreement, 'client_id' => $project, 'version' => 1, 'languages' => 'en', 'text' => 'sealed', 'text_hash' => str_repeat('d', 64), 'status' => 'sent', ...$owner, ...$made]);
    $db->table('client_agreement_links')->insert(['id' => $link, 'client_id' => $project, 'agreement_id' => $agreement, 'token_hash' => str_repeat('a', 64), ...$owner, ...$made]);
    $rows = fn (): array => [(array) $db->table('client_agreements')->sole(), (array) $db->table('client_agreement_links')->sole()];
    $old = $rows();

    cycleArtisan('migrate');
    [$page, $door] = $rows();
    expect(array_intersect_key($page, $old[0]))->toBe($old[0])->and(array_intersect_key($door, $old[1]))->toBe($old[1])
        ->and([$page['kind'], $page['page_state'], $page['last_event_hash'], $door['person'], $door['secret'], (int) $door['wrong'], (int) $door['pause_until']])->toBe([null, null, null, null, null, 0, 0]);
    $press = ['client_id' => $project, 'agreement_id' => $agreement, 'n' => 1, 'version' => 1, 'what' => 'sent', 'head' => 'sealed', 'event' => 'sealed', 'hash' => str_repeat('e', 64), ...$owner, 'created_at' => now()];
    $db->table('client_agreement_events')->insert(['id' => (string) Str::ulid(), ...$press]);
    // Two presses are never both the next one.
    expect(fn () => $db->table('client_agreement_events')->insert(['id' => (string) Str::ulid(), ...$press]))->toThrow(QueryException::class);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAGE_PRESSES)]);
    expect($schema->hasTable('client_agreement_events'))->toBeFalse()->and($columns())->toBe($before)->and($rows())->toBe($old);

    // The presses go with their agreement.
    cycleArtisan('migrate');
    $db->table('client_agreement_events')->insert(['id' => (string) Str::ulid(), ...$press]);
    $db->table('client_agreements')->where('id', $agreement)->delete();
    expect($db->table('client_agreement_events')->count())->toBe(0);
});

/** The PDF of an agreed page, made once for each version (Madad). */
const CYCLE_AGREED_PAPERS = '2027_03_17_000001_an_agreed_page_keeps_its_pdf';

it('adds the PDFs of agreed pages, one for each version, and takes only that away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    // This database's own tables: without its name MariaDB lists those of every database of the server.
    $tables = fn (): array => array_column($schema->getTables($schema->getCurrentSchemaListing()), 'name');
    cycleArtisan('migrate:fresh');
    $everything = $tables();
    [$owner, $project] = cycleProjectWithPaper($db);
    $agreement = (string) Str::ulid();
    $page = ['id' => $agreement, 'client_id' => $project, 'version' => 1, 'languages' => 'en', 'text' => 'sealed', 'text_hash' => str_repeat('d', 64), 'status' => 'sent', ...$owner, 'created_at' => now(), 'updated_at' => now()];
    $paper = ['client_id' => $project, 'agreement_id' => $agreement, 'version' => 1, 'sha256' => str_repeat('a', 64), 'mark_hash' => str_repeat('b', 64), 'file' => str_repeat('sealed', 20_000), ...$owner, 'created_at' => now()];
    $db->table('client_agreements')->insert($page);
    $db->table('client_agreement_papers')->insert(['id' => (string) Str::ulid(), ...$paper]);
    // One version never has two files; the next version has its own.
    expect(fn () => $db->table('client_agreement_papers')->insert(['id' => (string) Str::ulid(), ...$paper]))->toThrow(QueryException::class);
    $db->table('client_agreement_papers')->insert(['id' => (string) Str::ulid(), ...$paper, 'version' => 2]);
    expect(strlen((string) $db->table('client_agreement_papers')->where('version', 1)->value('file')))->toBe(120_000);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_AGREED_PAPERS)]);
    expect($tables())->not->toContain('client_agreement_papers')->and($db->table('client_agreements')->count())->toBe(1);

    // They go with their agreement.
    cycleArtisan('migrate');
    expect($tables())->toEqualCanonicalizing($everything);
    $db->table('client_agreement_papers')->insert(['id' => (string) Str::ulid(), ...$paper]);
    $db->table('client_agreements')->where('id', $agreement)->delete();
    expect($db->table('client_agreement_papers')->count())->toBe(0);
});

/** What an agreement to sign was made from, its codes and its signatures (Madad). */
const CYCLE_SIGNATURES = '2027_03_21_000001_an_agreement_keeps_its_signatures';

it('adds the signatures of an agreement, one of each person for each version, and takes only that away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    $tables = fn (): array => array_column($schema->getTables($schema->getCurrentSchemaListing()), 'name');
    cycleArtisan('migrate:fresh');
    $everything = $tables();
    [$owner, $project] = cycleProjectWithPaper($db);
    $agreement = (string) Str::ulid();
    $ours = ['client_id' => $project, 'agreement_id' => $agreement, ...$owner, 'created_at' => now()];
    $page = ['id' => $agreement, 'client_id' => $project, 'version' => 1, 'languages' => 'en', 'text' => 'sealed', 'text_hash' => str_repeat('d', 64), 'status' => 'sent', ...$owner, 'created_at' => now(), 'updated_at' => now()];
    $signing = [...$ours, 'source_id' => (string) Str::ulid(), 'source_version' => 2, 'details' => 'sealed', 'mail' => 'sealed'];
    $code = [...$ours, 'person' => 'james', 'mark' => str_repeat('a', 64), 'meant_for' => str_repeat('b', 64), 'ends_at' => now()];
    $signature = [...$ours, 'person' => 'james', 'version' => 1, 'press' => str_repeat('c', 64), 'seal' => str_repeat('sealed', 20_000)];
    $add = fn (string $table, array $row) => $db->table($table)->insert(['id' => (string) Str::ulid(), ...$row]);
    $all = function () use ($add, $signing, $code, $signature): void {
        $add('client_agreement_signings', $signing);
        $add('client_agreement_codes', $code);
        $add('client_agreement_signatures', $signature);
    };
    $db->table('client_agreements')->insert($page);
    $all();
    // One agreement is made from one page; nobody signs a version twice, and no press has two signatures. Codes can be many.
    expect(fn () => $add('client_agreement_signings', $signing))->toThrow(QueryException::class)
        ->and(fn () => $add('client_agreement_signatures', [...$signature, 'press' => str_repeat('e', 64)]))->toThrow(QueryException::class)
        ->and(fn () => $add('client_agreement_signatures', [...$signature, 'version' => 2]))->toThrow(QueryException::class);
    $add('client_agreement_signatures', [...$signature, 'version' => 2, 'press' => str_repeat('e', 64)]);
    $add('client_agreement_codes', $code);
    expect((int) $db->table('client_agreement_codes')->max('tries'))->toBe(0)->and(strlen((string) $db->table('client_agreement_signatures')->where('version', 1)->value('seal')))->toBe(120_000);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SIGNATURES)]);
    expect(array_values(array_diff($everything, $tables())))->toEqualCanonicalizing(['client_agreement_codes', 'client_agreement_signatures', 'client_agreement_signed_papers', 'client_agreement_signings', 'madad_pages_made'])->and($db->table('client_agreements')->count())->toBe(1);

    // They go with their agreement.
    cycleArtisan('migrate');
    expect($tables())->toEqualCanonicalizing($everything);
    $all();
    $db->table('client_agreements')->where('id', $agreement)->delete();
    foreach (['client_agreement_codes', 'client_agreement_signatures', 'client_agreement_signings'] as $table) {
        expect($db->table($table)->count())->toBe(0);
    }
});

/** The PDF of a signed agreement, beside the one that was made before there were signatures in it (Madad). */
const CYCLE_SIGNED_PAPERS = '2027_03_22_000001_a_signed_agreement_keeps_its_pdf';

it('adds the PDFs of signed agreements beside those that are there, and takes only them away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    $tables = fn (): array => array_column($schema->getTables($schema->getCurrentSchemaListing()), 'name');
    cycleArtisan('migrate:fresh');
    $everything = $tables();
    [$owner, $project] = cycleProjectWithPaper($db);
    $agreement = (string) Str::ulid();
    $db->table('client_agreements')->insert(['id' => $agreement, 'client_id' => $project, 'version' => 1, 'languages' => 'en', 'text' => 'sealed', 'text_hash' => str_repeat('d', 64), 'status' => 'sent', ...$owner, 'created_at' => now(), 'updated_at' => now()]);
    $paper = ['client_id' => $project, 'agreement_id' => $agreement, 'version' => 1, 'sha256' => str_repeat('a', 64), 'mark_hash' => str_repeat('b', 64), 'file' => str_repeat('sealed', 20_000), ...$owner, 'created_at' => now()];
    $add = fn (string $table, array $with = []) => $db->table($table)->insert(['id' => (string) Str::ulid(), ...$paper, ...$with]);
    $add('client_agreement_papers');
    $add('client_agreement_signed_papers');
    // One version never has two signed files; the next version has its own.
    expect(fn () => $add('client_agreement_signed_papers'))->toThrow(QueryException::class);
    $add('client_agreement_signed_papers', ['version' => 2]);
    expect(strlen((string) $db->table('client_agreement_signed_papers')->where('version', 1)->value('file')))->toBe(120_000);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SIGNED_PAPERS)]);
    expect(array_values(array_diff($everything, $tables())))->toEqualCanonicalizing(['client_agreement_signed_papers', 'madad_pages_made'])->and($db->table('client_agreement_papers')->count())->toBe(1);

    // They go with their agreement.
    cycleArtisan('migrate');
    expect($tables())->toEqualCanonicalizing($everything);
    $add('client_agreement_signed_papers');
    $db->table('client_agreements')->where('id', $agreement)->delete();
    expect($db->table('client_agreement_signed_papers')->count())->toBe(0);
});

/** How the link of one person to a page after a call was sent (Madad). */
const CYCLE_LINK_SENT = '2027_03_19_000001_a_link_knows_how_it_was_sent';

it('adds how a link was sent, leaves the links that are there as they were, and takes only that away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    $columns = fn (): array => $schema->getColumnListing('client_agreement_links');
    $new = ['locks', 'phone_mark', 'sent_by', 'said_sent_at', 'mail_failed_at', 'press_asked_at', 'reminder_asked_at', 'reminders'];
    cycleArtisan('migrate:fresh');
    $everything = $columns();
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_LINK_SENT)]);
    expect($columns())->toEqualCanonicalizing(array_values(array_diff($everything, $new)));

    [$owner, $project] = cycleProjectWithPaper($db);
    $agreement = (string) Str::ulid();
    $db->table('client_agreements')->insert(['id' => $agreement, 'client_id' => $project, 'version' => 1, 'languages' => 'en', 'text' => 'sealed', 'text_hash' => str_repeat('d', 64), 'status' => 'sent', ...$owner, 'created_at' => now(), 'updated_at' => now()]);
    $db->table('client_agreement_links')->insert(['id' => (string) Str::ulid(), 'client_id' => $project, 'agreement_id' => $agreement, 'token_hash' => str_repeat('a', 64), 'last_sent_at' => now(), 'ends_at' => now()->addDays(90), ...$owner, 'created_at' => now(), 'updated_at' => now()]);
    $row = (array) $db->table('client_agreement_links')->first();

    // An old link keeps its lock, and nothing says how it was sent.
    cycleArtisan('migrate');
    $link = (array) $db->table('client_agreement_links')->first();
    expect($columns())->toEqualCanonicalizing($everything)->and(array_diff_key($link, array_flip($new)))->toBe($row)
        ->and([(int) $link['locks'], $link['phone_mark'], $link['sent_by'], $link['said_sent_at'], $link['mail_failed_at'], $link['press_asked_at'], $link['reminder_asked_at'], (int) $link['reminders']])->toBe([1, null, null, null, null, null, null, 0]);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_LINK_SENT)]);
    expect((array) $db->table('client_agreement_links')->first())->toBe($row);
    cycleArtisan('migrate');
});

/**
 * A person, their project and a paper in it, put in without the models.
 *
 * @return array{array{workspace_id: int, user_id: int}, string, string}
 */
function cycleProjectWithPaper(Connection $db): array
{
    $made = ['created_at' => now(), 'updated_at' => now()];
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', ...$made]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), ...$made]);
    $owner = ['workspace_id' => $workspace, 'user_id' => $user];
    [$project, $file] = [(string) Str::ulid(), (string) Str::ulid()];
    $db->table('clients')->insert(['id' => $project, 'name' => 'Acme Holdings', ...$owner, ...$made]);
    $db->table('client_files')->insert(['id' => $file, 'client_id' => $project, 'name' => 'Offer.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, ...$owner, ...$made]);

    return [$owner, $project, $file];
}

/** The files that the other person adds to their changes on a page after a call (Madad). */
const CYCLE_PAGE_FILES = '2027_03_18_000001_a_page_takes_files';

it('adds the files of a page and changes no link, and takes only them away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAGE_FILES)]);
    expect($schema->hasTable('client_agreement_files'))->toBeFalse();
    [$owner, $project] = cycleProjectWithPaper($db);
    $made = ['created_at' => now(), 'updated_at' => now()];
    [$agreement, $link] = [(string) Str::ulid(), (string) Str::ulid()];
    $db->table('client_agreements')->insert(['id' => $agreement, 'client_id' => $project, 'version' => 1, 'languages' => 'en', 'text' => 'sealed', 'text_hash' => str_repeat('d', 64), 'status' => 'sent', ...$owner, ...$made]);
    $db->table('client_agreement_links')->insert(['id' => $link, 'client_id' => $project, 'agreement_id' => $agreement, 'token_hash' => str_repeat('a', 64), ...$owner, ...$made]);
    $old = (array) $db->table('client_agreement_links')->sole();

    cycleArtisan('migrate');
    $file = ['client_id' => $project, 'link_id' => $link, 'name' => 'sealed', 'mime' => 'application/pdf', 'size_bytes' => 20 * 1024 * 1024, 'sha256' => str_repeat('e', 64), 'chunk_size_bytes' => 5 * 1024 * 1024, 'total_chunks' => 4, ...$owner, ...$made];
    $db->table('client_agreement_files')->insert(['id' => (string) Str::ulid(), ...$file]);
    $row = $db->table('client_agreement_files')->sole();
    // Later migrations add columns to a link. What it had is as it was, column for column.
    expect([$row->path, $row->press, $row->sent_at])->toBe([null, null, null])->and(array_intersect_key((array) $db->table('client_agreement_links')->sole(), $old))->toBe($old);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAGE_FILES)]);
    expect($schema->hasTable('client_agreement_files'))->toBeFalse()->and((array) $db->table('client_agreement_links')->sole())->toBe($old);

    // A file goes with the link it came through, and so with the page and the project.
    cycleArtisan('migrate');
    $db->table('client_agreement_files')->insert(['id' => (string) Str::ulid(), ...$file]);
    $db->table('client_agreements')->where('id', $agreement)->delete();
    $db->table('client_agreement_links')->where('id', $link)->delete();
    expect($db->table('client_agreement_files')->count())->toBe(0);
});

/** Madad: what the other person says about a page after a call. */
const CYCLE_PAGE_VOICES = '2027_03_20_000002_a_page_hears_a_voice';

it('adds the voices of a page and changes no link, and takes only them away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAGE_VOICES)]);
    expect($schema->hasTable('client_agreement_voices'))->toBeFalse();
    [$owner, $project] = cycleProjectWithPaper($db);
    $made = ['created_at' => now(), 'updated_at' => now()];
    [$agreement, $link] = [(string) Str::ulid(), (string) Str::ulid()];
    $db->table('client_agreements')->insert(['id' => $agreement, 'client_id' => $project, 'version' => 1, 'languages' => 'en', 'text' => 'sealed', 'text_hash' => str_repeat('d', 64), 'status' => 'sent', ...$owner, ...$made]);
    $db->table('client_agreement_links')->insert(['id' => $link, 'client_id' => $project, 'agreement_id' => $agreement, 'token_hash' => str_repeat('a', 64), ...$owner, ...$made]);
    $old = (array) $db->table('client_agreement_links')->sole();

    cycleArtisan('migrate');
    // Two minutes of speech and what twenty changes point at, sealed: far more than a text column takes.
    $voice = ['client_id' => $project, 'link_id' => $link, 'fingerprint' => str_repeat('e', 64), 'sha256' => str_repeat('f', 64), 'state' => 'heard', 'heard' => str_repeat('x', 100_000), ...$owner, ...$made];
    $db->table('client_agreement_voices')->insert(['id' => (string) Str::ulid(), ...$voice]);
    $row = $db->table('client_agreement_voices')->sole();
    expect([$row->path, (int) $row->asked, strlen($row->heard)])->toBe([null, 0, 100_000])->and(array_intersect_key((array) $db->table('client_agreement_links')->sole(), $old))->toBe($old);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAGE_VOICES)]);
    expect($schema->hasTable('client_agreement_voices'))->toBeFalse()->and((array) $db->table('client_agreement_links')->sole())->toBe($old);

    // A voice goes with the link it came through, and so with the page and the project.
    cycleArtisan('migrate');
    $db->table('client_agreement_voices')->insert(['id' => (string) Str::ulid(), ...$voice]);
    $db->table('client_agreements')->where('id', $agreement)->delete();
    $db->table('client_agreement_links')->where('id', $link)->delete();
    expect($db->table('client_agreement_voices')->count())->toBe(0);
});

/** People & projects: beside a paper's fact that waits, the numbers that only the page's second reader saw. */
const CYCLE_FACT_SECOND = '2027_03_10_000001_add_second_to_client_facts';

it('adds the second reading of a fact, empty for the facts from before, and takes it away again keeping them', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_FACT_SECOND)]);
    expect($schema->hasColumn('client_facts', 'second'))->toBeFalse();
    [$owner, $project, $file] = cycleProjectWithPaper($db);
    $id = (string) Str::ulid();
    $db->table('client_facts')->insert(['id' => $id, 'client_id' => $project, 'client_file_id' => $file, 'kind' => 'price', 'status' => 'offered', 'source_type' => 'document', 'quote' => 'x',
        'made_by' => 'import', 'proof_state' => 'waiting', ...$owner, 'created_at' => now(), 'updated_at' => now()]);

    cycleArtisan('migrate');
    expect($db->table('client_facts')->where('id', $id)->value('second'))->toBeNull();
    $db->table('client_facts')->where('id', $id)->update(['second' => 'sealed']);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_FACT_SECOND)]);
    expect($schema->hasColumn('client_facts', 'second'))->toBeFalse()
        ->and($db->table('client_facts')->where('id', $id)->value('quote'))->toBe('x');
    cycleArtisan('migrate');
});

/** People & projects: topics, facts with proof and what they were read from, the person's rules and agreements, and a file's kind. */
const CYCLE_CLIENT_FACTS = '2027_03_01_000001_create_client_facts_tables';

it('adds the facts with proof of a project, empty for every project, and takes them away again keeping the project and its calls', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    $tables = ['client_topics', 'client_topic_covers', 'client_facts', 'client_fact_sources', 'client_rules', 'client_agreements'];
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_CLIENT_FACTS)]);
    foreach ($tables as $table) {
        expect($schema->hasTable($table))->toBeFalse($table);
    }
    expect($schema->hasColumn('clients', 'kind'))->toBeFalse();

    // A project from before: a folder in it, one call with its transcript, one file.
    $now = now();
    $made = ['created_at' => $now, 'updated_at' => $now];
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', ...$made]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), ...$made]);
    $owner = ['workspace_id' => $workspace, 'user_id' => $user];
    [$project, $folder, $call, $transcript, $file] = array_map(fn (): string => (string) Str::ulid(), range(1, 5));
    $db->table('clients')->insert(['id' => $project, 'name' => 'Acme Holdings', ...$owner, ...$made]);
    $db->table('clients')->insert(['id' => $folder, 'name' => 'Website', 'parent_id' => $project, ...$owner, ...$made]);
    $db->table('capture_sessions')->insert(['id' => $call, 'client_id' => $project, 'client_ref' => (string) Str::uuid(), 'source_app' => 'whatsapp', 'source_device' => 'phone',
        'started_at' => $now, 'status' => 'completed', ...$owner, ...$made]);
    $db->table('transcripts')->insert(['id' => $transcript, 'capture_session_id' => $call, 'kind' => 'final', 'provider' => 'assemblyai', 'status' => 'completed', ...$made]);
    $db->table('client_files')->insert(['id' => $file, 'client_id' => $project, 'name' => 'Offer.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, ...$owner, ...$made]);
    $before = $db->table('clients')->orderBy('id')->get(['id', 'name', 'parent_id'])->toArray();

    cycleArtisan('migrate');
    foreach ($tables as $table) {
        expect($db->table($table)->count())->toBe(0, $table);
    }
    expect($db->table('clients')->whereNotNull('kind')->count())->toBe(0);

    // One row of everything, as the server writes them (words and values are encrypted there: plain here).
    $inProject = ['client_id' => $project, ...$owner];
    [$price, $all, $said, $written, $newer, $first, $second] = array_map(fn (): string => (string) Str::ulid(), range(1, 7));
    foreach ([$price => 'website-price', $all => 'everything'] as $id => $slug) {
        $db->table('client_topics')->insert(['id' => $id, 'slug' => $slug, 'kind' => 'price', 'names' => '{"en":"Website"}', 'made_by' => 'code', ...$inProject, ...$made]);
    }
    $db->table('client_topic_covers')->insert(['topic_id' => $all, 'covered_topic_id' => $price]);
    $db->table('client_rules')->insert(['id' => $rule = (string) Str::ulid(), 'topic_id' => $price, 'kind' => 'price', 'op' => 'at_least', 'text' => 'x', ...$inProject, ...$made]);
    [$text, $other] = [str_repeat('1', 64), str_repeat('2', 64)];
    $agreement = ['capture_session_id' => $call, 'status' => 'agreed', 'text' => 'x', 'text_hash' => $text, 'yes_hash' => $text, 'languages' => 'en,ar', 'agreed_at' => $now, ...$inProject, ...$made];
    $db->table('client_agreements')->insert(['id' => $first, ...$agreement]);
    $db->table('client_agreements')->insert(['id' => $second, 'root_id' => $first, 'previous_id' => $first, 'version' => 2, ...$agreement]);
    $fact = ['topic_id' => $price, 'kind' => 'price', 'said_by' => 'them', 'quote' => 'x', 'made_by' => 'after_call', ...$inProject, ...$made];
    $ofCall = ['source_type' => 'call', 'capture_session_id' => $call, 'transcript_id' => $transcript, 'segment_index' => 3, 'status' => 'agreed', 'closed_by' => 'user', 'answer' => 'x', ...$fact];
    $ofFile = ['source_type' => 'document', 'client_file_id' => $file, 'line_ref' => 'P2:L14', 'page' => 2, 'status' => 'offered', ...$fact];
    $db->table('client_facts')->insert(['id' => $newer, 'fingerprint' => str_repeat('b', 64), ...$ofCall]);
    $db->table('client_facts')->insert(['id' => $said, 'fingerprint' => str_repeat('a', 64), 'replaced_at' => $now, 'replaced_by' => $newer, 'agreement_id' => $first, ...$ofCall]);
    $db->table('client_facts')->insert(['id' => $written, 'fingerprint' => str_repeat('c', 64), ...$ofFile]);
    $read = ['source_type' => 'call', 'capture_session_id' => $call, 'transcript_id' => $transcript, 'state' => 'read', 'kept' => 2, 'dropped' => '{"quote":1}', ...$inProject, ...$made];
    $db->table('client_fact_sources')->insert(['id' => $source = (string) Str::ulid(), ...$read]);
    expect($db->table('client_facts')->where('id', $said)->value('proof_state'))->toBe('ok')
        ->and((bool) $db->table('client_rules')->value('private'))->toBeTrue()
        // The same words of the same source are one fact; a fact needs a project that is there.
        ->and(fn () => $db->table('client_facts')->insert(['id' => (string) Str::ulid(), 'fingerprint' => str_repeat('a', 64), ...$ofCall]))->toThrow(QueryException::class)
        ->and(fn () => $db->table('client_facts')->insert(['id' => (string) Str::ulid(), 'fingerprint' => str_repeat('d', 64), ...$ofCall, 'client_id' => (string) Str::ulid()]))->toThrow(QueryException::class)
        ->and(fn () => $db->table('client_agreements')->insert(['id' => (string) Str::ulid(), 'root_id' => $first, 'version' => 2, ...$agreement]))->toThrow(QueryException::class)
        // A yes stands only with the text it was said to: no other text under it, and no yes that does not name its text.
        ->and(fn () => $db->table('client_agreements')->where('id', $first)->update(['text' => 'y', 'text_hash' => $other]))->toThrow(QueryException::class)
        ->and(fn () => $db->table('client_agreements')->where('id', $first)->update(['yes_hash' => $other]))->toThrow(QueryException::class)
        ->and(fn () => $db->table('client_agreements')->where('id', $first)->update(['agreed_at' => null]))->toThrow(QueryException::class)
        ->and(fn () => $db->table('client_agreements')->insert(['id' => (string) Str::ulid(), ...$agreement, 'yes_hash' => null]))->toThrow(QueryException::class)
        ->and(fn () => $db->table('client_agreements')->insert(['id' => (string) Str::ulid(), ...$agreement, 'yes_hash' => null, 'agreed_at' => null, 'client_answer' => 'yes']))->toThrow(QueryException::class)
        ->and($db->table('client_agreements')->where('id', $first)->update(['text' => 'sealed again', 'status' => 'different', 'client_answer' => 'different']))->toBe(1)
        ->and($db->table('client_agreements')->where('id', $first)->value('text_hash'))->toBe($text)
        // A call is read once, and a deal needs both sides and somebody who closed it: never a document's word alone,
        // never a call without the yes or without knowing who spoke, never a yes that nobody read back or confirmed.
        ->and(fn () => $db->table('client_fact_sources')->insert(['id' => (string) Str::ulid(), ...$read]))->toThrow(QueryException::class)
        ->and(fn () => $db->table('client_facts')->insert(['id' => (string) Str::ulid(), 'fingerprint' => str_repeat('e', 64), ...$ofFile, 'status' => 'agreed', 'closed_by' => 'user', 'answer' => 'x']))->toThrow(QueryException::class)
        ->and(fn () => $db->table('client_facts')->insert(['id' => (string) Str::ulid(), 'fingerprint' => str_repeat('f', 64), ...$ofCall, 'answer' => null]))->toThrow(QueryException::class)
        ->and(fn () => $db->table('client_facts')->insert(['id' => (string) Str::ulid(), 'fingerprint' => str_repeat('g', 64), ...$ofCall, 'closed_by' => null]))->toThrow(QueryException::class)
        ->and(fn () => $db->table('client_facts')->insert(['id' => (string) Str::ulid(), 'fingerprint' => str_repeat('h', 64), ...$ofCall, 'said_by' => null]))->toThrow(QueryException::class)
        ->and(fn () => $db->table('client_facts')->where('id', $written)->update(['status' => 'agreed', 'closed_by' => 'user']))->toThrow(QueryException::class)
        ->and($db->table('client_facts')->count())->toBe(3);

    // A call's facts go with its words; what was read, its agreements and the person's rules stay.
    $db->table('capture_sessions')->where('id', $call)->update(['client_id' => $folder]);
    $db->table('transcripts')->where('id', $transcript)->delete();
    expect($db->table('client_facts')->pluck('id')->all())->toBe([$written])
        ->and($db->table('client_fact_sources')->where('id', $source)->value('transcript_id'))->toBeNull()
        ->and($db->table('client_fact_sources')->count())->toBe(1);
    $db->table('client_topics')->where('id', $price)->delete();
    expect($db->table('client_facts')->count())->toBe(0)
        ->and($db->table('client_topic_covers')->count())->toBe(0)
        ->and($db->table('client_rules')->where('id', $rule)->value('topic_id'))->toBeNull()
        ->and($db->table('client_agreements')->count())->toBe(2);
    $db->table('capture_sessions')->where('id', $call)->update(['client_id' => $project]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_CLIENT_FACTS)]);
    foreach ($tables as $table) {
        expect($schema->hasTable($table))->toBeFalse($table);
    }
    expect($schema->hasColumn('clients', 'kind'))->toBeFalse()
        ->and($db->table('clients')->orderBy('id')->get(['id', 'name', 'parent_id'])->toArray())->toEqual($before)
        ->and($db->table('capture_sessions')->where('id', $call)->value('client_id'))->toBe($project)
        ->and($db->table('client_files')->where('id', $file)->value('name'))->toBe('Offer.pdf');

    cycleArtisan('migrate');
    foreach ($tables as $table) {
        expect($db->table($table)->count())->toBe(0, $table);
    }
    expect($db->table('clients')->count())->toBe(2)->and($schema->hasColumn('clients', 'kind'))->toBeTrue();
});

/** Where the person of a project is, for the days off and the clock on their side. */
const CYCLE_CLIENT_PLACES = '2027_03_05_000001_create_client_places_table';

it('adds where the person of a project is, unknown for every project, and takes it away again keeping the project', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_CLIENT_PLACES)]);
    expect($schema->hasTable('client_places'))->toBeFalse();

    $made = ['created_at' => now(), 'updated_at' => now()];
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', ...$made]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), ...$made]);
    $owner = ['workspace_id' => $workspace, 'user_id' => $user];
    [$gone, $stays] = array_map(fn (string $name): string => tap((string) Str::ulid(), fn (string $id) => $db->table('clients')->insert(['id' => $id, 'name' => $name, ...$owner, ...$made])), ['Ahmed', 'James']);

    cycleArtisan('migrate');
    expect($db->table('client_places')->count())->toBe(0);

    // One answer for a project, also an answer that says nothing; it goes with the project.
    $answer = fn (string $project, ?string $country, ?string $city): bool => $db->table('client_places')->insert(['id' => (string) Str::ulid(), 'client_id' => $project, 'country' => $country, 'city' => $city, ...$owner, ...$made]);
    $answer($gone, 'PK', 'karachi');
    $answer($stays, null, null);
    expect(fn () => $answer($stays, 'GB', 'london'))->toThrow(QueryException::class)
        ->and(fn () => $answer((string) Str::ulid(), 'GB', null))->toThrow(QueryException::class);
    $db->table('clients')->where('id', $gone)->delete();
    expect($db->table('client_places')->pluck('client_id')->all())->toBe([$stays]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_CLIENT_PLACES)]);
    expect($schema->hasTable('client_places'))->toBeFalse()
        ->and($db->table('clients')->pluck('name')->all())->toBe(['James']);
    cycleArtisan('migrate');
    expect($schema->hasTable('client_places'))->toBeTrue();
});

/** When something of what a project knows was saved last. */
const CYCLE_FACTS_SAVED = '2027_03_15_000001_a_project_remembers_when_something_was_saved';

it('adds when something of a project was saved, unknown for every project there is, and takes it away again keeping the project', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_FACTS_SAVED)]);
    expect($schema->hasColumn('clients', 'facts_saved_ms'))->toBeFalse();

    $made = ['created_at' => now(), 'updated_at' => now()];
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', ...$made]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), ...$made]);
    $db->table('clients')->insert(['id' => (string) Str::ulid(), 'name' => 'Ahmed', 'workspace_id' => $workspace, 'user_id' => $user, ...$made]);

    cycleArtisan('migrate');
    expect($db->table('clients')->get(['name', 'facts_saved_ms'])->map(fn (object $row): array => (array) $row)->all())->toBe([['name' => 'Ahmed', 'facts_saved_ms' => null]]);
    $db->table('clients')->update(['facts_saved_ms' => 1_800_000_000_123]); // More than fits into 32 bits.
    expect((int) $db->table('clients')->value('facts_saved_ms'))->toBe(1_800_000_000_123);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_FACTS_SAVED)]);
    expect($schema->hasColumn('clients', 'facts_saved_ms'))->toBeFalse()->and($db->table('clients')->pluck('name')->all())->toBe(['Ahmed']);
    cycleArtisan('migrate');
    expect($schema->hasColumn('clients', 'facts_saved_ms'))->toBeTrue();
});

/** The questions the person can begin a call with. */
const CYCLE_CLIENT_SENTENCES = '2027_03_13_000001_create_client_sentences_table';

it('adds the sentences before a call, none for every project, and takes them away again keeping the project', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_CLIENT_SENTENCES)]);
    expect($schema->hasTable('client_sentences'))->toBeFalse();

    $made = ['created_at' => now(), 'updated_at' => now()];
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', ...$made]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), ...$made]);
    $owner = ['workspace_id' => $workspace, 'user_id' => $user];
    [$gone, $stays] = array_map(fn (string $name): string => tap((string) Str::ulid(), fn (string $id) => $db->table('clients')->insert(['id' => $id, 'name' => $name, ...$owner, ...$made])), ['Ahmed', 'James']);

    cycleArtisan('migrate');
    expect($db->table('client_sentences')->count())->toBe(0);

    // One question for the same facts of a project, answered or not; it goes with the project.
    $ask = fn (string $project, string $facts, ?string $items = null): bool => $db->table('client_sentences')->insert(['id' => (string) Str::ulid(), 'client_id' => $project, 'mark' => hash('sha256', $facts), 'state' => $items === null ? 'writing' : 'written', 'items' => $items, ...$owner, ...$made]);
    $ask($gone, 'a');
    $ask($stays, 'a', str_repeat('x', 20_000));
    $ask($stays, 'b');
    expect(fn () => $ask($stays, 'b'))->toThrow(QueryException::class)
        ->and(fn () => $ask((string) Str::ulid(), 'a'))->toThrow(QueryException::class);
    $db->table('clients')->where('id', $gone)->delete();
    expect($db->table('client_sentences')->pluck('client_id')->all())->toBe([$stays, $stays]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_CLIENT_SENTENCES)]);
    expect($schema->hasTable('client_sentences'))->toBeFalse()
        ->and($db->table('clients')->pluck('name')->all())->toBe(['James']);
    cycleArtisan('migrate');
    expect($schema->hasTable('client_sentences'))->toBeTrue();
});

/** A page after a call while it is prepared. */
const CYCLE_PAGE_DRAFTS = '2027_03_17_000003_create_client_page_drafts_table';

it('adds the pages in preparation, none for every call, and takes them away again keeping the call', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAGE_DRAFTS)]);
    expect($schema->hasTable('client_page_drafts'))->toBeFalse();

    $made = ['created_at' => now(), 'updated_at' => now()];
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', ...$made]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), ...$made]);
    $owner = ['workspace_id' => $workspace, 'user_id' => $user];
    $new = fn (string $table, array $row): string => tap((string) Str::ulid(), fn (string $id) => $db->table($table)->insert(['id' => $id, ...$row, ...$owner, ...$made]));
    $project = $new('clients', ['name' => 'Ahmed']);
    [$gone, $stays] = array_map(fn (string $title): string => $new('capture_sessions', ['title' => $title, 'client_ref' => (string) Str::uuid(), 'client_id' => $project, 'started_at' => now(), 'source_device' => 'phone', 'source_app' => 'whatsapp', 'status' => 'completed']), ['one', 'two']);

    cycleArtisan('migrate');
    expect($db->table('client_page_drafts')->count())->toBe(0);

    // One page for a call; it goes with the call.
    $draft = fn (string $call): string => $new('client_page_drafts', ['client_id' => $project, 'capture_session_id' => $call, 'state' => 'waiting', 'languages' => 'en,ar', 'body' => str_repeat('x', 100_000), 'wanted_at' => now()]);
    $draft($gone);
    $draft($stays);
    expect(fn () => $draft($stays))->toThrow(QueryException::class)
        ->and(fn () => $draft((string) Str::ulid()))->toThrow(QueryException::class);
    $db->table('capture_sessions')->where('id', $gone)->delete();
    expect($db->table('client_page_drafts')->pluck('capture_session_id')->all())->toBe([$stays]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAGE_DRAFTS)]);
    expect($schema->hasTable('client_page_drafts'))->toBeFalse()->and($db->table('capture_sessions')->pluck('title')->all())->toBe(['two']);
});

/** What its owner did with a page in preparation. */
const CYCLE_PAGE_WORK = '2027_03_20_000001_a_draft_keeps_what_its_owner_did';

it('adds what the owner did with a page in preparation, empty for each one there is, and takes it away again keeping the page', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAGE_WORK)]);
    expect($schema->hasColumn('client_page_drafts', 'work'))->toBeFalse();

    $made = ['created_at' => now(), 'updated_at' => now()];
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', ...$made]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), ...$made]);
    $new = fn (string $table, array $row): string => tap((string) Str::ulid(), fn (string $id) => $db->table($table)->insert(['id' => $id, ...$row, 'workspace_id' => $workspace, 'user_id' => $user, ...$made]));
    $project = $new('clients', ['name' => 'Ahmed']);
    $call = $new('capture_sessions', ['title' => 'one', 'client_ref' => (string) Str::uuid(), 'client_id' => $project, 'started_at' => now(), 'source_device' => 'phone', 'source_app' => 'whatsapp', 'status' => 'completed']);
    $draft = $new('client_page_drafts', ['client_id' => $project, 'capture_session_id' => $call, 'state' => 'ready', 'languages' => 'en', 'body' => 'x', 'wanted_at' => now()]);

    cycleArtisan('migrate');
    expect($db->table('client_page_drafts')->value('work'))->toBeNull();
    $db->table('client_page_drafts')->where('id', $draft)->update(['work' => str_repeat('x', 100_000)]);
    expect(strlen((string) $db->table('client_page_drafts')->value('work')))->toBe(100_000);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAGE_WORK)]);
    expect($schema->hasColumn('client_page_drafts', 'work'))->toBeFalse()->and($db->table('client_page_drafts')->value('body'))->toBe('x');
});

/** How a page speaks to the person of a project: nobody was asked before. */
const CYCLE_SPOKEN_TO = '2027_03_23_000002_a_person_is_spoken_to_in_their_form';

it('adds how a person is spoken to, empty for each project there is, and takes it away again keeping the project', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SPOKEN_TO)]);
    expect($schema->hasColumn('clients', 'spoken_to_as'))->toBeFalse();

    $made = ['created_at' => now(), 'updated_at' => now()];
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', ...$made]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), ...$made]);
    $db->table('clients')->insert(['id' => (string) Str::ulid(), 'name' => 'Ahmed', 'workspace_id' => $workspace, 'user_id' => $user, ...$made]);

    cycleArtisan('migrate');
    expect($db->table('clients')->value('spoken_to_as'))->toBeNull();
    $db->table('clients')->update(['spoken_to_as' => json_encode(['sara' => 'her'])]);
    expect(json_decode((string) $db->table('clients')->value('spoken_to_as'), true))->toBe(['sara' => 'her']);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_SPOKEN_TO)]);
    expect($schema->hasColumn('clients', 'spoken_to_as'))->toBeFalse()->and($db->table('clients')->pluck('name')->all())->toBe(['Ahmed']);
});

/** How Arabic and Urdu speak of our user: nobody was asked before. */
const CYCLE_OURS_SPOKEN_TO = '2027_03_25_000001_our_user_is_spoken_to_in_their_form';

it('adds how our user is spoken of, not said for each account there is, and takes it away again keeping the account', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_OURS_SPOKEN_TO)]);
    expect($schema->hasColumn('users', 'spoken_to_as'))->toBeFalse();
    $db->table('users')->insert(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);

    cycleArtisan('migrate');
    expect($db->table('users')->value('spoken_to_as'))->toBeNull();
    $db->table('users')->update(['spoken_to_as' => 'her']);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_OURS_SPOKEN_TO)]);
    expect($schema->hasColumn('users', 'spoken_to_as'))->toBeFalse()->and($db->table('users')->pluck('name')->all())->toBe(['Nida Shah']);
});

/** When the person last said what is right about a topic of a project. */
const CYCLE_TOPICS_ANSWERED = '2027_03_09_000001_topics_keep_when_they_were_answered';

it('adds when the person answered about a topic, empty for every topic there is, and takes it away again keeping the topic', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_TOPICS_ANSWERED)]);
    expect($schema->hasTable('client_topics'))->toBeTrue()->and($schema->hasColumn('client_topics', 'answered_at'))->toBeFalse();

    $made = ['created_at' => now(), 'updated_at' => now()];
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', ...$made]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), ...$made]);
    $owner = ['workspace_id' => $workspace, 'user_id' => $user];
    [$project, $topic] = [(string) Str::ulid(), (string) Str::ulid()];
    $db->table('clients')->insert(['id' => $project, 'name' => 'Ahmed', ...$owner, ...$made]);
    $db->table('client_topics')->insert(['id' => $topic, 'client_id' => $project, 'slug' => 'website-price', 'kind' => 'price', 'names' => '{"en":"Website"}', 'made_by' => 'code', ...$owner, ...$made]);

    cycleArtisan('migrate');
    expect($db->table('client_topics')->pluck('answered_at', 'id')->all())->toBe([$topic => null]);
    $db->table('client_topics')->update(['answered_at' => '2026-12-25 10:00:00']);
    expect($db->table('client_topics')->value('answered_at'))->toStartWith('2026-12-25 10:00:00');

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_TOPICS_ANSWERED)]);
    expect($schema->hasColumn('client_topics', 'answered_at'))->toBeFalse()->and($db->table('client_topics')->pluck('slug')->all())->toBe(['website-price']);
    cycleArtisan('migrate');
    expect($schema->hasColumn('client_topics', 'answered_at'))->toBeTrue();
});

/** How many pages of a paper may be read for facts (Madad). */
const CYCLE_PAPER_PAGES = '2027_03_14_000001_a_paper_remembers_its_pages';

it('adds the pages of a paper, unknown for every source there is, and takes them away again keeping the source', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAPER_PAGES)]);
    expect($schema->hasTable('client_fact_sources'))->toBeTrue()->and($schema->hasColumn('client_fact_sources', 'pages'))->toBeFalse();

    $made = ['created_at' => now(), 'updated_at' => now()];
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', ...$made]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), ...$made]);
    $owner = ['workspace_id' => $workspace, 'user_id' => $user];
    [$project, $source] = [(string) Str::ulid(), (string) Str::ulid()];
    $db->table('clients')->insert(['id' => $project, 'name' => 'Ahmed', ...$owner, ...$made]);
    $db->table('client_fact_sources')->insert(['id' => $source, 'client_id' => $project, 'source_type' => 'document', 'state' => 'read', ...$owner, ...$made]);

    cycleArtisan('migrate');
    expect($db->table('client_fact_sources')->pluck('pages', 'id')->all())->toBe([$source => null]);
    $db->table('client_fact_sources')->update(['pages' => 100_000]);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAPER_PAGES)]);
    expect($schema->hasColumn('client_fact_sources', 'pages'))->toBeFalse()->and($db->table('client_fact_sources')->pluck('state')->all())->toBe(['read']);
    cycleArtisan('migrate');
    expect($schema->hasColumn('client_fact_sources', 'pages'))->toBeTrue();
});

/** The calls that got a ticket (Madad). */
const CYCLE_MADAD_CALLS = '2027_03_02_000001_create_madad_calls';

it('adds the table of calls with a ticket, and takes only that away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $schema = $db->getSchemaBuilder();
    // Of this database only: MariaDB lists the tables of every one it may see.
    $tables = fn (): array => array_column($schema->getTables($schema->getCurrentSchemaListing()), 'name');
    $everything = $tables();
    // First what came after it.
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_MADAD_CALLS) - 1]);
    $all = $tables();
    expect($schema->getColumnListing('madad_calls'))->toBe(['capture_session_id', 'workspace_id', 'user_id', 'tickets', 'rights', 'client_id', 'file_version', 'held_cents', 'ticket_ends_at', 'created_at', 'updated_at']);

    cycleArtisan('migrate:rollback', ['--step' => 1]);
    expect(array_values(array_diff($all, $tables())))->toBe(['madad_calls']);
    cycleArtisan('migrate');
    expect($tables())->toEqualCanonicalizing($everything);
});

/** The weekly numbers of the calls (Madad). */
const CYCLE_MADAD_NUMBERS = '2027_03_04_000001_create_madad_numbers_table';

it('adds the two tables of weekly numbers, and takes only those away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $schema = $db->getSchemaBuilder();
    // Of this database only: MariaDB lists the tables of every one it may see.
    $tables = fn (): array => array_column($schema->getTables($schema->getCurrentSchemaListing()), 'name');
    $everything = $tables();
    // First what came after it, if anything did.
    $later = cycleStepsFrom(CYCLE_MADAD_NUMBERS) - 1;
    if ($later > 0) {
        cycleArtisan('migrate:rollback', ['--step' => $later]);
    }
    $all = $tables();
    expect($all)->toContain('madad_numbers', 'madad_screen_numbers');

    cycleArtisan('migrate:rollback', ['--step' => 1]);
    expect(array_values(array_diff($all, $tables())))->toEqualCanonicalizing(['madad_numbers', 'madad_screen_numbers']);
    cycleArtisan('migrate');
    expect($tables())->toEqualCanonicalizing($everything);
});

/** The row of a call outlives its recording (Madad). */
const CYCLE_MADAD_CALLS_STAY = '2027_03_08_000001_calls_outlive_their_recording';

it('lets the row of a call outlive its recording, and ties it to the recording again on the way back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $keys = fn (): array => collect($db->getSchemaBuilder()->getForeignKeys('madad_calls'))->mapWithKeys(fn (array $key): array => [$key['columns'][0] => strtolower($key['on_delete'])])->sortKeys()->all();
    $stays = ['client_id' => 'set null', 'user_id' => 'cascade', 'workspace_id' => 'cascade'];
    $columns = $db->getSchemaBuilder()->getColumnListing('madad_calls');
    expect($keys())->toBe($stays);

    // One call with its recording, and one whose recording is gone.
    ['user' => $user, 'session' => $owned] = seedPhase2Library($db);
    $workspace = $db->table('capture_sessions')->where('id', $owned)->value('workspace_id');
    foreach ([$owned => 40, (string) Str::ulid() => 50] as $call => $cents) {
        $db->table('madad_calls')->insert(['capture_session_id' => $call, 'workspace_id' => $workspace, 'user_id' => $user, 'held_cents' => $cents, 'created_at' => now(), 'updated_at' => now()]);
    }
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_MADAD_CALLS_STAY)]);
    expect($keys())->toBe(['capture_session_id' => 'cascade', ...$stays])
        ->and($db->table('madad_calls')->get(['capture_session_id', 'held_cents'])->map(fn (object $row): array => (array) $row)->all())->toBe([['capture_session_id' => $owned, 'held_cents' => 40]]);

    cycleArtisan('migrate');
    expect($keys())->toBe($stays)->and($db->getSchemaBuilder()->getColumnListing('madad_calls'))->toBe($columns)
        ->and($db->table('madad_calls')->sole()->held_cents)->toBe(40);
    $db->table('capture_sessions')->where('id', $owned)->delete();
    expect($db->table('madad_calls')->count())->toBe(1);
});

/** Contacts are found by their number inside its country (numbers in the Gulf have fewer than ten digits). */
const CYCLE_PHONE_NUMBERS = '2027_02_13_000001_phone_numbers_are_kept_by_their_country';

it('works out what contacts and rules are found by again, keeps every number as it was typed, and goes back', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PHONE_NUMBERS)]);
    $now = now();
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), 'created_at' => $now, 'updated_at' => $now]);
    $project = (string) Str::ulid();
    $db->table('clients')->insert(['id' => $project, 'workspace_id' => $workspace, 'user_id' => $user, 'name' => 'Acme Holdings', 'created_at' => $now, 'updated_at' => $now]);
    // Typed, found by before, found by after, a rule's before, a rule's after.
    $numbers = [
        ['+966 50 123 4567', '6501234567', '501234567', 'phone:6501234567', 'phone:+966501234567'],
        ['050 765 4321', '0507654321', '507654321', 'phone:0507654321', 'phone:507654321'],
        ['+974 3312 3456', '7433123456', '33123456', 'phone:7433123456', 'phone:+97433123456'],
        ['+92 300 1234567', '3001234567', '3001234567', 'phone:3001234567', 'phone:+923001234567'],
        ['07700 900123', '7700900123', '7700900123', 'phone:7700900123', 'phone:7700900123'],
        // The first number once more in a form that was another one before: its rule stays as it is.
        ['+966 (0)50 123 4567', '0501234567', '501234567', 'phone:0501234567', 'phone:0501234567'],
    ];
    foreach ($numbers as [$typed, $digits, , $match]) {
        $db->table('client_contacts')->insert(['client_id' => $project, 'name' => $typed, 'phone' => $typed, 'phone_digits' => $digits, 'created_at' => $now, 'updated_at' => $now]);
        $db->table('filing_rules')->insert(['workspace_id' => $workspace, 'user_id' => $user, 'client_id' => $project, 'kind' => 'contact', 'value' => $typed, 'match_value' => $match,
            'created_at' => $now, 'updated_at' => $now]);
    }
    $db->table('client_contacts')->insert(['client_id' => $project, 'name' => 'Omar', 'email' => 'omar@example.test', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('filing_rules')->insert(['workspace_id' => $workspace, 'user_id' => $user, 'client_id' => $project, 'kind' => 'contact', 'value' => 'omar@example.test',
        'match_value' => 'email:omar@example.test', 'created_at' => $now, 'updated_at' => $now]);
    $kept = fn (): array => [$db->table('client_contacts')->orderBy('id')->pluck('phone')->all(), $db->table('filing_rules')->orderBy('id')->pluck('value')->all()];
    $found = fn (): array => [$db->table('client_contacts')->orderBy('id')->pluck('phone_digits')->all(), $db->table('filing_rules')->orderBy('id')->pluck('match_value')->all()];
    [$typed, $before] = [$kept(), $found()];

    cycleArtisan('migrate');
    expect($found())->toBe([[...array_column($numbers, 2), null], [...array_column($numbers, 4), 'email:omar@example.test']])->and($kept())->toBe($typed);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PHONE_NUMBERS)]);
    expect($found())->toBe($before)->and($kept())->toBe($typed);
});

/** What people say about the answers to the sentences they try: counts for a week, and nothing about anybody. */
const CYCLE_TRY_NUMBERS = '2027_03_13_000002_create_madad_try_numbers_table';

it('has no counts of tried sentences before, and one row for a week and a check after', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_TRY_NUMBERS)]);
    expect($db->getSchemaBuilder()->hasTable('madad_try_numbers'))->toBeFalse();

    cycleArtisan('migrate');
    $row = ['week' => '2027-03-15', 'check' => 0];
    expect($db->table('madad_try_numbers')->insertOrIgnore($row))->toBe(1)->and($db->table('madad_try_numbers')->insertOrIgnore($row))->toBe(0)
        ->and((array) $db->table('madad_try_numbers')->sole(['good', 'wrong']))->toEqual(['good' => 0, 'wrong' => 0]);
});

/** Whether a workspace is our own test account's. */
const CYCLE_TEST_WORKSPACE = '2027_03_23_000001_a_workspace_can_be_a_test';

it('says of no workspace that is there that it is a test, and takes only that away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    $everything = $schema->getColumnListing('workspaces');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_TEST_WORKSPACE)]);
    expect(array_values(array_diff($everything, $schema->getColumnListing('workspaces'))))->toBe(['is_test']);

    $id = $db->table('workspaces')->insertGetId(['name' => 'Old one', 'plan_id' => $db->table('plans')->value('id'), 'created_at' => now(), 'updated_at' => now()]);
    $row = (array) $db->table('workspaces')->find($id);
    cycleArtisan('migrate');
    $now = (array) $db->table('workspaces')->find($id);
    expect((bool) $now['is_test'])->toBeFalse()->and(array_diff_key($now, ['is_test' => 1]))->toBe($row);

    $db->table('workspaces')->where('id', $id)->update(['is_test' => true]);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_TEST_WORKSPACE)]);
    expect((array) $db->table('workspaces')->find($id))->toBe($row);
    cycleArtisan('migrate');
});

/** When a person said at sign-up that they are 18 or older. */
const CYCLE_ADULT = '2027_03_24_000001_an_account_says_its_owner_is_an_adult';

it('leaves the time of "I am 18 or older" empty for every account that is there, and takes only that away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleUpTo(CYCLE_ADULT);
    $everything = $schema->getColumnListing('users');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ADULT)]);
    expect(array_values(array_diff($everything, $schema->getColumnListing('users'))))->toBe(['adult_confirmed_at']);

    $id = $db->table('users')->insertGetId(['name' => 'Old one', 'email' => 'old.one@example.test', 'password' => 'x', 'terms_accepted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $row = (array) $db->table('users')->find($id);
    cycleUpTo(CYCLE_ADULT);
    $now = (array) $db->table('users')->find($id);
    expect($now['adult_confirmed_at'])->toBeNull()->and(array_diff_key($now, ['adult_confirmed_at' => 1]))->toBe($row);

    $db->table('users')->where('id', $id)->update(['adult_confirmed_at' => now()]);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_ADULT)]);
    expect((array) $db->table('users')->find($id))->toBe($row);
    cycleArtisan('migrate');
});

/** How many pages after a call a plan gives, and the calls that have one. */
const CYCLE_PAGES_A_MONTH = '2027_03_26_000001_a_plan_counts_pages';

it('adds the count of pages without a limit for any plan, keeps a counted call that is deleted, and takes both away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAGES_A_MONTH)]);
    expect($schema->hasTable('madad_pages_made'))->toBeFalse()->and($schema->hasColumn('plans', 'pages_a_month'))->toBeFalse();
    $plans = $db->table('plans')->orderBy('id')->get()->map(fn (object $plan): array => (array) $plan)->all();

    $made = ['created_at' => now(), 'updated_at' => now()];
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', ...$made]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), ...$made]);
    $call = (string) Str::ulid();
    $db->table('capture_sessions')->insert(['id' => $call, 'title' => 'one', 'client_ref' => (string) Str::uuid(), 'started_at' => now(), 'source_device' => 'phone', 'source_app' => 'whatsapp', 'status' => 'completed', 'workspace_id' => $workspace, 'user_id' => $user, ...$made]);

    cycleArtisan('migrate');
    expect($db->table('madad_pages_made')->count())->toBe(0)->and($db->table('plans')->whereNotNull('pages_a_month')->count())->toBe(0);

    // One for a call; it stays when the call goes, and goes with the workspace.
    $page = ['workspace_id' => $workspace, 'user_id' => $user, 'capture_session_id' => $call, 'made_at' => now()];
    $db->table('madad_pages_made')->insert($page);
    expect(fn () => $db->table('madad_pages_made')->insert($page))->toThrow(QueryException::class);
    $db->table('capture_sessions')->where('id', $call)->delete();
    expect($db->table('madad_pages_made')->count())->toBe(1);

    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAGES_A_MONTH)]);
    expect($schema->hasTable('madad_pages_made'))->toBeFalse()->and($db->table('plans')->orderBy('id')->get()->map(fn (object $plan): array => (array) $plan)->all())->toBe($plans);

    cycleArtisan('migrate');
    $db->table('madad_pages_made')->insert($page);
    $db->table('workspaces')->where('id', $workspace)->delete();
    expect($db->table('madad_pages_made')->count())->toBe(0);
});

/** When a counted page was sent, opened and answered the first time. */
const CYCLE_PAGE_TIMES = '2027_03_26_000002_a_counted_page_keeps_its_times';

it('adds the times of a counted page, all empty, and takes only them away again', function () {
    $db = cycleConnection();
    cycleArtisan('migrate:fresh');
    $all = $db->getSchemaBuilder()->getColumnListing('madad_pages_made');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAGE_TIMES)]);
    expect(array_values(array_diff($all, $db->getSchemaBuilder()->getColumnListing('madad_pages_made'))))->toEqualCanonicalizing(['sent_at', 'opened_at', 'yes_at', 'changes_at', 'no_at']);

    $made = ['created_at' => now(), 'updated_at' => now()];
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', ...$made]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), ...$made]);
    $db->table('madad_pages_made')->insert(['workspace_id' => $workspace, 'user_id' => $user, 'capture_session_id' => (string) Str::ulid(), 'page_id' => (string) Str::ulid(), 'made_at' => now()]);
    $before = (array) $db->table('madad_pages_made')->sole();
    cycleArtisan('migrate');
    expect((array) $db->table('madad_pages_made')->sole())->toEqual([...$before, 'sent_at' => null, 'opened_at' => null, 'yes_at' => null, 'changes_at' => null, 'no_at' => null]);
    $db->table('madad_pages_made')->update(['sent_at' => now()]);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_PAGE_TIMES)]);
    expect((array) $db->table('madad_pages_made')->sole())->toEqual($before);
    cycleArtisan('migrate');
});

/** What came into a project by itself waits for a yes before its share link opens it. */
const CYCLE_LINK_YES = '2027_04_06_000001_what_comes_by_itself_waits_for_a_yes';

it('marks what says itself that it came by a caller, a rule or a request link, leaves the others under their link, says no yes for anybody, and takes only its two columns away again', function () {
    $db = cycleConnection();
    $schema = $db->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_LINK_YES)]);
    expect($schema->hasColumn('capture_sessions', 'link_waits'))->toBeFalse()->and($schema->hasColumn('clients', 'link_yes_at'))->toBeFalse();

    $made = ['created_at' => now(), 'updated_at' => now()];
    $user = $db->table('users')->insertGetId(['name' => 'Nida Shah', 'email' => 'nida@example.test', 'password' => 'x', ...$made]);
    $workspace = $db->table('workspaces')->insertGetId(['name' => 'Nida', 'plan_id' => $db->table('plans')->where('key', 'free')->value('id'), ...$made]);
    $project = (string) Str::ulid();
    $db->table('clients')->insert(['id' => $project, 'name' => 'Acme', 'color' => '#8B5CF6', 'workspace_id' => $workspace, 'user_id' => $user, ...$made]);
    foreach ([['user', $project, null], ['contact', $project, null], ['rule', $project, null], ['requested', $project, 'user'], ['saved', $project, 'user'], ['none', null, null], ['requested', null, null]] as $at => [$how, $in, $by]) {
        $db->table('capture_sessions')->insert(['id' => (string) Str::ulid(), 'title' => "{$at} {$how}", 'client_ref' => (string) Str::uuid(), 'started_at' => now(), 'source_device' => 'phone', 'source_app' => 'whatsapp',
            'status' => 'completed', 'workspace_id' => $workspace, 'user_id' => $user, 'client_id' => $in, 'filed_by' => $by ?? ($in !== null ? $how : null), 'origin' => in_array($how, ['requested', 'saved'], true) ? $how : null,
            'deleted_at' => $how === 'rule' ? now() : null, ...$made]);
    }
    $rows = fn (string $table): array => $db->table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    [$recordings, $projects] = [$rows('capture_sessions'), $rows('clients')];

    cycleArtisan('migrate');
    expect($db->table('capture_sessions')->where('link_waits', true)->orderBy('title')->pluck('title')->all())->toBe(['1 contact', '2 rule', '3 requested'])
        ->and($db->table('capture_sessions')->pluck('updated_at', 'id')->all())->toEqual(array_column($recordings, 'updated_at', 'id'))
        ->and($db->table('clients')->whereNotNull('link_yes_at')->count())->toBe(0);

    $db->table('capture_sessions')->update(['link_waits' => true]);
    $db->table('clients')->update(['link_yes_at' => now()]);
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_LINK_YES)]);
    expect($rows('capture_sessions'))->toEqual($recordings)->and($rows('clients'))->toEqual($projects);
    cycleArtisan('migrate');
});

it('goes on where it stopped between its two tables, and back again', function () {
    $schema = cycleConnection()->getSchemaBuilder();
    cycleArtisan('migrate:fresh');
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_LINK_YES)]);
    $schema->table('capture_sessions', fn ($table) => $table->boolean('link_waits')->default(false));
    cycleArtisan('migrate');
    expect($schema->hasColumn('clients', 'link_yes_at'))->toBeTrue();

    $schema->table('clients', fn ($table) => $table->dropColumn('link_yes_at'));
    cycleArtisan('migrate:rollback', ['--step' => cycleStepsFrom(CYCLE_LINK_YES)]);
    expect($schema->hasColumn('capture_sessions', 'link_waits'))->toBeFalse();
    cycleArtisan('migrate');
});
