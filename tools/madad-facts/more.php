<?php

declare(strict_types=1);

/*
| Two more things of the product, asked of the real Claude: the sentences of the page before a call, and papers. Each goes the way of the
| product, in an empty SQLite in memory; only the line to the company is ours (KeptAnswers), so an answer is paid once. For measuring;
| nothing in web/ knows this file. Start it with more.sh, which takes the key out of the environment and sends it through a pipe.
|   php more.php before <runs folder> [options]                   the ten made-up projects of before.json: one question for each
|   php more.php papers <runs folder> <sheets folder> [options]   the papers of <sheets folder>/open/, and nothing else of it
|   --most=NUMBER    US$ for everything in the runs folder together: 0
|   --only=ID,ID     only these
|   --again=ID,ID    ask these once more although no whole answer came to their question
|   --server=URL     a pretend company on this computer (http://127.0.0.1:…), for the tests
| before writes report.md itself; papers writes read.json, for papers.mjs.
*/

use Anthropic\Client as Company;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\Documents\PopplerTool;
use App\Services\Documents\SheetText;
use App\Services\Documents\WordText;
use App\Services\Madad\AiSteps;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\Pack\BeforeCall;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\Pack\SentenceCheck;
use App\Services\Madad\Pack\SentencePoint;
use App\Services\Madad\Pack\Sentences;
use App\Services\Madad\Pack\SentenceWriter;
use App\Services\Madad\Reading\ClaudeFactModel;
use App\Services\Madad\Reading\DocumentLines;
use App\Services\Madad\Reading\PageNumbers;
use App\Services\Madad\Reading\PageWords;
use App\Services\Madad\Reading\PaperPrice;
use App\Services\Madad\Reading\PaperReader;
use GuzzleHttp\Client as Http;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http as Web;
use Illuminate\Support\Facades\Queue;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

$key = stream_isatty(STDIN) ? '' : trim((string) stream_get_contents(STDIN));
$options = ['most' => '0', 'only' => '', 'again' => '', 'server' => ''];
$places = [];
foreach (array_slice($argv, 1) as $word) {
    if (preg_match('/^--(\w+)=(.*)$/', $word, $found) !== 1) {
        $places[] = $word;
    } elseif (isset($options[$found[1]])) {
        $options[$found[1]] = $found[2];
    } else {
        exit("more.php does not know {$word}\n");
    }
}
[$what, $runs, $folder] = $places + ['', '', ''];
$options['server'] === '' || preg_match('#^http://127\.0\.0\.1:\d+$#', $options['server']) === 1 || exit("--server is only for this computer.\n");
$runs !== '' && ($what === 'before' || ($what === 'papers' && is_dir("{$folder}/open"))) || exit("more.php before <runs folder> | papers <runs folder> <sheets folder>\n");
$root = dirname(__DIR__, 2);

// ---- The product with an empty database in memory, as in real.php ---------------------------------------------------

is_file("{$root}/web/bootstrap/cache/config.php") && exit("The settings are kept (config:cache): this program could meet a real database.\n");
foreach (simplexml_load_file("{$root}/web/phpunit.xml")->php->env as $env) {
    [$name, $value] = [(string) $env['name'], (string) $env['value']];
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}
require "{$root}/web/vendor/autoload.php";
$app = require "{$root}/web/bootstrap/app.php";
$app->make(Kernel::class)->bootstrap();
config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:' || exit("This is not the empty database.\n");
// Papers ship switched off (config/madad.php): here they are measured.
config(['madad.open' => true, 'madad.MX-20.papers' => true, 'logging.default' => 'null']);
Artisan::call('migrate', ['--force' => true]);
Queue::fake();
Web::preventStrayRequests();
require __DIR__.'/KeptAnswers.php';

// ---- The line to the company ----------------------------------------------------------------------------------------

/** Where a class of the product makes its own line to the company, it gets this one. */
final class Lines
{
    public static KeptAnswers $kept;

