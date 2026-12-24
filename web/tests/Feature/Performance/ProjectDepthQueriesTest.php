<?php

declare(strict_types=1);

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
| A project's page offers New subfolder while the project is less than Client::MAX_DEPTH levels deep. Filament asks for
| that at every action it draws; the page reads the project's folders once a request for it.
*/

beforeEach(function () {
    $this->owner = $this->signInAsAdmin();
});

function depthProject(User $owner, string $name, ?Client $parent = null): Client
{
    return Client::factory()->create(['user_id' => $owner->id, 'name' => $name, 'parent_id' => $parent?->id]);
}

/** The reads of one person's whole project tree that [$run] makes. */
function treeReads(Closure $run): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $run();
    $count = collect(DB::getQueryLog())->filter(fn (array $q): bool => preg_match('/^select [`"]parent_id[`"], [`"]id[`"] from [`"]clients[`"]/', $q['query']) === 1)->count();
    DB::disableQueryLog();

    return $count;
}

it('reads the project\'s folders once for its page, not once for each action it draws', function () {
    $website = depthProject($this->owner, 'Website', depthProject($this->owner, 'Acme'));

    expect(treeReads(fn () => $this->get(ClientResource::getUrl('view', ['record' => $website], panel: 'app'))->assertOk()))->toBeLessThanOrEqual(1);
});

it('still offers New subfolder above the deepest level only', function () {
    $project = depthProject($this->owner, 'Level 1');
    foreach (range(2, Client::MAX_DEPTH) as $level) {
        $this->panelComponent(ViewClient::class, ['record' => $project->getKey()])->assertActionVisible('newSubfolder');
        $project = depthProject($this->owner, "Level {$level}", $project);
    }

    $this->panelComponent(ViewClient::class, ['record' => $project->getKey()])->assertActionHidden('newSubfolder');
});
