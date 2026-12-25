<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\ReadForFactsJob;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\ClientTopic;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\Pack\NameForms;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\CallReader;
use App\Services\Madad\Reading\Claims;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\NamedTopic;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Reading\ReadForFacts;
use App\Services\SettingsRepository;
use App\Services\TranscriptEditor;
use App\Services\Workspaces\Workspaces;
use Illuminate\Bus\UniqueLock;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../Facts/Support/fact_world.php';

/*
| When a call is read for facts, and what happens when something goes wrong meanwhile (App\Services\Madad\Reading\ReadForFacts,
| ReadForFactsJob). The model is a stand-in that points at the same words wherever it finds them, and it is counted how often it
| is asked. All people, firms and prices are invented.
*/

/** Points at a price of the website or the app, a yes after it and "I will send …": in whatever lines it is given. */
final class ReadCallJobModel implements FactModel
{
    public int $asked = 0;

    /** @var list<int> how many lines each question had that was paid */
    public array $lines = [];

    /** @var (Closure(int): void)|null what happens while the model thinks: it gets the number of the question */
    public ?Closure $during = null;

    /** @var WeakMap<ReadForFactsJob, bool> the jobs that ran in this test */
    public WeakMap $ran;

    public function __construct()
    {
        $this->ran = new WeakMap;
    }

    public function read(string $source, array $lines, array $topics, Closure $pay): Claims
    {
        $this->asked++;
        $pay(['input_tokens' => 2000, 'output_tokens' => 1000, 'model' => ClaudeClientAi::MODEL], function () use ($lines): array {
            $this->lines[] = count($lines);
            if ($this->during !== null) {
                ($this->during)($this->asked);
            }

            return ['input_tokens' => 1000, 'output_tokens' => 100, 'model' => ClaudeClientAi::MODEL];
        });
        $claims = $named = [];
        foreach ($lines as $n => $line) {
            foreach (['Website', 'App'] as $thing) {
                if (preg_match('/the '.strtolower($thing).' is [a-z ]+ riyals/i', $line->text, $said) === 1) {
                    $yes = $lines[$n + 1] ?? null;
                    $isYes = $yes instanceof Line && str_starts_with($yes->text, 'Okay, agreed');
                    $claims[] = new Claim($line->ref, $said[0], 'price', 'offered', topic: $thing, yesRef: $isYes ? $yes->ref : null, yesQuote: $isYes ? 'Okay, agreed.' : null);
                    $named[$thing] = NamedTopic::fresh('price', ['en' => $thing], [], $lines);
                }
            }
            if (preg_match('/I will send .+|Main .+ bhej doon ga.*|سأرسل.+|.+بھیج دوں گا.*/u', $line->text, $said) === 1) {
                $claims[] = new Claim($line->ref, $said[0], 'promise', 'said');
            }
        }

        return new Claims($claims, array_filter($named));
    }

    public function version(): string
    {
        return 'p-test';
    }
}

const READ_CALL_JOB = [['Me', 'The website is five thousand riyals.'], ['Client', 'Okay, agreed.'], ['Me', 'The app is three thousand riyals.'], ['Client', 'I must think about it.']];

beforeEach(function () {
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->model = new ReadCallJobModel;
    app()->instance(FactModel::class, $this->model);
    Queue::fake();
    $this->freezeSecond();
});

/** @param  list<array{0: string, 1: string}>  $said */
function readJobLines(array $said): array
{
    return array_map(fn (array $line, int $n): array => ['channel' => $line[0] === 'Me' ? 1 : 2, 'speaker' => $line[0], 'start_ms' => $n * 10_000, 'end_ms' => $n * 10_000 + 4000, 'text' => $line[1]],
        $said, array_keys($said));
}

/**
 * A call of a file that ended two minutes ago, with its words just finished.
 *
 * @param  array<string, mixed>  $w  the file and its person, as factsWorld gives them
 * @param  list<array{0: string, 1: string}>  $said
 * @param  array<string, mixed>  $call
 */
function readJobCall(array $w, array $said = READ_CALL_JOB, array $call = []): array
{
    $session = CaptureSession::factory()->create(['user_id' => $w['user']->id, 'client_id' => $w['client']->id, 'workspace_id' => $w['client']->workspace_id,
        'started_at' => now()->subMinutes(12), 'ended_at' => now()->subMinutes(2), ...$call]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Processing, 'language' => 'en', 'text' => '', 'segments' => []]);
    $transcript->update(['status' => TranscriptStatus::Completed, 'segments' => readJobLines($said), 'text' => 'x', 'completed_at' => now()]);

    return [...$w, 'session' => $session->refresh(), 'transcript' => $transcript];
}

/** What [$do] makes was there before Madad opened. */
function readJobShut(Closure $do): array
{
    config(['madad.open' => false]);
    $made = $do();
    config(['madad.open' => true]);

    return $made;
}

/** A person with a file and nothing in it that was read or waits. */
function readJobFile(array $project = []): array
{
    $w = readJobShut(fn (): array => factsWorld(project: $project));
    $w['session']->forceDelete();
    $w['client']->refresh(); // with what the database gives a new file

    return $w;
}

/** Runs the jobs that are due within a minute or two, one after the other and whatever they start, as the queue's worker does: a job's lock goes first. */
function readJobRun(int $most = 30): int
{
    $done = 0;
    while ($done < $most && ($job = Queue::pushed(ReadForFactsJob::class)->first(fn (ReadForFactsJob $job): bool => ! isset(test()->model->ran[$job]) && ($job->delay === null || $job->delay <= now()->addMinutes(2)))) !== null) {
        test()->model->ran[$job] = true;
        (new UniqueLock(app(Repository::class)))->release($job);
        $job->handle(app(ReadForFacts::class));
        $done++;
    }

    return $done;
}

/** One look of the queue at this file, without waiting for a job. */
function readJobNext(array $w): void
{
    app(ReadForFacts::class)->next($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
}

function readJobDoor(array $w): ProjectFacts
{
    return ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
}

/** @return list<string> what stands in the file and can be opened: the topic, the value, how it was said */
function readJobFacts(array $w): array
{
    $door = readJobDoor($w);
    $slugs = array_column($door->topics(), 'slug', 'id');
    $rows = array_map(fn (array $fact): string => ($slugs[$fact['topic_id']] ?? '-').' '.($fact['value']['value'] ?? '?').' '.$fact['status'], $door->facts());
    sort($rows);

    return $rows;
}

function readJobSource(array $w): ?ClientFactSource
{
    return ClientFactSource::query()->withoutGlobalScopes()->where('capture_session_id', $w['session']->id)->first();
}

it('reads a finished call by itself, a minute later, and pays for it once', function () {
    $w = readJobCall(readJobFile());

    $job = Queue::pushed(ReadForFactsJob::class)->sole();
    expect(now()->diffInSeconds($job->delay))->toEqual(60)->and($job->queue)->toBe('madad-reading')->and($job->connection)->toBe('madad-reading')
        // Until then it waits, so nothing is sure in this file.
        ->and(readJobSource($w)->state)->toBe('waiting')->and(readJobDoor($w)->reading())->toMatchArray(['done' => 0, 'of' => 1])
        // What lies in the queue names the file and nothing that was said.
        ->and(serialize($job))->not->toContain('thousand')->not->toContain($w['client']->name);

    readJobRun();
    expect(readJobFacts($w))->toBe(['app-price 3000 offered', 'website-price 5000 accepted'])
        ->and(readJobSource($w)->only(['state', 'reason', 'kept', 'tries', 'prompt', 'source_type']))->toBe(['state' => 'read', 'reason' => null, 'kept' => 2, 'tries' => 1, 'prompt' => 'p-test', 'source_type' => 'call'])
        ->and(readJobDoor($w)->reading())->toMatchArray(['done' => 1, 'of' => 1]);
    $paid = UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', 'client_call_facts')->sole();
    expect($paid->only(['user_id', 'workspace_id', 'client_id', 'capture_session_id', 'input_tokens', 'output_tokens']))->toEqual(['user_id' => $w['user']->id, 'workspace_id' => $w['client']->workspace_id,
        'client_id' => $w['client']->id, 'capture_session_id' => $w['session']->id, 'input_tokens' => 1000, 'output_tokens' => 100]);

    // Saved once more with the same words, and a job that comes twice: nobody is asked again.
    $w['transcript']->update(['language' => 'ar']);
    readJobNext($w);
    readJobRun();
    expect($this->model->asked)->toBe(1);
});

it('reads nothing where nobody has the page, the notes are off, or the plan has none', function (Closure $shut) {
    $w = readJobFile();
    $shut($w);
    readJobCall($w);
    Queue::assertNothingPushed();
    expect(ClientFactSource::query()->withoutGlobalScopes()->count())->toBe(0)->and($this->model->asked)->toBe(0);
})->with([
    'Madad is shut' => [fn () => config(['madad.open' => false])],
    'the flag is off' => [fn () => app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], [], 'off')],
    'the flag is on for somebody else' => [fn () => app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], [999_999], 'off')],
    'nothing here can read' => [fn () => app()->offsetUnset(FactModel::class)],
    'the notes of the file are off' => [fn (array $w) => $w['client']->update(['ai_notes' => false])],
]);

