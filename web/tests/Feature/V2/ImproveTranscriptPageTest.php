<?php

declare(strict_types=1);

use App\Enums\RetranscribeStatus;
use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\WorkspaceRole;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Models\CaptureSession;
use App\Models\RetranscribeJob;
use App\Models\Transcript;
use App\Models\User;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\TranscriptImprover;
use App\Services\TranscriptStore;
use App\Services\Workspaces\Workspaces;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\Data\Segment;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * Improve transcript on the new recording page (RTX-01, bugs/PARITY.md section 2), as the apps': the one line over the
 * transcript (a quick transcript offers Improve; Improving… N% with Cancel; Better transcript ready; or that it failed,
 * why, and Try again or the Groq key), and More › Re-transcribe… with Language, Speakers where the engine tells them
 * apart, and the plan minutes. Through TranscriptImprover, as the apps' API. The classic page keeps its backup-engine
 * banner and Re-transcribe as….
 */

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Filament::setCurrentPanel('app');
    Queue::fake();
    foreach (['groq', 'assemblyai', 'elevenlabs'] as $engine) {
        app(CredentialVault::class)->put($engine, 'api_key', $engine.'_test_key_1234567890');
    }
    elevenLabsHearsCustomers();
    $this->owner = Fx::user();
    $this->call = improvePageCall($this->owner);
});

/** A call with its audio and a finished English transcript; [$backup]: a backup engine wrote it (a quick transcript). */
function improvePageCall(User $owner, bool $backup = true): CaptureSession
{
    $call = Fx::session($owner, Fx::device($owner), ['title' => 'Payment terms', 'language' => 'en', 'status' => 'completed', 'duration_ms' => 150_000]);
    Fx::readyRecording($call, 'audio of the call');
    Transcript::query()->create([
        'capture_session_id' => $call->id, 'kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed,
        'language' => 'en', 'text' => 'Me: The proforma is ready.', 'completed_at' => now()->subHour(),
        'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'The proforma is ready.']],
        'meta' => $backup ? ['route' => ['used' => 'assemblyai', 'wanted' => 'groq', 'fallback' => true, 'backup' => true, 'backup_reason' => 'waited',
            'tried' => [['engine' => 'groq', 'code' => 'provider_rejected', 'transient' => 'rate_limited', 'at' => now()->toAtomString()]]]] : null,
    ]);

    return $call->fresh();
}

function improveDesign(bool $v2): void
{
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, $v2, 0, [], [], $v2 ? 'everyone' : 'off');
    }
}

/** The recording page's HTML for [$person], new design on or off, in [$language]. */
function improvePage(object $test, ?User $person = null, ?CaptureSession $call = null, bool $v2 = true, string $language = 'en'): string
{
    improveDesign($v2);
    $person ??= $test->owner;
    $person->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    $test->actingAs($person->fresh(), 'web');
    app()->setLocale($language);

    return (string) $test->get(CaptureSessionResource::getUrl('view', ['record' => $call ?? $test->call]))->assertOk()->getContent();
}

function improvePageComponent(object $test, ?CaptureSession $call = null): mixed
{
    improveDesign(true);
    $test->actingAs($test->owner->fresh(), 'web');

    return Livewire::test(ViewCaptureSession::class, ['record' => ($call ?? $test->call)->id]);
}

/** The run of [$job] finishes, as its engine's answer arrives. */
function improvePageFinish(RetranscribeJob $job): void
{
    $run = Transcript::query()->findOrFail($job->transcript_id);
    $run->update(['status' => TranscriptStatus::Processing]);
    app(TranscriptStore::class)->complete($run, new NormalizedTranscript('Me: The proforma is ready today.', [new Segment(1, 'Me', 0, 1000, 'The proforma is ready today.')], 'en'));
}

