<?php

declare(strict_types=1);

use App\Enums\TranscriptErrorCode;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\EngineFallbackJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\ProviderDeletion;
use App\Models\Transcript;
use App\Services\CredentialVault;
use App\Services\ProviderCopyEraser;
use App\Services\SettingsRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * Soniox can have the whole file while its answer with the file's id is lost (a time limit, a broken connection). Nobody
 * knows that id, and the sound would stay there for 30 days. So each file carries a random mark of ours, and the queue of
 * deletes looks for the file with exactly that mark.
 */

beforeEach(function () {
    Queue::fake();
    [$this->device] = $this->enroll(platform: 'android');
    app(CredentialVault::class)->put('soniox', 'api_key', 'soniox_test_key_1234567890');
    $this->marks = [];
    $this->deleted = [];
    $this->lists = 0;
    $this->upload = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    $this->pages = [[]];
    $this->list = function (HttpRequest $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $page = (int) ($query['cursor'] ?? 0);

        return Http::response(['files' => $this->pages[$page], 'next_page_cursor' => isset($this->pages[$page + 1]) ? (string) ($page + 1) : null]);
    };
    Http::fake(function (HttpRequest $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if ($request->method() === 'DELETE') {
            $this->deleted[] = $path;

            return Http::response('', 204);
        }
        if ($request->method() === 'GET' && $path === '/v1/files') {
            $this->lists++;

            return ($this->list)($request);
        }
        if ($path === '/v1/files') {
            preg_match('/name="client_reference_id".*?\r\n\r\n([^\r]*)\r\n/s', $request->body(), $m);
            $this->marks[] = $m[1] ?? null;

            return ($this->upload)();
        }

        return Http::response(['id' => 'job_1'], 201);
    });
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'ur', 'final_provider' => 'soniox']);
    $this->transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Pending, 'language' => 'ur']);
    $this->send = fn () => app()->call([new TranscribeFinalJob($this->transcript->id), 'handle']);
    /** A file as Soniox lists it. */
    $this->file = fn (string $id, ?string $mark): array => ['id' => $id, 'filename' => 'recording', 'size' => 4000, 'created_at' => now()->toAtomString(), 'client_reference_id' => $mark];
    $this->reconcile = function (int $minutes): void {
        $this->travel($minutes)->minutes();
        $this->artisan('stt:reconcile')->assertSuccessful();
    };
});

it('deletes the file whose id never came, by our mark, and no other file', function () {
    app(SettingsRepository::class)->set('routing.urdu_wait_hours', 0);
    ($this->send)();
    $mark = $this->marks[0];
    expect($mark)->toBeString()->and(strlen($mark))->toBeGreaterThan(20)
        ->and($mark)->not->toContain($this->transcript->id)->not->toContain($this->transcript->capture_session_id)
        ->and(ProviderDeletion::query()->count())->toBe(1);
    Queue::assertPushed(EngineFallbackJob::class, 1); // nobody waits for it: the next engine has the recording
    $this->pages = [
        [($this->file)('file_other', 'another mark'), ($this->file)('file_none', null), ($this->file)('file_begins', $mark.'x')],
        [($this->file)('file_lost', $mark), ($this->file)('file_upper', strtoupper($mark).'-')],
    ];

    ($this->reconcile)(6);

    expect($this->deleted)->toBe(['/v1/files/file_lost'])->and(ProviderDeletion::query()->count())->toBe(0);
});

it('marks every file of a recording with a mark of its own', function () {
    $this->upload = fn () => Http::response(['id' => 'file_'.count($this->marks)], 201);
    foreach (['channel_1', 'channel_2'] as $role) {
        $this->makeReadyRecording($this->transcript->captureSession, Fixtures::audio(4000), ['role' => $role, 'channels' => 1]);
    }
    ($this->send)();

    expect($this->marks)->toHaveCount(2)->and($this->marks[0])->not->toBe($this->marks[1])
        ->and($this->transcript->refresh()->status)->toBe(TranscriptStatus::Submitted)
        ->and(ProviderDeletion::query()->count())->toBe(0);
});

it('stops looking after a few tries when the file never arrived, and tells nobody', function () {
    ($this->send)();
    $this->pages = [[($this->file)('file_other', 'another mark')]];

    ($this->reconcile)(6);
    expect($this->lists)->toBe(1)->and(ProviderDeletion::query()->count())->toBe(1); // it may still be on its way
    ($this->reconcile)(12);

    expect($this->lists)->toBe(2)->and(ProviderDeletion::query()->count())->toBe(0)
        ->and($this->deleted)->toBe([])->and(app(ProviderCopyEraser::class)->stuck())->toBe([]);
});

it('finds a file that is listed only at the second look', function () {
    ($this->send)();
    ($this->reconcile)(6);
    $this->pages = [[($this->file)('file_lost', $this->marks[0])]];
    ($this->reconcile)(12);

    expect($this->deleted)->toBe(['/v1/files/file_lost'])->and(ProviderDeletion::query()->count())->toBe(0);
});

it('is told like every other copy that stays when Soniox does not let us look', function () {
    ($this->send)();
    $this->list = fn () => Http::response(['message' => 'down'], 503);
    foreach ([6, 12, 25, 45] as $minutes) {
        ($this->reconcile)($minutes);
    }

    expect(ProviderDeletion::query()->count())->toBe(1)
        ->and(app(ProviderCopyEraser::class)->stuck()[0]['copies'])->toBe(1);
});

it('looks for the file too when Soniox took it and named no id, or failed after taking it', function (array $body, int $status) {
    $this->upload = fn () => Http::response($body, $status);
    ($this->send)();
    $this->pages = [[($this->file)('file_lost', $this->marks[0])]];

    ($this->reconcile)(6);

    expect($this->deleted)->toBe(['/v1/files/file_lost'])->and(ProviderDeletion::query()->count())->toBe(0);
})->with(['no id' => [[], 201], 'server error' => [['message' => 'down'], 502]]);

it('looks for nothing when there is no key and nothing was sent', function () {
    app(CredentialVault::class)->forget('soniox', 'api_key');
    ($this->send)();

    expect($this->marks)->toBe([])->and(ProviderDeletion::query()->count())->toBe(0)
        ->and($this->transcript->refresh()->error_code)->toBe(TranscriptErrorCode::ProviderNotConfigured->value);
});

it('looks for nothing when Soniox refused the file', function () {
    $this->upload = fn () => Http::response(['message' => 'no'], 400);
    ($this->send)();

    expect(ProviderDeletion::query()->count())->toBe(0)->and(Transcript::query()->sole()->status)->toBe(TranscriptStatus::Failed);
});
