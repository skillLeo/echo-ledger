<?php

declare(strict_types=1);

use App\Models\Plan;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
| The update from the live version: every table of it holds rows, then the new migrations run. Not one old row may change,
| except the one switch in plans.features. On the test driver: SQLite here, MariaDB in the cloud.
*/

/** What the update brings: git diff --diff-filter=A <live> <new> -- web/database/migrations. */
const FULL_NEW = [
    '2027_02_10_000001_create_unsaved_calls',
    '2027_02_11_000001_plans_name_translated_captions',
    '2027_03_01_000001_create_client_facts_tables',
    '2027_03_02_000001_create_madad_calls',
    '2027_03_03_000001_create_client_agreement_links',
    '2027_03_04_000001_create_madad_numbers_table',
    '2027_03_05_000001_create_client_places_table',
    '2027_03_06_000001_create_madad_check_numbers_table',
    '2027_03_07_000001_create_transcript_line_records_table',
    '2027_03_08_000001_calls_outlive_their_recording',
    '2027_03_09_000001_topics_keep_when_they_were_answered',
    '2027_03_10_000001_add_second_to_client_facts',
    '2027_03_11_000001_create_engine_runs',
    '2027_03_12_000001_a_long_call_remembers_its_part',
    '2027_03_13_000001_create_client_sentences_table',
    '2027_03_13_000002_create_madad_try_numbers_table',
    '2027_03_14_000001_a_paper_remembers_its_pages',
    '2027_03_15_000001_a_project_remembers_when_something_was_saved',
    '2027_03_16_000001_a_page_keeps_every_press',
    '2027_03_17_000001_an_agreed_page_keeps_its_pdf',
    '2027_03_17_000002_a_call_remembers_when_its_file_was_chosen',
    '2027_03_17_000003_create_client_page_drafts_table',
    '2027_03_18_000001_a_page_takes_files',
    '2027_03_18_000002_a_call_remembers_what_its_checks_may_cost',
    '2027_03_19_000001_a_link_knows_how_it_was_sent',
    '2027_03_20_000001_a_draft_keeps_what_its_owner_did',
];
const FULL_ROWS = 7;

function fullConnection(): Connection
{
    $default = config('database.default');
    $config = config("database.connections.{$default}");
    if ($config['driver'] === 'sqlite') {
        $file = storage_path('framework/testing/full-'.getmypid().'.sqlite');
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, '');
        $config['database'] = $file;
    } else {
        $name = DB::connection($default)->getDatabaseName().'_full';
        DB::connection($default)->statement("DROP DATABASE IF EXISTS `{$name}`");
        DB::connection($default)->statement("CREATE DATABASE `{$name}`");
        $config['database'] = $name;
    }
    $config['foreign_key_constraints'] = true;
    config(['database.connections.full' => $config]);
    DB::purge('full');

    return DB::connection('full');
}

function fullArtisan(string $command, array $options = []): string
{
    $code = Artisan::call($command, ['--database' => 'full', '--force' => true, ...$options]);
    $said = Artisan::output();
    expect($code)->toBe(0, $said);

    return $said;
}

/** The names of the tables of this database, without the migrator's own. */
function fullTables(Connection $db): array
{
    $names = array_map(fn (array $t): string => $t['name'], $db->getSchemaBuilder()->getTables($db->getDriverName() === 'sqlite' ? null : $db->getDatabaseName()));

    return array_values(array_diff($names, ['migrations', 'sqlite_sequence']));
}

