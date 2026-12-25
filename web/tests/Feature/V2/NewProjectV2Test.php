<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Support\ProjectLooks;
use App\Filament\Support\SettingsContext;
use App\Livewire\Shell\Sidebar;
use App\Models\Client;
use App\Models\FilingRule;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Projects\ProjectLooks as Looks;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * New project in the redesigned Projects (projects_v2, PROJECTS_REDESIGN.md 4; the desktop's NewProjectDialog.tsx) on
 * the web console: the Projects panel's + on any page, All projects' New project and the empty page's Create your first
 * project open one dialog. Its name (its mark drawn as it is typed), its colour, a line on what it is and, if wanted, a
 * contact whose calls are filed into it; Create project always looks ready, and with no name the field says so. Then
 * the project's Overview opens.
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

it('opens from the Projects panel\'s + or the top bar\'s +, with its name, its look, what it is and Auto-file calls from', function () {
    Livewire::test(Sidebar::class)->mountAction('newProject')->assertActionMounted('newProject');
    // Drawn on a page (the sidebar draws its dialogs in the page's frame).
    Livewire::test(ListClients::class)->mountAction('newProject')
        ->assertMountedActionModalSee(['New project', 'A project keeps its calls, files, a brief and notes together, and Ask answers from all of them.',
            'Name', 'What is this project?', 'One line, if you like.', 'Auto-file calls from',
            "A contact's number or email: their calls go into this project by themselves.", 'Create project'])
        // Its mark and its colour, the six swatches; the mark follows the name as it is typed, on the colour it gives.
        ->assertMountedActionModalSeeHtml(['data-project-look', 'role="radiogroup" aria-label="Colour"', 'data-project-colour="pink"', 'data-new-project-description'])
        ->set('mountedActions.0.data.name', 'Delta Traders')
        ->assertMountedActionModalSeeHtml(['v2-project-icon v2-project-icon--lg v2-project-icon--'.ProjectLooks::drawn(ProjectLooks::defaultColor('Delta Traders')),
            '<span class="v2-project-icon-letters" dir="auto">DT</span>', "\$wire.\$entangle('mountedActions.0.data.color_token')"]);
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

it('keeps the colour picked and the line on what it is, cleaned as the API keeps it, or none of them', function () {
    Livewire::test(Sidebar::class)->callAction('newProject', ['name' => 'Delta', 'color_token' => 'green', 'description' => "  An online shop\nfor spare parts\u{202E} "])
        ->assertHasNoErrors();
    $delta = Client::query()->where('name', 'Delta')->sole();
    expect($delta->color_token)->toBe('green')->and($delta->description)->toBe('An online shop for spare parts');

    // Nothing picked: the colour follows the name (null), and no line.
    Livewire::test(Sidebar::class)->callAction('newProject', ['name' => 'Echo', 'description' => '   '])->assertHasNoErrors();
    $echo = Client::query()->where('name', 'Echo')->sole();
    expect($echo->color_token)->toBeNull()->and($echo->description)->toBeNull();

    Livewire::test(Sidebar::class)->callAction('newProject', ['name' => 'Foxtrot', 'color_token' => 'chartreuse'])->assertHasFormErrors(['color_token']);
    Livewire::test(Sidebar::class)->callAction('newProject', ['name' => 'Foxtrot', 'description' => str_repeat('a', 141)])->assertHasFormErrors(['description']);
    expect(Client::query()->where('name', 'Foxtrot')->exists())->toBeFalse();
});

it('offers the 30 icons of the shared list after No icon, a search over their words, and draws the one picked', function () {
    $dialog = Livewire::test(ListClients::class)->mountAction('newProject')->set('mountedActions.0.data.name', 'Delta Traders')
        ->assertMountedActionModalSee(['Icon', 'No icon', 'Matches', 'No icon matches'])
        ->assertMountedActionModalSeeHtml(['data-project-icons', 'placeholder="Search icons"', '$wire.$entangle(&#039;mountedActions.0.data.icon&#039;)',
            // No icon is the one picked until another is.
            'data-icon-choice=""', 'data-icon-choice="briefcase"', 'data-icon-choice="flag"', 'aria-label="shop" title="shop"']);
    $html = $dialog->getMountedActionModalHtml();
    expect(preg_match_all('~class="v2-project-icon-choice"~', $html))->toBe(count(Looks::ICONS))
        // No icon sets an empty choice, never null: a typed property of the page would lose its value over it.
        ->and($html)->toContain('x-on:click="icon = \'\'"')->not->toContain('icon = null');

    // Picked: the mark and the six swatches draw it.
    $dialog->set('mountedActions.0.data.icon', 'rocket')
        ->assertMountedActionModalSeeHtml(['data-icon="rocket"', "aria-checked=\"true\" x-bind:aria-checked=\"icon === 'rocket'"]);
});

it('keeps the icon picked, or none, and takes only one of the 30', function () {
    Livewire::test(Sidebar::class)->callAction('newProject', ['name' => 'Delta', 'icon' => 'building-store'])->assertHasNoErrors();
    expect(Client::query()->where('name', 'Delta')->sole()->icon)->toBe('building-store');

    // No icon, as the picker sets it, and a dialog where nobody touched it.
    Livewire::test(Sidebar::class)->callAction('newProject', ['name' => 'Echo', 'icon' => ''])->assertHasNoErrors();
    Livewire::test(Sidebar::class)->callAction('newProject', ['name' => 'Golf'])->assertHasNoErrors();
    expect(Client::query()->whereIn('name', ['Echo', 'Golf'])->whereNotNull('icon')->exists())->toBeFalse();

    // One of the labels' icons that no project takes, and one that isn't an icon.
    foreach (['cat', 'not-an-icon'] as $icon) {
        Livewire::test(Sidebar::class)->callAction('newProject', ['name' => 'Foxtrot', 'icon' => $icon])->assertHasFormErrors(['icon']);
    }
    expect(Client::query()->where('name', 'Foxtrot')->exists())->toBeFalse();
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
        ->assertMountedActionModalSee(['نیا پروجیکٹ', 'پروجیکٹ بنائیں', 'ان کی کالز خود یہاں آئیں', 'یہ پروجیکٹ کیا ہے؟', 'چاہیں تو ایک سطر۔'])
        ->assertMountedActionModalSeeHtml(['aria-label="رنگ"', 'aria-label="فیروزی"'])
        // The icon picker's words, and each icon's own first Urdu word.
        ->assertMountedActionModalSee(['آئیکن', 'کوئی آئیکن نہیں', 'کوئی آئیکن نہیں ملا'])
        ->assertMountedActionModalSeeHtml(['placeholder="آئیکن تلاش کریں"', 'data-icon-choice="building-store"', 'aria-label="دکان" title="دکان"'])
        // The Name field's required mark, as a screen reader says it (BW-92).
        ->assertMountedActionModalSee('(ضروری)')->assertMountedActionModalDontSee('(required)');
});
