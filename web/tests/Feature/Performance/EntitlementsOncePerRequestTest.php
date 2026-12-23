<?php

declare(strict_types=1);

use App\Models\Plan;
use App\Models\Workspace;
use App\Services\Entitlements\Entitlements;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/* A console page reads the workspace's plan once per request, not once per feature it asks about. */

/** The `select … from workspaces where id = ?` queries [$run] makes. */
function workspaceLookups(Closure $run): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $run();
    $count = collect(DB::getQueryLog())->filter(fn (array $q): bool => preg_match('/^select \* from [`"]workspaces[`"] where [`"]workspaces[`"]\.[`"]id[`"] = \?/', $q['query']) === 1)->count();
    DB::disableQueryLog();

    return $count;
}

it('gives code outside a request, like a queued job, a fresh entitlements reader each time', function () {
    expect(app(Entitlements::class))->not->toBe(app(Entitlements::class));
});

it('reads the workspace for its plan once while a console page asks about many features', function () {
    $owner = Fx::user();
    $this->actingAs($owner, 'web');

    expect(workspaceLookups(fn () => $this->get('/app/settings/plan')->assertOk()))->toBeLessThanOrEqual(3);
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
