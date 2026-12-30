<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\TranscribeFinalJob;
use App\Models\Client;
use App\Models\ClientKeyterm;
use App\Services\ChunkedUploadService;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\Pack\LikelyNames;
use App\Services\TranscriptStore;
use App\Stt\HintNumbers;
use App\Stt\HintWords;
use App\Stt\KeytermPolicy;
use App\Stt\SttManager;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * The shared word lists are missing or broken: a deploy that stopped half way, a wrong edit. Nobody can tell a name from a day or
 * a price then. So no engine is given a name, what was said is still written down, and the log says it once, without a name.
 */

/** The table of the word lists, but without the list [$gone] (none when it is empty), or with [$instead] in its place. */
function wordListsWithout(string $gone, ?array $instead = null): array
{
    $words = json_decode((string) file_get_contents(resource_path('madad/data/number_words.json')), true, flags: JSON_THROW_ON_ERROR);
    $instead === null ? Arr::forget($words, $gone) : Arr::set($words, $gone, $instead);

    return $words;
}

/** What a process finds that starts now: the table in [$dir], or [$words] as if they stood there. */
function startWithWordLists(?string $dir = null, ?array $words = null): void
{
    Book::useDirectory($dir ?? resource_path('madad/data'));
    foreach ([[Book::class, 'data', $words], [HintNumbers::class, 'words'], [HintNumbers::class, 'clues'], [HintNumbers::class, 'ends'],
        [HintWords::class, 'listed'], [KeytermPolicy::class, 'listsAreBroken', false]] as $kept) {
        (new ReflectionProperty($kept[0], $kept[1]))->setValue(null, $kept[2] ?? null);
    }
}

/** Every line that is written to the log from now on. */
function logFromNow(): ArrayObject
{
    $lines = new ArrayObject;
    Event::listen(MessageLogged::class, static fn (MessageLogged $line) => $lines->append($line));

    return $lines;
}

dataset('broken word lists', [
    'no file' => [static fn () => startWithWordLists('/nowhere')],
    'half of the file' => [static function (): void {
        $half = Storage::fake('half-word-lists');
        $half->put('number_words.json', substr((string) file_get_contents(resource_path('madad/data/number_words.json')), 0, 100_000));
        startWithWordLists($half->path(''));
    }],
    'the file of an older version' => [static fn () => startWithWordLists(words: wordListsWithout('hint_words'))],
    'an empty list' => [static fn () => startWithWordLists(words: wordListsWithout('hint_words.words.ur', []))],
]);

beforeEach(function () {
    [$this->device] = $this->enroll(platform: 'windows');
    $this->client = Client::factory()->create(['user_id' => $this->device->user_id]);
    foreach (['Khalid Rahman', 'Falcon Trading', 'April Johnson', 'SAR 4,000'] as $term) {
        ClientKeyterm::query()->create(['client_id' => $this->client->id, 'term' => $term]);
    }
});

afterEach(fn () => startWithWordLists());

it('has a recording written down without a single name, and says so once in the log', function (Closure $break, bool $isOn) {
    if ($isOn) {
        checkNumbers();
    }
    $this->configureAssemblyAi();
    $this->fakeAssemblyAi();
    $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['client_id' => $this->client->id, 'final_provider' => 'assemblyai']);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Pending]);
    $break();
    $log = logFromNow();

    (new TranscribeFinalJob($transcript->id))->handle(app(SttManager::class), app(ChunkedUploadService::class), app(TranscriptStore::class));

    $sent = Http::recorded(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/v2/transcript'))->sole()[0];
    expect($sent->data())->not->toHaveKey('keyterms_prompt')
        ->and($transcript->fresh()->status)->toBe(TranscriptStatus::Submitted)
        ->and($log)->toHaveCount(1)
        ->and($log[0]->level)->toBe('error')
        ->and($log[0]->message)->toBe('No engine is given a name: the word lists are missing or broken')
        ->and($log[0]->context)->toHaveKeys(['error', 'at'])->toHaveCount(2)
        ->and(json_encode($log[0]->context))->not->toMatch('/Khalid|Rahman|Falcon|Trading|April|Johnson|SAR/');
})->with('broken word lists')->with(['switch on' => true, 'switch off' => false]);

it('gives a live call no name either', function (Closure $break) {
    $break();
    $log = logFromNow();
    $stt = app(SttManager::class);

    expect($stt->keytermsFor($this->client))->toBe([])
        ->and($stt->keytermsFor($this->client, neverNumbers: true))->toBe([])
        ->and(LikelyNames::heard([['id' => 'n-1', 'kind' => 'person', 'en' => 'Khalid']], ['Falcon'], null, 'en', 8000))->toBe([])
        ->and($log)->toHaveCount(1);
})->with('broken word lists');

it('misses none of the lists: with one of them gone or empty no name goes', function () {
    $book = wordListsWithout('')['hint_words'];
    $in = static fn (string $path, array $names): array => array_map(static fn (string $name): string => "{$path}.{$name}", $names);
    $lists = ['hint_words', ...$in('hint_words', array_keys(Arr::except($book, 'about'))), ...$book['lists'], ...$book['loans'],
        'numbers.ur.ordinal_end', 'numbers.ur-Latn.ordinal_end', 'other_words.ar', 'other_words.ur'];
    foreach (['ar', 'ur', 'ur-Latn', 'en'] as $lang) {
        array_push($lists, "hint_words.words.{$lang}", "hint_words.numbers.{$lang}", ...$in("numbers.{$lang}", $book['numbers'][$lang]));
    }
    Log::spy();
    $open = [];
    foreach ($lists as $list) {
        foreach ([null, []] as $instead) {
            startWithWordLists(words: wordListsWithout($list, $instead));
            // Asked twice: what was read before the hole does not count as read.
            if ([...KeytermPolicy::forEngines(['Khalid']), ...KeytermPolicy::forEngines(['Khalid'])] !== []) {
                $open[] = $list;
            }
        }
    }

    expect(count($lists))->toBeGreaterThan(80)->and($open)->toBe([]);
    Log::shouldHaveReceived('error')->times(2 * count($lists));
});

it('gives the names again as soon as the lists are back, without a new start', function () {
    checkNumbers();
    startWithWordLists('/nowhere');
    $stt = app(SttManager::class);
    expect($stt->keytermsFor($this->client))->toBe([])->and(KeytermPolicy::listsAreBroken())->toBeTrue();

    Book::useDirectory(resource_path('madad/data'));

    expect($stt->keytermsFor($this->client))->toBe(['Khalid Rahman', 'Falcon Trading', 'Johnson'])->and(KeytermPolicy::listsAreBroken())->toBeFalse();
});