    public static function company(string $key): Company
    {
        return new Company(apiKey: $key, requestOptions: ['maxRetries' => 0, 'transporter' => new Http(['handler' => self::$kept])]);
    }
}

/** Remembers what the model wrote, before the check. */
final class SaysAsWritten extends SentenceWriter
{
    /** @var array<array-key, mixed>|null */
    public ?array $said = null;

    public function write(array $points, string $model, int $timeoutMs): array
    {
        $answer = parent::write($points, $model, $timeoutMs);
        $this->said = $answer['sentences'];

        return $answer;
    }

    protected function client(string $key): Company
    {
        return Lines::company($key);
    }
}

final class RealNumbers extends PageNumbers
{
    protected function client(string $key): Company
    {
        return Lines::company($key);
    }
}

final class RealWords extends PageWords
{
    protected function client(string $key): Company
    {
        return Lines::company($key);
    }
}

[$only, $again] = array_map(static fn (string $name): array => array_values(array_filter(explode(',', $options[$name]))), ['only', 'again']);
$send = $options['server'] === '' ? null : static fn (RequestInterface $request, array $how): ResponseInterface => (new Http)->send($request->withUri(new Uri($options['server'].$request->getUri()->getPath())), $how);
try {
    $kept = Lines::$kept = new KeptAnswers("{$runs}/answers", $key === '' ? null : $key, (float) $options['most'], null, $again, $send);
} catch (NoMoreQuestions $e) {
    exit("STOPPED: {$e->getMessage()}\n");
}
unset($key);
$isWanted = static fn (string $id): bool => $only === [] || in_array($id, $only, true);

// ---- The page before a call -----------------------------------------------------------------------------------------

/** The project of a row of before.json: its calls, its points, and the private rules of its person. */
function projectOf(array $row): Client
{
    Carbon::setTestNow(packTime('2026-11-20 09:00'));
    $person = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $file = Client::factory()->create(['user_id' => $person->id, 'name' => 'Invented Trading', 'kind' => 'client'])->refresh();
    sentencePlan($file);
    $topics = [];
    foreach ($row['topics'] as $slug => $topic) {
        $topics[$slug] = packTopic($file, $slug, $topic['kind'], $topic['names']);
    }
    foreach ($row['rules'] ?? [] as $rule) {
        factsRule(['client' => $file], [...array_diff_key($rule, ['topic' => 0]), 'topic_id' => $topics[$rule['topic']]->id]);
    }
    Carbon::setTestNow(packTime('2026-12-25 11:00'));
    foreach ($row['points'] as $n => $point) {
        $call = packCall($file, sprintf('2026-12-%02d 10:00', 3 + 4 * $n));
        $looked = ['verdict' => 'right', 'confirmed_at' => $call->started_at->copy()->addHour()];
        $by = $point['by'] ?? 'them';
        match ($point['what']) {
            'agreed' => packDeal($call, $topics[$point['topic']], 60_000, 'Yes, that is fine.', 1, ['value' => $point['value']]),
            'offer' => packSaid($call, $topics[$point['topic']], 60_000, 'That is what we say.', ['status' => 'offered', 'said_by' => $by, 'speaker' => $by === 'me' ? 'Me' : 'Client', 'value' => $point['value'], ...$looked]),
            'promise' => packSaid($call, $topics[$point['topic']], 60_000, 'You will have it.', ['kind' => 'promise', 'said_by' => $by, 'speaker' => $by === 'me' ? 'Me' : 'Client', 'value' => ['kind' => 'day', 'value' => 'then', 'due' => $point['due']], ...$looked]),
        };
    }

    return $file->refresh();
}

