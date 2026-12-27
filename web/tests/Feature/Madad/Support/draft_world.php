<?php

declare(strict_types=1);

use App\Jobs\MakePageDraftJob;
use App\Models\ClientPageDraft;
use App\Models\UsageLedgerEntry;
use App\Services\Madad\Agreed\Draft\ClaudePageWriter;
use App\Services\Madad\Agreed\Draft\ClaudeSecondReader;
use App\Services\Madad\Agreed\Draft\OtherWords;
use App\Services\Madad\Agreed\Draft\PageMaker;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\SecondReader;
use App\Services\Madad\PageDrafts;
use App\Services\Madad\Reading\NotRead;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/reading_world.php';

/*
| For the tests of a page that is prepared after a call: a pretend writer and a pretend second reader that count how often they
| are asked and keep what they were sent, and the worker of the queue. All people, firms and prices are invented.
*/

/** What a pretend model does with a question: pays for it as the real one does, or fails with a word. */
trait PretendPageModel
{
    public int $asked = 0;

    /** @var list<NotRead|Throwable> what the next questions end with; then they are answered */
    public array $fails = [];

    /** @var (Closure(): void)|null what happens while the model thinks */
    public ?Closure $during = null;

    public string $sent = '';

    private function paid(string $model, array $sent, Closure $pay): void
    {
        $this->asked++;
        $this->sent .= json_encode($sent, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $fail = array_shift($this->fails);
        $pay(['input_tokens' => 2000, 'output_tokens' => 1000, 'model' => $model], function () use ($model, $fail): array {
            $this->during === null ? null : ($this->during)();
            $fail === null ? null : throw $fail;

            return ['input_tokens' => 1000, 'output_tokens' => 100, 'model' => $model];
        });
    }
}

/** Writes the thing it is about, and the words of a point without a value. [$lies] are put in place of its lines. */
final class PretendPageWriter implements PageWriter
{
    use PretendPageModel;

    /** @var array<string, array{label: string, text: string}> by a word of the quote */
    public array $lies = [];

    public function write(array $points, array $languages, Closure $pay): array
    {
        $this->paid(ClaudePageWriter::MODEL, $points, $pay);
        $written = [];
        foreach ($points as $point) {
            $lie = array_find($this->lies, static fn (array $line, string $word): bool => str_contains($point['quotes'][0]['words'], $word));
            $written[$point['id']] = array_fill_keys($languages, $lie ?? ['label' => array_first($point['about']) ?? 'Photos', 'text' => $point['about'] === [] ? 'Send them' : '']);
        }

        return $written;
    }
}

/** Writes the owner's words in the other language as [$says] has them, one answer after the other; what stands there not it leaves out. */
final class PretendOtherWords implements OtherWords
{
    use PretendPageModel;

    /** @var array<string, list<string>> by what the owner typed: the first answer, the second one */
    public array $says = [];

    public function write(array $words, string $from, string $to, array $again, ?string $form, Closure $pay): array
    {
        $this->paid(ClaudePageWriter::MODEL, [$words, $from, $to, $again, $form], $pay);

        return array_filter(array_map(function (string $text): ?string {
            $says = $this->says[$text] ?? [];
            count($says) > 1 ? array_shift($this->says[$text]) : null;

            return $says[0] ?? null;
        }, $words));
    }
}

/** Finds every line right, but for those with a word of [$different], and misses what [$missing] says. */
final class PretendSecondReader implements SecondReader
{
    use PretendPageModel;

    /** @var list<string> */
    public array $different = [];

    /** @var list<array{line: string, quote: string}> */
    public array $missing = [];

    public ?string $work = 'website, app or software';

    /** @var list<string> */
    public array $talked = ['content'];

    public function check(array $shown, array $call, array $forgotten, Closure $pay): array
    {
        $this->paid(ClaudeSecondReader::MODEL, $shown, $pay);

        return ['same' => array_map(fn (array $line): bool => ! array_any($this->different, static fn (string $word): bool => str_contains($line['quotes'][0], $word)), array_column($shown, null, 'id')),
            'missing' => $this->missing, 'work' => $this->work, 'talked' => $this->talked];
    }
}

const DRAFT_CALL = [['Me', 'The website is five thousand riyals.'], ['Client', 'Okay, agreed.'], ['Me', 'I will send the photos on Thursday the 7th.'], ['Client', 'Thank you.']];

const DRAFT_CALL_WITHOUT_A_DAY = [DRAFT_CALL[0], DRAFT_CALL[1], ['Me', 'I will send the photos.'], DRAFT_CALL[3]];

/** A finished call of a file, and nobody has read it yet. */
function draftCall(array $said = DRAFT_CALL, array $call = []): array
{
    return readJobCall(readJobFile(), $said, $call);
}

/** @return array<string, mixed>|null as the owner of the call asks for it */
function draftWanted(array $w, array $languages = ['en']): ?array
{
    return app(PageDrafts::class)->want($w['session']->refresh(), $w['user'], $languages);
}

function draftSeen(array $w): ?array
{
    return app(PageDrafts::class)->of($w['session']->refresh(), $w['user']);
}

/** Runs the jobs of the pages as the queue's worker does, whatever they start, at the time they are due. */
function draftRun(int $most = 25): int
{
    $done = 0;
    static $ran = null;
    $ran ??= new WeakMap;
    while ($done < $most && ($job = Queue::pushed(MakePageDraftJob::class)->first(static fn (MakePageDraftJob $job): bool => ! isset($ran[$job]))) !== null) {
        $ran[$job] = true;
        $job->delay === null || $job->delay <= now() ? null : test()->travelTo($job->delay);
        (new UniqueLock(app(Repository::class)))->release($job);
        $job->handle(app(PageMaker::class));
        $done++;
    }

    return $done;
}

function draftRow(array $w): ?ClientPageDraft
{
    return ClientPageDraft::query()->withoutGlobalScopes()->where('capture_session_id', $w['session']->id)->first();
}

/** @return list<string> what stands on it: the label and the value */
function draftLinesOf(?array $seen): array
{
    return array_map(static fn (array $line): string => trim(implode(' ', [$line['label']['en'] ?? array_first($line['label']), json_encode($line['value'] ?: null), implode(' + ', $line['asks'])])), $seen['page']['lines'] ?? []);
}

/** @return array<string, int> how often each kind of question was paid for in this call */
function draftPaid(array $w): array
{
    return UsageLedgerEntry::query()->withoutGlobalScopes()->where('capture_session_id', $w['session']->id)->orderBy('use_case')->get()->countBy('use_case')->all();
}