it('offers Improve over a quick transcript, and Improve starts the apps\' job in the language and speakers picked', function () {
    $html = improvePage($this);
    expect($html)->toContain('data-improve="quick"')->toContain('This is a quick transcript. Make a better one?')
        ->toContain('class="v2-btn v2-btn-secondary" wire:click="mountAction(\'improve\')"')
        // The new page says it once: the line, not the classic banner too.
        ->not->toContain('Backup engine — Re-transcribe?');

    improvePageComponent($this)
        ->mountAction('improve')
        // The recording's own language first; Auto says which languages it hears.
        ->assertActionDataSet(['language' => 'en', 'speakers' => 'auto'])
        ->assertMountedActionModalSee('Improve transcript')
        ->setActionData(['language' => '', 'speakers' => 'auto'])
        ->assertMountedActionModalSee('Urdu, English, Roman Urdu, Arabic or mixed')
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertSet('improveWatched', true)
        ->assertSet('improveActed', true);

    $job = RetranscribeJob::query()->where('capture_session_id', $this->call->id)->sole();
    expect($job->status)->toBe(RetranscribeStatus::Waiting)
        ->and($job->language)->toBeNull()
        ->and($job->speakers)->toBeNull()
        ->and($job->user_id)->toBe($this->owner->id);
});

it('asks for Speakers only on one channel by an engine that tells them apart, and says the plan minutes', function () {
    // A call's two channels already tell its sides apart.
    improvePageComponent($this)->mountAction('improve')->assertMountedActionModalDontSee('3 or more');

    // One channel, by an engine that tells speakers apart (Groq Whisper does not).
    app(CredentialVault::class)->forget('groq', 'api_key');
    $this->call->recordings()->update(['channels' => 1]);
    $offer = app(TranscriptImprover::class)->overview($this->call->fresh());
    expect($offer['speakers_supported'])->toBeTrue();

    expect($offer['estimate_minutes'])->toBe(3);

    improvePageComponent($this)->mountAction('improve')->assertMountedActionModalSee(['Speakers', 'Auto', '3 or more', 'Uses about 3 min of your plan.'])
        ->setActionData(['language' => 'ur', 'speakers' => '3'])->callMountedAction()->assertHasNoActionErrors();

    expect(RetranscribeJob::query()->where('capture_session_id', $this->call->id)->sole())
        ->language->toBe('ur')->speakers->toBe(3);
});

it('warns before English only on a recording with Urdu in it', function () {
    Transcript::query()->where('capture_session_id', $this->call->id)->update(['language' => 'ur', 'text' => 'Me: میں کل invoice بھیجوں گا']);

    improvePageComponent($this)->mountAction('improve')->setActionData(['language' => 'en'])
        ->assertMountedActionModalSee('English only would translate the Urdu in this recording into English.');
});

it('shows how far a run is with Cancel, and Cancel stops it and keeps the transcript', function () {
    improvePageComponent($this)->callAction('improve', data: ['language' => '', 'speakers' => 'auto']);
    $job = RetranscribeJob::query()->where('capture_session_id', $this->call->id)->sole();
    $job->update(['status' => RetranscribeStatus::Running, 'progress' => 42]);
    $before = $this->call->fresh()->finalTranscript->id;

    $html = improvePage($this);
    expect($html)->toContain('data-improve="running"')->toContain('Improving transcript… 42%')
        ->toContain('wire:poll.3s="refreshImprove"')->toContain('data-improve-cancel');

    improvePageComponent($this)->call('cancelImprove')->assertSet('improveStopped', true)->assertSet('improveCancelFailed', false);

    expect($job->fresh()->status)->toBe(RetranscribeStatus::Cancelled)
        ->and($this->call->fresh()->finalTranscript->id)->toBe($before)
        // The quick transcript is still the one: the line offers Improve again.
        ->and(improvePage($this))->toContain('data-improve="quick"');
});

it('has no Cancel while the run is the recording\'s only transcript', function () {
    $job = RetranscribeJob::query()->create(['capture_session_id' => $this->call->id, 'user_id' => $this->owner->id,
        'transcript_id' => $this->call->finalTranscript->id, 'previous_transcript_id' => null, 'status' => RetranscribeStatus::Running,
        'progress' => 10, 'started_at' => now()]);
    Transcript::query()->whereKey($job->transcript_id)->update(['status' => TranscriptStatus::Processing]);

    expect(improvePage($this))->toContain('data-improve="running"')->not->toContain('data-improve-cancel');
});