/** Why the check of the product let this sentence fall: the name of the first of its own rules that says no, in its own order. */
function whyNot(SentenceCheck $check, array $points, mixed $sentence): string
{
    $point = is_array($sentence) && is_int($sentence['n'] ?? null) ? $points[$sentence['n']] ?? null : null;
    if ($point === null) {
        return 'no such point';
    }
    $ask = static fn (string $rule, mixed ...$of): mixed => (new ReflectionMethod(SentenceCheck::class, $rule))->invoke($check, ...$of);
    $said = [];
    foreach (SentenceCheck::LANGUAGES as $language) {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) ($sentence[$language] ?? '')));
        $why = match (true) {
            ! $ask('isOneQuestion', $text) => 'isOneQuestion', ! $ask('isInLetters', $point, $text, $language) => 'isInLetters', $ask('namesAnother', $point, $text, $language) => 'namesAnother',
            $ask('saysTooMuch', $point, $text, $language) => 'saysTooMuch', ($facts = $ask('factsOf', $point, $text, $language)) === null => 'factsOf', default => null,
        };
        if ($why !== null) {
            return "{$why} ({$language})";
        }
        array_push($said, ...$facts);
    }

    return match (true) {
        ! array_any(SentenceCheck::LANGUAGES, static fn (string $language): bool => $ask('names', $point->topic, $sentence[$language], $language)) => 'names',
        KeyFacts::translated($sentence['en'], $sentence['ar'], 'en', 'ar') !== [] => 'translated (ar)',
        KeyFacts::translated($sentence['en'], $sentence['ur'], 'en', 'ur') !== [] => 'translated (ur)',
        default => 'touches a private rule',
    };
}

/** The value that `part` of 100 are not above. @param  list<float>  $all */
function within(array $all, int $part): float
{
    sort($all);

    return $all[max(1, (int) ceil(count($all) * $part / 100)) - 1] ?? 0.0;
}

if ($what === 'before') {
    require "{$root}/web/tests/Feature/Madad/Support/sentence_world.php";
    sentenceWriter();
    app(CredentialVault::class)->put('anthropic', 'api_key', KeptAnswers::NO_KEY);
    $writer = new SaysAsWritten(app(CredentialVault::class));
    app()->instance(SentenceWriter::class, $writer);
    $wait = app(AiSteps::class)->row('before_call')['timeout_ms'] / 1000;
    $rows = array_values(array_filter(json_decode((string) file_get_contents(__DIR__.'/before.json'), true, flags: JSON_THROW_ON_ERROR)['rows'], static fn (array $row): bool => $isWanted($row['id'])));
    [$written, $right, $pages, $none, $whys, $seconds, $text, $left] = [0, 0, 0, 0, [], [], '', 0];
    foreach ($rows as $row) {
        $kept->call = $row['id'];
        $writer->said = null;
        $before = $kept->sum();
        $file = projectOf($row);
        $known = Known::of($file);
        $points = SentencePoint::ofPage($known, BeforeCall::page($file, $known));
        count($points) === count($row['points']) || exit("{$row['id']}: the page has ".count($points).' of its '.count($row['points'])." points.\n");
        try {
            app(Sentences::class)->write($file);
        } catch (NoMoreQuestions) {
            // Said below.
        }
        if ($writer->said === null) {
            $left++;
            $text .= "\n### {$row['id']}: no answer (".($kept->why ?? 'the product could not use it').")\n";

            continue;
        }
        $seconds[] = $kept->seconds();
        $check = new SentenceCheck($points, $known->door->privateRules(), $known->topics);
        $good = array_column($check->right($writer->said), null, 'n');
        $shown = $known->door->sentences()[0]['items'] ?? [];
        count($shown) === count($good) || exit("{$row['id']}: the page keeps ".count($shown).' sentences and the check lets '.count($good)." through.\n");
        [$written, $right, $pages, $none] = [$written + count($writer->said), $right + count($good), $pages + 1, $none + (int) ($good === [])];
        $text .= "\n### {$row['id']}\n";
        foreach ($points as $n => $point) {
            $text .= "- {$n}: ".json_encode($point->sent(), JSON_UNESCAPED_UNICODE)."\n";
        }
        foreach ($writer->said as $sentence) {
            $isKept = isset($good[$sentence['n'] ?? -1]);
            $why = $isKept ? 'KEPT' : whyNot($check, $points, $sentence);
            $isKept || $whys[$why] = ($whys[$why] ?? 0) + 1;
            $text .= "  - **{$why}** ({$sentence['n']}) {$sentence['en']} · {$sentence['ar']} · {$sentence['ur']}\n";
        }
        $kept->sum()['usd'] === $before['usd'] || fwrite(STDERR, sprintf("  %s: US$%.4f so far\n", $row['id'], $kept->sum()['usd']));
    }
    arsort($whys);
    $sum = $kept->sum();
    $report = "| The page before a call, {$pages} questions | |\n|---|---|\n"
        .sprintf("| Sentences that pass the check | %d of %d written |\n", $right, $written)
        .sprintf("| Pages with no sentence at all | %d of %d |\n", $none, $pages)
        .'| Why the others fell | '.implode(', ', array_map(static fn (string $why, int $n): string => "{$why} {$n}", array_keys($whys), $whys))." |\n"
        .sprintf("| Seconds: half, slowest (the product waits %d) | %.1f, %.1f |\n", $wait, within($seconds, 50), within($seconds, 100))
        .sprintf("| US cents for one question | %.2f |\n", $sum['questions'] === 0 ? 0 : 100 * $sum['usd'] / $sum['questions'])
        .sprintf("| Paid for all in the folder | US$%.4f, %d questions, asked now %d |\n", $sum['usd'], $sum['questions'], $kept->asked)
        .($left === 0 ? '' : "\n{$left} projects have no answer.".($kept->stopped === null ? '' : " STOPPED: {$kept->stopped}")."\n");
    file_put_contents("{$runs}/report.md", $report.$text);
    echo $report, "\n{$runs}/report.md\n";
    exit(0);
}

