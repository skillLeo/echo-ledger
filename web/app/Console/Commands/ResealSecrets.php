<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\AuditLog;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionClass;

/**
 * After an APP_KEY change (docs/runbooks/INCIDENT.md "Changing keys"): seals every stored value of an encrypted column
 * again with the current APP_KEY, opening it with the old key from APP_PREVIOUS_KEYS. The columns are found from the
 * models' casts, so a new encrypted column is covered without a change here. Without --apply it only counts. It prints
 * counts per column, never a value or a row. Short-lived sealed values in the cache (live calls, two-step setup) are
 * not touched: they expire on their own.
 */
final class ResealSecrets extends Command
{
    protected $signature = 'echoledger:reseal-secrets
        {--apply : Write the values sealed again; without it nothing changes}
        {--chunk=500 : Rows read at a time}';

    protected $description = 'Seals stored secrets again with the current APP_KEY after a key change (a dry run without --apply)';

    public function handle(AuditLog $audit): int
    {
        $apply = (bool) $this->option('apply');
        $chunk = max(1, (int) $this->option('chunk'));
        /** @var Encrypter $all */
        $all = app('encrypter');
        $current = new Encrypter($all->getKey(), (string) config('app.cipher'));
        if ($all->getPreviousKeys() === []) {
            $this->warn('APP_PREVIOUS_KEYS is empty: values sealed with an older key cannot be opened, only counted.');
        }

        $totals = ['current' => 0, 'old' => 0, 'resealed' => 0, 'unreadable' => 0];
        foreach (self::encryptedColumns() as $class => $columns) {
            /** @var Model $model */
            $model = new $class;
            $table = $model->getTable();
            $key = $model->getKeyName();
            $db = DB::connection($model->getConnectionName());
            if (! Schema::connection($model->getConnectionName())->hasTable($table)) {
                continue;
            }
            foreach ($columns as $column) {
                $n = ['current' => 0, 'old' => 0, 'resealed' => 0, 'unreadable' => 0];
                $db->table($table)->select([$key, $column])->whereNotNull($column)->where($column, '!=', '')
                    ->chunkById($chunk, function ($rows) use (&$n, $db, $table, $key, $column, $current, $all, $apply): void {
                        foreach ($rows as $row) {
                            $sealed = (string) $row->{$column};
                            try {
                                $current->decrypt($sealed, false);
                                $n['current']++;

                                continue;
                            } catch (DecryptException) {
                            }
                            try {
                                $plain = $all->decrypt($sealed, false);
                            } catch (DecryptException) {
                                $n['unreadable']++;

                                continue;
                            }
                            $n['old']++;
                            if ($apply) {
                                // Only if the row still holds what was read: a value changed meanwhile is new already.
                                $n['resealed'] += $db->table($table)->where($key, $row->{$key})->where($column, $sealed)
                                    ->update([$column => $current->encrypt($plain, false)]);
                            }
                        }
                    }, $key);
                if (array_sum($n) === 0) {
                    continue;
                }
                $this->line(sprintf('%s.%s: %d current key, %d old key%s, %d unreadable', $table, $column, $n['current'], $n['old'],
                    $apply ? sprintf(' (%d sealed again)', $n['resealed']) : '', $n['unreadable']));
                foreach ($n as $k => $v) {
                    $totals[$k] += $v;
                }
            }
        }

        $this->newLine();
        $this->line(sprintf('In all: %d current key, %d old key%s, %d unreadable.', $totals['current'], $totals['old'],
            $apply ? sprintf(' (%d sealed again)', $totals['resealed']) : '', $totals['unreadable']));
        if ($apply && $totals['resealed'] > 0) {
            $audit->record('secrets_resealed', null, null, "Stored secrets sealed again with the current app key: {$totals['resealed']}");
        }
        if ($totals['unreadable'] > 0) {
            $this->error('Some values open with no key in APP_KEY or APP_PREVIOUS_KEYS. Keep every old key until this is 0.');

            return self::FAILURE;
        }
        if (! $apply && $totals['old'] > 0) {
            $this->info('Run again with --apply to seal them with the current key.');
        } elseif ($totals['old'] > $totals['resealed']) {
            $this->info('Some values changed while this ran: run it again.');
        } elseif ($all->getPreviousKeys() === []) {
            $this->info('Nothing stored needs an old key now.');
        } else {
            // A running call or practice keeps text sealed in the cache for up to 3 hours (LiveContext::TTL_SECONDS).
            $this->info('Nothing stored needs the old key now. Keep APP_PREVIOUS_KEYS until 3 hours after the last run that sealed something again: a call or practice still running can need it until then. Then run this once more. If it still counts 0 for the old key, remove APP_PREVIOUS_KEYS and run php artisan optimize. Links signed with the old key stop working then.');
        }

        return self::SUCCESS;
    }

    /**
     * Every model in app/Models with an encrypted cast, and those columns.
     *
     * @return array<class-string<Model>, list<string>>
     */
    public static function encryptedColumns(): array
    {
        $found = [];
        foreach (File::allFiles(app_path('Models')) as $file) {
            $class = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            if (! class_exists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if (! $reflection->isInstantiable() || ! $reflection->isSubclassOf(Model::class)) {
                continue;
            }
            $columns = array_keys(array_filter((new $class)->getCasts(), fn (mixed $cast): bool => is_string($cast)
                && Str::startsWith($cast, ['encrypted', AsEncryptedArrayObject::class, AsEncryptedCollection::class])));
            if ($columns !== []) {
                $found[$class] = array_values($columns);
            }
        }
        ksort($found);

        return $found;
    }
}