it('looks again right before it asks: a switch that went off meanwhile leaves the call waiting', function () {
    $w = readJobCall(readJobFile());
    $w['client']->update(['ai_notes' => false]);
    readJobRun();
    expect($this->model->asked)->toBe(0)->and(readJobSource($w)->state)->toBe('waiting');

    $w['client']->update(['ai_notes' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], [], 'off');
    readJobNext($w);
    expect($this->model->asked)->toBe(0)->and(readJobSource($w)->state)->toBe('waiting');
});

it('asks the database nothing more after a transcript while nobody has the page', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], [], 'off');
    $w = readJobCall(readJobFile());
    app(InterfaceFlags::class)->rules(); // Every page and every address of the apps knows them already.
    $count = function (bool $open, string $words) use ($w): int {
        config(['madad.open' => $open]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $w['transcript']->update(['segments' => readJobLines([['Me', $words]])]);
        $w['session']->update(['client_id' => null]);
        $w['session']->update(['client_id' => $w['client']->id]);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    expect($count(true, 'One.'))->toBe($count(false, 'Two.'));
});

it('asks one question when two workers have the same call, and saves one set of facts', function () {
    $w = readJobCall(readJobFile());
    $this->model->during = fn () => readJobNext($w);
    readJobRun();

    expect($this->model->asked)->toBe(1)->and(readJobFacts($w))->toHaveCount(2)
        ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', 'client_call_facts')->count())->toBe(1);
    // And the queue holds one job for a file, never two at a time.
    $job = Queue::pushed(ReadForFactsJob::class)->first();
    expect($job->uniqueId())->toBe($w['client']->id)->and($job->middleware())->toHaveCount(1)->and($job->timeout)->toBeLessThan(config('queue.connections.madad-reading.retry_after'));
});

it('saves nothing of a call that went while it was read, and the question is paid all the same', function (Closure $gone) {
    $w = readJobCall(readJobFile());
    $this->model->during = fn () => $gone($w);
    readJobRun();

    expect($this->model->asked)->toBe(1)->and(ClientFact::query()->withoutGlobalScopes()->where('client_id', $w['client']->id)->count())->toBe(0)->and(ClientTopic::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', 'client_call_facts')->sole()->input_tokens)->toBe(1000);
})->with([
    'to Trash' => [fn (array $w) => $w['session']->delete()],
    'for good' => [fn (array $w) => $w['session']->forceDelete()],
    'to the Inbox' => [fn (array $w) => $w['session']->update(['client_id' => null])],
]);

it('reads a call that went to Trash with its question on the way once it is back', function () {
    $w = readJobCall(readJobFile());
    $this->model->during = fn (int $question) => $question === 1 ? $w['session']->delete() : null;
    readJobRun();
    $this->travel(1)->hours();
    app(ReadForFacts::class)->nightly();
    readJobRun();
    expect($this->model->asked)->toBe(1)->and(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'waiting', 'reason' => null]);

    $w['session']->restore();
    app(ReadForFacts::class)->nightly();
    readJobRun();
    expect(readJobFacts($w))->toBe(['app-price 3000 offered', 'website-price 5000 accepted'])->and($this->model->asked)->toBe(2);
});

it('shows the new words when a line is corrected while the model reads the old ones, and pays for one question', function () {
    $w = readJobCall(readJobFile());
    $this->model->during = fn (int $question) => $question === 1 ? app(TranscriptEditor::class)->replace($w['transcript'], 'five', 'six') : null;
    readJobRun();

    expect($this->model->asked)->toBe(1)->and(readJobFacts($w))->toBe(['app-price 3000 offered', 'website-price 6000 accepted'])->and(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'read', 'reason' => null]);
});

it('says a fixed word when the model gives nothing, keeps no fact, and reads the next call as if nothing was', function (string $why, bool $later, string $state) {
    $w = readJobFile();
    $first = readJobCall($w, call: ['started_at' => now()->subHours(2), 'ended_at' => now()->subHour()]);
    $second = readJobCall($w, [['Me', 'The website is nine thousand riyals.'], ['Client', 'Good.']]);
    $this->model->during = fn (int $question) => $question === 1 ? throw new NotRead($why, $later) : null;
    readJobRun();

    expect(readJobSource($first)->only(['state', 'reason', 'kept']))->toBe(['state' => $state, 'reason' => $why, 'kept' => 0])
        ->and(ClientFact::query()->where('capture_session_id', $first['session']->id)->count())->toBe(0);
    if ($state === 'failed') {
        expect(readJobFacts($w))->toBe(['website-price 9000 offered'])->and(readJobSource($second)->state)->toBe('read');
    } else {
        // Busy: the next one would not be answered either. Both are read ten minutes later.
        expect($this->model->asked)->toBe(1)->and(now()->diffInMinutes(Queue::pushed(ReadForFactsJob::class)->last()->delay))->toEqual(10);
        $this->travel(11)->minutes();
        readJobNext($w);
        readJobRun();
        expect(readJobSource($first)->state)->toBe('read')->and(readJobSource($second)->state)->toBe('read');
    }
})->with([
    'refused' => ['refused', false, 'failed'], 'cut' => ['cut', false, 'failed'], 'a wrong shape' => ['shape', false, 'failed'], 'the time is over' => ['time', false, 'failed'],
    'busy' => ['busy', true, 'waiting'],
]);

it('gives up a call that is busy three times', function () {
    $w = readJobCall(readJobFile());
    $this->model->during = fn () => throw new NotRead('busy', later: true);
    foreach ([1, 2, 3, 4] as $try) {
        readJobNext($w);
        $this->travel(11)->minutes();
    }
    expect($this->model->asked)->toBe(3)->and(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'failed', 'reason' => 'busy']);
});

it('does not ask the same question once more by itself when its worker died with it', function () {
    $w = readJobCall(readJobFile());
    // A worker that is killed says nothing any more: the call stays taken.
    $door = readJobDoor($w);
    $hash = CallReader::hash($w['transcript']->segments);
    expect($door->takeToRead(CallReader::source($w['session'], $w['transcript']), ['text_hash' => $hash, 'reader' => 'kf-'.Book::data()['version'], 'prompt' => 'p-test']))->toMatchArray(['try' => 1, 'part' => 0, 'lost' => false]);
    readJobNext($w);
    expect(readJobSource($w)->state)->toBe('reading')->and($this->model->asked)->toBe(0);
    $this->travel(31)->minutes();
    readJobNext($w);
    expect(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'failed', 'reason' => 'lost'])->and($this->model->asked)->toBe(0)
        // Its question may be paid: the person sees what it costs, and asks for it.
        ->and($door->unreadCalls())->toHaveCount(1);
});

