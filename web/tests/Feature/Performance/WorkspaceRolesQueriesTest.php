<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Pages\WorkspaceSettings;
use App\Models\Workspace;
use App\Services\Workspaces\Workspaces;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The workspace page lists its people, each with their role and, for an owner or admin, Change role and Remove. It
| reads every role at once and the workspace once for those checks, so it costs the same few queries however many
| people the workspace has.
*/

beforeEach(fn () => Filament::setCurrentPanel('app'));

/** @return array{roles: int, workspaces: int} one person's role reads and the workspace reads [$run] makes */
function workspacePageReads(Closure $run): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $run();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    return [
        'roles' => $queries->filter(fn (string $q): bool => preg_match('/^select [`"]role[`"] from [`"]workspace_user[`"] where [`"]workspace_id[`"] = \? and [`"]user_id[`"] = \?/', $q) === 1)->count(),
        'workspaces' => $queries->filter(fn (string $q): bool => preg_match('/^select \* from [`"]workspaces[`"] where [`"]workspaces[`"]\.[`"]id[`"] = \?/', $q) === 1)->count(),
    ];
}

/** workspacePageReads() of the workspace page, for its owner, with [$people] members beside them. */
function workspacePageWith(object $test, int $people): array
{
    $owner = Fx::user();
    $workspace = Workspace::query()->findOrFail($owner->current_workspace_id);
    foreach (range(1, $people) as $_) {
        app(Workspaces::class)->addMember($workspace, withoutWorkspace(Fx::user()));
    }
    $test->actingAs($owner->fresh(), 'web');

    return workspacePageReads(fn () => $test->get(WorkspaceSettings::getUrl(panel: 'app'))->assertOk());
}

it('reads the people\'s roles and the workspace as often with 12 people as with 2', function () {
    $two = workspacePageWith($this, 2);
    $twelve = workspacePageWith($this, 12);

    expect($twelve)->toBe($two)->and($twelve['roles'])->toBeLessThanOrEqual(1);
});

it('still shows each person\'s role and lets an admin manage members and viewers only', function () {
    $owner = Fx::user();
    $workspace = Workspace::query()->findOrFail($owner->current_workspace_id);
    $admin = withoutWorkspace(Fx::user());
    $member = withoutWorkspace(Fx::user());
    app(Workspaces::class)->addMember($workspace, $admin, WorkspaceRole::Admin);
    app(Workspaces::class)->addMember($workspace, $member);
    $this->actingAs($admin->fresh(), 'web');

    Livewire::test(WorkspaceSettings::class)
        ->assertSee(['Owner', 'Admin', 'Member'])
        ->assertActionVisible(TestAction::make('changeRole')->table($member))
        ->assertActionHidden(TestAction::make('changeRole')->table($owner))
        ->assertActionHidden(TestAction::make('remove')->table($admin));
});
