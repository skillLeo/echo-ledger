<?php

declare(strict_types=1);

namespace App\Services\Madad\Costs;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Services\Assist\Http\Pricing;
use App\Services\SettingsRepository;

/**
 * What the AI of a call takes: seconds, tokens and dollars, from the answers themselves.
 *
 * Every price comes from the list that has it already: a model from config/assist.php through the ledger's Pricing, a
 * clip and a judge from the speech engines' own list (`madad-clip --list`), and live captions from the price table in
 * Settings. A price that is missing is never guessed: the sum then says "at least", and why.
 *
 * An answer holds what people said. Nothing of it is kept here but counts, and a name is only passed on when it stands
 * in one of our own lists.
 *
 * @phpstan-type Tokens array{input: int, cached: int, written: int, output: int}
 * @phpstan-type Row array{step: string, model: string, answers: int, none: int, half_ms: int|null, most_ms: int|null, first_ms: int|null, tokens: Tokens, micros: int, fast: int|null, short: bool, how: string}
 * @phpstan-type Cost array{model: string, tokens: Tokens, micros: int, fast: int|null, gaps: list<string>, none: bool, cached: bool|null}
 */
final class CallCosts
{
    /** What Madad asks a model for, in the order of a call. */
    public const STEPS = [
        'ear_1' => 'Live captions and translation (ear 1)',
        'ear_2' => 'Second ear (ear 2)',
        'listen_again' => 'Listen again',
        'judge' => 'Judge',
        'translation' => 'Translation of a line',
        'first_look' => 'First look',
        'second_look' => 'Second look',
        'sentence' => 'What to say',
        'short_reply' => 'Short reply',
        'answer' => 'Answer to a question',
        'before_call' => 'Before the call',
        'missed' => 'What did I miss?',
        'after_call' => 'Reading a finished call or a document',
        'keep_warm' => 'Keeping the cache warm',
    ];

    /** Fast mode is only thought of here: somebody waits for the first words. */
    public const FAST_STEP = 'sentence';

    /** Asked once for a call, or without the person's file: nothing of them needs to be kept. */
    private const NOT_KEPT = ['translation', 'answer', 'before_call', 'missed', 'after_call'];

    /** How the counts of a line were found. */
    public const HOW = ['measured', 'counted', 'estimated'];

    /** Why the real bill is higher than the sum. */
    public const GAPS = [
        'price' => 'no price in our lists, so not in the sum',
        'counts' => 'the answer says no counts, and no list has a price for it, so not in the sum',
        'fast' => 'fast mode, counted at the normal price',
        'hour' => 'written into a cache that lasts an hour, counted at the price of the five-minute one',
        'search' => 'searched the web, counted without the price of the searches',
        'lost' => 'broke off without an answer; the company may charge for it all the same',
    ];

    /** Why a line was left out. */
    public const PROBLEMS = [
        'json' => 'is no JSON object',
        'call' => 'names no call',
        'step' => 'names a step that is not in the list',
        'number' => 'has a time, a length or a count that cannot be right',
        'answer' => 'has no answer',
        'how' => 'does not say in a word we know how its counts were found',
    ];

    public const NOT_LISTED = 'not in our lists';

    /** No time, length or count is higher. */
    public const MOST = 1_000_000_000;

    /** @var array<string, int> each call's name and its number here */
    private array $calls = [];

    /** @var array<int, float> seconds, by the call's number */
    private array $lengths = [];

    /** @var list<array{call: int, step: string, times: int, ms: int|null, first_ms: int|null, how: string, model: string, tokens: Tokens, micros: int, fast: int|null, gaps: list<string>, none: bool, cached: bool|null}> */
    private array $answers = [];

    /** @var array<string, array<string, array<string, int>>> what each engine takes, by id and by model, in micro-dollars */
    private array $engines = [];

    public function __construct(private readonly SettingsRepository $settings) {}

    /** The speech engines' own list, one JSON object in each line, as `madad-clip --list` prints it. */
    public function engines(string $list): void
    {
        foreach (explode("\n", $list) as $line) {
            $row = json_decode($line, true);
            if (! is_array($row) || ! is_string($row['id'] ?? null)) {
                continue;
            }
            $rate = array_map(static fn (mixed $of): array => array_filter((array) $of, 'is_int'), (array) ($row['price']['rate'] ?? []));
            foreach ([$row['id'], ...array_filter((array) ($row['models'] ?? []), 'is_string')] as $name) {
                $this->engines[$name] ??= $rate;
            }
        }
    }

