<?php

declare(strict_types=1);

use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\Workspace;
use App\Services\Entitlements\UpgradeRequests;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| A promo code's use cap must hold when two people ask at the same moment. On MariaDB (REPEATABLE READ) a plain read
| fixes the transaction's snapshot: a uses count read without a lock after it sees the uses as they were then, so two
| requests can both take the last use. The count must be a locking read, or the code's row must be locked before any
| plain read of the transaction. SQLite drops FOR UPDATE, so there a grammar marks locking reads in the SQL to check that.
*/

it('reads a promo code\'s uses under its lock, so two people cannot both take its last use', function () {
    Mail::fake();
    $person = Fx::user();
    Workspace::query()->whereKey($person->current_workspace_id)->update(['plan_id' => Plan::free()->id]);
    PromoCode::query()->create(['code' => 'LASTUSE50', 'plan' => 'pro', 'percent' => 50, 'months' => 1, 'max_uses' => 1, 'one_per_person' => false, 'active' => true]);

    $connection = DB::connection();
    if (onSqlite()) {
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
        {
            protected function compileLock(Builder $query, $value)
            {
                return $value === true ? '/* for update */' : '';
            }
        });
    }
    $log = [];
    Event::listen(TransactionBeginning::class, function () use (&$log): void {
        $log[] = 'BEGIN';
    });
    DB::listen(function ($query) use (&$log): void {
        $log[] = plainSql($query->sql);
    });

    app(UpgradeRequests::class)->create($person, (int) $person->current_workspace_id, 'pro', null, 'LASTUSE50');

    $inTransaction = array_slice($log, (int) array_search('BEGIN', $log, true) + 1);
    $locked = fn (string $sql): bool => str_contains($sql, 'for update');
    $index = fn (callable $match): ?int => ($found = array_keys(array_filter($inTransaction, $match))) === [] ? null : $found[0];
    $promoLock = $index(fn (string $sql): bool => str_contains($sql, 'from promo_codes') && $locked($sql));
    $firstPlainRead = $index(fn (string $sql): bool => str_starts_with($sql, 'select') && ! $locked($sql));
    $usesCount = $index(fn (string $sql): bool => str_contains($sql, 'count(*)') && str_contains($sql, 'from promo_code_uses'));

    expect($promoLock)->not->toBeNull()->and($usesCount)->not->toBeNull();
    $countIsLocked = $locked($inTransaction[$usesCount]);
    $lockComesFirst = $firstPlainRead === null || $promoLock < $firstPlainRead;
    expect($countIsLocked || $lockComesFirst)->toBeTrue('the uses count is a plain read after the snapshot was taken by: '.($inTransaction[$firstPlainRead] ?? ''));
});