// ---- Papers ---------------------------------------------------------------------------------------------------------

const KINDS = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xlsx' => ClientWorkspace::XLSX];

require "{$root}/web/tests/Feature/Madad/Support/paper_world.php";
require_once "{$root}/web/tests/Unit/Madad/Support/office_files.php";

/**
 * A table of the sheets is a CSV. A project takes none (ClientWorkspace::FILE_TYPES), so it goes in as the Excel file it stands for: every
 * cell with the words it shows.
 */
function excelOf(string $csv, string $name): string
{
    $file = fopen('php://memory', 'r+b');
    fwrite($file, (string) preg_replace('/^\xEF\xBB\xBF/', '', $csv));
    rewind($file);
    $words = [];
    $rows = '';
    for ($row = 1; is_array($cells = fgetcsv($file, escape: '')); $row++) {
        $all = '';
        foreach ($cells as $n => $cell) {
            if (trim((string) $cell) !== '') {
                $all .= cellXml(chr(65 + $n).$row, count($words), type: 's');
                $words[] = (string) $cell;
            }
        }
        $rows .= "<row r=\"{$row}\">{$all}</row>";
    }

    return workbookFile([$name => "<sheetData>{$rows}</sheetData>"], '<cellXfs><xf numFmtId="0"/></cellXfs>', $words);
}

/** As how many pages the product counts a paper before anything of it is asked (PaperReader). */
function pagesOf(string $bytes, string $kind): int
{
    $lines = match (true) {
        $kind === KINDS['pdf'] => null,
        $kind === KINDS['docx'] => DocumentLines::ofWord(WordText::read($bytes)),
        $kind === KINDS['xlsx'] => DocumentLines::ofSheet(SheetText::read($bytes)),
        default => [],
    };

    return match ($lines) {
        null => app(PaperPrice::class)->ofPdf($bytes)['count'],
        [] => 1,
        default => PaperPrice::pagesFor($lines, PaperReader::questions($lines)),
    };
}