it('says Better transcript ready over the better transcript, and nothing over the one it replaced', function () {
    improvePageComponent($this)->callAction('improve', data: ['language' => '', 'speakers' => 'auto']);
    $job = RetranscribeJob::query()->where('capture_session_id', $this->call->id)->sole();
    $quick = $this->call->finalTranscript->id;
    improvePageFinish($job);

    expect($job->fresh()->status)->toBe(RetranscribeStatus::Done)
        ->and(improvePage($this))->toContain('data-improve="done"')->toContain('Better transcript ready');

    // The page that saw it run tells the player the better transcript once it has ended.
    improvePageComponent($this)->call('refreshImprove')->assertDispatched('el-transcript-updated');

    app(TranscriptImprover::class)->useVersion($this->call->fresh(), $quick);
    expect(improvePage($this))->not->toContain('data-improve=');

    // Long after, the line has gone (the page did not see it run).
    app(TranscriptImprover::class)->useVersion($this->call->fresh(), $job->transcript_id);
    $this->travel(11)->minutes();
    expect(improvePage($this))->not->toContain('data-improve=');
});

it('says a failed run failed and why, with Try again in the same language and speakers', function () {
    improvePageComponent($this)->callAction('improve', data: ['language' => 'ur', 'speakers' => 'auto']);
    $job = RetranscribeJob::query()->where('capture_session_id', $this->call->id)->sole();
    app(TranscriptStore::class)->failWith(Transcript::query()->findOrFail($job->transcript_id), TranscriptErrorCode::ProviderUnreachable);
    expect($job->fresh()->status)->toBe(RetranscribeStatus::Failed);

    $html = improvePage($this);
    expect($html)->toContain('data-improve="failed"')->toContain('Couldn&#039;t improve the transcript. Your current transcript is safe.')
        ->toContain(e(TranscriptErrorCode::plainWords(TranscriptErrorCode::ProviderUnreachable)))->toContain('data-improve-retry')
        ->not->toContain('ProviderUnreachable');

    improvePageComponent($this)->call('retryImprove')->assertSet('improveRefusal', null);
    $again = RetranscribeJob::query()->where('capture_session_id', $this->call->id)->latest('id')->first();
    expect($again->id)->not->toBe($job->id)->and($again->language)->toBe('ur')->and($again->status)->toBe(RetranscribeStatus::Waiting);
});

it('sends a failure another try cannot fix to the Groq key instead of Try again', function (string $code, string $words) {
    improvePageComponent($this)->callAction('improve', data: ['language' => '', 'speakers' => 'auto']);
    $job = RetranscribeJob::query()->where('capture_session_id', $this->call->id)->sole();
    app(TranscriptStore::class)->failWith(Transcript::query()->findOrFail($job->transcript_id), TranscriptErrorCode::from($code));
    expect($job->fresh())->status->toBe(RetranscribeStatus::Failed)->error_code->toBe($code);

    $html = improvePage($this);
    expect($html)->toContain('data-improve="failed"')->toContain($words)->not->toContain('data-improve-retry')
        ->toContain('/app/settings/transcription-key');

    // A day later the failure is no longer news.
    $this->travel(25)->hours();
    expect(improvePage($this))->not->toContain('data-improve="failed"');
})->with([
    'no key yet' => ['needs_transcription_key', 'Add my Groq key'],
    'key refused' => ['own_key_rejected', 'Check my Groq key'],
]);

it('says why a start was refused while another change is being made', function () {
    $lock = Cache::lock('retranscribe:'.$this->call->id, 30);
    $lock->get();
    $wait = TranscriptImprover::$lockWaitSeconds;
    TranscriptImprover::$lockWaitSeconds = 0;
    try {
        improvePageComponent($this)->callAction('improve', data: ['language' => '', 'speakers' => 'auto'])->assertSet('improveRefusal', 'busy');
    } finally {
        TranscriptImprover::$lockWaitSeconds = $wait;
        $lock->release();
    }
    expect(RetranscribeJob::query()->where('capture_session_id', $this->call->id)->exists())->toBeFalse();
});