it('asks about one part once, also when the queue gives its job a second time', function () {
    $w = readJobCall(readJobFile(), [...READ_CALL_JOB, ...array_fill(0, CallReader::PART, ['Client', 'Good.'])]);
    readJobNext($w);
    $second = Queue::pushed(ReadForFactsJob::class)->last();
    expect($second->going['taken']['part'])->toBe(1)->and($second->uniqueId())->not->toBe($w['client']->id);
    $again = fn () => app(ReadForFacts::class)->next($second->clientId, $second->workspaceId, $second->userId, $second->going);
    $this->model->during = $again;
    $again();
    expect($this->model->asked)->toBe(2)->and(readJobSource($w)->state)->toBe('read');
});

it('gives up a call whose worker died with one of its parts', function () {
    $w = readJobCall(readJobFile(), [...READ_CALL_JOB, ...array_fill(0, CallReader::PART, ['Client', 'Good.'])]);
    readJobNext($w);
    $second = Queue::pushed(ReadForFactsJob::class)->last();
    expect(readJobFacts($w))->toHaveCount(2);
    // Asked, and then nothing was heard of it any more; the queue gives the job to another worker.
    expect(readJobDoor($w)->takePart($second->going['taken'], ReadForFactsJob::SECONDS))->toMatchArray(['part' => 1, 'lost' => false]);
    foreach ([['reading', 1], ['failed', 8]] as [$state, $minutes]) {
        $this->travel($minutes)->minutes();
        app(ReadForFacts::class)->next($second->clientId, $second->workspaceId, $second->userId, $second->going);
        expect(readJobSource($w)->state)->toBe($state)->and($this->model->asked)->toBe(1);
    }
    // Half of a call is not shown as if it were all of it.
    expect(readJobSource($w)->only(['reason', 'parts']))->toBe(['reason' => 'lost', 'parts' => 0])->and(readJobFacts($w))->toBe([]);
});

it('waits for the money of the next month, and for a key, without asking', function (Closure $shut, Closure $open, string $why) {
    $shut();
    $w = readJobCall(readJobFile());
    readJobRun();
    expect(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'waiting', 'reason' => $why])->and(UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(0);

    foreach (range(1, 6) as $night) {
        $night === 6 ? $open() : null;
        $this->travel(1)->days();
        app(ReadForFacts::class)->nightly();
        readJobRun();
    }
    expect(UsageLedgerEntry::query()->withoutGlobalScopes()->count())->toBe(1)->and(readJobSource($w)->state)->toBe('read')->and(readJobFacts($w))->toHaveCount(2);
})->with([
    'no money' => [fn () => app(SettingsRepository::class)->set('client_ai.monthly_usd', 0), fn () => app(SettingsRepository::class)->set('client_ai.monthly_usd', 5), 'money'],
    'no key' => [fn () => app(CredentialVault::class)->put('anthropic', 'api_key', ''), fn () => app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1'), 'key'],
]);

it('writes no word of a call into a log, a job or the source when an error holds one', function () {
    $log = Log::spy();
    $w = readJobCall(readJobFile());
    $this->model->during = fn () => throw new RuntimeException('Bad answer: "The website is five thousand riyals."');
    readJobRun();

    expect(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'failed', 'reason' => 'error']);
    $log->shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => ! str_contains($message.json_encode($context), 'thousand') && ($context['error'] ?? null) === RuntimeException::class);
    $log->shouldNotHaveReceived('warning', fn (string $message, array $context = []): bool => str_contains($message.json_encode($context), 'thousand'));
});

it('reads a long call in parts, each saved by itself, and a line that two parts share once', function () {
    $said = array_fill(0, 2 * CallReader::PART, ['Client', 'Good.']);
    $said[3] = ['Me', 'The website is five thousand riyals.'];
    $said[4] = ['Client', 'Okay, agreed.'];
    // Its yes stands behind the cut: only the next part can see it.
    $said[CallReader::PART - 1] = ['Me', 'The app is three thousand riyals.'];
    $said[CallReader::PART] = ['Client', 'Okay, agreed.'];
    $said[2 * CallReader::PART - 1] = ['Me', 'I will send the contract.'];
    $w = readJobCall(readJobFile(), $said);

    $seen = [];
    $this->model->during = function () use ($w, &$seen): void {
        $seen[] = [readJobSource($w)->state, count(readJobFacts($w))];
    };
    readJobRun();
    expect($this->model->lines)->toBe([450, 450, 40])
        ->and($seen)->toBe([['reading', 0], ['reading', 1], ['reading', 2]])
        ->and(readJobSource($w)->only(['state', 'tries']))->toBe(['state' => 'read', 'tries' => 1])
        ->and(readJobFacts($w))->toBe(['- ? said', 'app-price 3000 accepted', 'website-price 5000 accepted']);
});

it('takes a corrected number at once out of the file, and puts the new one in without asking anybody', function () {
    $w = readJobCall(readJobFile());
    readJobRun();
    app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'five', 'six');

    // The old price is no proof any more from this moment on, and nothing is sure until code looked.
    expect(readJobFacts($w))->toBe([])->and(readJobDoor($w)->reading())->toMatchArray(['done' => 0, 'of' => 1])->and(readJobSource($w)->reason)->toBe('edited');
    readJobRun();
    expect(readJobFacts($w))->toBe(['app-price 3000 offered', 'website-price 6000 accepted'])->and(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'read', 'reason' => null])
        ->and($this->model->asked)->toBe(1)->and(ClientFact::query()->withOpenProof()->count())->toBe(2);

    // Words around it: the same fact, with its proof as the line is now.
    $id = ClientFact::query()->withOpenProof()->where('status', 'accepted')->sole()->id;
    app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'The website is', 'Fine, the website is');
    readJobRun();
    $fact = ClientFact::query()->withOpenProof()->where('status', 'accepted')->sole();
    expect($fact->id)->toBe($id)->and($fact->quote)->toStartWith('Fine, the website')->and($fact->proof_state)->toBe('ok')
        ->and(mb_substr($w['transcript']->refresh()->segments[0]['text'], $fact->quote_start, $fact->quote_end - $fact->quote_start))->toBe($fact->quote);

    // The price is gone from the line.
    app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'six thousand riyals', 'nice');
    readJobRun();
    expect(readJobFacts($w))->toBe(['app-price 3000 offered'])->and($this->model->asked)->toBe(1);

    // And it is put back as it was when it was read: so is what it said, and nobody is asked again.
    app(TranscriptEditor::class)->restoreOriginal($w['transcript']->refresh());
    readJobRun();
    expect(readJobFacts($w))->toBe(['app-price 3000 offered', 'website-price 5000 accepted'])->and($this->model->asked)->toBe(1);
});

it('keeps what the person said is right about words that were corrected later, but without a proof', function () {
    $w = readJobCall(readJobFile());
    readJobRun();
    $deal = ClientFact::query()->where('status', 'accepted')->sole()->id;
    expect(readJobDoor($w)->confirm($deal))->toBeTrue()->and(readJobDoor($w)->deal())->toHaveCount(1);

    app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'The website is', 'So the website is');
    readJobRun();
    expect(readJobDoor($w)->deal())->toHaveCount(1)->and(ClientFact::query()->find($deal)->only(['status', 'verdict', 'proof_state']))->toBe(['status' => 'agreed', 'verdict' => 'right', 'proof_state' => 'ok']);

    // Another number stands there now: the old one is no deal, and the new one waits for the person.
    app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'five', 'six');
    readJobRun();
    expect(readJobDoor($w)->deal())->toBe([])->and(ClientFact::query()->find($deal)->proof_state)->toBe('waiting')
        ->and(array_map(fn (array $fact): int => $fact['value']['value'], readJobDoor($w)->waiting()))->toBe([6000]);

    // And back: the deal stands again.
    app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'six', 'five');
    readJobRun();
    expect(array_values(array_map(fn (array $fact): int => $fact['value']['value'], readJobDoor($w)->deal())))->toBe([5000])->and(ClientFact::query()->where('status', 'agreed')->sole()->id)->toBe($deal)->and($this->model->asked)->toBe(1);
});

