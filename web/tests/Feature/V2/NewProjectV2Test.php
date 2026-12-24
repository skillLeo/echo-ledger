<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Support\SettingsContext;
use App\Livewire\Shell\Sidebar;
use App\Models\Client;
use App\Models\FilingRule;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * New project in the redesigned Projects (projects_v2, PROJECTS_REDESIGN.md 4; the desktop's NewProjectDialog.tsx) on
 * the web console: the Projects panel's + on any page, All projects' New project and the empty page's Create your first
 * project open one dialog. Its name (its mark drawn as it is typed) and, if wanted, a contact whose calls are filed into
 * it; Create project always looks ready, and with no name the field says so. Then the project's Overview opens.
 */

beforeEach(function () {
    $this->owner = Fx::user(['name' => 'Bilal Qureshi']);
    $this->acme = Fx::client($this->owner, 'Acme Holdings');
    Filament::setCurrentPanel('app');
    foreach ([...InterfaceFlags::UI_V2, InterfaceFlags::PROJECTS_V2] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $this->actingAs($this->owner, 'web');
});

it('opens from the Projects panel\'s + or the top bar\'s +, with its name, its mark and Auto-file calls from', function () {
    Livewire::test(Sidebar::class)->mountAction('newProject')->assertActionMounted('newProject');
    // Drawn on a page (the sidebar draws its dialogs in the page's frame).
    Livewire::test(ListClients::class)->mountAction('newProject')
        ->assertMountedActionModalSee(['New project', 'A project keeps its calls, files, a brief and notes together, and Ask answers from all of them.',
            'Name', 'Auto-file calls from', "A contact's number or email: their calls go into this project by themselves.", 'Create project'])
        // The mark follows the name as it is typed.
        ->assertMountedActionModalSeeHtml('data-new-project-mark')
        ->set('mountedActions.0.data.name', 'Delta Traders')->assertMountedActionModalSeeHtml('<span class="v2-project-icon-letters" dir="auto">DT</span>');
});

it('makes the project, files a contact\'s calls into it and opens its Overview', function () {
    Livewire::test(Sidebar::class)->callAction('newProject', ['name' => '  Delta Traders ', 'from' => '+92 300 1234567'])->assertHasNoErrors()
        ->assertRedirect(ClientResource::getUrl('view', ['record' => Client::query()->where('name', 'Delta Traders')->sole()]));

    $project = Client::query()->where('name', 'Delta Traders')->sole();
    expect($project->user_id)->toBe($this->owner->id)->and($project->parent_id)->toBeNull()
        ->and(FilingRule::query()->where('client_id', $project->id)->where('kind', 'contact')->value('value'))->toBe('+92 300 1234567');

    Livewire::test(ListClients::class)->callAction('newProject', ['name' => 'Echo'])
        ->assertRedirect(ClientResource::getUrl('view', ['record' => Client::query()->where('name', 'Echo')->sole()]));
    expect(FilingRule::query()->where('client_id', Client::query()->where('name', 'Echo')->value('id'))->exists())->toBeFalse();
});

it('says what is missing under the field: no name, a name taken or a contact that is not one', function () {
    Livewire::test(Sidebar::class)->callAction('newProject', ['name' => ''])->assertHasFormErrors(['name' => 'required']);
    Livewire::test(ListClients::class)->callAction('newProject', ['name' => ''])->assertMountedActionModalSee('Give the project a name.')
        // The browser does not stop Create project first: the input has no required attribute of its own.
        ->assertMountedActionModalDontSeeHtml(' required')
        // Typing a name takes the message away.
        ->set('mountedActions.0.data.name', 'D')->assertMountedActionModalDontSee('Give the project a name.');
    Livewire::test(Sidebar::class)->callAction('newProject', ['name' => 'acme holdings'])->assertHasFormErrors(['name']);
    Livewire::test(ListClients::class)->callAction('newProject', ['name' => 'Delta', 'from' => 'not a number'])->assertHasFormErrors(['from'])
        ->assertMountedActionModalSee('Give a phone number or an email address.');

    expect(Client::query()->count())->toBe(1);
});

it('opens the same dialog from the empty page\'s Create your first project', function () {
    $this->acme->delete();
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $html = (string) $this->actingAs($this->owner->fresh(), 'web')->get('/app/clients')->assertOk()->getContent();

    expect($html)->toMatch('~wire:click="mountAction\(\'firstProject\'\)"[^>]*data-first-project~s')
        // The top bar's + › New project opens it too, not the old page.
        ->toMatch('~x-on:click="close\(\); \$dispatch\(\'el-new-project\'\)"[^>]*data-create="project"~s')
        ->toContain('x-on:el-new-project.window="$wire.mountAction(\'newProject\')"')->not->toContain('/app/clients/create');
    Livewire::test(ListClients::class)->callAction('firstProject', ['name' => 'First one'])->assertHasNoErrors();
    expect(Client::query()->where('name', 'First one')->exists())->toBeTrue();
});

it('is not there in a read-only console or with the flag off', function () {
    $team = Workspace::query()->findOrFail($this->owner->current_workspace_id);
    $member = Fx::user();
    app(Workspaces::class)->addMember($team, $member, WorkspaceRole::Member);
    $member->forceFill(['current_workspace_id' => $team->id, 'consent_seen_at' => now()])->save();
    $this->actingAs($member->fresh(), 'web');
    Livewire::test(Sidebar::class)->assertActionHidden('newProject');

    $this->actingAs($this->owner->fresh(), 'web');
    app(InterfaceFlags::class)->set(InterfaceFlags::PROJECTS_V2, false, 0, [], [], 'off');
    Livewire::test(Sidebar::class)->assertActionHidden('newProject');
});

it('says the dialog in Urdu', function () {
    // As the console's language middleware sets it for someone who chose Urdu.
    app()->setLocale('ur');

    Livewire::test(ListClients::class)->mountAction('newProject')
        ->assertMountedActionModalSee(['نیا پروجیکٹ', 'پروجیکٹ بنائیں', 'ان کی کالز خود یہاں آئیں']);
});