    /** One line of the answers. Null when it was read, else a key of PROBLEMS. */
    public function add(string $line): ?string
    {
        $row = json_decode($line, true);
        if (! is_array($row) || array_is_list($row)) {
            return 'json';
        }
        $name = $row['call'] ?? null;
        if (! is_int($name) && (! is_string($name) || $name === '')) {
            return 'call';
        }
        foreach (['length_s', 'sound_s', 'ms', 'total_ms', 'first_ms', 'micro_usd', 'names', 'times'] as $field) {
            $value = $row[$field] ?? 0;
            if ((! is_int($value) && ! is_float($value)) || $value < 0 || $value > self::MOST) {
                return 'number';
            }
        }
        $step = $row['step'] ?? $row['kind'] ?? null;
        $times = $row['times'] ?? 1;
        if ($step === null && isset($row['length_s'])) {
            $this->lengths[$this->call($name)] = (float) $row['length_s'];

            return null;
        }
        if (! is_string($step) || ! isset(self::STEPS[$step])) {
            return 'step';
        }
        if (! is_int($times) || ! is_int($row['names'] ?? 0)) {
            return 'number';
        }
        $said = AnswerTokens::ofLine($row);
        if ($step === 'ear_1' ? ! isset($row['sound_s']) : ! isset($row['answer']) && $said === null && ! isset($row['micro_usd'])) {
            return 'answer';
        }
        $how = $row['how'] ?? self::HOW[0];
        if (! in_array($how, self::HOW, true)) {
            return 'how';
        }
        $this->answers[] = [
            'call' => $this->call($name), 'step' => $step, 'times' => $times,
            'ms' => self::ms($row['ms'] ?? $row['total_ms'] ?? $row['answer']['ms'] ?? null), 'first_ms' => self::ms($row['first_ms'] ?? null), 'how' => $how,
            ...$step === 'ear_1' ? $this->live($row) : $this->answer($row, $said, $step),
        ];

        return null;
    }

    /** @return list<int> */
    public function calls(): array
    {
        return array_values($this->calls);
    }

    public function length(int $call): ?float
    {
        return ($this->lengths[$call] ?? 0.0) > 0.0 ? $this->lengths[$call] : null;
    }

    /** The hours of the calls whose length is known: only these count for an hour. */
    public function hours(): float
    {
        return array_sum($this->lengths) / 3600;
    }

    /**
     * One row for each step and model, of one call, of the calls whose length is known, or of all.
     *
     * @return list<Row>
     */
    public function rows(?int $call = null, bool $timed = false): array
    {
        $groups = [];
        foreach ($this->answers as $one) {
            if (($call === null || $one['call'] === $call) && (! $timed || $this->length($one['call']) !== null)) {
                $groups[$one['step']][$one['model']][] = $one;
            }
        }
        $rows = [];
        foreach (array_intersect_key(self::STEPS, $groups) as $step => $label) {
            foreach ($groups[$step] as $model => $answers) {
                $rows[] = ['step' => $label, 'model' => (string) $model, ...self::sum($answers)];
            }
        }

        return $rows;
    }

    /**
     * All of it in one row.
     *
     * @param  list<Row>  $rows
     * @return array{answers: int, tokens: Tokens, micros: int, fast: int|null, short: bool, how: string}
     */
    public static function total(array $rows): array
    {
        $fast = array_filter(array_column($rows, 'fast'), 'is_int') !== [];
        $total = ['answers' => 0, 'tokens' => self::none(), 'micros' => 0, 'fast' => $fast ? 0 : null, 'short' => false, 'how' => ''];
        foreach ($rows as $row) {
            $total['answers'] += $row['answers'];
            $total['tokens'] = self::plus($total['tokens'], $row['tokens']);
            $total['micros'] += $row['micros'];
            $total['fast'] = $fast ? $total['fast'] + ($row['fast'] ?? $row['micros']) : null;
            $total['short'] = $total['short'] || $row['short'];
        }

        return $total;
    }

