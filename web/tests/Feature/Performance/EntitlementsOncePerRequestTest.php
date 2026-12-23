<?php

declare(strict_types=1);

use App\Models\Plan;
use App\Models\Workspace;
use App\Services\Entitlements\Entitlements;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/* A console page reads the workspace's plan once per request, not once per feature it asks about. */

/** The reads of a person's own plan changes (`select entitlement_overrides from users …`) [$run] makes. */
function overrideLookups(Closure $run): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $run();
    $count = collect(DB::getQueryLog())->filter(fn (array $q): bool => preg_match('/^select [`"]entitlement_overrides[`"] from [`"]users[`"]/', $q['query']) === 1)->count();
    DB::disableQueryLog();

    return $count;
}

it('gives code outside a request, like a queued job, a fresh entitlements reader each time', function () {
    expect(app(Entitlements::class))->not->toBe(app(Entitlements::class));
});

it('reads the plan once while a console page asks about many features', function () {
    $owner = Fx::user();
    $this->actingAs($owner, 'web');

    expect(overrideLookups(fn () => $this->get('/app/settings/plan')->assertOk()))->toBe(1);
});

it('shows a plan changed between two requests on the next page', function () {
    $owner = Fx::user();
    $this->actingAs($owner, 'web');
    $workspace = Workspace::query()->findOrFail($owner->current_workspace_id);
    $this->get('/app/settings/plan')->assertOk();
    $other = Plan::query()->where('id', '!=', $workspace->plan_id)->whereNull('archived_at')->where('on_offer', true)->orderByDesc('sort_order')->firstOrFail();

    $workspace->forceFill(['plan_id' => $other->id])->save();

    $this->get('/app/settings/plan')->assertOk()->assertSee($other->name);
});

it('keeps a person\'s own plan changes only within a request, until forget()', function () {
    $owner = Fx::user();
    $shared = app(Entitlements::class)->forRequest();
    $elsewhere = app(Entitlements::class);
    expect($shared->overrides($owner->id)['limits'])->toBe([])->and($elsewhere->overrides($owner->id)['limits'])->toBe([]);

    $owner->forceFill(['entitlement_overrides' => ['limits' => ['devices' => 7]]])->save();
    expect($shared->overrides($owner->id)['limits'])->toBe([])
        ->and($elsewhere->overrides($owner->id)['limits'])->toBe(['devices' => 7]);
    $shared->forget();
    expect($shared->overrides($owner->id)['limits'])->toBe(['devices' => 7]);
});
