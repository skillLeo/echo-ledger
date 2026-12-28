<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\ReadForFactsJob;
use App\Models\CaptureSession;
use App\Models\ClientFactSource;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\Claims;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\NamedTopic;
use App\Services\Madad\Reading\ReadForFacts;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Queue;

require_once dirname(__DIR__, 2).'/Facts/Support/fact_world.php';
require_once __DIR__.'/reading_on.php';

/*
| For the tests of calls that are read for facts: a stand-in for the model that points at the same words wherever it finds
| them and counts how often it is asked, a person's file with calls, and the queue's worker. The test keeps the model as
| `$this->model`, binds it as FactModel and fakes the queue. All people, firms and prices are invented.
*/

/** Points at a price of the website or the app, a yes after it and "I will send …": in whatever lines it is given. */
final class ReadCallJobModel implements FactModel
{
    public int $asked = 0;

    /** @var list<int> how many lines each question had that was paid */
    public array $lines = [];

    /** @var array{0: int, 1: int} the tokens one question may write at most, and those it wrote in the end */
    public array $writes = [1000, 100];

    /** @var (Closure(int): void)|null what happens while the model thinks: it gets the number of the question */
    public ?Closure $during = null;

    /** @var WeakMap<ReadForFactsJob, bool> the jobs that ran in this test */
    public WeakMap $ran;

    public function __construct()
    {
        readingOn(); // Else nobody would ask it.
        $this->ran = new WeakMap;
    }

    public function read(string $source, array $lines, array $topics, Closure $pay): Claims
    {
        $this->asked++;
        $pay(['input_tokens' => 2000, 'output_tokens' => $this->writes[0], 'model' => ClaudeClientAi::MODEL], function () use ($lines): array {
            $this->lines[] = count($lines);
            if ($this->during !== null) {
                ($this->during)($this->asked);
            }

            return ['input_tokens' => 1000, 'output_tokens' => $this->writes[1], 'model' => ClaudeClientAi::MODEL];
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

/** A person with a file and nothing in it that was read or waits. Every language is open for customers. */
function readJobFile(array $project = []): array
{
    openLanguages();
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
