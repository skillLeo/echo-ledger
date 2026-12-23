<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\Client;
use App\Models\SentItem;
use App\Models\ShareLink;
use App\Models\User;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * A project's Members tab in the new look (UX-09, bugs/PARITY.md section 2), as the apps' MembersTab: who can open it
 * (you; the teammates it was sent to, or a project it sits in was; the people of its share links; anyone with a link),
 * one row per person with every way they have, then its open share links with how often each was viewed, the note,
 * and Share and Send to a teammate…. The classic project page keeps its tabs.
 */

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->owner = Fx::user(['name' => 'Sara Khan', 'email' => 'sara@example.test']);
    $this->folder = Fx::client($this->owner, 'Acme Holdings');
    $this->project = Client::query()->create(['user_id' => $this->owner->id, 'name' => 'Invoices', 'color' => '#8B5CF6', 'parent_id' => $this->folder->id]);
});

function membersDesign(bool $v2): void
{
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, $v2, 0, [], [], $v2 ? 'everyone' : 'off');
    }
}

/** The project page's HTML on [$tab] for its maker, new look on or off, in [$language]. */
function membersPage(object $test, string $tab = 'members', bool $v2 = true, string $language = 'en', ?User $person = null): string
{
    membersDesign($v2);
    $person ??= $test->owner;
    $person->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    $test->actingAs($person->fresh(), 'web');
    app()->setLocale($language);

    return (string) $test->get(ClientResource::getUrl('view', ['record' => $test->project]).'?tab='.$tab)->assertOk()->getContent();
}

function membersTeammate(object $test, string $name, string $email): User
{
    $teammate = Fx::user(['name' => $name, 'email' => $email]);
    app(Workspaces::class)->addMember(Workspace::query()->findOrFail($test->owner->current_workspace_id), $teammate, WorkspaceRole::Member);

    return $teammate;
}

function membersSend(object $test, Client $project, User $to): void
{
    SentItem::query()->create(['workspace_id' => $test->owner->current_workspace_id, 'from_user_id' => $test->owner->id, 'to_user_id' => $to->id,
        'kind' => 'project', 'client_id' => $project->id, 'title' => $project->name, 'sent_at' => now()]);
}

/** @param  array<string, mixed>  $attributes */
function membersLink(Client $project, array $attributes): ShareLink
{
    return ShareLink::query()->create(['client_id' => $project->id, 'token_hash' => hash('sha256', Str::random(40)), 'audience' => 'public',
        'view_count' => 0, 'created_by' => $project->user_id, ...$attributes]);
}

it('says only you can open a project nobody was given, with Share and Send to a teammate…', function () {
    $html = membersPage($this);
    expect($html)->toContain('id="tab-members"')->toContain('data-members')
        ->toContain('Sara Khan (you)')->toContain('Created by you')
        ->toContain('Only you can open Invoices: a project is private until you share it, even in a team.')
        ->toContain('wire:click="mountAction(\'share\')"')->toContain('wire:click="mountAction(\'send\')"')
        ->toContain('Send to a teammate…')
        ->not->toContain('data-member-link')->not->toContain('data-member="anyone"');
});

it('lists the teammates it was sent to, those of the folder it sits in, its link people and anyone with a link, one row each', function () {
    $omar = membersTeammate($this, 'Omar Ali', 'omar@example.test');
    $hina = membersTeammate($this, 'Hina Shah', 'hina@example.test');
    membersSend($this, $this->project, $omar);
    membersSend($this, $this->folder, $hina);
    // Omar also holds a people-only link: still one row, both ways said.
    membersLink($this->project, ['audience' => 'people', 'people' => ['omar@example.test', 'zara@example.test']]);
    membersLink($this->project, ['audience' => 'public', 'view_count' => 3, 'last_viewed_at' => now()->subDays(2), 'expires_at' => now()->addDays(5)]);
    // Neither a revoked nor an expired link lets anyone in.
    membersLink($this->project, ['audience' => 'password', 'revoked_at' => now()->subDay()]);
    membersLink($this->project, ['audience' => 'password', 'expires_at' => now()->subDay()]);

    $html = membersPage($this);
    expect(substr_count($html, 'data-member wire:key'))->toBe(3)
        ->and($html)->toContain('Omar Ali')
        ->toContain('Sent to them · can open it until you stop sharing; Through a share link')
        ->toContain('Hina Shah')->toContain('Sent with Acme Holdings · can open it until you stop sharing')
        ->toContain('zara@example.test')
        ->toContain('data-member="anyone"')->toContain('Anyone with the link')
        ->toContain('Only you and these can open Invoices. Change who can from Share.')
        // Share links: the two open ones, how often each was viewed and until when.
        ->and(substr_count($html, 'data-member-link'))->toBe(2)
        ->and($html)->toContain('Only omar@example.test, zara@example.test')->toContain('Not viewed yet')
        ->toContain('3 views · last viewed')->toContain('until ')
        ->not->toContain('Anyone with the link and the password');
});

