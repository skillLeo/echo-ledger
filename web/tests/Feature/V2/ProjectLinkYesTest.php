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

it('says how many came in by themselves while a link of its own is open, those of its folders too', function () {
    ($this->came)();
    ($this->came)(byItself: false);
    expect(($this->members)())->not->toContain('data-link-yes');

    ($this->link)();
    expect(($this->members)())->toContain('data-link-yes="ask"')->toContain(CAME_ONE);
    ($this->came)(Client::query()->create(['user_id' => $this->owner->id, 'name' => 'Old', 'color' => '#8B5CF6', 'parent_id' => $this->project->id]));
    expect(($this->members)())->toContain(CAME_TWO)->not->toContain(SHOWN_TOO);
});

it('leaves the question about a link of the project above to that project, whose yes it is', function () {
    ($this->came)();
    ($this->link)($this->folder);
    expect(($this->members)())->toContain('data-member-link')->not->toContain('data-link-yes');
    $this->project = $this->folder;
    expect(($this->members)())->toContain('data-link-yes="ask"')->toContain(CAME_ONE);
});

it('shares the project above and leaves a folder\'s own yes alone', function () {
    $this->project->forceFill(['link_yes_at' => now()])->save();
    ($this->came)();
    $folder = $this->project;
    $this->project = $this->folder;
    ($this->page)()->mountAction('share')->assertMountedActionModalSee('Every new one, and also the one that is there now.');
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

it('says in the move dialog who can open the project there, when a share link of the new place or one above it is open', function () {
    $acme = Fx::client($this->owner, 'Acme');
    $inside = Client::query()->create(['user_id' => $this->owner->id, 'name' => 'Inside', 'color' => '#8B5CF6', 'parent_id' => $acme->id]);
    $says = function (?Client $into, array $see, array $not = []): void {
        $page = ($this->page)()->mountAction('moveProject')->setActionData(['parent_id' => $into?->id]);
        $see === [] ?: $page->assertMountedActionModalSee($see);
        $page->assertMountedActionModalDontSee($not);
    };
    $sentence = 'can then open the recordings of this project too.';
    $says($acme, [], [$sentence]);

    $link = ($this->link)($acme);
    $says($acme, ["People with the share link of “Acme” {$sentence}"]);
    $says($inside, ["People with the share link of “Acme” {$sentence}"]);
    ($this->link)($inside);
    $says($inside, ["People with the share link of “Inside”, “Acme” {$sentence}"]);
    // Nothing new: the top level, and the folder it is in already, whose link opens it now.
    ($this->link)($this->folder);
    $says(null, [], [$sentence]);
    $says($this->folder, [], [$sentence]);

    $link->forceFill(['revoked_at' => now()])->save();
    $says($acme, [], [$sentence]);
});

it('names no project of somebody else in the move dialog', function () {
    $other = Fx::user(['name' => 'Omar Ali', 'email' => 'omar@example.test']);
    $theirs = Fx::client($other, 'Hidden name');
    ($this->link)($theirs);
    ($this->page)()->mountAction('moveProject')->setActionData(['parent_id' => $theirs->id])->assertMountedActionModalDontSee('Hidden name');
});
