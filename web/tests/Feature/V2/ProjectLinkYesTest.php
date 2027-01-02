<?php

declare(strict_types=1);

use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\ShareLink;
use App\Services\InterfaceFlags;
use App\Services\ShareLinks;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The yes for a project's share links on the website (docs/API.md "What comes into a project by itself"): its Members tab
 * says how many recordings came in by themselves and are not shown, with the question beside it, and how to stop it once
 * it was said. The share dialog asks the same, where there is something to ask.
 */

const CAME_ONE = '1 recording came into this project by itself. The project\'s own share links don\'t show it.';
const CAME_TWO = '2 recordings came into this project by themselves. The project\'s own share links don\'t show them.';
const SHOWN_TOO = 'The project\'s own share links also show recordings that come in by themselves.';

beforeEach(function () {
    Filament::setCurrentPanel('app');
    $this->owner = Fx::user(['name' => 'Sara Khan', 'email' => 'sara@example.test']);
    $this->folder = Fx::client($this->owner, 'Acme Holdings');
    $this->project = Client::query()->create(['user_id' => $this->owner->id, 'name' => 'Invoices', 'color' => '#8B5CF6', 'parent_id' => $this->folder->id]);
    $this->came = fn (?Client $to = null, bool $byItself = true): CaptureSession => CaptureSession::factory()->create([
        'user_id' => $this->owner->id, 'workspace_id' => $this->owner->current_workspace_id, 'client_id' => ($to ?? $this->project)->id, 'link_waits' => $byItself]);
    $this->link = fn (?Client $of = null): ShareLink => ShareLink::query()->create(['client_id' => ($of ?? $this->project)->id, 'token_hash' => hash('sha256', Str::random(40)),
        'audience' => 'public', 'view_count' => 0, 'created_by' => $this->owner->id]);
    $this->members = function (string $language = 'en'): string {
        foreach (InterfaceFlags::UI_V2 as $flag) {
            app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
        }
        $this->owner->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
        $this->actingAs($this->owner->fresh(), 'web');
        app()->setLocale($language);

        return html_entity_decode((string) $this->get(ClientResource::getUrl('view', ['record' => $this->project]).'?tab=members')->assertOk()->getContent(), ENT_QUOTES);
    };
    $this->page = fn () => Livewire::actingAs($this->owner->fresh())->test(ViewClient::class, ['record' => $this->project->id])->call('setTab', 'members');
});

const IN_FOLDERS_ONE = '1 recording in the folders of this project came in by itself. The project\'s own share links don\'t show it.';

it('says how many came in by themselves while a link of its own is open', function () {
    ($this->came)();
    ($this->came)(byItself: false);
    expect(($this->members)())->not->toContain('data-link-yes');
    // A link of the folder it is in shows nothing of it, so there is nothing to ask.
    $above = ($this->link)($this->folder);
    expect(($this->members)())->toContain('data-member-link')->not->toContain('data-link-yes');

    ($this->link)();
    expect(($this->members)())->toContain('data-link-yes="ask"')->toContain(CAME_ONE);
    ($this->came)();
    expect(($this->members)())->toContain(CAME_TWO)->not->toContain(SHOWN_TOO)->not->toContain('data-link-yes="folders"');
});

it('says what its folders hold in a line of its own, without a button, before and after the yes', function () {
    ($this->came)();
    $this->project = $this->folder;
    expect(($this->members)())->not->toContain('data-link-yes');
    ($this->link)($this->folder);
    expect(($this->members)())->toContain(IN_FOLDERS_ONE)->toContain('data-link-yes="folders"')->not->toContain('showWhatComes')->not->toContain('data-link-yes="ask"');

    ($this->came)($this->folder);
    expect(($this->members)())->toContain(CAME_ONE)->toContain(IN_FOLDERS_ONE);
    ($this->page)()->mountAction('showWhatComes')->assertMountedActionModalSee('and also the one that is there now.')->callMountedAction();
    expect(($this->members)())->toContain(SHOWN_TOO)->toContain(IN_FOLDERS_ONE)->not->toContain('data-link-yes="ask"');
});

it('shares a project without a question about what only its folders hold, and leaves their yes alone', function () {
    $this->project->forceFill(['link_yes_at' => now()])->save();
    ($this->came)();
    $folder = $this->project;
    $this->project = $this->folder;
    ($this->page)()->mountAction('share')->assertMountedActionModalDontSee('Also show recordings that come in by themselves');
    linkYesShare($this);
    expect($folder->fresh()->link_yes_at)->not->toBeNull()->and($this->project->fresh()->link_yes_at)->toBeNull();
});

it('says nothing where everything was put there by hand', function () {
    ($this->link)();
    ($this->came)(byItself: false);
    expect(($this->members)())->toContain('data-member-link')->not->toContain('data-link-yes');
});

it('asks once, with the number that came before, and keeps the yes', function () {
    ($this->link)();
    ($this->came)();
    ($this->came)();
    $page = ($this->page)()->mountAction('showWhatComes')->assertMountedActionModalSee(['Show recordings that come in by themselves?',
        'The project\'s share links then show every new one, and also the 2 that are there now.']);
    expect($this->project->fresh()->link_yes_at)->toBeNull();

    $page->callMountedAction();
    expect($this->project->fresh()->link_yes_at)->not->toBeNull()
        ->and($this->folder->fresh()->link_yes_at)->toBeNull();
    ($this->came)();
    expect(($this->members)())->toContain('data-link-yes="stop"')->toContain(SHOWN_TOO)->not->toContain('came into this project');
});