it('never leaves a price with a thing when its line is about another thing by now', function (bool $isRight) {
    $w = readJobCall(readJobFile());
    readJobRun();
    $isRight ? readJobDoor($w)->confirm(ClientFact::query()->where('status', 'accepted')->sole()->id) : null;
    app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'The website is five', 'The app is five');
    readJobRun();
    expect(readJobFacts($w))->toBe(['app-price 3000 offered', 'app-price 5000 accepted'])->and(readJobDoor($w)->deal())->toBe([])->and($this->model->asked)->toBe(1);

    app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'The app is five', 'The website is five');
    readJobRun();
    expect(readJobFacts($w))->toBe(['app-price 3000 offered', 'website-price 5000 '.($isRight ? 'agreed' : 'accepted')]);
})->with(['nobody looked at it yet' => [false], 'the person said it is right' => [true]]);

it('gives each of two prices to the other thing when their names are put right, and back', function () {
    $w = readJobCall(readJobFile(), [['Me', 'The website is five thousand riyals, the app is three thousand riyals.'], ['Client', 'I must think about it.']]);
    readJobRun();
    $asHeard = ['app-price 3000 offered', 'website-price 5000 offered'];
    $asSaid = ['app-price 5000 offered', 'website-price 3000 offered'];
    expect(readJobFacts($w))->toBe($asHeard);

    foreach ([1, 2] as $time) {
        app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'The website is five thousand riyals, the app is', 'The app is five thousand riyals, the website is');
        readJobRun();
        expect(readJobFacts($w))->toBe($asSaid, "put right, time $time");
        app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'The app is five thousand riyals, the website is', 'The website is five thousand riyals, the app is');
        readJobRun();
        expect(readJobFacts($w))->toBe($asHeard, "back, time $time");
    }
    expect($this->model->asked)->toBe(1)->and(ClientFact::query()->count())->toBe(4);
});

it('gives a deal back when the yes to it was changed by mistake and is put back', function (bool $isRight) {
    $w = readJobCall(readJobFile());
    readJobRun();
    $deal = ClientFact::query()->where('status', 'accepted')->sole()->id;
    $isRight ? readJobDoor($w)->confirm($deal) : null;
    // Twice, because the offer that stands in for the deal is there already the second time.
    foreach ([1, 2] as $time) {
        app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'Okay, agreed', 'Okay, wait');
        readJobRun();
        expect(readJobFacts($w))->toBe(['app-price 3000 offered', 'website-price 5000 offered'], "gone, time $time");
        app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'Okay, wait', 'Okay, agreed');
        readJobRun();
        expect(readJobFacts($w))->toBe(['app-price 3000 offered', 'website-price 5000 '.($isRight ? 'agreed' : 'accepted')], "back, time $time")
            ->and(ClientFact::query()->withOpenProof()->whereNotNull('answer')->sole()->id)->toBe($deal);
    }
    expect($this->model->asked)->toBe(1)->and(ClientFact::query()->count())->toBe(3);
})->with(['nobody looked at it yet' => [false], 'the person said it is right' => [true]]);

it('reads a call anew when it shows another version of its words', function () {
    $w = readJobCall(readJobFile());
    readJobRun();
    // As Retranscriber::choose does it: the two change places in the database, and the recording is touched.
    $better = $w['session']->transcripts()->create(['kind' => TranscriptKind::Alternate, 'provider' => 'soniox', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'x',
        'segments' => readJobLines([['Me', 'The website is seven thousand riyals.'], ['Client', 'Okay, agreed.']]), 'completed_at' => now()]);
    DB::table('transcripts')->where('id', $w['transcript']->id)->update(['kind' => 'swap']);
    DB::table('transcripts')->where('id', $better->id)->update(['kind' => TranscriptKind::Final->value]);
    DB::table('transcripts')->where('id', $w['transcript']->id)->update(['kind' => TranscriptKind::Alternate->value]);
    $this->travel(5)->seconds();
    $w['session']->touch();
    expect(readJobSource($w)->only(['state', 'transcript_id']))->toBe(['state' => 'waiting', 'transcript_id' => $better->id]);

    readJobRun();
    expect(readJobFacts($w))->toBe(['website-price 7000 accepted'])->and($this->model->asked)->toBe(2)->and(ClientFact::query()->count())->toBe(1);
});

it('forgets in the old file what a moved call said, and reads it in the new one', function () {
    $w = readJobCall(readJobFile());
    $stays = readJobCall($w, [['Me', 'The website is eight thousand riyals.'], ['Client', 'Good.']], ['started_at' => now()->subHours(3), 'ended_at' => now()->subHours(2)]);
    readJobRun();
    readJobDoor($w)->confirm(ClientFact::query()->where('status', 'accepted')->sole()->id);
    $other = [...$w, 'client' => Client::factory()->create(['user_id' => $w['user']->id, 'workspace_id' => $w['client']->workspace_id, 'name' => 'Another Invented'])];

    $w['session']->refresh()->update(['client_id' => $other['client']->id]);
    // At once, before anything is read; also what the person said was right, and the topic that only this call had named.
    expect(readJobFacts($w))->toBe(['website-price 8000 offered'])->and(array_column(readJobDoor($w)->topics(), 'slug'))->toBe(['website-price'])
        ->and(ClientFact::query()->where('capture_session_id', $w['session']->id)->count())->toBe(0);
    readJobRun();
    expect(readJobFacts($other))->toBe(['app-price 3000 offered', 'website-price 5000 accepted'])->and(readJobDoor($other)->deal())->toBe([])->and(readJobSource($w)->client_id)->toBe($other['client']->id)
        ->and(readJobSource($stays)->state)->toBe('read')->and($this->model->asked)->toBe(3);

    // To the Inbox: nobody knows it any more.
    $w['session']->update(['client_id' => null]);
    readJobRun();
    expect(readJobFacts($other))->toBe([])->and(readJobDoor($other)->topics())->toBe([])->and(readJobSource($w))->toBeNull()->and($this->model->asked)->toBe(3);
});

it('reads a new call that is taken out of the Inbox, and leaves an old one to the person', function (int $days, int $asked) {
    $w = readJobCall($file = readJobFile(), call: ['client_id' => null, 'started_at' => now()->subDays($days)->subHour(), 'ended_at' => now()->subDays($days)]);
    expect($this->model->asked)->toBe(0);
    $w['session']->update(['client_id' => $file['client']->id]);
    readJobRun();
    expect($this->model->asked)->toBe($asked);
})->with(['yesterday' => [1, 1], 'last month' => [31, 0]]);

it('asks once which of two voices is the person, and until then nobody said yes', function () {
    $two = fn (array $said): array => array_map(fn (array $line): array => [['Me' => 'A', 'Client' => 'B'][$line[0]], $line[1]], $said);
    $w = readJobCall(readJobFile(), $two(READ_CALL_JOB));
    readJobRun();
    expect(ClientFact::query()->where('status', 'accepted')->count())->toBe(0)->and(readJobDoor($w)->askWho())->toBe([$w['session']->id])
        ->and(app(ReadForFacts::class)->iAm($w['session'], 'C'))->toBeFalse()->and(app(ReadForFacts::class)->iAm($w['session'], 'A'))->toBeTrue()->and(readJobDoor($w)->askWho())->toBe([]);

    readJobRun();
    expect(readJobFacts($w))->toBe(['app-price 3000 offered', 'website-price 5000 accepted'])->and(ClientFact::query()->where('status', 'accepted')->sole()->said_by)->toBe('me')
        ->and(readJobSource($w)->only(['state', 'reason', 'my_speaker']))->toBe(['state' => 'read', 'reason' => null, 'my_speaker' => 'A'])->and(app(ReadForFacts::class)->iAm($w['session'], 'A'))->toBeFalse();
});

it('asks nobody about one voice, three voices, or a call whose sides are known', function (array $labels) {
    $w = readJobCall(readJobFile(), array_map(fn (string $label): array => [$label, 'Good morning.'], $labels));
    readJobRun();
    expect(readJobDoor($w)->askWho())->toBe([])->and(readJobSource($w)->state)->toBe('read');
})->with([[['A', 'A']], [['A', 'B', 'C']], [['Me', 'Client']], [['Me', 'Speaker 2']]]);