/** The value of row [$k] in a column: the same for a key and for whatever leads to it, so that no row hangs in the air. */
function fullValue(string $table, array $column, int $k): mixed
{
    $type = strtolower($column['type']);
    $size = preg_match('/\((\d+)/', $type, $m) ? (int) $m[1] : 255;
    $kind = strtolower($column['type_name']);

    return match (true) {
        $type === 'tinyint(1)', str_contains($kind, 'bool') => $k % 2,
        str_contains($kind, 'tinyint') => $k,
        str_contains($kind, 'int') => $column['name'] === 'id' || str_ends_with($column['name'], '_id') ? 900 + $k : 10 + $k,
        in_array($kind, ['decimal', 'numeric', 'double', 'float', 'real'], true) => 1 + $k / 4,
        in_array($kind, ['datetime', 'timestamp'], true) => sprintf('2026-12-%02d 10:20:30', 10 + $k),
        $kind === 'date' => sprintf('2026-12-%02d', 10 + $k),
        $kind === 'time' => '10:20:30',
        $kind === 'year' => 2026,
        str_contains($kind, 'blob'), str_contains($kind, 'binary') => str_pad((string) $k, min($size, 16), 'x'),
        str_contains($kind, 'text'), $kind === 'json' => json_encode(['row' => $k, 'in' => "{$table}.{$column['name']}", 'اردو' => 'é']),
        $kind === 'uuid' => sprintf('0a0a0a0a-%s-4a0a-8a0a-%012d', substr(md5($table.$column['name']), 0, 4), $k),
        $kind === 'enum' => preg_match("/'([^']+)'/", $type, $m) ? $m[1] : null,
        default => $size <= 3 ? substr(str_pad((string) $k, 3, '0', STR_PAD_LEFT), -$size) : substr(substr(md5($table.$column['name']), 0, max(1, min($size, 30) - 2)).sprintf('%02d', $k), 0, $size),
    };
}

/** Rows in every table of the old version. Returns how many tables could not be filled, by name. */
function fullFill(Connection $db): array
{
    $schema = $db->getSchemaBuilder();
    $left = [];
    $schema->disableForeignKeyConstraints();
    foreach (fullTables($db) as $table) {
        $columns = $schema->getColumns($table);
        $leads = [];
        foreach ($schema->getForeignKeys($table) as $key) {
            foreach ($key['columns'] as $i => $name) {
                $leads[$name] = [$key['foreign_table'], $key['foreign_columns'][$i]];
            }
        }
        for ($k = 1; $k <= FULL_ROWS; $k++) {
            $all = $needed = [];
            foreach ($columns as $column) {
                if (($column['generation'] ?? null) !== null) {
                    continue;
                }
                $to = $leads[$column['name']] ?? null;
                $value = match (true) {
                    $to === null => fullValue($table, $column, $k),
                    $to[0] === $table => null,
                    default => fullValue($to[0], [...$column, 'name' => $to[1]], $k),
                };
                $all[$column['name']] = $value;
                if (! $column['nullable']) {
                    $needed[$column['name']] = $value;
                }
            }
            try {
                $db->table($table)->insert($all);
            } catch (Throwable $first) {
                try {
                    $db->table($table)->insert($needed);
                } catch (Throwable $second) {
                    $left[$table] = substr($second->getMessage(), 0, 160);
                }
            }
        }
    }
    $schema->enableForeignKeyConstraints();

    return $left;
}

/** Every row of every old table, in the old columns only. */
function fullPicture(Connection $db, array $columns): array
{
    $picture = [];
    foreach ($columns as $table => $names) {
        $rows = $db->table($table)->get($names)->map(fn (object $row): string => json_encode((array) $row, JSON_INVALID_UTF8_SUBSTITUTE))->all();
        sort($rows);
        $picture[$table] = $rows;
    }

    return $picture;
}

