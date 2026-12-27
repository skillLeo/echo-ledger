<?php

declare(strict_types=1);

/*
| Old calls and papers go the way of the product: its question (FactPrompt), its rules (Claims::where, Gates). Only who answers is another one than in
| the product. For measuring; nothing in web/ knows this file.
|   php read.php <vendor/autoload.php> <web folder> <sheets folder> <open|locked> <runs folder> [options]
|   --ask             ask a text model at Groq for every answer that is not kept in the runs folder yet. The key comes from GROQ_API_KEY and is shown nowhere.
|                     Without it nothing leaves this computer: the kept answers are read again with the rules of today.
|   --model=NAME      openai/gpt-oss-120b     --effort=WORD  medium
|   --minute=NUMBER   tokens the key may use in a minute: 8000. It decides how many lines go into one question.
|   --most=NUMBER     so many questions and no more: 90. Never more than ten in a minute.
|   --dry             ask nothing, only say how many questions are left
|   --only=ID,ID      only these sheets
|   --say=facts|all   no model at all: a reader who says exactly the answers of the sheet, or every trap too
| An answer is asked for once and kept with what it cost. When the limit of the day is reached it stops; the same command goes on later.
*/

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Found;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Reading\Claims;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\FactPrompt;
use App\Services\Madad\Reading\NamedTopic;
use App\Services\Madad\Reading\NotRead;
use Illuminate\Support\Carbon;

$options = ['model' => 'openai/gpt-oss-120b', 'effort' => 'medium', 'minute' => '8000', 'most' => '90', 'only' => '', 'say' => '', 'ask' => false, 'dry' => false];
$places = [];
foreach (array_slice($argv, 1) as $word) {
    if (preg_match('/^--(\w+)(?:=(.*))?$/', $word, $found) !== 1) {
        $places[] = $word;
    } elseif (isset($options[$found[1]])) {
        $options[$found[1]] = $found[2] ?? true;
    } else {
        exit("read.php does not know {$word}\n");
    }
}
[$autoload, $web, $folder, $part, $runs] = $places + ['', '', '', '', ''];
is_file($autoload) && is_dir("{$web}/app/Services/Madad/Reading") && is_dir("{$folder}/{$part}") && $runs !== '' || exit("read.php <vendor/autoload.php> <web folder> <sheets folder> <open|locked> <runs folder> [options]\n");
require __DIR__.'/sheets.php';
useWeb($autoload, $web);

/** Nothing more can be asked now. */
final class Stopped extends RuntimeException {}

final class GroqFactModel implements FactModel
{
    /** Which sheet is read, for the name of the file. */
    public string $sheet = '';

    /** @var array{asked: int, in: int, out: int, seconds: float} */
    public array $cost = ['asked' => 0, 'in' => 0, 'out' => 0, 'seconds' => 0.0];

    /** Tokens a minute, as the answers themselves say it. */
    public ?int $limit = null;

    /** Answers that are not kept yet, and the tokens that may go into them. */
    public int $open = 0;

    public int $openTokens = 0;

    private ?int $left = null;

    private float $fresh = 0.0;

    private float $last = 0.0;

    public function __construct(private readonly string $folder, private readonly string $model, private readonly string $effort, private readonly int $room, private readonly bool $ask, private readonly int $most) {}

    public function version(): string
    {
        return FactPrompt::VERSION;
    }