it('stops starting after 30 tries a minute, as the apps\' API does', function () {
    for ($i = 0; $i < 30; $i++) {
        RateLimiter::hit('improve:'.$this->owner->id, 60);
    }

    improvePageComponent($this)->callAction('improve', data: ['language' => '', 'speakers' => 'auto'])->assertSet('improveRefusal', 'rate_limited')
        ->assertSee('Too many tries. Wait a minute, then try again.');
    expect(RetranscribeJob::query()->where('capture_session_id', $this->call->id)->exists())->toBeFalse();
});

it('says when a recording was improved as often as a day allows', function () {
    foreach (range(1, 3) as $_) {
        RetranscribeJob::query()->create(['capture_session_id' => $this->call->id, 'user_id' => $this->owner->id, 'status' => 'cancelled', 'progress' => 0, 'started_at' => now()->subHour(), 'finished_at' => now()->subHour()]);
    }

    improvePageComponent($this)->callAction('improve', data: ['language' => '', 'speakers' => 'auto'])->assertSet('improveRefusal', 'improved_often')
        ->assertSee('You can improve a recording 3 times a day. Try again tomorrow.')->assertDontSee('data-improve-retry', false);
    expect(RetranscribeJob::query()->where('capture_session_id', $this->call->id)->count())->toBe(3);
});

it('offers nothing in a read-only console, or for a recording without its audio', function () {
    $workspace = Workspace::query()->findOrFail($this->owner->current_workspace_id);
    $member = Fx::user();
    app(Workspaces::class)->addMember($workspace, $member, WorkspaceRole::Member);
    $member->forceFill(['current_workspace_id' => $workspace->id])->save();
    $theirs = improvePageCall($member->fresh());

    expect(improvePage($this, $member->fresh(), $theirs))->not->toContain('data-improve=')->not->toContain('mountAction(\'improve\'');

    $this->call->recordings()->update(['upload_status' => 'failed']);
    expect(improvePage($this))->not->toContain('data-improve=')->not->toContain('mountAction(\'improve\'');
    improvePageComponent($this)->assertActionHidden('improve')->assertActionHidden('versions');
});

it('puts Re-transcribe… in the new page\'s More, and keeps the classic page\'s banner and Re-transcribe as…', function () {
    expect(improvePage($this))->toContain('mountAction(\'improve\', {}')->toContain('Re-transcribe…')->not->toContain('mountAction(\'retranscribe_as\'');

    $classic = improvePage($this, v2: false);
    expect($classic)->toContain('Backup engine — Re-transcribe?')->toContain('mountAction(\'retranscribe_as\'')
        ->not->toContain('data-improve=')->not->toContain('mountAction(\'improve\'')->not->toContain('mountAction(\'versions\'');
});

it('says the line in Urdu', function () {
    expect(improvePage($this, language: 'ur'))->toContain('data-improve="quick"')
        ->toContain(e(__('This is a quick transcript. Make a better one?', [], 'ur')))->not->toContain('This is a quick transcript.');
});

it('opens Improve\'s sheet from the new page\'s language chip, as the apps\' chip, and Re-transcribe as… from the classic one', function () {
    $chip = '<button type="button" class="el-chip" wire:click="mountAction(\'improve\')" aria-label="Language: English.';
    expect(improvePage($this))->toContain($chip);
    improvePageComponent($this)->mountAction('improve')->assertActionMounted('improve');

    expect(improvePage($this, v2: false))->toContain('<button type="button" class="el-chip" wire:click="mountAction(\'retranscribe_as\')" aria-label="Language: English.');

    // While a run waits or runs the chip only says the language: one at a time, and More has no Re-transcribe… either.
    improvePageComponent($this)->callAction('improve', data: ['language' => '', 'speakers' => 'auto']);
    expect(improvePage($this))->not->toContain($chip)->not->toContain('mountAction(\'improve\', {}');
    improvePageComponent($this)->assertActionHidden('improve');
});

