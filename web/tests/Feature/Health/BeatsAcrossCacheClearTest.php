<?php

declare(strict_types=1);

use App\Services\Health\DeployPreflight;
use App\Services\Health\Uptime;
use Illuminate\Support\Facades\Cache;

/*
| A deploy runs optimize:clear, which empties the cache. The scheduler's and the workers' beats are kept across it, so
| /healthz and the preflight do not say "scheduler: fail" or "not ready" until the next beat; their ages stay true.
*/

beforeEach(function () {
    config(['queue.default' => 'database', 'queue.connections.database.queue' => 'default']);
});

it('keeps the scheduler\'s and the workers\' beats when the cache is cleared', function (string $store) {
    config(['cache.default' => $store]);
    $scheduler = now()->subSeconds(40)->getTimestamp();
    $worker = now()->subSeconds(20)->getTimestamp();
    Cache::put(Uptime::HEARTBEAT, $scheduler, now()->addDay());
    foreach (['default', ...DeployPreflight::OWN_QUEUES] as $queue) {
        Cache::put(Uptime::WORKER.$queue, $worker, now()->addDay());
    }
    Cache::put('something-else', 'gone after the clear');

    $this->artisan('cache:clear')->assertSuccessful();

    expect(Cache::get('something-else'))->toBeNull()
        ->and(Cache::get(Uptime::HEARTBEAT))->toBe($scheduler)
        ->and(app(Uptime::class)->checks()['scheduler'])->toBe('ok');
    foreach (['default', ...DeployPreflight::OWN_QUEUES] as $queue) {
        expect(Cache::get(Uptime::WORKER.$queue))->toBe($worker);
    }
})->with(['the database cache (production)' => 'database', 'the array cache' => 'array']);

it('keeps a stopped scheduler stopped across the clear', function () {
    Cache::put(Uptime::HEARTBEAT, now()->subMinutes(12)->getTimestamp(), now()->addDay());

    $this->artisan('cache:clear')->assertSuccessful();

    expect(app(Uptime::class)->checks()['scheduler'])->toBe('fail');
});

it('puts back nothing that was not there', function () {
    $this->artisan('cache:clear')->assertSuccessful();

    expect(Cache::get(Uptime::HEARTBEAT))->toBeNull()
        ->and(app(Uptime::class)->checks()['scheduler'])->toBe('fail');
});