    public function read(string $source, array $lines, array $topics, Closure $pay): Claims
    {
        // The topics grow with what the rules let through before: the kept answer knows which ones it was given.
        $name = hash('sha256', json_encode([$this->model, $this->effort, FactPrompt::INSTRUCTION, FactPrompt::schema(), (new FactPrompt($source, $lines, []))->data()], JSON_THROW_ON_ERROR));
        $file = "{$this->folder}/{$this->sheet}-{$lines[0]->ref}-".substr($name, 0, 12).'.json';
        if (is_file($file)) {
            $kept = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        } elseif (! $this->ask) {
            $this->open++;
            $this->openTokens += tokens(FactPrompt::INSTRUCTION) + tokens((new FactPrompt($source, $lines, $topics))->data()) + 2000;
            throw new NotRead('not asked yet');
        } else {
            $kept = ['topics' => $topics, ...$this->ask(new FactPrompt($source, $lines, $topics))];
            file_put_contents($file, json_encode($kept, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        if ($kept['why'] !== null) {
            throw new NotRead($kept['why']);
        }

        return (new FactPrompt($source, $lines, $kept['topics']))->claims(json_decode($kept['answer'], true));
    }

    /** @return array{why: string|null, answer: string, in: int, out: int, seconds: float} */
    private function ask(FactPrompt $prompt): array
    {
        $body = ['model' => $this->model, 'messages' => [['role' => 'system', 'content' => FactPrompt::INSTRUCTION], ['role' => 'user', 'content' => $prompt->data()]],
            'max_completion_tokens' => $this->room, ...(str_contains($this->model, 'gpt-oss') ? ['reasoning_effort' => $this->effort] : []),
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'facts', 'strict' => true, 'schema' => FactPrompt::schema()]]];
        $need = $this->room + tokens(FactPrompt::INSTRUCTION) + tokens($prompt->data()) + tokens((string) json_encode(FactPrompt::schema()));
        $url = getenv('GROQ_URL') ?: 'https://api.groq.com/openai/v1';
        preg_match('#^(https://api\.groq\.com/|http://127\.0\.0\.1:\d+(?:/|$))#', $url) === 1 || throw new Stopped('GROQ_URL is another server');
        $this->cost['asked'] < $this->most || throw new Stopped("{$this->most} questions are asked, that is all for this time");
        for ($try = 0; ; $try++) {
            usleep((int) (1e6 * max(0, 6.5 - (microtime(true) - $this->last))));
            $this->last = microtime(true);
            if ($this->left !== null && $this->left < $need && $this->fresh > microtime(true)) {
                usleep((int) (1e6 * min(90, $this->fresh - microtime(true))));
            }
            $at = microtime(true);
            try {
                $reply = (new GuzzleHttp\Client)->post("{$url}/chat/completions", ['json' => $body, 'headers' => ['Authorization' => 'Bearer '.getenv('GROQ_API_KEY')], 'http_errors' => false, 'timeout' => 300]);
            } catch (GuzzleHttp\Exception\TransferException) {
                // Its message can hold the request, and the request holds the key.
                $try < 3 ? sleep(5 * 3 ** $try) : throw new Stopped('Groq cannot be reached');

                continue;
            }
            $code = $reply->getStatusCode();
            $said = json_decode((string) $reply->getBody(), true);
            $this->limit = (int) $reply->getHeaderLine('x-ratelimit-limit-tokens') ?: $this->limit;
            $this->left = $reply->hasHeader('x-ratelimit-remaining-tokens') ? (int) $reply->getHeaderLine('x-ratelimit-remaining-tokens') : null;
            $this->fresh = microtime(true) + seconds($reply->getHeaderLine('x-ratelimit-reset-tokens'));
            $why = is_string($said['error']['code'] ?? null) ? preg_replace('/\W+/', ' ', $said['error']['code']) : 'no code';
            if ($code === 200) {
                $cost = ['in' => (int) ($said['usage']['prompt_tokens'] ?? 0), 'out' => (int) ($said['usage']['completion_tokens'] ?? 0), 'seconds' => round(microtime(true) - $at, 2)];
                $this->cost = ['asked' => $this->cost['asked'] + 1, 'in' => $this->cost['in'] + $cost['in'], 'out' => $this->cost['out'] + $cost['out'], 'seconds' => $this->cost['seconds'] + $cost['seconds']];
                fwrite(STDERR, "  {$this->sheet}: {$cost['in']} + {$cost['out']} tokens, {$cost['seconds']} s\n");

                // Only an answer that ended by itself counts.
                return ['why' => ($said['choices'][0]['finish_reason'] ?? '') === 'stop' ? null : 'cut', 'answer' => (string) ($said['choices'][0]['message']['content'] ?? ''), ...$cost];
            }
            if ($code === 413) {
                throw new NotRead('cut');
            }
            if ($code === 400 && str_starts_with($why, 'json')) {
                return ['why' => 'shape', 'answer' => '', 'in' => 0, 'out' => 0, 'seconds' => 0.0];
            }
            if ($code === 429) {
                $wait = seconds($reply->getHeaderLine('retry-after')) ?: 20.0;
                $wait <= 600 && $try < 30 || throw new Stopped('the limit of the day is reached, it goes on in '.round($wait / 60).' minutes');
                fwrite(STDERR, '  waits '.round($wait)." s for the limit of the minute\n");
                usleep((int) (1e6 * ($wait + 1)));
            } elseif ($code >= 500 && $try < 3) {
                sleep(5 * 3 ** $try);
            } else {
                throw new Stopped("Groq says {$code} ({$why})");
            }
        }
    }
}

/** A reader who says what the sheet says: every answer, and with "all" every trap as if it were one. */
final class SheetFactModel implements FactModel
{
    /** @param array<string, mixed> $sheet */
    public function __construct(public array $sheet, private readonly bool $all) {}

