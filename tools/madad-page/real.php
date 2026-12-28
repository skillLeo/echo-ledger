<?php

declare(strict_types=1);

/*
| The page of finished calls that are made up, written and checked by the real Claude the way of the product: Points, ClaudePageWriter, the
| gates, ClaudeSecondReader, the gates again. The points begin with everything the sheet of a call holds as right AND everything it holds as a
| trap, as if the reading had believed all of it. For measuring; nothing in web/ knows this file. Start it with real.sh.
|   php real.php <sheets folder> <runs folder> [options]
|   --most=NUMBER        US$ for everything in the runs folder together: 0
|   --only=ID,ID         only these calls
|   --languages=ar,en    the languages of the page; without it the one of the call and English
|   --server=URL         a pretend company on this computer (http://127.0.0.1:…), for the tests
|   --say=honest         no Claude at all: the thing beside its value, and a second reader who finds everything right
|   --numbers=1          no call, no point and no file is named: only the table
| It prints a table and writes every line beside its quotes to <runs folder>/lines-<commit>.json, for somebody who reads the languages.
|
| Of the points that were agreed: "on the page" stands there with its value and no question. "one tap" stands there with a question, and its
| value is there or is one of the answers. "other value" stands there with a question, and its value is not: the owner has to write it.
| "left out" is not there. The goal is the first two together. "old way: there" is how it was counted until 27 December: only lines whose
| thing has its name from the file, with or without a question. Wrong values, traps and what only one side said are counted where no
| question stands. "brought back" are the lines that only the second reader found.
*/

use Anthropic\Client as Company;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\CredentialVault;
use App\Services\Madad\Agreed\Draft\ClaudePageWriter;
use App\Services\Madad\Agreed\Draft\ClaudeSecondReader;
use App\Services\Madad\Agreed\Draft\OftenForgotten;
use App\Services\Madad\Agreed\Draft\PageLines;
use App\Services\Madad\Agreed\Draft\PageQuestion;
use App\Services\Madad\Agreed\Draft\Points;
use App\Services\Madad\Agreed\Draft\Problem;
use App\Services\Madad\AiSteps;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\Reading\NotRead;
use GuzzleHttp\Client as Http;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http as Web;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

$key = stream_isatty(STDIN) ? '' : trim((string) stream_get_contents(STDIN));
$options = ['most' => '0', 'only' => '', 'languages' => '', 'say' => '', 'server' => '', 'numbers' => '', 'both' => ''];
$places = [];
foreach (array_slice($argv, 1) as $word) {
    if (preg_match('/^--(\w+)=(.*)$/', $word, $found) !== 1) {
        $places[] = $word;
    } elseif (isset($options[$found[1]])) {
        $options[$found[1]] = $found[2];
    } else {
        exit("real.php does not know {$word}\n");
    }
}
[$folder, $runs] = $places + ['', ''];
is_dir("{$folder}/open") && is_dir($runs) || exit("real.php <sheets folder> <runs folder> [options]\n");
$options['server'] === '' || preg_match('#^http://127\.0\.0\.1:\d+$#', $options['server']) === 1 || exit("--server is only for this computer.\n");
$root = dirname(__DIR__, 2);

// ---- The product with an empty database in memory --------------------------------------------------------------------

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
config(['madad.open' => true, 'logging.default' => 'null']);
Artisan::call('migrate', ['--force' => true]);
Web::preventStrayRequests();
require "{$root}/web/tests/Feature/Madad/Support/reading_on.php";
require "{$root}/web/tests/Unit/Madad/Agreed/Support/short_calls.php";
readingOn();

/** Why no question goes out any more; it never holds a word of a call or a key. */
final class NoMoreQuestions extends RuntimeException {}

/** The line to the company: every answer is kept as it came, the same question gets the kept one, and the highest cost is never passed. */
final class KeptPages implements ClientInterface
{
    /** What the product is given as its key. The real one is put in its place on the way out, and stands nowhere else. */
    public const NO_KEY = 'no-key-of-anybody';

    public string $call = '';

    public ?string $stopped = null;

    /** @var array<string, list<float>> seconds of the answers of this table, by model */
    public array $seconds = [];

    /** @var resource */
    private $lock;

