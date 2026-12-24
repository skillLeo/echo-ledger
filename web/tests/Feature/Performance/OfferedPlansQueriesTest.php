<?php

declare(strict_types=1);

use App\Models\Plan;
use App\Services\Entitlements\Entitlements;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/* A console page reads the plans on offer once per request, not once for each feature it shows a plan for. */

/** The reads of the plans on offer (`select * from plans where on_offer …`) [$run] makes. */
function offeredPlanReads(Closure $run): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $run();
    $count = collect(DB::getQueryLog())->filter(fn (array $q): bool => preg_match('/^select \* from [`"]plans[`"] where [`"]on_offer[`"]/', $q['query']) === 1)->count();
    DB::disableQueryLog();

    return $count;
}

it('reads the plans on offer once while a settings page shows them', function () {
    $this->actingAs(Fx::user(), 'web');

    expect(offeredPlanReads(fn () => $this->get('/app/settings/plan')->assertOk()))->toBe(1);
});

it('shows a plan taken off offer within the request after forget(), and at once outside a request', function () {
    $shared = app(Entitlements::class)->forRequest();
    $elsewhere = app(Entitlements::class);
    $keys = fn (Entitlements $e): array => array_map(fn (Plan $p): string => $p->key, $e->offered());
    $before = $keys($shared);
    $gone = Plan::query()->where('key', end($before))->firstOrFail();

    $gone->forceFill(['on_offer' => false])->save();

    expect($keys($shared))->toBe($before)
        ->and($keys($elsewhere))->not->toContain($gone->key);
    $shared->forget();
    expect($keys($shared))->not->toContain($gone->key)->toBe($keys($elsewhere));
});
