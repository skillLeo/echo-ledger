<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Pages\Live;
use App\Filament\Pages\LiveAssist\AssistPrepPage;
use App\Filament\Support\SettingsContext;
use App\Models\AssistPrep;
use App\Models\User;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\Workspaces;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Call Assistant's part of the Assistant page, as the apps' Hub (bugs/PARITY.md section 2): how it works, three equal
 * choices that each open Get ready, and More types, in the parity world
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

it('gives a read-only console no choices', function () {
    $workspace = Workspace::query()->findOrFail($this->owner->current_workspace_id);
    $viewer = Fx::user(['name' => 'Omar Viewer']);
    app(Workspaces::class)->addMember($workspace, $viewer, WorkspaceRole::Member);
    $viewer->forceFill(['current_workspace_id' => $workspace->id])->save();

    $html = hubPage($this, $viewer);
    expect($html)->toContain('data-assist-hub')->toContain('Job interview')
        ->not->toContain('wire:click="getReady(')->not->toContain('More types:');

    $this->actingAs($viewer->fresh(), 'web');
    Livewire::test(Live::class)->call('getReady', 'interview')->assertForbidden();
    expect(AssistPrep::query()->where('user_id', $viewer->id)->exists())->toBeFalse();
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
        'A first talk with someone who may hire you.', 'Any other call you want help with.', 'More types:', 'In the phone and computer apps', 'Get the apps'] as $key) {
        expect(__($key, [], 'ur'))->not->toBe($key, $key);
    }
});
