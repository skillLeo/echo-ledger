<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Models\Client;
use App\Models\SentItem;
use App\Models\ShareLink;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

/*
 * docs/API.md "Who can open a project (since 2.0.0-bp)": GET /api/clients/{id}/members lists everyone who can open one
 * of the person's projects, the sends and open share links of the projects it sits in included, as the console's
 * Members tab counts it, so the apps never show fewer people than can open it.
 */

beforeEach(function () {
    $this->me = Fx::user(['name' => 'Sara Khan', 'email' => 'sara@example.test']);
    [$this->device, $this->token] = $this->enroll($this->me);
    $this->folder = Fx::client($this->me, 'Acme Holdings');
    $this->project = Client::query()->create(['user_id' => $this->me->id, 'name' => 'Invoices', 'color' => '#8B5CF6', 'parent_id' => $this->folder->id]);
});

function apiMembersTeammate(object $test, string $name, string $email): User
{
    $teammate = Fx::user(['name' => $name, 'email' => $email]);
    app(Workspaces::class)->addMember(Workspace::query()->findOrFail($test->me->current_workspace_id), $teammate, WorkspaceRole::Member);

    return $teammate;
}

function apiMembersSend(object $test, Client $project, User $to): void
{
    SentItem::query()->create(['workspace_id' => $test->me->current_workspace_id, 'from_user_id' => $test->me->id, 'to_user_id' => $to->id,
        'kind' => 'project', 'client_id' => $project->id, 'title' => $project->name, 'sent_at' => now()]);
}

/** @param  array<string, mixed>  $attributes */
function apiMembersLink(Client $project, array $attributes): ShareLink
{
    return ShareLink::query()->forceCreate(['client_id' => $project->id, 'token_hash' => hash('sha256', Str::random(40)), 'audience' => 'public',
        'view_count' => 0, 'created_by' => $project->user_id, ...$attributes]);
}

it('says nobody but you can open a project nobody was given', function () {
    $this->asToken($this->token)->getJson("/api/clients/{$this->project->id}/members")
        ->assertOk()->assertExactJson(['people' => [], 'links' => [], 'link_yes' => false, 'link_waits' => 0, 'link_asks' => false]);
});

it('lists the people a project was sent to, those of the folder it sits in and its link people, one row each with every way', function () {
    $omar = apiMembersTeammate($this, 'Omar Ali', 'omar@example.test');
    $hina = apiMembersTeammate($this, 'Hina Shah', 'hina@example.test');
    apiMembersSend($this, $this->project, $omar);
    apiMembersSend($this, $this->folder, $hina);
    apiMembersLink($this->project, ['audience' => 'people', 'people' => ['Omar@example.test', 'zara@example.test']]);
    $folder = ['id' => (string) $this->folder->id, 'name' => 'Acme Holdings'];

    $people = $this->asToken($this->token)->getJson("/api/clients/{$this->project->id}/members")->assertOk()->json('people');

    expect($people)->toHaveCount(3)
        ->and($people[0])->toMatchArray(['name' => 'Omar Ali', 'email' => 'omar@example.test', 'avatar_color' => $omar->avatarColor(),
            'ways' => [['via' => 'sent', 'project' => null], ['via' => 'link', 'project' => null]]])
        ->toHaveKeys(['avatar_url', 'avatar_version'])
        ->and($people[1])->toMatchArray(['name' => 'Hina Shah', 'email' => 'hina@example.test', 'ways' => [['via' => 'sent', 'project' => $folder]]])
        ->and($people[2])->toMatchArray(['name' => null, 'email' => 'zara@example.test', 'avatar_url' => null, 'ways' => [['via' => 'link', 'project' => null]]]);
});

it('counts the open links of the folders a project sits in, and never a revoked or expired one', function () {
    $top = Fx::client($this->me, 'Clients');
    $this->folder->forceFill(['parent_id' => $top->id])->save();
    apiMembersLink($top, ['audience' => 'people', 'people' => ['nadia@example.test'], 'created_at' => now()->subHours(3)]);
    $public = apiMembersLink($this->folder, ['audience' => 'public', 'view_count' => 4, 'created_at' => now()->subHour()]);
    $own = apiMembersLink($this->project, ['audience' => 'password', 'password_hash' => bcrypt('a long pass phrase'), 'created_at' => now()]);
    apiMembersLink($this->folder, ['audience' => 'public', 'revoked_at' => now()->subDay()]);
    apiMembersLink($top, ['audience' => 'people', 'people' => ['late@example.test'], 'expires_at' => now()->subDay()]);

    $body = $this->asToken($this->token)->getJson("/api/clients/{$this->project->id}/members")->assertOk()->json();

    expect($body['people'])->toHaveCount(1)
        ->and($body['people'][0])->toMatchArray(['email' => 'nadia@example.test', 'ways' => [['via' => 'link', 'project' => ['id' => (string) $top->id, 'name' => 'Clients']]]])
        ->and(array_column($body['links'], 'id'))->toHaveCount(3)
        ->and($body['links'][0])->toMatchArray(['id' => $own->id, 'client_id' => (string) $this->project->id, 'audience' => 'password', 'has_password' => true, 'active' => true, 'project' => null])
        ->and($body['links'][1])->toMatchArray(['id' => $public->id, 'audience' => 'public', 'view_count' => 4,
            'project' => ['id' => (string) $this->folder->id, 'name' => 'Acme Holdings']])
        ->and($body['links'][2])->toMatchArray(['audience' => 'people', 'people' => ['nadia@example.test'], 'project' => ['id' => (string) $top->id, 'name' => 'Clients']])
        ->and(json_encode($body))->not->toContain('token_hash')->not->toContain('password_hash');
});

it('keeps a project below it and a project beside it out', function () {
    $below = Client::query()->create(['user_id' => $this->me->id, 'name' => 'Receipts', 'color' => '#8B5CF6', 'parent_id' => $this->project->id]);
    $beside = Fx::client($this->me, 'Northwind');
    $omar = apiMembersTeammate($this, 'Omar Ali', 'omar@example.test');
    apiMembersSend($this, $below, $omar);
    apiMembersSend($this, $beside, $omar);
    apiMembersLink($below, ['audience' => 'public']);
    apiMembersLink($beside, ['audience' => 'people', 'people' => ['omar@example.test']]);

    $this->asToken($this->token)->getJson("/api/clients/{$this->project->id}/members")
        ->assertOk()->assertExactJson(['people' => [], 'links' => [], 'link_yes' => false, 'link_waits' => 0, 'link_asks' => false]);
});

it('answers 404 for a project of someone else', function () {
    $other = Fx::user();
    $theirs = Fx::client($other, 'Their project');
    apiMembersLink($theirs, ['audience' => 'people', 'people' => ['omar@example.test']]);

    $this->asToken($this->token)->getJson("/api/clients/{$theirs->id}/members")
        ->assertNotFound()->assertJsonPath('code', 'client_not_found');
    $this->asToken($this->token)->getJson('/api/clients/01JZZZZZZZZZZZZZZZZZZZZZZZ/members')
        ->assertNotFound()->assertJsonPath('code', 'client_not_found');
});

it('needs a token that can read the library', function () {
    [, $token] = $this->enroll($this->me, ['sessions:write']);

    $this->asToken($token)->getJson("/api/clients/{$this->project->id}/members")->assertForbidden();
});