it('leaves out what was uploaded or sent, because nobody knows its day, and what has no words', function () {
    $w = readJobFile();
    $sent = readJobCall($w, call: ['origin' => CaptureSession::ORIGIN_REQUESTED]);
    $empty = readJobCall($w, [['Me', ' '], ['Client', '']]);
    readJobRun();
    expect($this->model->asked)->toBe(0)->and(readJobSource($sent)->only(['state', 'reason']))->toBe(['state' => 'skipped', 'reason' => 'date'])
        ->and(readJobSource($empty)->only(['state', 'reason']))->toBe(['state' => 'skipped', 'reason' => 'empty'])->and(readJobDoor($w)->reading())->toMatchArray(['done' => 0, 'of' => 0]);
});

it('waits for the second engine that still hears an unsure word, a quarter of an hour at most', function () {
    app(CredentialVault::class)->put('elevenlabs', 'api_key', 'test-1234567890');
    $w = readJobFile();
    $call = readJobCall($w);
    $unsure = readJobLines(READ_CALL_JOB);
    $unsure[2]['uncertain'] = true;
    $call['transcript']->update(['segments' => $unsure]);
    $this->travel(2)->minutes();
    $run = fn () => readJobNext($w);
    $run();
    expect($this->model->asked)->toBe(0)->and(readJobSource($call)->state)->toBe('waiting');

    $this->travel(14)->minutes();
    $run();
    expect($this->model->asked)->toBe(1)->and(readJobSource($call)->state)->toBe('read');
});

it('says what the old calls cost before anything is paid, and reads them the newest first, behind the new ones', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], [], 'off');
    $w = readJobFile();
    $old = array_map(fn (int $days): array => readJobCall($w, [['Me', "The website is {$days} thousand riyals."], ['Client', 'Good.']], ['started_at' => now()->subDays($days * 30), 'ended_at' => now()->subDays($days * 30), 'duration_ms' => 1_800_000]), [2, 1, 3]);
    readJobCall($w, call: ['origin' => CaptureSession::ORIGIN_IMPORTED, 'started_at' => now()->subDays(40), 'ended_at' => now()->subDays(40)]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    $reading = app(ReadForFacts::class);

    expect($reading->priceOf($w['client']))->toBe(['calls' => 3, 'minutes' => 90, 'usd' => 0.6])
        ->and($reading->readOld($w['client'], $w['user'], 0.4))->toBeNull()->and($this->model->asked)->toBe(0)->and(ClientFactSource::query()->count())->toBe(0)
        ->and($reading->readOld($w['client'], $w['user'], 0.6))->toBe(3);
    $new = readJobCall($w);

    $order = [];
    $this->model->during = function () use (&$order): void {
        $order[] = ClientFactSource::query()->where('state', 'reading')->sole()->capture_session_id;
    };
    readJobRun();
    expect($order)->toBe([$new['session']->id, $old[1]['session']->id, $old[0]['session']->id, $old[2]['session']->id])
        ->and($reading->priceOf($w['client']))->toBe(['calls' => 0, 'minutes' => 0, 'usd' => 0.0])->and($reading->readOld($w['client'], $w['user'], 0.0))->toBe(0);
});

it('finds at night a call that no job was told about', function () {
    $file = readJobFile();
    $w = readJobShut(fn (): array => readJobCall($file, call: ['started_at' => now()->subHours(5), 'ended_at' => now()->subHours(4)]));
    Queue::assertNothingPushed();
    app(ReadForFacts::class)->nightly();
    readJobRun();
    expect(readJobFacts($w))->toHaveCount(2);
});

it('gives a promise the real last day of its words, where the one who said it is', function (string $said, string $zone, ?string $due) {
    $this->travelTo('2026-12-22 15:00:00'); // A Tuesday.
    $w = readJobFile();
    $w['user']->forceFill(['timezone' => $zone])->save();
    $w = readJobCall($w, [['Me', $said], ['Client', 'Good.']]);
    readJobRun();
    expect(ClientFact::query()->sole()->value['due'] ?? null)->toBe($due);
})->with([
    'English, the week ends on Sunday' => ['I will send the contract next week.', 'Asia/Karachi', '2027-01-03'],
    'English, the week ends on Saturday' => ['I will send the contract next week.', 'Asia/Riyadh', '2027-01-02'],
    'Arabic' => ['سأرسل العقد الأسبوع القادم', 'Asia/Dubai', '2027-01-03'],
    'Urdu' => ['میں کنٹریکٹ اگلے ہفتے بھیج دوں گا', 'Asia/Karachi', '2027-01-03'],
    'a weekday' => ['I will send the contract by Friday.', 'Asia/Karachi', '2026-12-25'],
    'the date of that very day, west of London' => ['I will send the contract on Tuesday 22 December.', 'America/New_York', '2026-12-22'],
    'no day' => ['I will send the contract.', 'Asia/Karachi', null],
]);

it('counts the pauses of a call into the moment of what was said after them', function () {
    $w = readJobCall(readJobFile(), call: ['pauses' => [['at_ms' => 15_000, 'paused_ms' => 300_000]]]);
    readJobRun();
    $at = ClientFact::query()->orderBy('start_ms')->get()->map(fn (ClientFact $fact): int => (int) $w['session']->started_at->diffInSeconds($fact->happened_at))->all();
    expect($at)->toBe([0, 20 + 300]);
});

/** A call of last month that nobody read and nobody asked for. */
function readJobOld(array $w, array $said = READ_CALL_JOB): array
{
    return readJobShut(fn (): array => readJobCall($w, $said, ['started_at' => now()->subDays(31)->subHour(), 'ended_at' => now()->subDays(31)]));
}

/** From now on no fact takes corrected words, and the error holds a line of the call. */
function readJobRefuses(): void
{
    ClientFact::updating(fn (ClientFact $fact) => $fact->isDirty('quote') ? throw new RuntimeException('The website is five thousand riyals.') : null);
}

it('leaves an old call that nobody asked for alone, whatever is done to it', function (Closure $do) {
    $w = readJobOld(readJobFile());
    $this->travel(5)->seconds();
    $do($w);
    readJobRun();
    expect($this->model->asked)->toBe(0)->and(readJobSource($w))->toBeNull();
})->with([
    'a word is put right' => [fn (array $w) => app(TranscriptEditor::class)->replace($w['transcript'], 'must', 'have to')],
    'a picture is added or taken away' => [fn (array $w) => $w['session']->touch()],
    'it is written down anew' => [function (array $w): void {
        $w['transcript']->update(['status' => TranscriptStatus::Processing]);
        $w['transcript']->update(['status' => TranscriptStatus::Completed, 'segments' => readJobLines([['Me', 'The website is nine thousand riyals.'], ['Client', 'Good.']])]);
    }],
]);

it('looks at corrected words also while another call waits for money', function () {
    $w = readJobFile();
    $read = readJobCall($w);
    readJobRun();
    expect(readJobFacts($w))->toHaveCount(2);
    app(SettingsRepository::class)->set('client_ai.monthly_usd', 0);
    $waits = readJobCall($w, [['Me', 'The website is nine thousand riyals.'], ['Client', 'Good.']], ['started_at' => now()->subHours(3), 'ended_at' => now()->subHours(2)]);
    readJobRun();
    expect(readJobSource($waits)->only(['state', 'reason']))->toBe(['state' => 'waiting', 'reason' => 'money']);

    $this->travel(1)->hours();
    app(TranscriptEditor::class)->replace($read['transcript']->refresh(), 'I must think', 'I have to think');
    readJobRun();
    $soon = readJobSource($read)->state;
    foreach ([1, 2, 3] as $night) {
        $this->travel(1)->days();
        app(ReadForFacts::class)->nightly();
        readJobRun();
    }
    expect([$soon, readJobSource($read)->state, count(readJobFacts($w))])->toBe(['read', 'read', 2]);
});