    public function version(): string
    {
        return FactPrompt::VERSION;
    }

    public function read(string $source, array $lines, array $topics, Closure $pay): Claims
    {
        $refs = array_flip(array_map(static fn (Line $line): string => $line->ref, $lines));
        $facts = [...array_filter($this->sheet['facts'], static fn (array $one): bool => ! ($one['optional'] ?? false)), ...($this->all ? $this->sheet['traps'] : [])];
        $rows = array_map(fn (array $one): array => ['line' => $one['cell'] ?? 'L'.$one['n'], 'quote' => quoteOf($this->sheet, $one), 'kind' => $one['kind'], 'topic' => 'N '.$one['topic'], 'use' => 'now',
            'status' => ($one['status'] ?? 'offered') === 'said' ? 'said' : 'offered', 'yes_line' => isset($one['yes']) ? 'L'.$one['yes']['n'] : null, 'yes_quote' => $one['yes']['quote'] ?? null], $facts);
        $rows = array_values(array_filter($rows, static fn (array $row): bool => isset($refs[$row['line']])));
        $named = [];
        foreach ($this->sheet['topics'] as $key => $topic) {
            $names = ['en' => '', 'ar' => '', 'ur' => ''];
            foreach ($topic['names'] as $name) {
                $language = preg_match('/\p{Arabic}/u', $name) === 1 ? ($this->sheet['language'] === 'ur' ? 'ur' : 'ar') : 'en';
                $names[$language] = $names[$language] ?: $name;
            }
            $kinds = array_unique(array_column(array_filter($facts, static fn (array $one): bool => $one['topic'] === $key), 'kind'));
            $named[] = ['id' => "N {$key}", 'is' => count($kinds) === 1 && in_array(end($kinds), ['person', 'place'], true) ? end($kinds) : 'thing', ...$names, 'said' => $topic['names']];
        }

        return (new FactPrompt($source, $lines, []))->claims(['topics' => $named, 'facts' => $rows]);
    }
}

/** About so many tokens; rather too many. */
function tokens(string $text): int
{
    $plain = strlen((string) preg_replace('/[^\x00-\x7f]/u', '', $text));

    return (int) ceil($plain / 3.6 + (mb_strlen($text, 'UTF-8') - $plain) * 0.6);
}

/** "1m26.4s", "750ms", "12": as seconds. */
function seconds(string $text): float
{
    preg_match_all('/([\d.]+)(ms|h|m|s|$)/', $text, $found, PREG_SET_ORDER);

    return array_sum(array_map(static fn (array $one): float => (float) $one[1] * ['ms' => 0.001, 'h' => 3600, 'm' => 60, 's' => 1, '' => 1][$one[2]], $found));
}

/** @return list<array{from: int, to: int, first: int, last: int}> the parts of a source, and the lines each of them answers for: from `first` to before `last` */
function partsOf(array $lines, int $room): array
{
    [$parts, $from, $all] = [[], 0, count($lines)];
    while (true) {
        [$to, $sum] = [$from, 0];
        while ($to < $all && $to - $from < 450 && ($to - $from < 12 || $sum < $room)) {
            $sum += tokens($lines[$to++]->text) + 9;
        }
        $common = min(20, 2 * intdiv($to - $from, 12)); // Seen twice: a yes may stand behind the cut.
        $parts[] = ['from' => $from, 'to' => $to, 'first' => $from === 0 ? 0 : $from + intdiv($half ?? 0, 2), 'last' => $to === $all ? $all : $to - intdiv($common, 2)];
        if ($to === $all) {
            return $parts;
        }
        [$from, $half] = [$to - $common, $common];
    }
}

/** @return list<array<string, mixed>> the topics of the made-up project after this part, as the product's Saver files them: one for each thing and kind */
function filed(array $rows, Claims $claims, array $facts): array
{
    foreach ($facts as $found) {
        $named = $claims->topics[$found->topic ?? ''] ?? null;
        if ($named !== null && ! array_any($rows, static fn (array $row): bool => $row['kind'] === $found->kind && ($row['id'] === $named->id || NamedTopic::known($row)->isCalled($named)))) {
            $rows[] = ['id' => 'topic-'.(count($rows) + 1), 'kind' => $found->kind, 'names' => $named->names, 'words' => $named->words];
        }
    }

    return $rows;
}

is_dir($runs) || mkdir($runs, 0o700, true);
$room = (int) $options['minute'] >= 40000 ? 32000 : (int) (0.6 * (int) $options['minute']);
$model = new GroqFactModel($runs, $options['model'], $options['effort'], $room, $options['ask'] && ! $options['dry'], (int) $options['most']);
$rowsRoom = (int) (0.97 * (int) $options['minute']) - $room - tokens(FactPrompt::INSTRUCTION) - tokens((string) json_encode(FactPrompt::schema()));
$out = ['facts' => [], 'said' => [], 'notRead' => [], 'version' => FactPrompt::VERSION, 'reader' => $options['say'] !== '' ? "the sheet itself ({$options['say']})" : "{$options['model']}, {$options['effort']}"];
$only = array_filter(explode(',', $options['only']));
try {
    foreach (glob("{$folder}/{$part}/*.json") ?: [] as $file) {
        $sheet = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        if ($only !== [] && ! in_array($sheet['id'], $only, true)) {
            continue;
        }
        [$lines, $on, $rows, $facts, $all, $missing] = [linesOf($sheet), Carbon::parse($sheet['start']), [], [], [], []];
        $model->sheet = $sheet['id'];
        $reader = $options['say'] === '' ? $model : new SheetFactModel($sheet, $options['say'] === 'all');
        $numbers = array_column($sheet['lines'], 'ref', 'n');
        $parts = $options['say'] === '' ? partsOf($lines, $rowsRoom) : [['from' => 0, 'to' => count($lines), 'first' => 0, 'last' => count($lines)]];
        while (($one = array_shift($parts)) !== null) {
            $own = array_flip(array_map(static fn (Line $line): string => $line->ref, array_slice($lines, $one['first'], $one['last'] - $one['first'])));
            try {
                $said = $reader->read($sheet['source'], array_slice($lines, $one['from'], $one['to'] - $one['from']), $rows, static fn (array $worst, Closure $call): array => $call());
            } catch (NotRead $e) {
                if ($e->why === 'cut' && $one['to'] - $one['from'] >= 16) {
                    // Too much for one answer: both halves by themselves, with a few lines in common.
                    $middle = intdiv($one['from'] + $one['to'], 2);
                    $middle = max($one['first'], min($one['last'], $middle));
                    array_unshift($parts, [...$one, 'to' => min($one['to'], $middle + 3), 'last' => $middle], [...$one, 'from' => max($one['from'], $middle - 3), 'first' => $middle]);
                } else {
                    $missing[] = ['lines' => count($own), 'why' => $e->why];
                }

                continue;
            }
            $claims = $said->where($lines);
            $passed = array_values(array_filter(Gates::run($sheet['source'], $lines, $claims->claims, $on)->facts, static fn (Found $found): bool => isset($own[$found->quote->line->ref])));
            foreach ($passed as $found) {
                $named = $claims->topics[$found->topic ?? ''] ?? null;
                $ref = $found->quote->line->ref;
                $facts[] = [...$found->columns(), 'topic' => $named === null ? null : array_values($named->names)[0], 'topics' => $named?->all() ?? [],
                    'line_ref' => $sheet['source'] === 'document' ? $numbers[(int) substr($ref, 1)] ?? $ref : null];
            }
            foreach ($claims->claims as $n => $claim) {
                if (! isset($own[$claim->ref]) && array_any($lines, static fn (Line $line): bool => $line->ref === $claim->ref)) {
                    continue;
                }
                $all[] = ['ref' => $claim->ref, 'quote' => $claim->quote, 'kind' => $claim->kind, 'status' => $claim->status, 'use' => $claim->use, 'yes' => $claim->yesRef, 'yes_quote' => $claim->yesQuote,
                    'topics' => ($claims->topics[$said->claims[$n]->topic ?? ''] ?? null)?->all() ?? [], 'topic_kept' => $claim->topic !== null,
                    'why' => array_key_first(Gates::run($sheet['source'], $lines, [$claim], $on)->dropped)];
            }
            $rows = filed($rows, $claims, $passed);
        }
        if ($missing !== [] && array_sum(array_column($missing, 'lines')) >= count($lines)) {
            $out['notRead'][$sheet['id']] = $missing[0]['why'];
        } else {
            [$out['facts'][$sheet['id']], $out['said'][$sheet['id']]] = [$facts, $all];
            $missing === [] ? null : $out['notRead'][$sheet['id']] = 'parts: '.implode(', ', array_map(static fn (array $one): string => "{$one['lines']} lines {$one['why']}", $missing));
        }
    }
} catch (Stopped $e) {
    $out['stopped'] = $e->getMessage();
}
if ($options['dry']) {
    exit("{$model->open} questions are left, about {$model->openTokens} tokens (".FactPrompt::VERSION.", {$options['model']}).\n");
}
$out += ['cost' => $model->cost, 'limit' => $model->limit];
echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
