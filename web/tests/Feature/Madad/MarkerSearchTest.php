<?php

declare(strict_types=1);

use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Client;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Encryption\Encrypter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\FilesystemAdapter as FarAdapter;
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
    'a log channel with a name' => [fn () => Log::channel('single')->warning('The engine refused: '.PLANTED), 'log: '.PLANTED],
    'a cache with a name' => [fn () => markerFileCache()->put('alert', ['last' => PLANTED], 60), 'cache '.sha1('alert').': '.PLANTED],
    'the name of a lock' => [fn () => Cache::lock('call:'.PLANTED, 60)->get(), 'cache call:'.PLANTED.': '.PLANTED],
    'a session of the website' => [fn () => Session::put('draft', ['text' => PLANTED]), 'session: '.PLANTED],
    'the text of a mail' => [fn () => Mail::raw('Hello '.PLANTED, fn ($mail) => $mail->to('a@example.test')->subject('Notes')), 'mail: '.PLANTED],
    'the subject of a mail' => [fn () => Mail::raw('Hello', fn ($mail) => $mail->to('a@example.test')->subject(PLANTED)), 'mail: '.PLANTED],
    'the page of a mail' => [fn () => Mail::html('<p>'.PLANTED.'</p>', fn ($mail) => $mail->to('a@example.test')->subject('Notes')), 'mail: '.PLANTED],
    'whom a mail went to' => [fn () => Mail::raw('Hello', fn ($mail) => $mail->to('a@example.test', PLANTED)->subject('Notes')), 'mail: '.PLANTED],
    'a file in a mail' => [fn () => Mail::raw('Hello', fn ($mail) => $mail->to('a@example.test')->subject('Notes')->attachData(markerZip('word/document.xml', PLANTED), 'a.docx')), 'mail: '.PLANTED],
    'a ZIP' => [fn () => Storage::disk('local')->put('exports/a.zip', markerZip('word/document.xml', str_repeat('some words of a call ', 40).PLANTED)), 'file local:exports/a.zip: '.PLANTED],
    'the name of a file in a ZIP' => [fn () => Storage::disk('local')->put('exports/a.zip', markerZip(PLANTED.'.txt', '0')), 'file local:exports/a.zip: '.PLANTED],
    'a ZIP in a ZIP' => [fn () => Storage::disk('local')->put('exports/a.zip', markerZip('b.docx', markerZip('word/document.xml', PLANTED))), 'file local:exports/a.zip: '.PLANTED],
    'a packed value' => [fn () => Storage::disk('local')->put('a.bin', (string) gzcompress(str_repeat('some words ', 30).PLANTED)), 'file local:a.bin: '.PLANTED],
    'a disk in place of a far one' => [function (): void {
        Fx::fakeDisk('s3');
        Storage::disk('s3')->put('a.txt', PLANTED);
    }, 'file s3:a.txt: '.PLANTED],
    'a list on level 12' => [fn () => Cache::put('call:1', array_reduce(range(1, 12), fn (mixed $inner): array => ['next' => $inner], PLANTED), 60), 'cache call:1: '.PLANTED],
    'an encrypted value in a log line' => [fn () => Log::warning('Refused: '.json_encode(['sealed' => Crypt::encryptString(PLANTED)])), 'log: '.PLANTED],
]);

it('reads base64 wherever the word begins in it, and a link', function (string $before): void {
    expect(MarkerSearch::in('data:text/plain;base64,'.base64_encode($before.PLANTED.' and more'), [PLANTED, 'MARKFACTA1Y']))->toBe([PLANTED])
        ->and(MarkerSearch::in('https://example.test/?q='.rawurlencode($before.'پانچہزار'), ['پانچہزار']))->toBe(['پانچہزار']);
})->with(['', 'x', 'xx', 'xxx']);

it('reads every text of every message of a call, however deep it stands', function (): void {
    $samples = glob(base_path('../docs/madad-samples/*.json')) ?: [];
    expect($samples)->not->toBe([]);
    foreach ($samples as $sample) {
        $message = json_decode((string) file_get_contents($sample), true, flags: JSON_THROW_ON_ERROR);
        $texts = [];
        array_walk_recursive($message, function (mixed $text) use (&$texts): void {
            if (is_string($text) && $text !== '') {
                $texts[] = $text;
            }
        });
        expect(MarkerSearch::in($message, $texts))->toBe($texts, $sample)
            ->and(MarkerSearch::in((string) json_encode($message), $texts))->toBe($texts, $sample);
    }
});

