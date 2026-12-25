<?php

declare(strict_types=1);

use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Client;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Madad\Support\MarkerSearch;
use Tests\Feature\Madad\Support\TwoOfEverything;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The two tools the Madad tests share: MarkerSearch must find a marker planted in any place it says it looks at, or its
| "nothing found" would prove nothing; TwoOfEverything must hold files that really are apart.
*/

const PLANTED = 'MARKFACTA1X';

final class MarkerJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $words) {}

    public function handle(): void {}
}

final class MarkerSecretJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public string $words) {}

    public function handle(): void {}
}

beforeEach(function (): void {
    foreach (['recordings', 'local', 'public', 'downloads'] as $disk) {
        Fx::fakeDisk($disk);
    }
    $this->search = MarkerSearch::listen();
});

afterEach(fn () => Fx::cleanupDisks());

it('finds nothing where nothing was planted', function (): void {
    Fx::transcript(Fx::session(Fx::user()), 'An ordinary sentence.');

    expect($this->search->find([PLANTED]))->toBe([]);
});

it('finds a planted marker in every place', function (Closure $plant, string $place): void {
    $plant();

    expect(implode("\n", $this->search->find([PLANTED])))->toContain($place);
})->with([
    'a plain column' => [fn () => Fx::session(Fx::user(), null, ['title' => 'x '.PLANTED]), 'table capture_sessions.title: '.PLANTED],
    'small letters' => [fn () => Fx::session(Fx::user(), null, ['title' => strtolower(PLANTED)]), 'table capture_sessions.title: '.PLANTED],
    'a list in a column' => [fn () => Fx::transcript(Fx::session(Fx::user()), PLANTED), 'table transcripts.segments: '.PLANTED],
    'an encrypted column' => [fn () => markerAssist(['summary' => PLANTED]), 'table assist_sessions.summary: '.PLANTED],
    'an encrypted list' => [fn () => markerAssist(['facts' => ['client' => ['name' => PLANTED]]]), 'table assist_sessions.facts: '.PLANTED],
    'a waiting job' => [fn () => markerQueued(new MarkerJob(PLANTED)), 'table jobs.payload: '.PLANTED],
    'an encrypted waiting job' => [fn () => markerQueued(new MarkerSecretJob(PLANTED)), 'table jobs.payload: '.PLANTED],
    'a failed job' => [fn () => DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}',
        'exception' => 'RuntimeException: the engine said '.PLANTED, 'failed_at' => now()]), 'table failed_jobs.exception: '.PLANTED],
    'a file' => [fn () => Storage::disk('local')->put('notes/a.txt', 'x '.PLANTED), 'file local:notes/a.txt: '.PLANTED],
    'the name of a file' => [fn () => Storage::disk('recordings')->put(PLANTED.'.bin', '0'), 'file recordings:'.PLANTED.'.bin: '.PLANTED],
    'a packed file' => [fn () => Storage::disk('local')->put('a.gz', (string) gzencode('x '.PLANTED)), 'file local:a.gz: '.PLANTED],
    'the cache' => [fn () => Cache::put('call:1', ['line' => PLANTED], 60), 'cache call:1: '.PLANTED],
    'a cache key' => [fn () => Cache::put('call:'.PLANTED, 1, 60), 'cache call:'.PLANTED.': '.PLANTED],
    'a log line' => [fn () => Log::warning('The engine refused: '.PLANTED), 'log: '.PLANTED],
    'what a log line carries' => [fn () => Log::info('A line', ['quote' => ['text' => PLANTED]]), 'log: '.PLANTED],
    'an exception in the log' => [fn () => report(new RuntimeException('HTTP 400: '.PLANTED)), 'log: '.PLANTED],
    'an error report' => [fn () => report(new RuntimeException('HTTP 400: '.PLANTED)), 'error report: '.PLANTED],
]);

it('reads Arabic and Urdu words, which JSON keeps as codes', function (string $words): void {
    markerAssist(['facts' => ['client' => $words]]);
    Fx::session(Fx::user())->forceFill(['title' => json_encode(['name' => $words])])->save();

    expect($this->search->find([$words]))->toContain("table assist_sessions.facts: {$words}", "table capture_sessions.title: {$words}");
})->with(['خمسةآلاف', 'پانچہزار']);

it('leaves encrypted values shut when it looks at the raw database only', function (): void {
    markerAssist(['summary' => PLANTED]);

    expect($this->search->find([PLANTED], MarkerSearch::RAW_ONLY))->toBe([])
        ->and($this->search->find([PLANTED]))->toBe(['table assist_sessions.summary: '.PLANTED]);
});

it('makes eight files that stand apart, and names every wrong mix', function (): void {
    $two = new TwoOfEverything;

    expect(Client::query()->withoutGlobalScopes()->count())->toBe(8)
        ->and(CaptureSession::query()->withoutGlobalScopes()->distinct()->count('client_id'))->toBe(8)
        ->and($two->foreign('A', 1, 'X'))->toHaveCount(21)->not->toContain(TwoOfEverything::marker('A', 1, 'X'))
        ->and($two->mixes())->toHaveCount(24);
    foreach (TwoOfEverything::PEOPLE as $person) {
        foreach (TwoOfEverything::PLACES as $place) {
            ['client' => $client, 'session' => $session] = $two->file($person, $place, 'Y');
            expect([$client->workspace_id, $client->user_id, $session->workspace_id, $session->user_id, $session->client_id, $two->devices[$person.$place]->workspace_id])
                ->toBe([$two->places[$place]->id, $two->people[$person]->id, $two->places[$place]->id, $two->people[$person]->id, $client->id, $two->places[$place]->id]);
        }
    }
    foreach ($two->mixes() as $mix) {
        expect(Client::query()->withoutGlobalScopes()->where(['id' => $mix['client_id'], 'workspace_id' => $mix['workspace_id'], 'user_id' => $mix['user_id']])->exists())->toBeFalse($mix['mix']);
    }
    // Every marker of a file stands in the database, so a search for the foreign ones can find them.
    foreach ($two->foreign('A', 1, 'X') as $marker) {
        expect($this->search->tables([$marker]))->not->toBe([], $marker);
    }
});

/** @param  array<string, mixed>  $words */
function markerAssist(array $words): AssistSession
{
    $device = Fx::device();

    return AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id, 'mode' => 'fast', 'plan' => 'pro',
        'practice' => false, 'platform' => 'windows', 'transport' => 'http', 'status' => 'active', 'started_at' => now(), ...$words]);
}

function markerQueued(object $job): void
{
    Queue::connection('database')->push($job);
}