it('stops at once, without a question, also when no link is open any more', function () {
    $this->project->forceFill(['link_yes_at' => now()])->save();
    ($this->came)();
    expect(($this->members)())->toContain('data-link-yes="stop"');
    $link = ($this->link)();

    ($this->page)()->call('stopShowingWhatComes');
    expect($this->project->fresh()->link_yes_at)->toBeNull()
        ->and($link->fresh()->revoked_at)->toBeNull()
        ->and(($this->members)())->toContain(CAME_ONE);
});

it('says it in Urdu', function () {
    ($this->link)();
    ($this->came)();
    ($this->came)();
    expect(($this->members)('ur'))->toContain("\u{2068}2\u{2069} ریکارڈنگز اس پروجیکٹ میں خود بخود آئیں")->not->toContain('came into this project');
    $this->project->forceFill(['link_yes_at' => now()])->save();
    expect(($this->members)('ur'))->not->toContain(SHOWN_TOO)->toContain('data-link-yes="stop"');
});

it('takes a yes from nobody but the one who made the project', function () {
    ($this->came)();
    $other = Fx::user(['name' => 'Omar Ali', 'email' => 'omar@example.test']);
    $page = ($this->page)();
    auth()->setUser($other);
    $this->project->forceFill(['link_yes_at' => now()])->save();
    $page->instance()->stopShowingWhatComes();
    expect($this->project->fresh()->link_yes_at)->not->toBeNull();
});

/** The share dialog's answer, given for [$project] with [$more]. */
function linkYesShare(object $test, array $more = []): void
{
    ($test->page)()->callAction('share', data: ['audience' => 'public', 'expires' => '86400', ...$more])->assertHasNoActionErrors();
}

it('asks in the share dialog when something came in by itself, and says no unless it is switched on', function () {
    ($this->came)();
    ($this->page)()->mountAction('share')->assertMountedActionModalSee(['Also show recordings that come in by themselves', 'Every new one, and also the one that is there now.']);

    linkYesShare($this);
    expect($this->project->fresh()->link_yes_at)->toBeNull()->and(ShareLink::query()->count())->toBe(1);
    linkYesShare($this, ['link_yes' => true]);
    expect($this->project->fresh()->link_yes_at)->not->toBeNull();
    // Said once: the next link starts with it, and it stays.
    linkYesShare($this);
    expect($this->project->fresh()->link_yes_at)->not->toBeNull();
});

it('asks in the share dialog before the first one comes, where a caller is known, and never otherwise', function () {
    $question = 'Also show recordings that come in by themselves';
    ($this->came)(byItself: false);
    ($this->page)()->mountAction('share')->assertMountedActionModalDontSee($question);
    ClientContact::query()->create(['client_id' => $this->project->id, 'name' => 'Ahmed', 'phone' => '+92 300 0000000']);
    ($this->page)()->mountAction('share')->assertMountedActionModalSee([$question, 'Every new one.']);
});

it('says no yes when the link could not be made', function () {
    ($this->came)();
    foreach (range(1, ShareLinks::MAX_ACTIVE_PER_SESSION) as $ignored) {
        ($this->link)();
    }
    linkYesShare($this, ['link_yes' => true]);
    expect(ShareLink::query()->count())->toBe(ShareLinks::MAX_ACTIVE_PER_SESSION)->and($this->project->fresh()->link_yes_at)->toBeNull();
});

it('sends only what was pressed: a yes taken back on another device while the dialog is open stays taken back, and one said there stays', function (bool $before) {
    ($this->came)();
    $this->project->forceFill(['link_yes_at' => $before ? now() : null])->save();
    $page = ($this->page)()->mountAction('share');
    $this->project->forceFill(['link_yes_at' => $before ? null : now()])->save();

    $page->callMountedAction()->assertHasNoActionErrors();
    expect(ShareLink::query()->count())->toBe(1)->and($this->project->fresh()->link_yes_at !== null)->toBe(! $before);
})->with(['taken back' => true, 'said' => false]);

it('takes the yes back in the dialog when the switch is turned off', function () {
    $this->project->forceFill(['link_yes_at' => now()])->save();
    linkYesShare($this, ['link_yes' => false]);
    expect($this->project->fresh()->link_yes_at)->toBeNull();
});

it('shows a yes that stands as a switch that is on, also when nothing waits, and says what comes from folders', function () {
    $this->project->forceFill(['link_yes_at' => now()])->save();
    ($this->page)()->mountAction('share')->assertSchemaStateSet(['link_yes' => true], 'mountedActionSchema0')
        ->assertMountedActionModalSee(['Also show recordings that come in by themselves', 'From its subfolders, only those that were put there by hand.']);
    $this->project->forceFill(['link_yes_at' => null])->save();
    ($this->came)();
    ($this->page)()->mountAction('share')->assertSchemaStateSet(['link_yes' => false], 'mountedActionSchema0');
});