it('one call that cannot be looked at again does not stop the others of its file', function () {
    $w = readJobCall(readJobFile(), call: ['started_at' => now()->subHours(3), 'ended_at' => now()->subHours(2)]);
    readJobRun();
    // Any error of the second look: here the row is refused, as MariaDB does with a value that is too long.
    readJobRefuses();
    app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'The website is', 'So the website is');
    $next = readJobCall($w, [['Me', 'The website is nine thousand riyals.'], ['Client', 'Good.']]);
    readJobRun();
    foreach ([1, 2, 3] as $night) {
        $this->travel(1)->days();
        app(ReadForFacts::class)->nightly();
        readJobRun();
    }
    expect(readJobSource($next)->state)->toBe('read');
});

it('a recording whose day nobody knows is not read because somebody says which voice is theirs', function () {
    $w = readJobCall(readJobFile(), [['A', 'The website is five thousand riyals.'], ['B', 'Okay, agreed.']], ['origin' => CaptureSession::ORIGIN_IMPORTED]);
    readJobRun();
    expect(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'skipped', 'reason' => 'date']);
    app(ReadForFacts::class)->iAm($w['session'], 'A');
    readJobRun();
    expect($this->model->asked)->toBe(0)->and(readJobSource($w)->state)->toBe('skipped');
});

it('a part whose call was taken anew meanwhile is not asked, and not paid', function (Closure $anew) {
    $w = readJobCall(readJobFile(), [['A', 'The website is five thousand riyals.'], ['B', 'Okay, agreed.'], ...array_fill(0, CallReader::PART, ['B', 'Good.'])]);
    readJobNext($w);
    $second = Queue::pushed(ReadForFactsJob::class)->last();
    expect($second->going['taken']['part'])->toBe(1)->and($this->model->asked)->toBe(1);
    $anew($w);
    $asked = $this->model->asked;
    app(ReadForFacts::class)->next($second->clientId, $second->workspaceId, $second->userId, $second->going);
    expect($this->model->asked)->toBe($asked);
})->with([
    'the person said which voice is theirs' => [fn (array $w) => app(ReadForFacts::class)->iAm($w['session'], 'A')],
    'its job waited behind others for longer than half an hour' => [function (array $w): void {
        test()->travel(31)->minutes();
        readJobNext($w);
    }],
]);

it('a long call that is busy in its last part does not pay for the first ones again', function () {
    $w = readJobCall(readJobFile(), [...READ_CALL_JOB, ...array_fill(0, CallReader::PART, ['Client', 'Good.'])]);
    $this->model->during = fn (int $question) => $question === 2 ? throw new NotRead('busy', later: true) : null;
    readJobRun();
    $this->travel(11)->minutes();
    readJobNext($w);
    readJobRun();
    // Part one, part two (busy), part two again.
    expect(readJobSource($w)->state)->toBe('read')->and($this->model->asked)->toBe(3);
});

it('nothing of a person who left the workspace is read on its bill', function () {
    $w = readJobCall(readJobFile());
    $workspace = Workspace::query()->findOrFail($w['client']->workspace_id);
    $boss = User::factory()->create();
    $workspace->members()->attach($boss->id, ['role' => 'owner']);
    app(Workspaces::class)->removeMember($workspace, $w['user']);
    expect($workspace->members()->whereKey($w['user']->id)->exists())->toBeFalse();
    readJobRun();
    app(ReadForFacts::class)->nightly();
    readJobRun();
    expect($this->model->asked)->toBe(0);
});

it('tries corrected words again later, and lets the person ask for the call when that fails for good', function () {
    $w = readJobCall(readJobFile());
    readJobRun();
    readJobRefuses();
    $log = Log::spy();
    app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'The website is', 'So the website is');
    readJobRun();
    expect(readJobSource($w)->only(['state', 'reason', 'tries']))->toBe(['state' => 'waiting', 'reason' => 'edited', 'tries' => 1])->and(readJobDoor($w)->nextToRead())->toBeNull();
    foreach ([2, 3] as $try) {
        $this->travel(11)->minutes();
        readJobRun();
    }
    expect(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'failed', 'reason' => 'error'])->and(readJobDoor($w)->unreadCalls())->toHaveCount(1)->and($this->model->asked)->toBe(1);
    $log->shouldNotHaveReceived('warning', fn (...$said): bool => str_contains((string) json_encode($said), 'thousand'));
});

it('asks the next part of a call before anything new, and gives up on that part alone', function () {
    $w = readJobCall(readJobFile(), [...READ_CALL_JOB, ...array_fill(0, CallReader::PART, ['Client', 'Good.'])]);
    $this->model->during = fn (int $question) => $question > 1 ? throw new NotRead('busy', later: true) : null;
    readJobRun();
    $parts = Queue::pushed(ReadForFactsJob::class)->filter(fn (ReadForFactsJob $job): bool => $job->going !== null);
    expect($parts->pluck('queue')->unique()->all())->toBe(['madad-reading-next'])
        ->and(collect(app(Schedule::class)->events())->contains(fn ($event): bool => str_contains((string) $event->command, '--queue=madad-reading-next,madad-reading ')))->toBeTrue();
    foreach (range(1, 5) as $later) {
        $this->travel(11)->minutes();
        readJobRun();
    }
    // Part one once, part two three times.
    expect($this->model->asked)->toBe(4)->and(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'failed', 'reason' => 'busy']);
});

it('does not read an old call in its new file when it was never read in the old one', function (?string $state, int $asked) {
    $w = readJobOld(readJobFile());
    if ($state !== null) {
        readJobDoor($w)->waits(CallReader::source($w['session'], $w['transcript']), reason: 'asked');
        ClientFactSource::query()->update(['state' => $state]);
    }
    $other = Client::factory()->create(['user_id' => $w['user']->id, 'workspace_id' => $w['client']->workspace_id]);
    $w['session']->update(['client_id' => $other->id]);
    readJobRun();
    expect($this->model->asked)->toBe($asked);
})->with(['never asked for' => [null, 0], 'could not be read' => ['failed', 0], 'waited' => ['waiting', 1], 'was read' => ['read', 1]]);

it('starts every file in turn at night, also behind those that cannot be read', function () {
    $files = [];
    foreach (range(1, 3) as $n) {
        $w = readJobOld(readJobFile());
        readJobDoor($w)->waits(CallReader::source($w['session'], $w['transcript']), reason: 'asked');
        $files[] = $w['client']->id;
    }
    sort($files);
    $ids = fn (array $rows): array => array_column($rows, 'client');
    expect($ids(ProjectFacts::whereSourcesWait(2)))->toBe([$files[0], $files[1]])->and($ids(ProjectFacts::whereSourcesWait(2, $files[1])))->toBe([$files[2]]);
    foreach ([1, 2] as $night) {
        app(ReadForFacts::class)->nightly();
        expect(Queue::pushed(ReadForFactsJob::class)->pluck('clientId')->unique()->sort()->values()->all())->toBe($files);
    }
});

it('finds a call at night that no reader was told about, and only that one', function () {
    $w = readJobFile();
    $known = readJobCall($w, call: ['started_at' => now()->subHours(3), 'ended_at' => now()->subHours(2)]);
    $missed = readJobShut(fn (): array => readJobCall($w, call: ['started_at' => now()->subHours(5), 'ended_at' => now()->subHours(4)]));
    expect(ProjectFacts::missed(now()->subDays(2), now()->subHour(), 10))->toBe([$missed['session']->id]);
    readJobRun();
    app(ReadForFacts::class)->nightly();
    readJobRun();
    expect($this->model->asked)->toBe(2)->and(ProjectFacts::missed(now()->subDays(2), now()->subHour(), 10))->toBe([])->and(readJobSource($known)->state)->toBe('read');
});

/** A call of three parts: a price of the website in the first, of the app in the second, a promise in the last. */
function readJobLong(array $w): array
{
    $said = array_fill(0, 2 * CallReader::PART, ['Client', 'Good.']);
    $said[3] = ['Me', 'The website is five thousand riyals.'];
    $said[CallReader::PART + 100] = ['Me', 'The app is three thousand riyals.'];
    $said[2 * CallReader::PART - 1] = ['Me', 'I will send the contract.'];

    return readJobCall($w, $said);
}