it('reads the whole answer of a request', function (): void {
    Route::get('/marker-search/{kind}', fn (string $kind) => match ($kind) {
        'text' => response()->json(['line' => ['text' => PLANTED]]),
        'header' => response('0', 200, ['X-Name' => PLANTED]),
        'stream' => response()->streamDownload(fn () => print (PLANTED), 'a.txt'),
        'file' => response()->download(Storage::disk('local')->path('a.txt')),
        default => response('0'),
    });
    Storage::disk('local')->put('a.txt', PLANTED);

    foreach (['text', 'header', 'stream', 'file'] as $kind) {
        expect(MarkerSearch::in($this->get('/marker-search/'.$kind)->assertOk(), [PLANTED]))->toBe([PLANTED], $kind);
    }
    expect(MarkerSearch::in($this->get('/marker-search/none')->assertOk(), [PLANTED]))->toBe([]);
});

it('says so when it cannot look into something', function (Closure $plant, string $says): void {
    $plant();

    expect(fn () => $this->search->find([PLANTED]))->toThrow(LogicException::class, $says);
})->with([
    'a ZIP that does not open' => [fn () => Storage::disk('local')->put('a.zip', "PK\x03\x04 and no more"), 'file local:a.zip: a ZIP that does not open'],
    'a gzip that does not open' => [fn () => Storage::disk('local')->put('a.gz', "\x1f\x8b and no more"), 'file local:a.gz: a gzip that does not open'],
    'a PDF' => [fn () => Storage::disk('local')->put('a.pdf', '%PDF-1.7 and more'), 'file local:a.pdf: the words of a PDF cannot be read here'],
    'a value of another key' => [fn () => Fx::session(Fx::user(), null, ['title' => (new Encrypter(str_repeat('k', 32), 'aes-256-cbc'))->encryptString(PLANTED)]), 'table capture_sessions.title: an encrypted value that the app\'s key does not open'],
    'too many layers' => [fn () => Storage::disk('local')->put('a.gz', array_reduce(range(1, 8), fn (string $inner): string => (string) gzencode($inner), PLANTED)), 'file local:a.gz: more than 6 layers'],
    'a disk far away' => [function (): void {
        $far = Mockery::mock(FarAdapter::class);
        Storage::set('s3', new FilesystemAdapter(new Flysystem($far), $far));
    }, 'file s3: this disk is not on this computer'],
    'a mailer of another kind' => [function (): void {
        config(['mail.default' => 'smtp']);
        Mail::purge();
    }, 'mail: this search cannot look into what "smtp" sent'],
    'jobs that a fake takes' => [fn () => Queue::fake(), 'Queue::fake() takes away'],
    'commands that a fake takes' => [fn () => Bus::fake(), 'Bus::fake() takes away'],
    'mails that a fake takes' => [fn () => Mail::fake(), 'Mail::fake() takes away'],
    'notices that a fake takes' => [fn () => Notification::fake(), 'Notification::fake() takes away'],
    'errors that a fake takes' => [fn () => Exceptions::fake(), 'Exceptions::fake() takes away'],
]);

it('does not look without a word, and never starts without listening', function (): void {
    expect(fn () => $this->search->find([]))->toThrow(LogicException::class, 'No word to look for')
        ->and((new ReflectionClass(MarkerSearch::class))->isInstantiable())->toBeFalse();
});

it('leaves out only the place that is named', function (): void {
    Storage::disk('local')->put('a.txt', PLANTED);
    Storage::disk('local')->put('a.txt.old', PLANTED);
    Fx::session(Fx::user(), null, ['title' => PLANTED]);

    expect($this->search->find([PLANTED], except: ['file local:a.txt']))->toBe(['table capture_sessions.title: '.PLANTED, 'file local:a.txt.old: '.PLANTED])
        ->and($this->search->find([PLANTED], except: ['file local:', 'table capture']))->toBe(['table capture_sessions.title: '.PLANTED])
        ->and($this->search->find([PLANTED], except: ['file local:', 'table capture_sessions']))->toBe([])
        ->and($this->search->kept())->toBe(['local:a.txt', 'local:a.txt.old']);
});

it('proves a deletion only when the words were there before', function (): void {
    $session = Fx::session(Fx::user(), null, ['title' => PLANTED]);
    Storage::disk('local')->put('a.txt', PLANTED);

    // The person's own activity log says which recording they deleted, by its title; staff see only what happened there.
    $own = ['table audit_events'];
    expect($this->search->gone([PLANTED], fn () => $session->forceDelete(), except: $own))->toBe(['file local:a.txt: '.PLANTED])
        ->and($this->search->gone([PLANTED], fn () => Storage::disk('local')->delete('a.txt'), except: $own))->toBe([])
        ->and(fn () => $this->search->gone([PLANTED], fn () => null, except: $own))->toThrow(LogicException::class, 'proves nothing: '.PLANTED);
});