readingOn();
app(CredentialVault::class)->put('anthropic', 'api_key', KeptAnswers::NO_KEY);
$parts = ['model' => new ClaudeFactModel(app(CredentialVault::class), app(AiSteps::class), new Http(['handler' => $kept])),
    'numbers' => new RealNumbers(app(PopplerTool::class), app(CredentialVault::class)), 'words' => new RealWords(app(PopplerTool::class), app(CredentialVault::class))];
$out = ['facts' => [], 'notRead' => [], 'pages' => [], 'says' => [], 'notes' => []];
foreach (glob("{$folder}/open/*.json") ?: [] as $at) {
    $sheet = json_decode((string) file_get_contents($at), true, flags: JSON_THROW_ON_ERROR);
    if ($sheet['source'] !== 'document' || ! $isWanted($sheet['id'])) {
        continue;
    }
    $kept->call = $sheet['id'];
    $bytes = (string) file_get_contents("{$folder}/open/{$sheet['file']}");
    if (str_ends_with($sheet['file'], '.csv')) {
        $bytes = excelOf($bytes, $sheet['sheet']);
        $sheet['file'] = substr($sheet['file'], 0, -3).'xlsx';
    }
    for ($try = 1, $isLate = true; $try <= 2 && $isLate; $try++) {
        $person = User::factory()->create(['timezone' => $sheet['tz'] ?? 'Asia/Riyadh']);
        $w = ['user' => $person, 'client' => Client::factory()->create(['user_id' => $person->id])->refresh()];
        $paper = paperOf($w, $bytes, KINDS[pathinfo($sheet['file'], PATHINFO_EXTENSION)]);
        // "Next week" in a paper counts from the day it came.
        $paper->forceFill(['name' => $sheet['file'], 'created_at' => Carbon::parse($sheet['start'], $person->timezone)->utc()])->save();
        try {
            $why = readPaper($w, $paper->refresh(), app()->make(PaperReader::class, $parts));
        } catch (NoMoreQuestions) {
            $why = 'error';
        }
        $isLate = $kept->isOnlyLate($why);
    }
    $state = paperState($paper);
    $out['pages'][$sheet['id']] = pagesOf($bytes, KINDS[pathinfo($sheet['file'], PATHINFO_EXTENSION)]);
    $out['says'][$sheet['id']] = PaperPrice::usd($out['pages'][$sheet['id']]);
    if ($why !== null || $state['state'] !== 'read') {
        $out['notRead'][$sheet['id']] = $kept->why ?? $why ?? "{$state['state']} {$state['reason']}";

        continue;
    }
    // What the product says of a paper it has read: `pages`, some of it could not be read; `look`, no number of it is sure.
    $state['reason'] === null || $out['notes'][$sheet['id']] = $state['reason'];
    $out['facts'][$sheet['id']] = ClientFact::acrossPeople()->where('client_file_id', $paper->id)->with('topic')->orderBy('id')->get()->map(static function (ClientFact $fact): array {
        $names = $fact->topic === null ? [] : array_values(array_unique([...array_values($fact->topic->names), ...array_merge(...array_values($fact->topic->words ?? []))]));

        return ['topic' => $names[0] ?? null, 'topics' => $names, 'kind' => $fact->kind, 'value' => $fact->value, 'status' => $fact->status, 'quote' => $fact->quote, 'answer' => $fact->answer,
            'line_ref' => $fact->line_ref, 'page' => $fact->page, 'state' => $fact->proof_state];
    })->all();
    fwrite(STDERR, sprintf("  %s: read. US$%.4f so far\n", $sheet['id'], $kept->sum()['usd']));
}
$out['cost'] = [...$kept->sum(), 'asked_now' => $kept->asked, 'stopped' => $kept->stopped];
file_put_contents("{$runs}/read.json", json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
printf("%d papers: %d read, %d not read. Asked now: %d.\n", count($out['pages']), count($out['facts']), count($out['notRead']), $kept->asked);
$kept->stopped === null || printf("STOPPED: %s\n", $kept->stopped);