it('changes no row of a full library of the live version, but the one switch of the plans', function () {
    $db = fullConnection();
    // As on the live server: all the old ones ran in an earlier batch, also the two whose names are later than the first new one.
    $files = app('migrator')->getMigrationFiles([database_path('migrations'), ...app('migrator')->paths()]);
    expect(array_diff(FULL_NEW, array_keys($files)))->toBe([]);
    fullArtisan('migrate:fresh', ['--path' => array_values(array_diff_key($files, array_flip(FULL_NEW))), '--realpath' => true]);
    $schema = $db->getSchemaBuilder();
    expect($schema->hasTable('unsaved_calls'))->toBeFalse()->and($schema->hasColumn('clients', 'kind'))->toBeFalse();

    $left = fullFill($db);
    $tables = fullTables($db);
    $columns = [];
    foreach ($tables as $table) {
        $columns[$table] = $schema->getColumnListing($table);
        isset($left[$table]) ?: expect($db->table($table)->count())->toBeGreaterThanOrEqual(FULL_ROWS, $table);
    }
    fwrite(STDERR, PHP_EOL.$db->getDriverName().': '.count($tables).' old tables, not filled: '.json_encode($left).PHP_EOL);
    $left === [] ?: throw new LogicException(count($left).' tables not filled: '.json_encode($left));

    $plans = $db->table('plans')->orderBy('id')->get()->keyBy('id');
    $before = fullPicture($db, array_diff_key($columns, ['plans' => 1]));

    $began = microtime(true);
    fullArtisan('migrate');
    expect($db->table('migrations')->where('batch', 2)->pluck('migration')->sort()->values()->all())->toBe(FULL_NEW);
    fwrite(STDERR, '26 migrations: '.round(microtime(true) - $began, 2).' s'.PHP_EOL);

    expect(fullPicture($db, array_diff_key($columns, ['plans' => 1])))->toBe($before);
    foreach ($db->table('plans')->orderBy('id')->get() as $plan) {
        $old = (array) $plans[$plan->id];
        $now = (array) $plan;
        $was = json_decode((string) $old['features'], true);
        $is = json_decode((string) $now['features'], true);
        unset($is['call_translate'], $old['features'], $now['features']);
        expect($now)->toBe($old)->and($is)->toBe($was);
    }
    expect($db->table('clients')->whereNotNull('kind')->orWhereNotNull('facts_saved_ms')->count())->toBe(0);
    foreach (array_diff(fullTables($db), $tables) as $table) {
        expect($db->table($table)->count())->toBe(0, $table);
    }

    // The same release once more, after the files went back and came again: nothing runs a second time.
    $again = fullPicture($db, $columns);
    expect(fullArtisan('migrate'))->toContain('Nothing to migrate')->and(fullPicture($db, $columns))->toBe($again);

    // The way back right after the switch: exactly these 26 go, not the two older ones with later names, and every row is as before.
    fullArtisan('migrate:rollback', ['--step' => 26]);
    expect($db->table('migrations')->whereIn('migration', FULL_NEW)->count())->toBe(0)
        ->and($db->table('migrations')->whereIn('migration', ['2027_02_12_000001_count_elevenlabs_at_its_price', '2027_02_13_000001_phone_numbers_are_kept_by_their_country'])->count())->toBe(2);
    $back = fullTables($db);
    sort($back);
    $first = $tables;
    sort($first);
    expect($back)->toBe($first);
    foreach ($tables as $table) {
        expect($schema->getColumnListing($table))->toBe($columns[$table], $table);
    }
    expect(fullPicture($db, array_diff_key($columns, ['plans' => 1])))->toBe($before);
    foreach ($db->table('plans')->orderBy('id')->get() as $plan) {
        $old = (array) $plans[$plan->id];
        $now = (array) $plan;
        expect(json_decode((string) $now['features'], true))->toBe(json_decode((string) $old['features'], true));
        unset($old['features'], $now['features']);
        expect($now)->toBe($old);
    }

    // And the release once more after it.
    fullArtisan('migrate');
    expect(fullPicture($db, $columns))->toBe($again);
})->after(function () {
    if (config('database.connections.full.driver') === 'sqlite') {
        DB::disconnect('full');
        @unlink((string) config('database.connections.full.database'));
    } else {
        DB::statement('DROP DATABASE IF EXISTS `'.config('database.connections.full.database').'`');
    }
});

it('gives the captions to the free plan when the old admin page saved it after a way back', function () {
    $free = Plan::query()->where('key', Plan::FREE)->firstOrFail();
    expect($free->allows('call_translate'))->toBeFalse();
    // What the live version's admin page does with one switch (Plans.php): it keeps only the names it knows.
    $free->forceFill(['features' => array_diff_key((array) $free->features, ['call_translate' => 1])])->save();
    expect($free->fresh()->allows('call_translate'))->toBeTrue();
});