it('reads Arabic and Urdu words, which JSON keeps as codes', function (string $words): void {
    markerAssist(['facts' => ['client' => $words]]);
    Fx::session(Fx::user())->forceFill(['title' => json_encode(['name' => $words])])->save();
    Log::warning('HTTP 400: '.json_encode(['text' => $words]).' and '.json_encode(json_encode(['text' => $words])));
    Mail::raw($words, fn ($mail) => $mail->to('a@example.test')->subject($words));

    expect($this->search->find([$words]))->toContain("table assist_sessions.facts: {$words}", "table capture_sessions.title: {$words}", "log: {$words}", "mail: {$words}");
})->with(['خمسةآلاف', 'پانچہزار']);

it('takes no number out of the random stamp of a library, and still reads every other word there', function (): void {
    Cache::put('library-facets:stamp:1:1', 'a07654c1d2e3f4a5');
    expect($this->search->cache(['7654']))->toBe([]);

    Cache::put('library-facets:stamp:1:1', 'the price is 7654');
    Cache::put('library-facets:stamp:1:7654', 'a07654c1d2e3f4a5');
    Cache::put('another-stamp', 'a07654c1d2e3f4a5');
    expect($this->search->cache(['7654']))->toEqualCanonicalizing([
        'cache library-facets:stamp:1:1: 7654', 'cache library-facets:stamp:1:7654: 7654', 'cache another-stamp: 7654',
    ]);
});

it('takes no number out of a key that is a hash, and still reads what stands beside it', function (): void {
    Cache::put('3a7321a979ef2ed3b2da1626fc47bbad:timer', 'nothing');
    expect($this->search->find(['7321']))->toBe([]);

    Cache::put('3a7321a979ef2ed3b2da1626fc47bbad', 'the price is 7321');
    Cache::put('price-7321', 'nothing');
    expect($this->search->cache(['7321']))->toEqualCanonicalizing(['cache 3a7321a979ef2ed3b2da1626fc47bbad: 7321', 'cache price-7321: 7321']);
});

it('takes no number out of a random code in a table, and still finds it beside one, in a longer number and as a word', function (): void {
    $code = '3a7321a979ef2ed3b2da1626fc47bbad3a7321a979ef2ed3b2da1626fc47bbad';
    expect(MarkerSearch::in(['token' => $code], ['7321']))->toBe([])
        ->and(MarkerSearch::in(['token' => $code.' 7321'], ['7321']))->toBe(['7321'])
        ->and(MarkerSearch::in(['token' => $code.'7321'], ['7321']))->toBe(['7321'])
        ->and(MarkerSearch::in('0300 1237321', ['7321']))->toBe(['7321'])
        ->and(MarkerSearch::in(str_repeat('7321', 16), ['7321']))->toBe(['7321'])
        ->and(MarkerSearch::in($code, ['a979ef2e']))->toBe(['a979ef2e']);
});

it('leaves encrypted values shut when it looks at the raw database only', function (): void {
    markerAssist(['summary' => PLANTED]);

    expect($this->search->find([PLANTED], MarkerSearch::RAW_ONLY))->toBe([])
        ->and($this->search->find([PLANTED]))->toBe(['table assist_sessions.summary: '.PLANTED]);
});

it('makes eight files that stand apart, and names every wrong mix', function (): void {
    $two = new TwoOfEverything;

    expect(Client::query()->withoutGlobalScopes()->count())->toBe(8)
        ->and(CaptureSession::query()->withoutGlobalScopes()->distinct()->count('client_id'))->toBe(8)
        ->and($two->foreign('A', 1, 'X', ['NAME', 'TITLE', 'FACT']))->toHaveCount(21)->not->toContain(TwoOfEverything::marker('A', 1, 'X'))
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
    foreach ($two->foreign('A', 1, 'X', ['NAME', 'TITLE', 'FACT']) as $marker) {
        expect($this->search->tables([$marker]))->not->toBe([], $marker);
    }
});

it('knows the texts a card adds among the foreign words', function (): void {
    $two = new TwoOfEverything;
    $theirs = TwoOfEverything::marker('B', 2, 'Y', 'quote');
    $mine = TwoOfEverything::marker('A', 1, 'X', 'quote');

    expect($two->foreign('A', 1, 'X'))->toContain($theirs, TwoOfEverything::marker('B', 2, 'Y'))->not->toContain($mine)
        ->and(MarkerSearch::in('He said '.$theirs, $two->foreign('A', 1, 'X')))->toBe([$theirs]);
});

function markerZip(string $name, string $content): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'marker');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString($name, $content);
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/** The file cache, in a folder of this test (the cache's own is shared by all tests that run at once). */
function markerFileCache(): Repository
{
    Fx::fakeDisk('downloads');
    config(['cache.stores.file.path' => Storage::disk('downloads')->path(''), 'cache.stores.file.lock_path' => Storage::disk('downloads')->path('')]);

    return Cache::store('file');
}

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
