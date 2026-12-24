<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Pages\WorkspaceSettings;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Services\Accounts\Invitations;
use App\Services\Workspaces\Workspaces;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

beforeEach(fn () => Filament::setCurrentPanel('app'));

it('lets an owner add a new person as a member with a one-time password', function () {
    $owner = Fx::user();
    $this->actingAs($owner, 'web');

    Livewire::test(WorkspaceSettings::class)
        ->callAction('addMember', ['email' => 'New.Person@Example.test', 'name' => 'New Person', 'role' => 'member'])
        ->assertNotified();

    $person = User::query()->where('email', 'new.person@example.test')->firstOrFail();
    $workspace = Workspace::query()->findOrFail($owner->current_workspace_id);
    expect($workspace->roleOf($person))->toBe(WorkspaceRole::Member)
        ->and($person->current_workspace_id)->toBe($workspace->id)
        ->and($person->is_super_admin)->toBeFalse()
        ->and($person->workspaces()->count())->toBe(1);
});

it('says once that each person\'s recordings are theirs alone: in What each role may do, not again over the People table', function () {
    $this->actingAs(Fx::user(), 'web');
    $html = html_entity_decode((string) $this->get(WorkspaceSettings::getUrl(panel: 'app'))->assertOk()->getContent(), ENT_QUOTES);

    expect(substr_count($html, "Each person's recordings and projects are theirs alone, owners and admins included, until they share them."))->toBe(1)
        ->and($html)->toContain('data-workspace-roles')
        // The roles' table says what each may do; the People table is headed People and nothing more.
        ->not->toContain('Owners and admins invite and remove people and revoke devices');
});

it('invites an existing account, changes roles and removes members, but never the owner themselves', function () {
    $owner = Fx::user();
    $other = Fx::user();
    $this->actingAs($owner, 'web');
    $workspace = Workspace::query()->findOrFail($owner->current_workspace_id);

    $page = Livewire::test(WorkspaceSettings::class)
        ->callAction('addMember', ['email' => $other->email, 'role' => 'member'])
        ->assertNotified('Invitation sent to '.$other->email)
        ->assertCanNotSeeTableRecords([$other]);
    // Accepting the link makes them a member.
    app(Invitations::class)->accept(WorkspaceInvitation::query()->where('email', $other->email)->firstOrFail(), $other);
    $page = Livewire::test(WorkspaceSettings::class)->assertCanSeeTableRecords([$owner, $other]);
    $page->callAction(TestAction::make('changeRole')->table($other), ['role' => 'admin']);
    expect($workspace->roleOf($other))->toBe(WorkspaceRole::Admin);
    $page->callAction(TestAction::make('remove')->table($other));
    expect($workspace->roleOf($other))->toBeNull()
        ->and($other->fresh()->current_workspace_id)->not->toBe($workspace->id);

    $page->assertActionHidden(TestAction::make('remove')->table($owner));
    expect($workspace->roleOf($owner))->toBe(WorkspaceRole::Owner)
        ->and(Hash::check('password', (string) $other->fresh()->password))->toBeTrue(); // an existing account keeps its password
});

it('shows members the list but no member management', function () {
    $owner = Fx::user();
    $member = withoutWorkspace(Fx::user());
    app(Workspaces::class)->addMember(Workspace::query()->findOrFail($owner->current_workspace_id), $member);
    $this->actingAs($member->fresh(), 'web');

    Livewire::test(WorkspaceSettings::class)
        ->assertCanSeeTableRecords([$owner, $member])
        ->assertActionHidden('addMember')->assertActionHidden('rename')
        ->assertActionHidden(TestAction::make('remove')->table($owner))
        ->assertActionHidden(TestAction::make('changeRole')->table($owner))
        ->assertDontSee('All workspaces');
});