it('goes on after the part that was paid last, whatever came between', function (Closure $stops, Closure $again, array $state) {
    $w = readJobLong(readJobFile());
    $this->model->during = fn (int $question) => $question === 2 ? $stops($w) : null;
    readJobRun();
    expect(readJobSource($w)->only(['state', 'reason', 'parts']))->toBe([...$state, 'parts' => 2])->and($this->model->lines)->toBe([450, 450]);

    $again();
    $this->travel(1)->days();
    Cache::flush();
    app(ReadForFacts::class)->nightly();
    readJobRun();
    expect($this->model->lines)->toBe([450, 450, 40])->and(readJobFacts($w))->toBe(['- ? said', 'app-price 3000 offered', 'website-price 5000 offered'])
        ->and(readJobSource($w)->only(['state', 'parts']))->toBe(['state' => 'read', 'parts' => 0]);
})->with([
    'the money of the month is used up' => [fn (array $w) => app(SettingsRepository::class)->set('client_ai.monthly_usd', 0), fn () => app(SettingsRepository::class)->set('client_ai.monthly_usd', 5), ['state' => 'waiting', 'reason' => 'money']],
    'the page is switched off' => [fn (array $w) => app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], [], 'off'), fn () => app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone'), ['state' => 'reading', 'reason' => 'next']],
    'the notes of the file are off' => [fn (array $w) => $w['client']->update(['ai_notes' => false]), fn () => Client::query()->update(['ai_notes' => true]), ['state' => 'reading', 'reason' => 'next']],
]);

it('pays for each part once when a line is corrected between two of them, and shows the line as it is', function () {
    $w = readJobLong(readJobFile());
    $this->model->during = fn (int $question) => $question === 2 ? app(TranscriptEditor::class)->replace($w['transcript'], 'five', 'six') : null;
    readJobRun();
    expect($this->model->asked)->toBe(3)->and(readJobFacts($w))->toBe(['- ? said', 'app-price 3000 offered', 'website-price 6000 offered'])->and(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'read', 'reason' => null]);
});

it('shows the first part of a long call again when a line was changed and put back while the next one was read', function () {
    $w = readJobLong(readJobFile());
    $this->model->during = function (int $question) use ($w): void {
        $words = [2 => ['five', 'six'], 3 => ['six', 'five']][$question] ?? null;
        $words === null ? null : app(TranscriptEditor::class)->replace($w['transcript']->refresh(), ...$words);
    };
    readJobRun();
    expect($this->model->asked)->toBe(3)->and(readJobFacts($w))->toBe(['- ? said', 'app-price 3000 offered', 'website-price 5000 offered'])->and(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'read', 'reason' => null]);
});

it('hides the old price of a call that is read in part and waits, as soon as its line is corrected', function () {
    $w = readJobLong(readJobFile());
    $this->model->during = fn () => app(SettingsRepository::class)->set('client_ai.monthly_usd', 0);
    readJobRun();
    expect(readJobFacts($w))->toBe(['website-price 5000 offered'])->and(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'waiting', 'reason' => 'money']);
    app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'five', 'six');
    expect(readJobFacts($w))->toBe([]);

    $this->model->during = null;
    app(SettingsRepository::class)->set('client_ai.monthly_usd', 5);
    $this->travel(1)->days();
    app(ReadForFacts::class)->nightly();
    readJobRun();
    expect(readJobFacts($w))->toBe(['- ? said', 'app-price 3000 offered', 'website-price 6000 offered'])->and($this->model->lines)->toBe([450, 450, 40]);
});

it('looks at words that were saved right before the call was taken with the old ones', function () {
    $w = readJobCall(readJobFile());
    // The worker has the words in its hand when the correction is saved, and takes the call after that.
    $door = readJobDoor($w);
    $old = $w['transcript']->fresh();
    app(TranscriptEditor::class)->replace($w['transcript'], 'five', 'six');
    app(CallReader::class)->read($door, $w['client'], $w['user'], $w['session'], $old, null);
    expect(readJobFacts($w))->toBe([])->and(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'waiting', 'reason' => 'edited']);
    readJobRun();
    expect(readJobFacts($w))->toBe(['app-price 3000 offered', 'website-price 6000 accepted'])->and($this->model->asked)->toBe(1);
});

it('lets the last of two prices stand also when the cut between two parts is right behind the first', function () {
    foreach ([20, CallReader::PART - CallReader::COMMON / 2 - 2] as $at) {
        $said = array_fill(0, CallReader::PART + 100, ['Client', 'Good.']);
        $said[$at] = ['Me', 'The website is five thousand riyals.'];
        $said[$at + 2] = ['Me', 'The website is four thousand riyals.'];
        $w = readJobCall(readJobFile(), $said);
        readJobRun();
        expect(readJobFacts($w))->toBe(['website-price 4000 offered'], "line $at");
    }
});

it('finds at night what was corrected or moved while the page was switched off', function () {
    $w = readJobCall(readJobFile());
    $moves = readJobCall($w, [['Me', 'The app is nine thousand riyals.'], ['Client', 'Good.']]);
    readJobRun();
    $other = [...$w, 'client' => Client::factory()->create(['user_id' => $w['user']->id, 'workspace_id' => $w['client']->workspace_id])];
    // In the very second in which it was read.
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], [], 'off');
    app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'five', 'six');
    $moves['session']->refresh()->update(['client_id' => $other['client']->id]);
    readJobRun();
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');

    $this->travel(5)->minutes();
    app(ReadForFacts::class)->nightly();
    readJobRun();
    expect(readJobFacts($w))->toBe(['app-price 3000 offered', 'website-price 6000 accepted'])->and(readJobFacts($other))->toBe(['app-price 9000 offered'])
        ->and(ClientFact::query()->where(['client_id' => $w['client']->id, 'capture_session_id' => $moves['session']->id])->count())->toBe(0)
        // Paid again only for the call that is in another file now.
        ->and($this->model->asked)->toBe(3)->and(ProjectFacts::changed(10))->toBe([]);
});

it('leaves no half of a call behind when a part was lost with its job, whoever finds that out', function (bool $edited) {
    $w = readJobLong(readJobFile());
    readJobNext($w);
    readJobDoor($w)->takePart(Queue::pushed(ReadForFactsJob::class)->last()->going['taken'], ReadForFactsJob::SECONDS);
    $edited ? app(TranscriptEditor::class)->replace($w['transcript'], 'five', 'six') : null;
    expect(ClientFact::query()->count())->toBe(1);

    Queue::fake(); // The queue has lost the job as well.
    $this->travel(1)->days();
    Cache::flush();
    app(ReadForFacts::class)->nightly();
    readJobRun();
    expect(readJobSource($w)->only(['state', 'reason', 'parts']))->toBe(['state' => 'failed', 'reason' => 'lost', 'parts' => 0])->and(ClientFact::query()->count())->toBe(0)->and($this->model->asked)->toBe(1);
})->with(['the words are the same' => [false], 'a line was corrected since' => [true]]);

it('takes the old price away at once also while this person does not have the page', function () {
    $w = readJobCall(readJobFile());
    readJobRun();
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], [User::factory()->create()->id], 'off');
    app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'five', 'six');
    expect(readJobFacts($w))->toBe([])->and(readJobSource($w)->only(['state', 'reason']))->toBe(['state' => 'waiting', 'reason' => 'edited']);

    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    $this->travel(1)->days();
    app(ReadForFacts::class)->nightly();
    readJobRun();
    expect(readJobFacts($w))->toBe(['app-price 3000 offered', 'website-price 6000 accepted'])->and($this->model->asked)->toBe(1);
});

it('hides nothing at night when only the notes of a transcript were saved', function () {
    $w = readJobCall(readJobFile());
    readJobRun();
    $this->travel(5)->minutes();
    $w['transcript']->refresh()->update(['meta' => ['summary' => 'x']]);
    expect(ProjectFacts::changed(10))->toBe([['recording' => $w['session']->id, 'client' => $w['client']->id]]);
    $this->travel(1)->seconds(); // One saved in the very second of the look is looked at once more.
    app(ReadForFacts::class)->nightly();
    expect(readJobFacts($w))->toHaveCount(2)->and(readJobSource($w)->state)->toBe('read')->and(ProjectFacts::changed(10))->toBe([]);
});