    /**
     * How often each gap was met.
     *
     * @return list<array{step: string, model: string, gap: string, times: int}>
     */
    public function gaps(): array
    {
        $found = [];
        foreach ($this->answers as $one) {
            foreach ($one['gaps'] as $gap) {
                $key = $one['step']."\0".$one['model']."\0".$gap;
                $found[$key] ??= ['step' => self::STEPS[$one['step']], 'model' => $one['model'], 'gap' => $gap, 'times' => 0];
                $found[$key]['times'] += $one['times'];
            }
        }

        return array_values($found);
    }

    /**
     * Where the cache does not work: requests that were long enough for it and read nothing from it, although the same
     * step had asked the same model before in this call.
     *
     * @return list<array{step: string, model: string, times: int, of: int}>
     */
    public function cold(): array
    {
        $asked = $found = [];
        foreach ($this->answers as $one) {
            if ($one['cached'] === null) {
                continue;
            }
            $key = $one['step']."\0".$one['model'];
            $first = isset($asked[$one['call']."\0".$key]) ? 0 : 1;
            $asked[$one['call']."\0".$key] = true;
            $later = max(0, $one['times'] - $first);
            $found[$key] ??= ['step' => self::STEPS[$one['step']], 'model' => $one['model'], 'times' => 0, 'of' => 0];
            $found[$key]['of'] += $later;
            $found[$key]['times'] += $one['cached'] ? 0 : $later;
        }

        return array_values(array_filter($found, static fn (array $one): bool => $one['times'] > 0));
    }

