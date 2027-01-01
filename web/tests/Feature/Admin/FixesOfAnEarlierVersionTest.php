<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Infolists\TranscriptPlayerEntry;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Services\InterfaceFlags;
use App\Services\Retranscriber;
use App\Services\TranscriptEditor;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
 * A recording's page that is open while an Improve makes another version its transcript still shows the version before, with its
 * suggested fixes. Each version counts its own from 0: Accept there must not take the fix with that number in the new one,
 * which nobody has seen. Nor do Find and replace and Restore change the new one before its words are on the page.
 */
beforeEach(function () {
    Queue::fake();
    Filament::setCurrentPanel('app');
    $fix = fn (string $from, string $to): array => ['suggestions' => [['line' => 0, 'from' => $from, 'to' => $to, 'reason' => 'name', 'status' => 'open']]];
    $this->session = $this->sessionWithTranscript($this->signInAsAdmin(['name' => 'Sam Admin']), [
        ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 2_000, 'text' => 'Hello acme limited, the price is four thousand.'],
    ], ['title' => 'Acme kickoff'], transcript: ['meta' => $fix('acme limited', 'Acme Ltd')]);
    $this->old = $this->session->finalTranscript;
    $this->page = $this->panelComponent(ViewCaptureSession::class, ['record' => $this->session->id]);
    $this->shown = TranscriptPlayerEntry::payload($this->session->fresh());
    $this->improve = function () use ($fix): Transcript {
        $better = Transcript::query()->create(['capture_session_id' => $this->session->id, 'kind' => TranscriptKind::Alternate, 'provider' => 'soniox', 'status' => TranscriptStatus::Completed,
            'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 2_000, 'text' => 'Hello Acme Ltd, the price is fourteen thousand.']], 'meta' => $fix('fourteen', 'forty')]);
        app(Retranscriber::class)->choose($better);

        return $better->fresh();
    };
    $this->says = fn (Transcript $transcript): array => [$transcript->fresh()->segments[0]['text'], $transcript->fresh()->meta['suggestions'][0]['status']];
});

it('takes no fix of a version the person has not seen, and shows them the one of now', function (bool $accept) {
    expect($this->shown['suggestions'])->toBe([['id' => 0, 'line' => 0, 'from' => 'acme limited', 'to' => 'Acme Ltd', 'reason' => 'name']]);
    $better = ($this->improve)();

    $answer = $this->page->call('decideFix', 0, $accept, $this->old->id)->effects['returns'][0];

    expect(($this->says)($better))->toBe(['Hello Acme Ltd, the price is fourteen thousand.', 'open'])
        ->and(($this->says)($this->old))->toBe(['Hello acme limited, the price is four thousand.', 'open'])
        ->and(TranscriptRevision::query()->count())->toBe(0)
        ->and($answer['error'])->toBe('That suggestion is no longer open.')->and($answer['id'])->toBe($better->id)
        ->and($answer['segments'][0]['text'])->toBe('Hello Acme Ltd, the price is fourteen thousand.')
        ->and($answer['suggestions'])->toBe([['id' => 0, 'line' => 0, 'from' => 'fourteen', 'to' => 'forty', 'reason' => 'name']]);

    // What they see now, they can accept.
    $state = $this->page->call('decideFix', 0, true, $answer['id'])->effects['returns'][0];
    expect($state)->not->toHaveKey('error')->and($state['segments'][0]['text'])->toBe('Hello Acme Ltd, the price is forty thousand.')->and($state['suggestions'])->toBe([]);
})->with(['Accept' => true, 'Dismiss' => false]);

it('takes the fix that is on the page while the version is the same, also for a page that was open before it knew to ask', function (bool $says) {
    $state = $this->page->call('decideFix', ...[0, true, ...$says ? [$this->old->id] : []])->effects['returns'][0];

    expect($this->shown['id'])->toBe($this->old->id)->and($state)->not->toHaveKey('error')->and(($this->says)($this->old))->toBe(['Hello Acme Ltd, the price is four thousand.', 'accepted']);
})->with(['with its version' => true, 'without' => false]);

describe('Find and replace and Restore original', function () {
    beforeEach(function () {
        $this->reason = 'This recording has a newer version of its text now. Nothing was changed.';
        $this->stored = fn (): string => json_encode([DB::table('transcripts')->orderBy('id')->get(), DB::table('transcript_revisions')->orderBy('id')->get()], JSON_THROW_ON_ERROR);
        // Corrected by hand in both, on the phone in the new one: there is something to restore in each.
        app(TranscriptEditor::class)->edit($this->old->fresh(), [0 => 'Hello acme limited, the price is four thousand now.']);
        $this->improves = function (): Transcript {
            $better = ($this->improve)();
            app(TranscriptEditor::class)->edit($better, [0 => 'Hello Acme Ltd, the price is 4,500, not four thousand.']);

            return $better->fresh();
        };
        $this->open = fn (): Testable => $this->panelComponent(ViewCaptureSession::class, ['record' => $this->session->id]);
        /** A dialog of the page, filled in and not pressed yet. */
        $this->dialog = function (Testable $page, string $dialog): Testable {
            $page->mountAction($dialog);

            return $dialog === 'replace' ? $page->fillForm(['find' => 'four thousand', 'replace' => 'five thousand']) : $page;
        };
        $this->typed = fn (Testable $page): array => array_column($page->instance()->mountedActions, 'data', 'name');
    });

    it('changes nothing while the page shows the version before: it says why, shows the one of now, and the next press is for that one', function (string $dialog, string $then, string $says) {
        $page = ($this->open)();
        $better = ($this->improves)();
        $stored = ($this->stored)();

        ($this->dialog)($page, $dialog)->callMountedAction()->assertNotified($this->reason)
            ->assertDispatched('el-transcript-updated', fn (string $event, array $state): bool => $state['id'] === $better->id && $state['segments'][0]['text'] === 'Hello Acme Ltd, the price is 4,500, not four thousand.');
        expect(($this->stored)())->toBe($stored)
            // What was typed into Find and replace stays there.
            ->and(array_column(($this->typed)($page), 'find'))->toBe($dialog === 'replace' ? ['four thousand'] : []);

        ($dialog === 'replace' ? $page : ($this->dialog)($page, $dialog))->callMountedAction()->assertNotified($then);
        expect($better->fresh()->segments[0]['text'])->toBe($says)->and($this->old->fresh()->segments[0]['text'])->toBe('Hello acme limited, the price is four thousand now.');
    })->with([
        'Find and replace' => ['replace', 'Replaced 1 time', 'Hello Acme Ltd, the price is 4,500, not five thousand.'],
        'Restore original' => ['history', 'The original transcript is back', 'Hello Acme Ltd, the price is fourteen thousand.'],
    ]);

    it('does as it is told once the page shows the one of now, whatever brought it', function (Closure $brings) {
        $page = ($this->open)();
        $better = ($this->improves)();
        $brings->call($this, $page);

        ($this->dialog)($page, 'replace')->callMountedAction()->assertNotified('Replaced 1 time');
        expect($better->fresh()->segments[0]['text'])->toBe('Hello Acme Ltd, the price is 4,500, not five thousand.');
    })->with([
        'the page\'s own look' => [fn (Testable $page) => $page->call('refreshLiveStatus')],
        'a line typed in the one before' => [fn (Testable $page) => $page->call('saveSegment', 0, 'Mine.', 'Hello acme limited, the price is four thousand now.', $this->old->id)],
        'a fix of the one before' => [fn (Testable $page) => $page->call('decideFix', 0, true, $this->old->id)],
        'a press that was refused' => [fn (Testable $page) => ($this->dialog)($page, 'history')->callMountedAction()],
    ]);

    it('counts captions for what the page shows while the final transcript has no words', function () {
        $words = $this->old->fresh()->only(['status', 'segments']);
        $this->old->fresh()->update(['status' => TranscriptStatus::Processing, 'segments' => null]);
        Transcript::query()->create(['capture_session_id' => $this->session->id, 'kind' => TranscriptKind::Live, 'provider' => 'deepgram', 'status' => TranscriptStatus::Completed,
            'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 2_000, 'text' => 'Hello, four thousand.']]]);
        $page = ($this->open)();
        $this->old->fresh()->update($words);

        ($this->dialog)($page, 'replace')->callMountedAction()->assertNotified($this->reason);
        expect($this->old->fresh()->segments[0]['text'])->toBe('Hello acme limited, the price is four thousand now.');
    });

    it('speaks of no newer version when the final text is there and has no words, so that the page goes on showing the captions', function () {
        $this->old->fresh()->update(['segments' => []]);
        Transcript::query()->create(['capture_session_id' => $this->session->id, 'kind' => TranscriptKind::Live, 'provider' => 'deepgram', 'status' => TranscriptStatus::Completed,
            'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 2_000, 'text' => 'Hello, four thousand.']]]);
        $stored = ($this->stored)();

        ($this->dialog)(($this->open)(), 'replace')->callMountedAction()->assertNotified('Nothing matched');
        expect(($this->stored)())->toBe($stored);
    });

    it('does as before on a page that knows no version, as one that was open before this update', function () {
        Transcript::query()->whereKey($this->old->id)->update(['capture_session_id' => CaptureSession::factory()->create()->id]);
        $page = ($this->open)();
        Transcript::query()->whereKey($this->old->id)->update(['capture_session_id' => $this->session->id]);

        ($this->dialog)($page, 'replace')->callMountedAction()->assertNotified('Replaced 1 time');
        expect($this->old->fresh()->segments[0]['text'])->toBe('Hello acme limited, the price is five thousand now.');
    });
});

it('tells the server which version is on the screen, and shows the new one with the reason', function (bool $isNew) {
    $probe = @shell_exec('node --version 2>&1');
    if (! is_string($probe) || preg_match('/^v\d+/', trim($probe)) !== 1) {
        $this->markTestSkipped('Node.js is not available to evaluate the player script.');
    }
    foreach ($isNew ? InterfaceFlags::UI_V2 : [] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $page = storage_path('framework/testing/decided-fix-'.bin2hex(random_bytes(6)).'.html');
    @mkdir(dirname($page), 0755, true);
    file_put_contents($page, $this->get('/app/sessions/'.$this->session->id)->assertOk()->getContent());
    $result = Process::path(base_path())->env(['PLAYER_PAGE' => $page])->timeout(60)->run(['node', '--test', 'tests/js/decided-fix.test.mjs']);
    unlink($page);

    expect($result->successful())->toBeTrue($result->output().$result->errorOutput())->and($result->output())->not->toMatch('/# SKIP/');
})->with(['the classic page' => false, 'the new page' => true]);
