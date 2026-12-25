<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
| The database cache removes an expired row only when its key is read again, so the rows of keys nobody asks for any
| more are deleted once a day, and the locks' with them.
*/

it('runs once a day', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'echoledger:prune-cache'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('45 4 * * *')->and($event->withoutOverlapping)->toBeTrue();
});

it('deletes the expired rows of the cache and its locks, however many, and keeps the rest', function () {
    $this->freezeTime();
    $now = now()->getTimestamp();
    $old = array_map(fn (int $i): array => ['key' => "old-{$i}", 'value' => 'x', 'expiration' => $now - $i], range(0, 2099));
    foreach (array_chunk($old, 300) as $rows) {
        DB::table('cache')->insert($rows);
    }
    DB::table('cache')->insert(['key' => 'live', 'value' => 'x', 'expiration' => $now + 1]);
    DB::table('cache_locks')->insert([['key' => 'over', 'owner' => 'a', 'expiration' => $now - 60], ['key' => 'held', 'owner' => 'b', 'expiration' => $now + 60]]);

    expect(Artisan::call('echoledger:prune-cache'))->toBe(0)
        ->and(Artisan::output())->toContain('Removed 2100 expired cache row(s) and 1 lock(s).')
        ->and(DB::table('cache')->pluck('key')->all())->toBe(['live'])
        ->and(DB::table('cache_locks')->pluck('key')->all())->toBe(['held']);
});

it('keeps what the database store still answers with', function () {
    $store = Cache::store('database');
    $store->put('for a minute', 'kept', 60);
    $store->forever('for good', 'kept');
    $lock = $store->lock('busy', 60);
    expect($lock->get())->toBeTrue();

    Artisan::call('echoledger:prune-cache');

    expect($store->get('for a minute'))->toBe('kept')->and($store->get('for good'))->toBe('kept')
        ->and($store->lock('busy', 60)->get())->toBeFalse();
});