    /**
     * Live captions cost by the hour of each side, whatever is said.
     *
     * @param  array<string, mixed>  $row
     * @return Cost
     */
    private function live(array $row): array
    {
        $engine = is_string($row['model'] ?? null) ? SttProviderKey::tryFrom($row['model']) : null;
        $hour = $engine === null ? 0.0
            : $this->settings->priceFor($engine, ($row['translates'] ?? true) === false ? SttUseCase::LiveCaptions : SttUseCase::GameTranslate);

        return [
            'model' => $engine?->getLabel() ?? self::NOT_LISTED, 'tokens' => self::none(),
            'micros' => (int) ceil(round($row['sound_s'] / 3600 * $hour * 1_000_000, 3)), 'fast' => null,
            'gaps' => $hour > 0.0 ? [] : ['price'], 'none' => false, 'cached' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return Cost
     */
    private function answer(array $row, ?AnswerTokens $said, string $step): array
    {
        $answer = $row['answer'] ?? null;
        $asked = is_string($row['model'] ?? null) ? $row['model'] : null;
        $name = $asked !== null && $this->knows($asked) ? $asked : self::NOT_LISTED;
        $error = is_array($answer) ? $answer['error'] ?? null : null;
        $clip = $error === null && $said === null ? $this->clip($asked, $answer, $row) : null;
        if ($clip !== null) {
            return ['model' => $name, 'tokens' => self::none(), 'micros' => $clip, 'fast' => null, 'gaps' => [], 'none' => false, 'cached' => null];
        }
        $said ??= AnswerTokens::of($answer);
        if ($said === null) {
            // Refused or too busy costs nothing. When nobody saw how it ended, the work may be done and charged.
            $gaps = $error === null ? ['counts'] : (in_array($error, ['timeout', 'network'], true) ? ['lost'] : []);

            return ['model' => $name, 'tokens' => self::none(), 'micros' => 0, 'fast' => null, 'gaps' => $gaps, 'none' => $error !== null, 'cached' => null];
        }
        [$micros, $gaps] = $this->bill($said, $asked, $said->fast);
        [$fast, $fastGaps] = $step === self::FAST_STEP ? $this->bill($said, $asked, true) : [null, []];
        $tokens = array_reduce(array_column($said->attempts, 'tokens'), self::plus(...), self::none());
        // With one attempt, the model that answered is the one to name.
        $name = count($said->attempts) === 1 ? $this->billed($said->attempts[0]['model'], $asked) ?? self::NOT_LISTED : $name;
        $prompt = $tokens['input'] + $tokens['cached'] + $tokens['written'];

        return ['model' => $name, 'tokens' => $tokens, 'micros' => $micros, 'fast' => array_intersect(['fast', 'price'], $fastGaps) === [] ? $fast : null, 'gaps' => $gaps, 'none' => false,
            'cached' => str_starts_with($name, 'claude-') && $prompt >= Prompt::SHORTEST && ($tokens['written'] > 0 || ! in_array($step, self::NOT_KEPT, true)) ? $tokens['cached'] > 0 : null];
    }

    /**
     * What all attempts of an answer cost, and what is missing in that. The price list of a model may hold beside `price`
     * a row `fast` for fast mode, and in both `cache_write_1h`; `assist.web_search` is the price of 1,000 searches.
     *
     * @return array{0: int, 1: list<string>}
     */
    private function bill(AnswerTokens $said, ?string $asked, bool $fast): array
    {
        $micros = 0;
        $gaps = [];
        foreach ($said->attempts as $i => $attempt) {
            $model = $this->billed($attempt['model'], $asked);
            $listed = $model === null ? null : $this->cost($model, $attempt['tokens']);
            if ($model === null || $listed === null) {
                $gaps[] = 'price';

                continue;
            }
            $row = self::listed($model, $attempt['tokens'], $fast);
            if ($fast && $row === []) {
                $gaps[] = 'fast';
            }
            $micros += $fast && $row !== [] ? self::micros($attempt['tokens'], $row) : $listed;
            if ($i === 0 && $said->keptAnHour > 0) {
                $more = is_numeric($row['cache_write_1h'] ?? null) ? $row['cache_write_1h'] - ($row['cache_write'] ?? 0) : null;
                $micros += $more === null ? 0 : (int) ceil($said->keptAnHour * $more);
                $gaps = $more === null ? [...$gaps, 'hour'] : $gaps;
            }
        }
        if ($said->searches > 0) {
            $search = config('assist.web_search');
            $micros += is_numeric($search) ? (int) ceil($said->searches * $search * 1_000) : 0;
            $gaps = is_numeric($search) ? $gaps : [...$gaps, 'search'];
        }

        return [$micros, array_values(array_unique($gaps))];
    }

    /**
     * The row of the price list that counts for a request: fast mode's, the one for long prompts, or the usual one.
     *
     * @param  Tokens  $tokens
     * @return array<string, mixed>
     */
    private static function listed(string $model, array $tokens, bool $fast): array
    {
        $models = (array) config('assist.models', []);
        $spec = (array) ($models[$model] ?? []);
        $long = (array) ($spec['long_context'] ?? []);
        $row = $fast ? 'fast' : ($tokens['input'] + $tokens['cached'] + $tokens['written'] > ($long['above_tokens'] ?? PHP_INT_MAX) ? 'long_context' : 'price');

        return (array) ($spec[$row] ?? []);
    }

    /**
     * @param  Tokens  $tokens
     * @param  array<string, mixed>  $row  US$ for a million tokens
     */
    private static function micros(array $tokens, array $row): int
    {
        return (int) ceil($tokens['input'] * (float) ($row['input'] ?? 0) + $tokens['cached'] * (float) ($row['cache_read'] ?? 0)
            + $tokens['written'] * (float) ($row['cache_write'] ?? 0) + $tokens['output'] * (float) ($row['output'] ?? 0));
    }

    /**
     * What one clip cost: what the engine's driver counted, else the length of the clip at the engine's price, as
     * services/madad-engines/src/price.rs counts it. Null when it is no clip, or nothing is known.
     *
     * @param  array<string, mixed>  $row
     */
    private function clip(?string $engine, mixed $answer, array $row): ?int
    {
        $counted = is_array($answer) ? $answer['cost_usd'] ?? null : null;
        if ((is_int($counted) || is_float($counted)) && $counted >= 0 && $counted < self::MOST) {
            return (int) ceil(round($counted * 1_000_000, 3));
        }
        if (isset($row['micro_usd'])) {
            return (int) ceil($row['micro_usd']);
        }
        $rate = $this->engines[$engine ?? ''] ?? [];
        $ms = (int) round(($row['sound_s'] ?? 0) * 1000);
        $names = $row['names'] ?? 0;
        if ($ms === 0) {
            return null;
        }
        if (isset($rate['steps']['per_hour'], $rate['steps']['step_ms'])) {
            $step = max(1, $rate['steps']['step_ms']);

            return (int) ceil(ceil($ms / $step) * $step * $rate['steps']['per_hour'] / 3_600_000);
        }
        if (! isset($rate['sound']['per_hour'])) {
            return null;
        }
        $hour = $rate['sound']['per_hour'] + ($names > 0 ? $rate['sound']['terms_per_hour'] ?? 0 : 0);

        return (int) ceil(max($ms, $rate['sound']['min_billed_ms'] ?? 0) * $hour / 3_600_000) + ($rate['sound']['per_term'] ?? 0) * $names;
    }

    /** The model a company says it used, when we know it; the one we asked when that is the same with a date behind it. */
    private function billed(?string $said, ?string $asked): ?string
    {
        return match (true) {
            $said !== null && $this->knows($said) => $said,
            $asked !== null && $this->knows($asked) && ($said === null || str_starts_with($said, $asked.'-')) => $asked,
            default => null,
        };
    }

    private function knows(string $model): bool
    {
        return array_key_exists($model, $this->engines) || array_key_exists($model, (array) config('assist.models', []));
    }

    /**
     * Micro-dollars, or null when no list has a price. A price of nothing is no price.
     *
     * @param  Tokens  $tokens
     */
    private function cost(string $model, array $tokens): ?int
    {
        $in = $tokens['input'] + $tokens['cached'] + $tokens['written'];
        $rate = $this->engines[$model]['tokens'] ?? [];
        if (isset($rate['input_per_million'], $rate['output_per_million'])) {
            return (int) ceil(($in * $rate['input_per_million'] + $tokens['output'] * $rate['output_per_million']) / 1_000_000);
        }

        return array_sum(Pricing::price($model, $in)) > 0.0 ? Pricing::cost($model, $tokens) : null;
    }

    private function call(int|string $name): int
    {
        return $this->calls['c'.$name] ??= count($this->calls) + 1;
    }

    /**
     * @param  non-empty-list<array{times: int, ms: int|null, first_ms: int|null, how: string, tokens: Tokens, micros: int, fast: int|null, gaps: list<string>, none: bool}>  $answers
     * @return array{answers: int, none: int, half_ms: int|null, most_ms: int|null, first_ms: int|null, tokens: Tokens, micros: int, fast: int|null, short: bool, how: string}
     */
    private static function sum(array $answers): array
    {
        $row = ['answers' => 0, 'none' => 0, 'half_ms' => self::within($answers, 'ms', 50), 'most_ms' => self::within($answers, 'ms', 95),
            'first_ms' => self::within($answers, 'first_ms', 95), 'tokens' => self::none(), 'micros' => 0, 'fast' => null, 'short' => false,
            'how' => implode(', ', array_intersect(self::HOW, array_column($answers, 'how')))];
        foreach ($answers as $one) {
            $row['answers'] += $one['times'];
            $row['none'] += $one['none'] ? $one['times'] : 0;
            $row['tokens'] = self::plus($row['tokens'], $one['tokens'], $one['times']);
            $row['micros'] += $one['micros'] * $one['times'];
            $row['fast'] = $one['fast'] === null ? $row['fast'] : ($row['fast'] ?? 0) + $one['fast'] * $one['times'];
            $row['short'] = $row['short'] || $one['gaps'] !== [];
        }

        return $row;
    }

    /**
     * The time in which [$share] of 100 answers were there. One that never came counts with the time it was waited for.
     *
     * @param  list<array<string, mixed>>  $answers
     */
    private static function within(array $answers, string $field, int $share): ?int
    {
        $times = [];
        foreach ($answers as $one) {
            if ($one[$field] !== null) {
                $times[$one[$field]] = ($times[$one[$field]] ?? 0) + $one['times'];
            }
        }
        ksort($times);
        $left = (int) ceil(array_sum($times) * $share / 100);
        foreach ($times as $ms => $count) {
            $left -= $count;
            if ($left <= 0) {
                return $ms;
            }
        }

        return null;
    }

    private static function ms(mixed $value): ?int
    {
        return (is_int($value) || is_float($value)) && $value >= 0 ? (int) round($value) : null;
    }

    /** @return Tokens */
    private static function none(): array
    {
        return ['input' => 0, 'cached' => 0, 'written' => 0, 'output' => 0];
    }

    /**
     * @param  Tokens  $a
     * @param  Tokens  $b
     * @return Tokens
     */
    private static function plus(array $a, array $b, int $times = 1): array
    {
        return ['input' => $a['input'] + $b['input'] * $times, 'cached' => $a['cached'] + $b['cached'] * $times,
            'written' => $a['written'] + $b['written'] * $times, 'output' => $a['output'] + $b['output'] * $times];
    }
}
