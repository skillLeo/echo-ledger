<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
| Every migration's way back, for a deploy that has to go back past it: one at a time, `migrate:rollback` leaves the
| schema exactly as it was before the migration, and running it again gives exactly what it gave the first time. On the
| test driver: SQLite by default, MariaDB in the MariaDB run (DB_CONNECTION=mariadb), which production uses and which
| alone refuses to drop an index a foreign key still needs. Uses its own connection `way_back` so the test transaction
| of the default connection is not involved.
*/

/** What a down() leaves as its up() made it, on purpose (its comment says why). */
const WAY_BACK_KEPT = [
    '2026_10_27_000003_stop_auto_updating_started_at' => ['column capture_sessions.started_at', 'column device_pairing_codes.expires_at', 'column usage_ledger.occurred_at'],
];

function wayBackConnection(): Connection
{
    $default = config('database.default');
    $config = config("database.connections.{$default}");
    if ($config['driver'] === 'sqlite') {
        $config['database'] = ':memory:';
    } else {
        $config['database'] = DB::connection($default)->getDatabaseName().'_way_back';
        DB::connection($default)->statement("DROP DATABASE IF EXISTS `{$config['database']}`");
        DB::connection($default)->statement("CREATE DATABASE `{$config['database']}`");
    }
    $config['foreign_key_constraints'] = true;
    config(['database.connections.way_back' => $config]);
    DB::purge('way_back');

    return DB::connection('way_back');
}

/**
 * The whole schema: every table, column (with its place, type, default and collation), index, foreign key and check,
 * and the migrations that count as run.
 *
 * @return array<string, string> what it is => how it is
 */
function wayBackSchema(Connection $db): array
{
    $queries = $db->getDriverName() === 'sqlite' ? [
        "SELECT 'table ' || name AS what, '' AS how FROM sqlite_master WHERE type = 'table'",
        <<<'SQL'
            SELECT 'column ' || t.name || '.' || c.name AS what,
                c.cid || ' ' || c.type || ' notnull ' || c."notnull" || ' default ' || ifnull(c.dflt_value, 'none') || ' key ' || c.pk AS how
            FROM sqlite_master t, pragma_table_xinfo(t.name) c WHERE t.type = 'table'
            SQL,
        <<<'SQL'
            SELECT 'index ' || t.name || '.' || i.name AS what, 'unique ' || i."unique" || ' (' || group_concat(c.name) || ')' AS how
            FROM sqlite_master t, pragma_index_list(t.name) i, pragma_index_info(i.name) c WHERE t.type = 'table' GROUP BY t.name, i.name
            SQL,
        <<<'SQL'
            SELECT 'foreign key ' || t.name || '.' || f."from" AS what,
                f."table" || '.' || ifnull(f."to", '') || ' update ' || f.on_update || ' delete ' || f.on_delete AS how
            FROM sqlite_master t, pragma_foreign_key_list(t.name) f WHERE t.type = 'table'
            SQL,
    ] : [
        "SELECT CONCAT('table ', table_name) AS what, CONCAT_WS(' ', engine, table_collation) AS how FROM information_schema.tables WHERE table_schema = DATABASE()",
        <<<'SQL'
            SELECT CONCAT('column ', table_name, '.', column_name) AS what,
                CONCAT_WS(' ', ordinal_position, column_type, 'null', is_nullable, 'default', IFNULL(column_default, 'none'), collation_name, extra) AS how
            FROM information_schema.columns WHERE table_schema = DATABASE()
            SQL,
        <<<'SQL'
            SELECT CONCAT('index ', table_name, '.', index_name) AS what,
                CONCAT(MAX(index_type), ' unique ', 1 - MAX(non_unique), ' (', GROUP_CONCAT(column_name, IFNULL(sub_part, '') ORDER BY seq_in_index), ')') AS how
            FROM information_schema.statistics WHERE table_schema = DATABASE() GROUP BY table_name, index_name
            SQL,
        <<<'SQL'
            SELECT CONCAT('foreign key ', c.table_name, '.', c.constraint_name) AS what,
                CONCAT(c.column_name, ' to ', c.referenced_table_name, '.', c.referenced_column_name, ' update ', r.update_rule, ' delete ', r.delete_rule) AS how
            FROM information_schema.key_column_usage c
            JOIN information_schema.referential_constraints r
                ON r.constraint_schema = c.constraint_schema AND r.table_name = c.table_name AND r.constraint_name = c.constraint_name
            WHERE c.table_schema = DATABASE()
            SQL,
        "SELECT CONCAT('check ', table_name, '.', constraint_name) AS what, check_clause AS how FROM information_schema.check_constraints WHERE constraint_schema = DATABASE()",
    ];
    $queries[] = $db->getDriverName() === 'sqlite'
        ? "SELECT 'migration ' || migration AS what, 'run' AS how FROM migrations"
        : "SELECT CONCAT('migration ', migration) AS what, 'run' AS how FROM migrations";
    $schema = [];
    foreach ($queries as $query) {
        foreach ($db->select($query) as $row) {
            $schema[$row->what] = (string) $row->how;
        }
    }
    ksort($schema);

    return $schema;
}

/**
 * @param  array<string, string>  $wanted
 * @param  array<string, string>  $found
 * @return array<string, string>
 */
function wayBackDifferences(array $wanted, array $found): array
{
    $differences = [];
    foreach ($wanted + $found as $what => $_) {
        if (($wanted[$what] ?? null) !== ($found[$what] ?? null)) {
            $differences[$what] = ($wanted[$what] ?? 'not there').' became '.($found[$what] ?? 'not there');
        }
    }

    return $differences;
}

function wayBackArtisan(string $command, array $options = []): void
{
    $code = Artisan::call($command, ['--database' => 'way_back', '--force' => true, ...$options]);
    expect($code)->toBe(0, Artisan::output());
}

it('takes every migration back and up again, one at a time, to exactly the schema it had', function () {
    Storage::fake('recordings'); // a down() may erase files with their rows
    $db = wayBackConnection();
    $paths = array_map(fn (string $path): string => 'database/migrations/'.basename($path), glob(database_path('migrations/*.php')) ?: []);
    expect($paths)->not->toBeEmpty();
    Artisan::call('migrate:install', ['--database' => 'way_back']);

    $faults = [];
    $before = wayBackSchema($db);
    foreach ($paths as $i => $path) {
        $name = basename($path, '.php');
        wayBackArtisan('migrate', ['--path' => $path]);
        $after = wayBackSchema($db);
        try {
            wayBackArtisan('migrate:rollback', ['--step' => 1]);
            $fault = ['after the way back' => array_diff_key(wayBackDifferences($before, wayBackSchema($db)), array_flip(WAY_BACK_KEPT[$name] ?? []))];
            wayBackArtisan('migrate', ['--path' => $path]);
            $fault['after up again'] = wayBackDifferences($after, wayBackSchema($db));
        } catch (Throwable $e) {
            $fault['error'] = [$e->getMessage()];
        }
        $fault = array_filter($fault);
        if ($fault !== []) {
            // The database is built again up to here, so one fault does not hide or cause the next.
            $faults[$name] = $fault;
            wayBackArtisan('db:wipe');
            wayBackArtisan('migrate', ['--path' => array_slice($paths, 0, $i + 1)]);
        }
        $before = $after;
    }

    expect($faults)->toBe([], 'Cannot be taken back as they were: '.json_encode($faults, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
})->after(function () {
    $name = (string) config('database.connections.way_back.database');
    DB::purge('way_back');
    if (str_ends_with($name, '_way_back')) {
        DB::statement("DROP DATABASE IF EXISTS `{$name}`");
    }
});
