<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Pages\Live;
use App\Filament\Pages\LiveAssist\AssistPrepPage;
use App\Filament\Support\SettingsContext;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\User;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\Workspaces;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Call Assistant's part of the Assistant page, as the apps' Hub (bugs/PARITY.md section 2): how it works, three equal
 * choices that each open Get ready, More types, Coming up and Past sessions, in the parity world
 * (tests/Feature/V2/Support/parity_world.php, Call Assistant on for everyone).
 */

require_once __DIR__.'/Support/parity_world.php';

beforeEach(function () {
    [$this->owner] = webParityWorld();
    webParityDesign(true);
});

function hubPage(object $test, ?User $user = null): string
{
    app('auth')->forgetGuards();
    SettingsContext::forget();

    return (string) $test->actingAs(($user ?? $test->owner)->fresh(), 'web')->get('/app/live')->assertOk()->getContent();
}

/** A prep of [$user]'s, with [$fields] over a plain draft interview. */
function hubPrep(User $user, array $fields = []): AssistPrep
{
    return AssistPrep::query()->create(['workspace_id' => $user->current_workspace_id, 'user_id' => $user->id, 'meeting_type' => 'interview',
        'hint_level' => 'natural', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft', ...$fields]);
}

/** The text of the rows of a hub list (data-hub-coming or data-hub-past), each "title | meta | end". */
function hubRows(string $html, string $list): array
{
    $doc = new DOMDocument;
    @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
    $xp = new DOMXPath($doc);
    $text = fn (?DOMNode $n): string => $n === null ? '' : trim((string) preg_replace('/\s+/u', ' ', $n->textContent));

    return array_map(fn (DOMElement $li): string => implode(' | ', array_filter([
        $text($xp->query('.//*[contains(@class, "v2-row-title")]', $li)->item(0)),
        $text($xp->query('.//*[contains(@class, "v2-row-meta")]', $li)->item(0)),
        $text($xp->query('.//*[contains(@class, "v2-row-value")]', $li)->item(0)),
    ])), iterator_to_array($xp->query('//*[@data-hub-'.$list.']//li')));
}

it('shows how it works, three equal choices, Practice said to be in the apps, and More types', function () {
    $html = hubPage($this);
    expect($html)->toContain('data-assist-hub')
        ->toContain('Get ready for an interview or a client call. Get help while you talk, on a private card hidden from screen share.')
        ->toContain('data-hub-how')->toContain('Tell it about the call.')->toContain("localStorage.setItem('el-assist-how-seen', '1')");
    foreach (['client' => 'Client or boss meeting', 'interview' => 'Job interview'] as $key => $name) {
        expect($html)->toMatch('~<button type="button" class="v2-hub-choice" data-kind="'.$key.'"[^>]*wire:click="getReady\(\''.$key.'\'\)"~')->toContain($name);
    }
    expect($html)->toMatch('~<div class="v2-hub-choice is-off" data-kind="practice" aria-disabled="true">~')->toContain('A mock interview, out loud. No call is recorded.')
        ->toMatch('~data-kind="practice".*?In the phone and computer apps <a class="v2-link" href="[^"]*/app/get-the-apps">Get the apps</a>~s')
        ->toContain('More types:')->toMatch('~data-kind="new_client"[^>]*>Prospective client</button>~')->toMatch('~data-kind="general"[^>]*>Other meeting</button>~')
        // The page's other rows stay: the sessions and the preps.
        ->toContain('/app/live-assist/sessions')->toContain('/app/live-assist/preps');
});

it('opens Get ready on a draft of the kind chosen, and chosen again, on that same empty draft', function () {
    $this->actingAs($this->owner->fresh(), 'web');
    $page = Livewire::test(Live::class)->call('getReady', 'interview');
    $prep = AssistPrep::query()->where('user_id', $this->owner->id)->sole();
    $page->assertRedirect(AssistPrepPage::getUrl(['prep' => $prep->id]));
    expect($prep->meeting_type)->toBe('interview')->and($prep->status)->toBe('draft');

    Livewire::test(Live::class)->call('getReady', 'interview')->assertRedirect(AssistPrepPage::getUrl(['prep' => $prep->id]));
    Livewire::test(Live::class)->call('getReady', 'client');
    Livewire::test(Live::class)->call('getReady', 'new_client');
    expect(AssistPrep::query()->where('user_id', $this->owner->id)->orderBy('created_at')->pluck('meeting_type')->all())
        ->toBe(['interview', 'existing_client', 'new_client']);

    // A draft with something in it is not taken over: choosing its kind starts another.
    $prep->forceFill(['title' => 'Interview at Acme'])->save();
    Livewire::test(Live::class)->call('getReady', 'interview');
    expect(AssistPrep::query()->where('user_id', $this->owner->id)->where('meeting_type', 'interview')->count())->toBe(2);

    Livewire::test(Live::class)->call('getReady', 'practice')->assertForbidden();
    Livewire::test(Live::class)->call('getReady', 'nonsense')->assertForbidden();
});

it('lists Coming up as the apps do: waiting, scheduled soonest first, then drafts with something in them, newest first', function () {
    $mate = User::query()->where('email', 'sana@qureshi-textiles.example')->firstOrFail();
    hubPrep($this->owner, ['title' => 'Interview at Acme', 'counterpart' => 'Sara Khan', 'status' => 'scheduled', 'scheduled_at' => Carbon::parse('2026-11-20 10:00')]);
    hubPrep($this->owner, ['meeting_type' => 'existing_client', 'counterpart' => 'Bilal', 'status' => 'scheduled', 'scheduled_at' => Carbon::parse('2026-11-18 15:00')]);
    hubPrep($this->owner, ['title' => 'Supplier call', 'meeting_type' => 'general', 'status' => 'armed', 'armed_until' => now()->addHour()]);
    hubPrep($this->owner, ['title' => 'Gone by', 'status' => 'armed', 'armed_until' => now()->subMinute()]);
    hubPrep($this->owner, ['title' => 'Called off', 'status' => 'cancelled']);
    hubPrep($this->owner, ['meeting_type' => 'new_client']);
    $withFile = hubPrep($this->owner, ['meeting_type' => 'new_client']);
    AssistPrepItem::query()->create(['assist_prep_id' => $withFile->id, 'workspace_id' => $withFile->workspace_id, 'user_id' => $this->owner->id,
        'section' => 'about_them', 'kind' => 'file', 'name' => 'Brief.pdf', 'status' => 'ready', 'position' => 0]);
    $withFile->forceFill(['updated_at' => now()->addMinute()])->saveQuietly();
    hubPrep($this->owner, ['company' => 'Acme']);
    hubPrep($this->owner, ['title' => 'Last week', 'status' => 'done']);
    hubPrep($mate, ['title' => 'Not yours', 'status' => 'scheduled', 'scheduled_at' => Carbon::parse('2026-11-18 09:00')]);

    $html = hubPage($this);
    $coming = hubRows($html, 'coming');
    expect($coming)->toHaveCount(5)
        ->and($coming[0])->toBe('Supplier call | Other meeting | Ready')
        ->and($coming[1])->toStartWith('Client or boss meeting | Bilal · ')->toEndWith(' | Continue')
        ->and($coming[2])->toStartWith('Interview at Acme | Job interview · Sara Khan · ')
        ->and($coming[3])->toBe('Prospective client | Brief.pdf | Continue')
        ->and($coming[4])->toStartWith('Job interview | Saved ')
        ->and(hubRows($html, 'past'))->toBe(['Last week | Job interview'])
        ->and($html)->not->toContain('Not yours')->not->toContain('Gone by')->not->toContain('Called off');
});

it('deletes a coming session after asking, the person\'s own only', function () {
    $mine = hubPrep($this->owner, ['title' => 'Interview at Acme', 'status' => 'scheduled', 'scheduled_at' => now()->addDay()]);
    $theirs = hubPrep(User::query()->where('email', 'sana@qureshi-textiles.example')->firstOrFail(), ['title' => 'Theirs', 'status' => 'scheduled', 'scheduled_at' => now()->addDay()]);
    expect(hubPage($this))->toContain('data-delete-prep="'.$mine->id.'"')->toContain('aria-label="Delete Interview at Acme"');

    $this->actingAs($this->owner->fresh(), 'web');
    Livewire::test(Live::class)->mountAction('deletePrep', ['id' => $mine->id])
        ->assertMountedActionModalSee(['Delete this session?', 'Its notes, files and voice notes are deleted. Your project files and saved CVs stay. Sessions started from it keep their reports.'])
        ->callMountedAction()->assertNotified('Session deleted');
    Livewire::test(Live::class)->mountAction('deletePrep', ['id' => $theirs->id])->callMountedAction();
    expect(AssistPrep::query()->whereKey($mine->id)->exists())->toBeFalse()
        ->and(AssistPrep::query()->withoutGlobalScopes()->whereKey($theirs->id)->exists())->toBeTrue();
});

it('gives a read-only console the lists and why it has no choices, but no choices, how it works or Delete', function () {
    $workspace = Workspace::query()->findOrFail($this->owner->current_workspace_id);
    $viewer = Fx::user(['name' => 'Omar Viewer']);
    app(Workspaces::class)->addMember($workspace, $viewer, WorkspaceRole::Member);
    $viewer->forceFill(['current_workspace_id' => $workspace->id])->save();
    $prep = hubPrep($viewer->fresh(), ['title' => 'Omar interview', 'status' => 'scheduled', 'scheduled_at' => now()->addDay()]);

    $html = hubPage($this, $viewer);
    expect($html)->toContain('data-assist-hub')->toContain('Omar interview')
        ->not->toContain('wire:click="getReady(')->not->toContain('More types:')->not->toContain('data-delete-prep')
        ->toContain('Your role in this workspace can&#039;t prepare calls.')->not->toContain('v2-hub-choice')->not->toContain('data-hub-how');

    $this->actingAs($viewer->fresh(), 'web');
    Livewire::test(Live::class)->call('getReady', 'interview')->assertForbidden();
    Livewire::test(Live::class)->assertActionHidden('deletePrep');
    expect(AssistPrep::query()->where('user_id', $viewer->id)->pluck('id')->all())->toBe([$prep->id]);
});

it('shows no hub where Call Assistant is off', function () {
    app(InterfaceFlags::class)->set('live_assist', false, 0, [], [], 'off');
    expect(hubPage($this))->not->toContain('data-assist-hub');
    $this->actingAs($this->owner->fresh(), 'web');
    Livewire::test(Live::class)->call('getReady', 'interview')->assertForbidden();
});

it('says the hub in Urdu', function () {
    foreach (['Get ready for an interview or a client call. Get help while you talk, on a private card hidden from screen share.', 'How Call Assistant works',
        'How Live Assist works', 'Tell it about the call.', 'Get ready.', 'Start the call. It listens and helps.', 'OK', 'What kind of call?',
        'Applying for a job. Uses the job post and your CV.', 'A meeting about your work. Starts with your update.', 'A mock interview, out loud. No call is recorded.',
        'A first talk with someone who may hire you.', 'Any other call you want help with.', 'More types:', 'Coming up', 'Past sessions',
        'Its notes, files and voice notes are deleted. Your project files and saved CVs stay. Sessions started from it keep their reports.',
        'Delete :name', 'Saved :date', 'In the phone and computer apps', 'Get the apps', 'Delete this session?', 'Session deleted',
        'Your role in this workspace can\'t prepare calls.'] as $key) {
        expect(__($key, [], 'ur'))->not->toBe($key, $key);
    }
});
