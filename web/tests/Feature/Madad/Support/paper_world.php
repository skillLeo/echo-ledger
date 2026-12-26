<?php

declare(strict_types=1);

use App\Jobs\ReadForFactsJob;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\ClientFile;
use App\Models\UsageLedgerEntry;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\Claims;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\NamedTopic;
use App\Services\Madad\Reading\PaperPrice;
use App\Services\Madad\Reading\PaperReader;
use App\Services\Storage\RecordingFiles;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Facts/Support/fact_world.php';
require_once __DIR__.'/page_answers.php';
require_once __DIR__.'/reading_on.php';

/*
| A project with papers for the tests of the paper reader: real files, sealed as the app keeps them, a model that points at
| the prices it finds, and a provider whose answers about pictures the test gives. All firms and prices are invented.
*/

/** Points at "The website is 5,000 riyals." in whatever lines it is given, and remembers the places of them. */
final class PaperModel implements FactModel
{
    /** @var list<list<string>> the places of the lines, for each question */
    public array $asked = [];

    /** @var list<string> what kind of source it was told it reads */
    public array $sources = [];

    /** @var (Closure(int): void)|null what happens while the model thinks: it gets the number of the question */
    public ?Closure $during = null;

    /** @var (Closure(list<Line>): list<Claim>)|null what it says instead */
    public ?Closure $says = null;

    public function __construct()
    {
        readingOn(); // Else nobody would ask it.
    }

    public function read(string $source, array $lines, array $topics, Closure $pay): Claims
    {
        $this->asked[] = array_column($lines, 'ref');
        $this->sources[] = $source;
        $pay(['input_tokens' => 2000, 'output_tokens' => 1000, 'model' => ClaudeClientAi::MODEL], function (): array {
            if ($this->during !== null) {
                ($this->during)(count($this->asked));
            }

            return ['input_tokens' => 1000, 'output_tokens' => 100, 'model' => ClaudeClientAi::MODEL];
        });
        $claims = $named = [];
        foreach ($lines as $line) {
            foreach (['Website', 'App', 'Logo'] as $thing) {
                if (preg_match('/the '.strtolower($thing).' is [\d,]+ riyals/i', $line->text, $said) === 1) {
                    $claims[] = new Claim($line->ref, $said[0], 'price', 'offered', topic: $thing);
                    $named[$thing] = NamedTopic::fresh('price', ['en' => $thing], [], $lines);
                }
            }
        }

        return new Claims($this->says === null ? $claims : ($this->says)($lines), array_filter($named));
    }

    public function version(): string
    {
        return 'p-test';
    }
}

/**
 * A paper of the project of [$w], sealed on the (pretended) disk as the app adds it; null for [$mime]: words that were pasted.
 *
 * @param  array<string, mixed>  $w  the project and its person, as factsWorld gives them
 */
function paperOf(array $w, string $bytes, ?string $mime = 'application/pdf'): ClientFile
{
    static $disk = null;
    if ($disk !== app()) {
        // Once in a test: a second one would empty it.
        Storage::fake('recordings');
        $disk = app();
    }
    $paper = ClientFile::query()->create(['workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id, 'client_id' => $w['client']->id,
        'name' => 'Offer', 'mime' => $mime ?? 'text/plain', 'size_bytes' => strlen($bytes), 'status' => 'ready', 'text' => $mime === null ? $bytes : 'not the paper itself']);
    if ($mime !== null) {
        $plain = (string) tempnam(sys_get_temp_dir(), 'el-test-');
        file_put_contents($plain, $bytes);
        app(RecordingFiles::class)->encryptInto($plain, $path = "client-files/{$w['client']->id}/{$paper->id}.elr", $paper->id);
        @unlink($plain);
        $paper->forceFill(['path' => $path])->save();
    }

    return $paper->refresh();
}

/** The reader with a provider that says this about the pictures of pages: its numbers, and its words. */
function paperReader(FactModel $model, array $numbers = [], array $words = []): PaperReader
{
    return app()->make(PaperReader::class, ['model' => $model, 'numbers' => pageReader($numbers), 'words' => wordReader($words)]);
}

/**
 * Reads a paper to its end, or one part of it: each next part comes from the queue, as its job would bring it.
 *
 * @param  array<string, mixed>|null  $going
 * @param  int  $allowed  the person said yes to so many pages; PaperPrice::BY_ITSELF: nobody was asked
 * @return string|null what the reader said last
 */
function readPaper(array $w, ClientFile $paper, PaperReader $reader, bool $toItsEnd = true, ?array $going = null, int $allowed = 100): ?string
{
    $door = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, $w['user']->id);
    if ($going === null && in_array(paperState($paper)['reason'] ?? null, [null, 'long'], true)) {
        $door->waits([...PaperReader::source($paper), 'pages' => $allowed === PaperPrice::BY_ITSELF ? null : $allowed], again: true);
    }
    do {
        $before = Queue::pushed(ReadForFactsJob::class)->count();
        $said = $reader->read($door, $w['client']->refresh(), $w['user'], $paper, $going);
        $next = Queue::pushed(ReadForFactsJob::class);
        $going = $next->last()?->going;
    } while ($toItsEnd && $next->count() > $before);

    return $said;
}

/** @return list<string> what was found, by its place: "P1:L1 website-price 5000 ok" */
function paperFacts(ClientFile $paper): array
{
    return ClientFact::query()->withoutGlobalScopes()->where('client_file_id', $paper->id)->with('topic')->orderBy('id')->get()
        ->map(fn (ClientFact $fact): string => "{$fact->line_ref} {$fact->topic?->slug} {$fact->value['value']} {$fact->proof_state}")->all();
}

/** @return array<string, mixed>|null how the reading of it stands */
function paperState(ClientFile $paper, string ...$more): ?array
{
    return ClientFactSource::query()->withoutGlobalScopes()->where('client_file_id', $paper->id)->first()?->only(['state', 'reason', ...$more]);
}

/** @return array<string, int> how many questions were paid, by what they were for */
function paperPaid(): array
{
    return UsageLedgerEntry::query()->withoutGlobalScopes()->orderBy('use_case')->pluck('use_case')->countBy()->all();
}
