<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Exceptions\ApiError;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Retranscriber;
use App\Services\TranscriptEditor;
use App\Services\TranscriptImprover;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/meeting_saves.php';

uses(InteractsWithDeviceApi::class);

/*
 * Two devices correct one line at the same moment, or an Improve finishes while a line is saved (docs/API.md "Editing
 * transcripts", `was`): the words a person saw are compared with the ones of now, under the lock of the transcript's row, and
 * never with those the request had read before it. So is the version that a suggested fix, Find and replace and Restore are
 * for. How to run it on a real server: LocksReadTheNewestRowTest.
 */

beforeEach(function () {
    saveForEverybody($this);
    Mail::fake();
    Queue::fake();
    $this->owner = Fx::user(['name' => 'Sample Owner', 'email' => 'owner@example.test']);
    $this->device = Fx::device($this->owner);
    $this->session = Fx::session($this->owner, $this->device);
    $this->id = Fx::transcript($this->session, 'The price is 4,000.')->id;
    // What an Improve has just finished: it becomes the recording's transcript next.
    $this->better = Transcript::query()->create(['capture_session_id' => $this->session->id, 'kind' => TranscriptKind::Alternate, 'provider' => 'soniox', 'status' => TranscriptStatus::Completed,
        'language' => 'en', 'text' => 'Me: The price is four thousand.', 'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 900, 'text' => 'The price is four thousand.']], 'completed_at' => now()])->id;
    $this->read = fn (?string $id = null): Transcript => Transcript::query()->findOrFail($id ?? $this->id);
    $this->says = fn (?string $id = null): string => (string) ($this->read)($id)->segments[0]['text'];
    /** One line saved over the words that a person saw there. */
    $this->saves = fn (string $text, string $was = 'The price is 4,000.'): Transcript => app(TranscriptEditor::class)->edit(($this->read)(), [0 => $text], was: [0 => $was]);
    $this->improves = fn (): bool => app(Retranscriber::class)->choose(($this->read)($this->better));
    $this->sends = fn (string $text, string $was = 'The price is 4,000.') => $this->asToken(Fx::token($this->device))
        ->patchJson("/api/transcripts/{$this->id}", ['edits' => [['index' => 0, 'text' => $text, 'was' => $was]]]);
    /** A suggested fix in the first version, and a line changed by hand there, so that Restore has something to do. */
    $this->offers = function (): void {
        ($this->read)()->forceFill(['meta' => ['suggestions' => [['line' => 0, 'from' => '4,000', 'to' => '5,000', 'reason' => 'price', 'status' => 'open']]]])->save();
        ($this->saves)('The price is 4,000 now.');
    };
    /** All that is stored of the first version, without its place among the versions. */
    $this->stored = fn (): array => [array_diff_key(($this->read)()->getRawOriginal(), ['kind' => true, 'updated_at' => true]), TranscriptRevision::query()->pluck('source')->all()];
    $this->presses = [
        'Accept' => fn () => app(ClientWorkspace::class)->decideFix(($this->read)(), 0, true),
        'Dismiss' => fn () => app(ClientWorkspace::class)->decideFix(($this->read)(), 0, false),
        'Find and replace' => fn () => app(TranscriptEditor::class)->replace(($this->read)(), '4,000', '5,000'),
        'Restore' => fn () => app(TranscriptEditor::class)->restoreOriginal(($this->read)()),
    ];
});

afterEach(fn () => putBackWhatWasThere($this));

it('finds a correction that was saved after the request had read the line', function () {
    $happened = meanwhile('/^select .* from transcripts where exists /', fn () => ($this->saves)('The price is 5,000.'));

    ($this->sends)('The price is 6,000.')->assertStatus(409)->assertJsonPath('code', 'line_changed')->assertJsonPath('transcript.segments.0.text', 'The price is 5,000.');
    expect($happened())->toBe(1)->and(($this->says)())->toBe('The price is 5,000.');
});

it('answers with the words of now when somebody else has just saved the same ones', function () {
    $happened = meanwhile('/^select .* from transcripts where exists /', fn () => ($this->saves)('The price is 5,000.'));

    ($this->sends)('The price is 5,000.')->assertOk()->assertJsonPath('segments.0.text', 'The price is 5,000.');
    expect($happened())->toBe(1)->and(TranscriptRevision::query()->where('source', TranscriptRevision::EDIT)->count())->toBe(1);
});

it('finds an Improve that finished after the request had read the line', function () {
    $happened = meanwhile('/^select .* from transcripts where exists /', fn () => ($this->improves)());

    ($this->sends)('The price is 6,000.')->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')->assertJsonPath('transcript.id', $this->better)
        ->assertJsonPath('transcript.segments.0.text', 'The price is four thousand.');
    expect($happened())->toBe(1)->and(($this->says)())->toBe('The price is 4,000.')->and(($this->says)($this->better))->toBe('The price is four thousand.');
});

it('finds "Use this version" between the two as well', function () {
    ($this->improves)();
    app(TranscriptImprover::class)->keepReplaced($this->session->fresh());
    [$this->id, $earlier] = [$this->better, $this->id];
    // Read anew: a model saves itself on the connection it came from.
    $happened = meanwhile('/^select .* from transcripts where exists /', fn () => app(TranscriptImprover::class)->useVersion(CaptureSession::query()->findOrFail($this->session->id), $earlier));

    ($this->sends)('The price is 6,000.', 'The price is four thousand.')->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')->assertJsonPath('transcript.id', $earlier);
    expect($happened())->toBe(1)->and(($this->says)())->toBe('The price is four thousand.');
});

it('finds an Improve that finished after the request had read the transcript, whatever was pressed', function (string $where, array $body) {
    ($this->offers)();
    $stored = ($this->stored)();
    $happened = meanwhile('/^select .* from transcripts where exists /', fn () => ($this->improves)());

    $this->asToken(Fx::token($this->device))->postJson("/api/transcripts/{$this->id}/{$where}", $body)->assertStatus(409)->assertJsonPath('code', 'transcript_replaced')
        ->assertJsonPath('transcript.id', $this->better)->assertJsonPath('transcript.segments.0.text', 'The price is four thousand.');
    expect($happened())->toBe(1)->and(($this->stored)())->toBe($stored)->and(($this->says)($this->better))->toBe('The price is four thousand.');
})->with([
    'Accept' => ['suggestions/0', ['accept' => true]],
    'Dismiss' => ['suggestions/0', ['accept' => false]],
    'Find and replace' => ['replace', ['find' => '4,000', 'replace' => '5,000']],
    'Restore' => ['restore', []],
]);

it('gives the website the better version when an Improve finishes after its page has read the transcript', function () {
    Filament::setCurrentPanel('app');
    $this->actingAs($this->owner, 'web');
    $page = Livewire::test(ViewCaptureSession::class, ['record' => $this->session->id]);
    $happened = meanwhile('/^select .* from transcripts where .*kind = /', fn () => ($this->improves)());

    $state = $page->call('saveSegment', 0, 'The price is 6,000.', 'The price is 4,000.', $this->id)->effects['returns'][0];
    expect($happened())->toBe(1)->and($state['clash'])->toBeTrue()->and($state['id'])->toBe($this->better)->and($state['segments'][0]['text'])->toBe('The price is four thousand.')
        ->and(($this->says)())->toBe('The price is 4,000.')->and(($this->says)($this->better))->toBe('The price is four thousand.');
});

it('changes nothing on the website either when an Improve finishes after its page has read the transcript, and says why beside the better version', function (?string $dialog, string $reason) {
    ($this->offers)();
    Filament::setCurrentPanel('app');
    $this->actingAs($this->owner, 'web');
    $page = Livewire::test(ViewCaptureSession::class, ['record' => $this->session->id]);
    if ($dialog !== null) {
        $page->mountAction($dialog);
        $dialog !== 'replace' ?: $page->fillForm(['find' => '4,000', 'replace' => '5,000']);
    }
    $stored = ($this->stored)();
    $happened = meanwhile('/^select .* from transcripts where .*kind = /', fn () => ($this->improves)());

    if ($dialog === null) {
        $state = $page->call('decideFix', 0, true, $this->id)->effects['returns'][0];
        expect($state['error'])->toBe($reason)->and($state['id'])->toBe($this->better)->and($state['segments'][0]['text'])->toBe('The price is four thousand.');
    } else {
        $page->callMountedAction()->assertNotified($reason)
            ->assertDispatched('el-transcript-updated', fn (string $event, array $state): bool => $state['id'] === $this->better && $state['segments'][0]['text'] === 'The price is four thousand.');
        // What was typed into Find and replace stays there, and the next press is for the version of now.
        $left = array_column($page->instance()->mountedActions, 'data', 'name');
        expect($left)->toBe($dialog === 'replace' ? ['replace' => ['find' => '4,000', 'replace' => '5,000', 'match_case' => false, 'whole_word' => true]] : []);
        $dialog !== 'replace' ?: $page->fillForm(['find' => 'four', 'replace' => 'five'])->callMountedAction()->assertNotified('Replaced 1 time');
    }
    expect($happened())->toBe(1)->and(($this->stored)())->toBe($dialog === 'replace' ? [$stored[0], [...$stored[1], 'original', 'replace']] : $stored)
        ->and(($this->says)($this->better))->toBe($dialog === 'replace' ? 'The price is five thousand.' : 'The price is four thousand.');
})->with([
    'Accept' => [null, 'That suggestion is no longer open.'],
    'Find and replace' => ['replace', 'This recording has a newer version of its text now. Nothing was changed.'],
    'Restore original' => ['history', 'This recording has a newer version of its text now. Nothing was changed.'],
]);

it('lets the second of two saves wait for the first one, and then find it', function () {
    $waits = null;
    $happened = meanwhile('/^select .* from transcripts .*for update/', function () use (&$waits): void {
        $waits = hasToWait(fn () => ($this->saves)('The price is 5,000.'));
    });
    ($this->saves)('The price is 6,000.');

    expect($happened())->toBe(1)->and($waits)->toBeTrue()
        ->and(fn () => ($this->saves)('The price is 5,000.'))->toThrow(fn (ApiError $e) => expect($e->apiCode())->toBe('line_changed'))
        ->and(($this->says)())->toBe('The price is 6,000.');
})->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('lets an Improve wait for a save that came first: the words are in the version it keeps', function () {
    $waits = null;
    $happened = meanwhile('/^select .* from transcripts .*for update/', function () use (&$waits): void {
        $waits = hasToWait($this->improves);
    });
    ($this->saves)('The price is 6,000.');
    expect($happened())->toBe(1)->and($waits)->toBeTrue();
    ($this->improves)();

    expect(($this->says)())->toBe('The price is 6,000.')
        ->and(($this->read)()->kind)->toBe(TranscriptKind::Alternate)->and(($this->says)($this->better))->toBe('The price is four thousand.');
})->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('lets a save wait for an Improve that is changing the versions, and then find the new one', function () {
    $waits = null;
    $happened = meanwhile('/^update transcripts set kind/', function () use (&$waits): void {
        $waits = hasToWait(fn () => ($this->saves)('The price is 6,000.'));
    });
    ($this->improves)();

    expect($happened())->toBe(1)->and($waits)->toBeTrue()
        ->and(fn () => ($this->saves)('The price is 6,000.'))->toThrow(fn (ApiError $e) => expect($e->apiCode())->toBe('transcript_replaced'))
        ->and(($this->says)())->toBe('The price is 4,000.');
})->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('lets every other press wait for an Improve that is changing the versions, and then find the new one', function (string $press) {
    ($this->offers)();
    $stored = ($this->stored)();
    $waits = null;
    $happened = meanwhile('/^update transcripts set kind/', function () use (&$waits, $press): void {
        $waits = hasToWait($this->presses[$press]);
    });
    ($this->improves)();

    expect($happened())->toBe(1)->and($waits)->toBeTrue()
        ->and($this->presses[$press])->toThrow(fn (ApiError $e) => expect($e->apiCode())->toBe('transcript_replaced')->and($e->extra()['transcript']->id)->toBe($this->better))
        ->and(($this->stored)())->toBe($stored);
})->with(['Accept', 'Dismiss', 'Find and replace', 'Restore'])->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');

it('lets an Improve wait for a press that came first: what it changed is in the version it keeps', function (string $press, string $says) {
    ($this->offers)();
    $waits = null;
    $happened = meanwhile('/^select .* from transcripts .*for update/', function () use (&$waits): void {
        $waits = hasToWait($this->improves);
    });
    ($this->presses[$press])();
    // Before the Improve comes again: its own locks are not the ones meant here.
    expect($happened())->toBe(1)->and($waits)->toBeTrue();
    ($this->improves)();

    expect(($this->says)())->toBe($says)->and(($this->read)()->kind)->toBe(TranscriptKind::Alternate);
})->with([
    'Accept' => ['Accept', 'The price is 5,000 now.'],
    'Dismiss' => ['Dismiss', 'The price is 4,000 now.'],
    'Find and replace' => ['Find and replace', 'The price is 5,000 now.'],
    'Restore' => ['Restore', 'The price is 4,000.'],
])->skip(fn () => ! locksRows(), 'Only MariaDB and MySQL lock rows.');