it('keeps another project\'s sends and links out', function () {
    $omar = membersTeammate($this, 'Omar Ali', 'omar@example.test');
    $other = Fx::client($this->owner, 'Northwind');
    membersSend($this, $other, $omar);
    membersLink($other, ['audience' => 'public']);

    expect(membersPage($this))->not->toContain('Omar Ali')->not->toContain('data-member-link')
        ->toContain('Only you can open Invoices');
});

it('has no Members tab on the classic project page', function () {
    expect(membersPage($this, v2: false))->not->toContain('id="tab-members"')->not->toContain('data-members');

    membersDesign(false);
    $this->actingAs($this->owner->fresh(), 'web');
    Livewire::test(ViewClient::class, ['record' => $this->project->id])->call('setTab', 'members')->assertSet('tab', 'overview');

    membersDesign(true);
    Livewire::test(ViewClient::class, ['record' => $this->project->id])->call('setTab', 'members')->assertSet('tab', 'members');
});

it('says it in Urdu, each line of its words in the page\'s direction with an email kept apart', function () {
    membersSend($this, $this->project, membersTeammate($this, 'Omar Ali', 'omar@example.test'));
    $html = (string) preg_replace('~<!--\[if (END)?BLOCK\]><!\[endif\]-->~', '', membersPage($this, language: 'ur'));
    // As the apps' Said: never dir="auto", which a name or email at the start would turn left to right.
    expect($html)->toContain('<span class="v2-row-title">'.e(__(':name (you)', ['name' => 'Sara Khan'], 'ur')).'</span>')
        ->toContain('<span class="v2-row-meta"><bdi dir="ltr">omar@example.test</bdi> · '.e(__('Sent to them · can open it until you stop sharing', [], 'ur')))
        ->toContain('<span class="v2-row-title" dir="auto">Omar Ali</span>');
    expect($html)->toContain(e(__('Who can open it', [], 'ur')))->toContain(e(__('Created by you', [], 'ur')))
        ->toContain(e(__('Send to a teammate…', [], 'ur')))
        ->toContain(e(__('Only you and these can open :name. Change who can from Share.', ['name' => 'Invoices'], 'ur')))
        ->not->toContain('Created by you')->not->toContain('Who can open it');
});

it('counts the links of the folder it sits in, which open it too, and says so', function () {
    membersTeammate($this, 'Omar Ali', 'omar@example.test');
    membersLink($this->folder, ['audience' => 'people', 'people' => ['omar@example.test']]);
    membersLink($this->folder, ['audience' => 'public', 'view_count' => 1]);
    membersLink($this->folder, ['audience' => 'public', 'revoked_at' => now()->subDay()]);

    $html = membersPage($this);
    expect($html)->toContain('omar@example.test')->toContain('Through a share link of Acme Holdings')
        ->toContain('data-member="anyone"')
        ->toContain('Only you and these can open Invoices. Change who can from Share.')
        ->and(substr_count($html, 'data-member-link'))->toBe(2)
        ->and($html)->toContain('A link of Acme Holdings · Not viewed yet')->toContain('A link of Acme Holdings · 1 view')
        ->not->toContain('Only you can open Invoices');
});
