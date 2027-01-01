<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Infolists\TranscriptPlayerEntry;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Services\InterfaceFlags;
use App\Services\Retranscriber;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Admin\Support\AdminTestHelpers;

uses(AdminTestHelpers::class);

/*
 * A recording's page that is open while an Improve makes another version its transcript still shows the suggested fixes of
 * the version before. Each version counts its own from 0: Accept there must not take the fix with that number in the new one,
 * which nobody has seen.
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
