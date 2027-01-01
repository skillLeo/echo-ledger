<?php

declare(strict_types=1);

use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Models\Client;
use App\Models\TranscriptRevision;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\Views\TranscriptViews;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/Support/client_workspace_helpers.php';

/*
 * A suggested fix puts its words in the place of others in one line. It was cut at 100 characters, and Accept then took the
 * letters behind the cut out of the line ("finished" became "ished"). Now one that would have to be cut is not offered, and one
 * that cannot be made, cut before or with its words gone from the line, is no longer open: nothing changes, and it goes.
 */
const LONG_WORDS = 'the price is five thousand riyals for the shop and we pay half now and the other half when it is finished in the month of March';

beforeEach(function () {
    Queue::fake();
    Filament::setCurrentPanel('app');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->device = Fx::device();
    $this->project = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
    $this->session = Fx::session($this->device->user, $this->device, ['language' => 'en', 'client_id' => $this->project->id]);
    $this->transcript = Fx::transcript($this->session, 'So '.LONG_WORDS.', Ali.');
    $this->offers = function (string $from, string $to, string $reason = 'name'): void {
        $this->transcript->forceFill(['meta' => ['suggestions' => [['line' => 0, 'from' => $from, 'to' => $to, 'reason' => $reason, 'status' => 'open']]]])->save();
    };
    $this->says = fn (): string => $this->transcript->fresh()->segments[0]['text'];
    $this->status = fn (): string => $this->transcript->fresh()->meta['suggestions'][0]['status'];
    $this->api = fn (bool $accept) => $this->asToken(Fx::token($this->device))->postJson("/api/transcripts/{$this->transcript->id}/suggestions/0", ['accept' => $accept]);
});

it('offers no fix that would have to be cut', function () {
    $ai = fakeClientAi();
    $this->project->keyterms()->create(['term' => 'riyals']);
    $short = str_repeat('a', 99);
    $this->transcript->update(['segments' => [[...$this->transcript->segments[0], 'text' => 'So '.LONG_WORDS.", Ali. {$short} {$short}a"]]]);
    $ai->fixes = array_map(fn (string $from, string $to): array => ['line' => 0, 'from' => $from, 'to' => $to, 'reason' => 'name'],
        [LONG_WORDS, 'Ali', 'Ali', $short, "{$short}a"], [str_replace('five', 'fifteen', LONG_WORDS), str_repeat('b', 101), 'Aly', str_repeat('b', 99), 'b']);

    app(ClientWorkspace::class)->suggestFixes($this->transcript->fresh(), $this->project);

    expect(array_map(fn (array $fix): array => [$fix['from'], $fix['to']], $this->transcript->fresh()->meta['suggestions']))->toBe([['Ali', 'Aly'], [$short, str_repeat('b', 99)]]);
});

it('offers none of the views\' own either', function () {
    $fixes = (new ReflectionMethod(TranscriptViews::class, 'withMisheard'))->invoke(null, [], $this->transcript->segments,
        [0 => [['from' => LONG_WORDS, 'to' => str_replace('five', 'fifteen', LONG_WORDS)], ['from' => 'Ali', 'to' => str_repeat('b', 101)], ['from' => ' Ali ', 'to' => 'Aly']]]);

    expect(array_column($fixes['suggestions'], 'to'))->toBe(['Aly']);
});

it('makes no fix that was cut before, or whose words are gone from the line: it is no longer open, and nothing changes', function (string $from, string $to, string $reason) {
    $line = ($this->says)();
    ($this->offers)($from, $to, $reason);

    ($this->api)(true)->assertNotFound()->assertJsonPath('code', 'suggestion_not_found')->assertJsonPath('message', 'That suggestion is no longer open.');
    expect(($this->says)())->toBe($line)->and(($this->status)())->toBe('stale')->and(TranscriptRevision::query()->count())->toBe(0);

    // On the page it goes, with the reason.
    ($this->offers)($from, $to, $reason);
    $state = Livewire::actingAs($this->device->user->fresh(), 'web')->test(ViewCaptureSession::class, ['record' => $this->session->id])->instance()->decideFix(0, true, $this->transcript->id);
    expect($state['error'])->toBe('That suggestion is no longer open.')->and($state['suggestions'])->toBe([])->and($state['segments'][0]['text'])->toBe($line)
        ->and(($this->says)())->toBe($line);
})->with([
    'both sides cut' => [mb_substr(LONG_WORDS, 0, 100), mb_substr(str_replace('five', 'fifteen', LONG_WORDS), 0, 100), 'name'],
    'the new words cut' => ['Ali', str_repeat('b', 100), 'name'],
    'one of the views, cut' => [mb_substr(LONG_WORDS, 0, 100), mb_substr(str_replace('five', 'fifteen', LONG_WORDS), 0, 100), 'view_check'],
    'the words are gone' => ['5,000', '15,000', 'name'],
]);

it('dismisses such a fix as any other, and makes a whole one', function () {
    ($this->offers)(mb_substr(LONG_WORDS, 0, 100), 'b');
    ($this->api)(false)->assertOk()->assertJsonPath('suggestions', []);
    expect(($this->status)())->toBe('dismissed');

    ($this->offers)('finished', 'done');
    ($this->api)(true)->assertOk();
    expect(($this->says)())->toBe('So '.str_replace('finished', 'done', LONG_WORDS).', Ali.')->and(($this->status)())->toBe('accepted');
});