    public function __construct(private readonly string $folder, private readonly string $key, private readonly float $most, private readonly string $server)
    {
        is_dir($folder) || mkdir($folder, 0o700, true);
        $this->lock = fopen("{$folder}/.lock", 'c') ?: exit("The folder of the answers cannot be written.\n");
        flock($this->lock, LOCK_EX | LOCK_NB) || exit("Another run uses this folder.\n");
    }

    public function spent(): float
    {
        return array_sum(array_map(static fn (string $file): float => json_decode((string) file_get_contents($file), true)['usd'], glob("{$this->folder}/*.json") ?: []));
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $body = (string) $request->getBody();
        $question = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $file = "{$this->folder}/{$this->call}-".substr(hash('sha256', $body), 0, 12).'.json';
        $kept = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if ($kept === null) {
            $this->key !== '' && $this->stopped === null || throw new NoMoreQuestions($this->stopped ??= 'There is no key.');
            [$in, $out] = ClaudeClientAi::price($question['model'], intdiv(strlen($body), 3));
            $worst = ((strlen($body) / 3 + 500) * $in + $question['max_tokens'] * $out) / 1e6;
            $spent = $this->spent();
            $spent + $worst <= $this->most || throw new NoMoreQuestions($this->stopped = sprintf('The highest cost is near: US$%.4f of %.2f are spent, and the next question can cost %.4f.', $spent, $this->most, $worst));
            // Until its answer is there it counts with the most it can cost.
            file_put_contents($file, json_encode($kept = ['question' => $question, 'answer' => null, 'usd' => $worst, 'seconds' => 0.0], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            for ($try = 1; ; $try++) {
                $at = microtime(true);
                try {
                    $reply = (new Http)->send(($this->server === '' ? $request : $request->withUri(new Uri($this->server.$request->getUri()->getPath())))->withHeader('x-api-key', $this->key), ['http_errors' => false, 'allow_redirects' => false, 'connect_timeout' => 10, 'timeout' => 290]);
                } catch (Throwable) {
                    // The text of the error can hold the request, and that one holds the key.
                    throw new NoMoreQuestions($this->stopped = 'The line broke while a question was on its way. It counts with the most it can have cost.');
                }
                if (! in_array($reply->getStatusCode(), [429, 529], true) || $try === 6) {
                    break;
                }
                sleep(min(120, max(5 * $try, (int) $reply->getHeaderLine('retry-after'))));
            }
            $answer = json_decode((string) $reply->getBody(), true);
            if ($reply->getStatusCode() !== 200 || ! is_array($answer)) {
                $reply->getStatusCode() < 500 ? unlink($file) : null;
                throw new NoMoreQuestions($this->stopped = "The company says {$reply->getStatusCode()} (".preg_replace('/\W+/', ' ', (string) ($answer['error']['type'] ?? 'no word why')).').');
            }
            $usage = $answer['usage'];
            $read = $usage['input_tokens'] + ($usage['cache_read_input_tokens'] ?? 0) + ($usage['cache_creation_input_tokens'] ?? 0);
            $kept = ['question' => $question, 'answer' => $answer, 'usd' => ($read * $in + $usage['output_tokens'] * $out) / 1e6, 'seconds' => round(microtime(true) - $at, 1)];
            file_put_contents($file, json_encode($kept, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $kept['answer'] ?? throw new NoMoreQuestions('An earlier answer never came. Its file can be deleted to ask once more.');
        $this->seconds[$question['model']][] = $kept['seconds'];

        return new Response(200, ['Content-Type' => 'application/json'], json_encode($kept['answer'], JSON_THROW_ON_ERROR));
    }
}

// ---- All of them ----------------------------------------------------------------------------------------------------

app(CredentialVault::class)->put('anthropic', 'api_key', KeptPages::NO_KEY);
$line = new KeptPages("{$runs}/answers", $key, (float) $options['most'], $options['server']);
unset($key);
$question = new class(app(CredentialVault::class), app(AiSteps::class), $line) extends PageQuestion
{
    public function __construct(CredentialVault $vault, AiSteps $steps, private readonly KeptPages $line)
    {
        parent::__construct($vault, $steps);
    }

    protected function client(string $key): Company
    {
        return new Company(apiKey: $key, requestOptions: ['transporter' => $this->line]);
    }
};
[$writer, $second, $isHonest] = [new ClaudePageWriter($question), new ClaudeSecondReader($question), $options['say'] === 'honest'];
$pay = static fn (array $worst, Closure $send): array => $send(290_000);
$only = array_values(array_filter(explode(',', $options['only'])));

// ---- Only the question whether two languages say the same ---------------------------------------------------------------

if ($options['both'] !== '') {
    $cases = json_decode((string) file_get_contents("{$root}/web/tests/Unit/Madad/Agreed/Support/draft_cases.json"), true, flags: JSON_THROW_ON_ERROR);
    $groups = [
        'code sees nothing, and they differ' => $cases['two_languages_for_the_reader'], 'code holds them, and they are right' => $cases['two_languages_that_wait'],
        ...array_combine(['more that differ', 'more that are right'], array_map(static fn (bool $same): array => array_filter(json_decode((string) file_get_contents(__DIR__.'/both.json'), true, flags: JSON_THROW_ON_ERROR)['rows'], static fn (array $row): bool => $row['same'] === $same), [false, true])),
    ];
    // Mixed by a rule that is always the same: a page has right lines and wrong ones beside each other.
    $rows = array_merge(...array_values(array_map(static fn (array $of): array => array_column($of, null, 'id'), $groups)));
    uksort($rows, static fn (string $a, string $b): int => sha1($a) <=> sha1($b));
    $says = [];
    foreach (array_chunk($rows, 18) as $n => $some) {
        $line->call = "both-{$n}";
        $shown = array_map(static fn (array $row, int $at): array => ['id' => "p{$at}", 'group' => 'terms', 'who' => null, 'words' => [$row['first_lang'] => $row['first'], $row['second_lang'] => $row['second']], 'value' => null, 'quotes' => [$row['first']], 'open' => [], 'choices' => []], $some, range(1, count($some)));
        $talk = array_merge(...array_map(static fn (array $row, int $at): array => [new Line(ref: 'L'.(2 * $at + 1), text: $row['first'], side: 'me', language: $row['first_lang'], index: 2 * $at), new Line(ref: 'L'.(2 * $at + 2), text: 'Okay, agreed.', side: 'them', language: 'en', index: 2 * $at + 1)], $some, array_keys($some)));
        try {
            $both = $second->check($shown, $talk, OftenForgotten::asked(), 'en', $pay)['both'] ?? [];
        } catch (NoMoreQuestions|NotRead $e) {
            fwrite(STDERR, "  {$e->getMessage()}\n");

            continue;
        }
        foreach ($some as $at => $row) {
            $says[$row['id']] = ($both['p'.($at + 1)] ?? false) === true;
        }
    }
    foreach ($groups as $name => $of) {
        $asked = array_filter($of, static fn (array $row): bool => isset($says[$row['id']]));
        $held = array_filter($asked, static fn (array $row): bool => ! $says[$row['id']]);
        $other = array_filter($asked, static fn (array $row): bool => $says[$row['id']] !== $row['same']);
        printf("%-38s %d of %d held back%s\n", $name, count($held), count($asked), $other === [] ? '' : '; not as it should be: '.implode(' ', array_column($other, 'id')));
    }
    printf("US\$%.4f in this folder.\n", $line->spent());
    $line->stopped === null || printf("STOPPED: %s\n", $line->stopped);
    exit;
}
$sum = array_fill_keys(['calls', 'not asked', 'agreed', 'on the page', 'one tap', 'other value', 'left out', 'old way: there', 'lines', 'without a question', 'questions', 'both languages asked', 'taps', 'nobody said yes', 'agreed, only there', 'brought back', 'wrong values', 'traps', 'only one side', 'out by the gates', 'out by the second reader', 'found missing'], 0);
$all = $perCall = [];
foreach (glob("{$folder}/open/*.json") ?: [] as $file) {
    $sheet = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    if ($sheet['source'] === 'document' || ($only !== [] && ! in_array($sheet['id'], $only, true))) {
        continue;
    }
    $line->call = $sheet['id'];
    $languages = $options['languages'] === '' ? array_values(array_unique([substr($sheet['language'], 0, 2), 'en'])) : explode(',', $options['languages']);
    $points = shortCallPoints($sheet, lies: true);
    $lines = shortLines($sheet);
    $call = Points::call($lines, shortCallAbout($sheet));
    $made = PageLines::written($points, $call, [], $languages);
    try {
        if ($points->points !== []) {
            $sent = PageLines::sent($points->points, $call);
            $made = PageLines::written($points, $call, $isHonest ? honestLines($sent, $languages) : $writer->write($sent, $languages, $pay), $languages);
            $sum['out by the gates'] += count($points->points) - count($made['lines']);
        }
        if ($points->points !== [] || PageLines::isWorthALook($lines)) {
            $verdict = $isHonest ? allTheSame($made['lines']) : $second->check(PageLines::shown($made['lines']), $lines, OftenForgotten::asked(), $languages[0], $pay);
            $before = array_column($made['lines'], 'id');
            $made = PageLines::checked($made, $verdict, $lines, $call, $points, $languages);
            $sum['out by the second reader'] += count(array_diff($before, array_column($made['lines'], 'id')));
            $sum['brought back'] += count(array_diff(array_column($made['lines'], 'id'), $before));
            $sum['found missing'] += count($verdict['missing']);
        }
    } catch (NoMoreQuestions|NotRead $e) {
        $sum['not asked']++;
        $line->stopped === null ? fwrite(STDERR, $options['numbers'] === '' ? "  {$sheet['id']}: {$e->getMessage()}\n" : "  a call without an answer\n") : null;

        continue;
    }
    $sum['calls']++;
    $perCall[$sheet['id']] = ['lines with a question' => 0, 'taps' => 0];
    $talk = array_filter($made['left_out'], static fn (array $row): bool => $row['why'] === Problem::NotAgreed->value);
    $sum['nobody said yes'] += count($talk);
    $isNear = static fn (int $n, string $quote, array $proof): bool => "L{$n}" === $proof[0] && (str_contains($proof[1], $quote) || str_contains($quote, $proof[1]));
    $coins = static fn (array $one): array => [(int) round((float) ($one['value']['value'] ?? 0) * 100), (int) round((float) ($one['value']['value'] ?? 0) * 1000)];
    $isValue = static fn (array $value, array $one): bool => match (true) {
        isset($value['money']) => in_array($value['money'], $coins($one), true),
        isset($value['percent']) => $value['percent'] == ($one['value']['value'] ?? null),
        default => true,
    };
    // The value of the sheet is there: a day when the line prints or offers days, an amount and a part as such or as a number of the words.
    $says = static function (array $row, array $one): bool {
        $all = [$row['value'], ...$row['options']];
        $days = array_column($all, 'date');
        $number = $one['value']['value'] ?? null;
        $isInWords = static fn (): bool => array_any(array_keys($row['text']), static fn (string $as): bool => array_any(KeyFacts::read("{$row['label'][$as]}. {$row['text'][$as]}", $as), static fn (Fact $fact): bool => $fact->value == $number));

        return match ($one['value']['kind'] ?? null) {
            'amount' => array_any(array_column($all, 'money'), static fn (int $money): bool => in_array($money, [(int) round((float) $number * 100), (int) round((float) $number * 1000)], true)) || $isInWords(),
            'percent' => array_any(array_column($all, 'percent'), static fn (int $percent): bool => $percent == $number) || $isInWords(),
            'date' => $days === [] || array_any($days, static fn (string $day): bool => in_array($number, [$day, date('j-n', (int) strtotime($day))], true)),
            default => true,
        };
    };
    foreach (array_filter($sheet['facts'], static fn (array $one): bool => isset($one['yes'])) as $one) {
        $sum['agreed']++;
        $isIt = static fn (array $row): bool => array_any([[$one['n'], $one['quote']], [$one['yes']['n'], $one['yes']['quote']]], static fn (array $place): bool => $isNear($place[0], $place[1], $row['proof'][0]))
            || ($row['topic'] === $one['topic'] && [$row['value'], $row['options']] !== [[], []] && $says($row, $one));
        $there = array_values(array_filter($made['lines'], $isIt));
        $right = array_values(array_filter($there, static fn (array $row): bool => $says($row, $one)));
        $is = match (true) {
            array_any($right, static fn (array $row): bool => $row['asks'] === []) => 'on the page',
            $right !== [] => 'one tap',
            $there !== [] => 'other value',
            default => 'left out',
        };
        $sum[$is]++;
        $sum['agreed, only there'] += $is === 'left out' && array_any($talk, static fn (array $row): bool => $isNear($one['n'], $one['quote'], [$row['ref'], $row['words']]) || $isNear($one['yes']['n'], $one['yes']['quote'], [$row['ref'], $row['words']])) ? 1 : 0;
        $sum['old way: there'] += array_any($made['lines'], static fn (array $row): bool => $row['topic'] === $one['topic'] && ($isNear($one['n'], $one['quote'], $row['proof'][0]) || ($row['value'] !== [] && $isValue($row['value'], $one)) || array_any($row['options'], static fn (array $value): bool => $isValue($value, $one)))) ? 1 : 0;
        $options['numbers'] === '' && in_array($is, ['other value', 'left out'], true) ? print "  {$is}: {$sheet['id']} {$one['id']}\n" : null;
    }
    foreach ($made['lines'] as $row) {
        $isSure = $row['asks'] === [];
        $sum['lines']++;
        $sum[$isSure ? 'without a question' : 'questions']++;
        // One tap answers all questions of a line that bring their only answer along, and every other question is a tap of its own.
        $brought = count(array_intersect($row['asks'], array_keys($row['suggests'] ?? [])));
        $sum['taps'] += $taps = count($row['asks']) - $brought + min(1, $brought);
        $perCall[$sheet['id']]['taps'] += $taps;
        $perCall[$sheet['id']]['lines with a question'] += $isSure ? 0 : 1;
        $sum['both languages asked'] += in_array(Problem::BothLanguages->value, $row['asks'], true) ? 1 : 0;
        $isIts = static fn (array $one): bool => $isNear($one['n'], $one['quote'], $row['proof'][0]);
        $facts = array_filter($sheet['facts'], $isIts);
        $isWrong = $isSure && $row['value'] !== [] && ! array_any($facts, static fn (array $one): bool => $isValue($row['value'], $one));
        $isTrap = $isSure && $facts === [] && array_any($sheet['traps'], $isIts);
        $isOneSide = $isSure && $facts !== [] && ! in_array($row['group'], ['tasks'], true) && ! array_any($facts, static fn (array $one): bool => isset($one['yes']) || in_array($one['kind'], ['promise', 'place'], true));
        $sum['wrong values'] += $isWrong ? 1 : 0;
        $sum['traps'] += $isTrap ? 1 : 0;
        $sum['only one side'] += $isOneSide ? 1 : 0;
        $options['numbers'] === '' && ($isWrong || $isTrap || $isOneSide) ? print ("  LOOK: {$sheet['id']} {$row['proof'][0][0]}\n") : null;
        $all[$sheet['id']][] = ['label' => $row['label'], 'text' => $row['text'], 'value' => $row['value'], 'options' => $row['options'], 'note' => $row['note'], 'asks' => $row['asks'], 'quotes' => array_column($row['proof'], 1)];
    }
}
$commit = trim((string) shell_exec('git -C '.escapeshellarg($root).' rev-parse --short=9 HEAD'));
file_put_contents($name = "{$runs}/lines-{$commit}".($isHonest ? '-honest' : '').'.json', json_encode($all, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
foreach ($sum as $what => $number) {
    printf("%-26s %d\n", $what, $number);
}
foreach ($perCall === [] ? [] : ['lines with a question', 'taps'] as $what) {
    $numbers = array_column($perCall, $what);
    sort($numbers);
    $half = intdiv(count($numbers), 2);
    printf("%-26s middle %.1f, most %d\n", "{$what}, a call", count($numbers) % 2 === 1 ? $numbers[$half] : ($numbers[$half - 1] + $numbers[$half]) / 2, array_last($numbers));
}
$sum['agreed'] === 0 || printf("%-26s %.1f of 100\n", 'page and one tap together', 100 * ($sum['on the page'] + $sum['one tap']) / $sum['agreed']);
foreach ($line->seconds as $model => $seconds) {
    sort($seconds);
    printf("%-26s %d answers, middle %.1f s, slowest %.1f s\n", $model, count($seconds), $seconds[intdiv(count($seconds), 2)], array_last($seconds));
}
printf("US$%.4f in this folder.\n", $line->spent());
$line->stopped === null || printf("STOPPED: %s\n", $line->stopped);
echo $options['numbers'] === '' ? "{$name}\n" : '';