it('switches between the workspaces a person belongs to and only those', function () {
    $user = Fx::user();
    $second = app(Workspaces::class)->createFor($user, 'Second');
    $stranger = Workspace::query()->findOrFail(Fx::user()->current_workspace_id);
    $this->actingAs($user, 'web');

    Livewire::test(WorkspaceSettings::class)->callAction('switch', ['workspace_id' => $second->id]);
    expect($user->fresh()->current_workspace_id)->toBe($second->id);

    Livewire::test(WorkspaceSettings::class)->callAction('switch', ['workspace_id' => $stranger->id])->assertHasActionErrors(['workspace_id']);
    expect($user->fresh()->current_workspace_id)->toBe($second->id);
});

it('gives the server admin an overview of every workspace without content, on the admin panel since v1.6', function () {
    $admin = Fx::superAdmin();
    $other = Fx::user();
    Fx::session($other, null, ['title' => 'Private title']);
    $this->actingAs($admin, 'web');

    Livewire::test(WorkspaceSettings::class)->assertDontSee('All workspaces');
    $this->get(WorkspaceSettings::getUrl(panel: 'app'))->assertOk()->assertDontSee('All workspaces');
    $this->get('/admin')->assertOk()->assertSee('All workspaces')->assertSee(e($other->currentWorkspace->name))->assertDontSee('Private title');
});

it('names each workspace\'s owner on the admin overview, with their customer page, so Personal workspaces are told apart', function () {
    $ayesha = Fx::user(['name' => 'Ayesha Khan']);
    $bilal = Fx::user(['name' => '']);
    $this->actingAs(Fx::superAdmin(), 'web');

    // Not a method the browser can call (protected): read as the page builds it.
    $overview = new ReflectionMethod(Dashboard::class, 'overview');
    $rows = collect($overview->invoke(Livewire::test(Dashboard::class)->instance()))->keyBy('email');

    expect($rows[$ayesha->email]['owner'])->toBe('Ayesha Khan')
        ->and($rows[$ayesha->email]['url'])->toBe(CustomerResource::getUrl('view', ['record' => $ayesha], panel: 'admin'))
        // No name: the address says whose it is.
        ->and($rows[$bilal->email]['owner'])->toBe($bilal->email)
        ->and($rows[$bilal->email]['name'])->toBe($bilal->currentWorkspace->name);
});

it('shows the owner on each overview row, linked to their customer page', function () {
    $ayesha = Fx::user(['name' => 'Ayesha Khan']);
    $bilal = Fx::user(['name' => '']);
    Workspace::query()->create(['name' => 'Left behind', 'plan_id' => Workspace::query()->findOrFail($ayesha->current_workspace_id)->plan_id]);
    $this->actingAs(Fx::superAdmin(), 'web');

    $html = (string) $this->get('/admin')->assertOk()->getContent();
    $owners = (string) preg_replace('/\s+/', ' ', strip_tags(implode(' ', array_map(fn (array $m): string => $m[0],
        (preg_match_all('/<td[^>]*data-workspace-owner[^>]*>.*?<\/td>/s', $html, $cells, PREG_SET_ORDER) ? $cells : [])))));

    expect($html)->toContain('>Owner</th>')
        ->and($html)->toContain('href="'.e(CustomerResource::getUrl('view', ['record' => $ayesha], panel: 'admin')).'"')
        ->and($html)->toContain('href="'.e(CustomerResource::getUrl('view', ['record' => $bilal], panel: 'admin')).'"')
        // A name with the address under it; with no name, the address once.
        ->and($owners)->toContain('Ayesha Khan '.$ayesha->email)
        ->and(substr_count($owners, $bilal->email))->toBe(1)
        ->and($owners)->toContain('No owner');
});

it('keeps the overview\'s owners out of reach of a call from the browser', function () {
    Fx::user(['name' => 'Ayesha Khan']);
    $this->actingAs(Fx::superAdmin(), 'web');

    expect(fn () => Livewire::test(Dashboard::class)->call('overview'))->toThrow(Exception::class);
});