it('reads a call whose every line was unsure once a person put its words right', function (int $days, int $asked) {
    $w = readJobFile();
    $session = CaptureSession::factory()->create(['user_id' => $w['user']->id, 'client_id' => $w['client']->id, 'workspace_id' => $w['client']->workspace_id, 'started_at' => now()->subMinutes(12), 'ended_at' => now()->subMinutes(2)]);
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'x', 'completed_at' => now()->subHour(),
        'segments' => array_map(fn (array $line): array => [...$line, 'uncertain' => true], readJobLines(READ_CALL_JOB))]);
    readJobRun();
    expect($this->model->asked)->toBe(0)->and(ClientFactSource::query()->sole()->only(['state', 'reason']))->toBe(['state' => 'skipped', 'reason' => 'empty']);

    $this->travel($days)->days();
    app(TranscriptEditor::class)->edit($transcript->refresh(), [0 => 'The website is five thousand riyals now.', 1 => 'Okay, agreed.']);
    readJobRun();
    // By itself while it is new; later the person sees the price first.
    expect($this->model->asked)->toBe($asked)->and(readJobDoor($w)->unreadCalls())->toHaveCount(1 - $asked);
})->with(['the same day' => [0, 1], 'a month later' => [31, 0]]);

it('takes the names a call gave to things with it when it is deleted for good', function () {
    $w = readJobCall(readJobFile());
    $stays = readJobCall($w, [['Me', 'The website is nine thousand riyals.'], ['Client', 'Good.']]);
    readJobRun();
    expect(array_column(readJobDoor($w)->topics(), 'slug'))->toEqualCanonicalizing(['website-price', 'app-price']);
    // How the person's name is written in the other alphabets was paid for, and has nothing to do with this call.
    $forms = NameForms::idOf('Khalid');
    readJobDoor($w)->saveTopic($forms, 'person', ['en' => 'Khalid', 'ar' => 'خالد'], 'ai');
    $w['session']->refresh()->delete();
    expect(ClientTopic::query()->count())->toBe(3); // It can still come back out of Trash.
    $w['session']->forceDelete();
    expect(ClientTopic::query()->pluck('slug')->all())->toEqualCanonicalizing(['website-price', $forms])->and(readJobFacts($stays))->toBe(['website-price 9000 offered']);
    // With its file there is nothing left to do.
    $stays['client']->forceDelete();
    expect(ClientTopic::query()->count())->toBe(0);
});

it('gives the deal back its place when the call that had taken it belongs to somebody else', function () {
    $w = readJobCall(readJobFile(), [['Me', 'The website is five thousand riyals.'], ['Client', 'Okay, agreed.']], ['started_at' => now()->subHours(5), 'ended_at' => now()->subHours(4)]);
    readJobRun();
    $prices = fn (): array => array_values(array_map(fn (array $fact): int => $fact['value']['value'], readJobDoor($w)->deal()));
    $yes = fn () => readJobDoor($w)->confirm(array_values(readJobDoor($w)->waiting())[0]['id']);
    $yes();
    $wrong = readJobCall($w, [['Me', 'The website is six thousand riyals.'], ['Client', 'Okay, agreed.']]);
    readJobRun();
    $yes();
    expect($prices())->toBe([6000]);
    $wrong['session']->refresh()->update(['client_id' => null]);
    readJobRun();
    expect($prices())->toBe([5000]);
});

it('leaves a deal behind the later one from another call when the call between them is moved away', function () {
    $deal = fn (array $w, string $price, int $hours): array => readJobCall($w, [['Me', "The website is $price thousand riyals."], ['Client', 'Okay, agreed.']], ['started_at' => now()->subHours($hours), 'ended_at' => now()->subHours($hours - 1)]);
    $w = readJobFile();
    [, $wrong] = [$deal($w, 'five', 9), $deal($w, 'six', 6), $last = $deal($w, 'seven', 3)];
    readJobRun();
    $door = readJobDoor($w);
    foreach (['five', 'six', 'seven'] as $price) {
        $door->confirm(ClientFact::query()->get()->sole(fn (ClientFact $fact): bool => str_contains($fact->quote, $price))->id);
    }
    $fact = fn (string $price): ClientFact => ClientFact::query()->get()->sole(fn (ClientFact $one): bool => str_contains($one->quote, $price));
    expect($fact('five')->replaced_by)->toBe($fact('six')->id)->and($fact('six')->replaced_by)->toBe($fact('seven')->id);

    $wrong['session']->refresh()->update(['client_id' => null]);
    readJobRun();
    expect($fact('five')->replaced_at)->not->toBeNull()->and($fact('five')->replaced_by)->toBe($fact('seven')->id)->and(array_column($door->deal(), 'id'))->toBe([$fact('seven')->id]);

    // A call that is deleted was about this file all the same: what it had replaced stays replaced.
    $last['session']->refresh()->forceDelete();
    expect($fact('five')->replaced_at)->not->toBeNull()->and($door->deal())->toBe([]);
});

it('looks at corrected words in the lane that goes first, and reads no call before its time because of them', function () {
    $w = readJobCall(readJobFile());
    readJobRun();
    $new = readJobCall($w, [['Me', 'The app is nine thousand riyals.'], ['Client', 'Good.']]);
    app(TranscriptEditor::class)->replace($w['transcript']->refresh(), 'five', 'six');

    [$minute, $look] = Queue::pushed(ReadForFactsJob::class)->slice(-2)->values()->all();
    expect([$minute->queue, $minute->look, $minute->uniqueId()])->toBe(['madad-reading', false, $w['client']->id])
        ->and([$look->queue, $look->look, $look->uniqueId(), $look->delay])->toBe(['madad-reading-next', true, $w['client']->id.':look', null])->and($look->middleware())->toBe([]);
    $look->handle(app(ReadForFacts::class));
    expect(readJobFacts($w))->toBe(['app-price 3000 offered', 'website-price 6000 accepted'])->and($this->model->asked)->toBe(1)->and(readJobSource($new)->state)->toBe('waiting');
    // Nothing is corrected any more: the job has nothing to do, also while a call waits.
    $look->handle(app(ReadForFacts::class));
    expect($this->model->asked)->toBe(1);
});

it('never says too small a sum: a short note carries the whole instruction, and a call nobody measured its real length', function () {
    $w = readJobFile();
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, false, 0, [], [], 'off');
    $old = ['started_at' => now()->subDays(40), 'ended_at' => now()->subDays(40)->addMinutes(90)];
    foreach (range(1, 10) as $n) {
        readJobCall($w, call: [...$old, 'duration_ms' => 20_000]);
    }
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    expect(app(ReadForFacts::class)->priceOf($w['client']))->toBe(['calls' => 10, 'minutes' => 4, 'usd' => 0.3]);
    CaptureSession::query()->update(['duration_ms' => null]);
    expect(app(ReadForFacts::class)->priceOf($w['client']))->toBe(['calls' => 10, 'minutes' => 900, 'usd' => 6.0]);
    CaptureSession::query()->update(['ended_at' => null]);
    expect(app(ReadForFacts::class)->priceOf($w['client'])['usd'])->toBe(4.0);
});

it('looks at the facts of a call again when its words are written down anew in the same place', function () {
    $w = readJobCall(readJobFile());
    readJobRun();
    $w['transcript']->refresh()->update(['status' => TranscriptStatus::Processing]);
    $w['transcript']->update(['status' => TranscriptStatus::Completed, 'segments' => readJobLines([['Me', 'The website is nine thousand riyals.'], ['Client', 'Good.'], ['Me', 'The app is three thousand riyals.']])]);
    readJobRun();
    expect(readJobFacts($w))->toBe(['app-price 3000 offered', 'website-price 9000 offered'])->and($this->model->asked)->toBe(1);
});