it('lists the versions once an Improve replaced the transcript, and Use this version makes the earlier one the transcript again', function () {
    $quick = $this->call->finalTranscript->id;
    improvePageComponent($this)->assertActionHidden('versions');

    improvePageComponent($this)->callAction('improve', data: ['language' => '', 'speakers' => 'auto']);
    $job = RetranscribeJob::query()->where('capture_session_id', $this->call->id)->sole();
    improvePageFinish($job);
    expect($this->call->fresh()->finalTranscript->id)->toBe($job->transcript_id);

    expect(improvePage($this))->toContain('mountAction(\'versions\', {}')->toContain('Versions');

    improvePageComponent($this)
        ->mountAction('versions')
        ->assertMountedActionModalSee(['Versions', 'Current', 'Use this version', 'Kept until'])
        ->assertMountedActionModalSeeHtml('data-use-version="'.$quick.'"')
        // The current one has no button.
        ->assertMountedActionModalDontSeeHtml('data-use-version="'.$job->transcript_id.'"')
        ->call('useTranscriptVersion', $quick)
        ->assertSet('versionProblem', null)
        ->assertActionNotMounted('versions')
        ->assertDispatched('el-transcript-updated');

    expect($this->call->fresh()->finalTranscript->id)->toBe($quick)
        // The better one is now the earlier version: it can be used again.
        ->and(collect(app(TranscriptImprover::class)->versions($this->call->fresh()))->firstWhere('transcript_id', $job->transcript_id)['current'])->toBeFalse();
});

it('says why a version could not be used, and leaves the transcript as it is', function () {
    improvePageComponent($this)->callAction('improve', data: ['language' => '', 'speakers' => 'auto']);
    $first = RetranscribeJob::query()->where('capture_session_id', $this->call->id)->sole();
    improvePageFinish($first);
    $quick = $first->previous_transcript_id;
    $current = $this->call->fresh()->finalTranscript->id;

    // Its days ran out while the dialog was open: it says so, and that none is left, until it is closed.
    $page = improvePageComponent($this)->mountAction('versions');
    $earlier = Transcript::query()->findOrFail($quick);
    $earlier->forceFill(['meta' => [...($earlier->meta ?? []), 'kept_until' => now()->subMinute()->toAtomString()]])->save();
    $page->call('useTranscriptVersion', $quick)
        ->assertSet('versionProblem', 'gone')->assertActionMounted('versions')
        ->assertMountedActionModalSee(['Couldn\'t switch to this version.', 'That version is no longer kept.', 'There are no earlier versions.']);
    $page->call('unmountAction')->assertActionHidden('versions');
    $earlier->forceFill(['meta' => [...$earlier->meta, 'kept_until' => now()->addDay()->toAtomString()]])->save();

    // While another Improve runs: Re-transcribe… waits (the line has Cancel), and a switch says why.
    RateLimiter::clear('improve:'.$this->owner->id);
    improvePageComponent($this)->callAction('improve', data: ['language' => '', 'speakers' => 'auto']);
    improvePageComponent($this)->assertActionHidden('improve')->assertActionVisible('versions')
        ->mountAction('versions')->call('useTranscriptVersion', $quick)
        ->assertSet('versionProblem', 'busy')
        ->assertMountedActionModalSee('Another change to this recording is still being made. Try again in a moment.');

    expect($this->call->fresh()->finalTranscript->id)->toBe($current);
});

it('puts Versions in Urdu', function () {
    improvePageComponent($this)->callAction('improve', data: ['language' => '', 'speakers' => 'auto']);
    improvePageFinish(RetranscribeJob::query()->where('capture_session_id', $this->call->id)->sole());

    expect(improvePage($this, language: 'ur'))->toContain('mountAction(\'versions\', {}')->toContain(__('Versions', [], 'ur'))
        ->and(__('Versions', [], 'ur'))->not->toBe('Versions');

    // The dialog too, the language's name included.
    improvePageComponent($this)->mountAction('versions')
        ->assertMountedActionModalSee([__('English', [], 'ur'), __('Current', [], 'ur'), __('Use this version', [], 'ur')])
        ->assertMountedActionModalDontSee('English');
});
