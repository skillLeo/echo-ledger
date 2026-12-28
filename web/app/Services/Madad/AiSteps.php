<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Services\CredentialVault;
use App\Services\Madad\Costs\CallCosts;
use App\Services\SettingsRepository;
use Illuminate\Support\Carbon;

/**
 * What a call may ask a model for: each kind of question of CallCosts::STEPS with its switch, its time limit, and how many
 * questions and how much money one call may take of it. The kinds that listen are not here: they are rows of Engines.
 *
 * Everything is off until somebody switches it on in Admin › AI in calls. A row that is missing, broken or out of range is off
 * too, and never "without a limit". A kind is asked only while one of its models is open in Engines, and none is while Madad
 * in calls is switched off (CallSwitch).
 *
 * The relay gets its kinds with give(). What this server asks itself goes through ask(), before every single question.
 */
final class AiSteps
{
    /** They listen, or decide between what two of them heard. */
    public const EARS = ['ear_1', 'ear_2', 'listen_again', 'judge'];

    /** This server asks these itself; the others are asked by the relay, during the call. */
    public const OURS = ['before_call', 'after_call'];

    /** They are read while they are written: the time limit is that of the first words. */
    public const FIRST_WORDS = ['sentence', 'short_reply'];

    /** The look for problems at each line. */
    private const LOOK = 'first_look';

    /** Their model has a fast way: the answer comes sooner and costs twice as much. Off until somebody switches it on. */
    public const FAST = ['sentence'];

    /** What can be missing in a row. `on` is the switch itself. */
    public const PARTS = ['known', 'model', 'timeout_ms', 'most_asks', 'most_cents', 'on'];

    public const MIN_MS = 500;

    /** Somebody waits: no longer than this. */
    public const MAX_MS = 10_000;

    /** Nobody waits for these on the phone or at the desk. */
    public const LONGER_MS = ['before_call' => 60_000, 'after_call' => 600_000];

    public const MAX_ASKS = 5_000;

    /** Ten dollars for one kind in one call. */
    public const MAX_CENTS = 1_000;

    private const SAVED = 'madad.ask.';

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly Engines $engines,
        private readonly CredentialVault $vault,
        private readonly CompanyRoom $room,
        private readonly CallSwitch $calls,
    ) {}

    /** @return list<string> a kind that is new in CallCosts::STEPS is here by itself, off */
    public function ids(): array
    {
        return array_values(array_diff(array_keys(CallCosts::STEPS), self::EARS));
    }

    /**
     * One row, or null for a kind nobody knows. `models` are asked one after the other: the second only when the first has no
     * answer that can be used.
     *
     * @return array{id: string, name: string, models: list<string>, on: bool, timeout_ms: int|null, most_asks: int|null, most_cents: int|null, fast: bool, by: int|null, at: string|null}|null
     */
    public function row(string $id): ?array
    {
        if (! in_array($id, $this->ids(), true)) {
            return null;
        }
        $saved = $this->settings->get(self::SAVED.$id);
        $saved = is_array($saved) ? $saved : [];

        return [
            'id' => $id,
            'name' => CallCosts::STEPS[$id],
            'models' => array_values(array_filter((array) ($this->start($id)['models'] ?? []), 'is_string')),
            'on' => ($saved['on'] ?? false) === true,
            ...self::limits($id, $saved),
            'fast' => in_array($id, self::FAST, true) && ($saved['fast'] ?? false) === true,
            'by' => is_int($saved['by'] ?? null) ? $saved['by'] : null,
            'at' => is_string($saved['at'] ?? null) && strtotime($saved['at']) !== false ? Carbon::parse($saved['at'])->toIso8601String() : null,
        ];
    }

    /**
     * The numbers a row begins with on the page, before anybody saved it.
     *
     * @return array{timeout_ms: int|null, most_asks: int|null, most_cents: int|null}
     */
    public function usual(string $id): array
    {
        return self::limits($id, $this->start($id));
    }

    /**
     * What is empty in the row of [$id], in the order of PARTS: nothing, and it may be asked.
     *
     * @return list<string>
     */
    public function missing(string $id): array
    {
        $row = $this->row($id);
        if ($row === null) {
            return self::PARTS;
        }
        $there = [
            'known' => $row['models'] !== [],
            'model' => $this->openModels($row['models']) !== [],
            'timeout_ms' => $row['timeout_ms'] !== null,
            'most_asks' => $row['most_asks'] !== null,
            'most_cents' => $row['most_cents'] !== null,
            'on' => $row['on'],
        ];

        return array_values(array_filter(self::PARTS, static fn (string $part): bool => ! $there[$part]));
    }

    /** Whether a kind is asked at all now: its own switch, the one for all of them, and a model that is open. */
    public function isOn(string $id): bool
    {
        return $this->calls->on() && $this->missing($id) === [];
    }

    public function set(string $id, bool $on, int $timeoutMs, int $asks, int $cents, int $by, bool $fast = false): void
    {
        $limits = self::limits($id, ['timeout_ms' => $timeoutMs, 'most_asks' => $asks, 'most_cents' => $cents]);
        $this->settings->set(self::SAVED.$id, ['on' => $on, ...$limits, 'fast' => $fast && in_array($id, self::FAST, true), 'by' => $by, 'at' => now()->toIso8601String()]);
    }

    /**
     * What the relay may ask now, by kind. What is not named is off.
     *
     * @return array<string, array{models: list<string>, timeout_ms: int|null, most_asks: int|null, most_cents: int|null, keeps_cents?: int, fast?: true}>
     */
    public function give(): array
    {
        if (! $this->calls->on()) {
            return [];
        }
        $give = [];
        foreach (array_diff($this->ids(), self::OURS) as $id) {
            if ($this->missing($id) === []) {
                $give[$id] = $this->asked((array) $this->row($id));
            }
        }
        if (isset($give[self::LOOK]) && ($own = (int) config('madad.MA-04d.look_cents')) > 0) {
            // Only on a server for our own trial: the look has money of its own in the ticket, and so much of it is for the rest.
            $kept = $this->isOn('after_call') ? (int) config('madad.MA-04d.after_call_cents') : 0;
            $give[self::LOOK]['keeps_cents'] = max(0, (int) config('madad.MA-04d.ticket_cents') - $own - $kept);
        }

        return [...$give, ...$this->everyLine()];
    }

    /**
     * The model that translates every finished line, when the setting names one (EveryLine) and it is open, and behind it the one that
     * stands in for it. It is no kind of the page: who translates is one setting of the server. A model of a company that the relay has
     * no way to is nothing here. `by_direction` is there when the setting names somebody else for a direction, also when that one is shut:
     * then nobody translates it but the engine that hears.
     *
     * @return array<string, array{models: list<string>, timeout_ms: int|null, most_asks: int|null, most_cents: int|null, by_direction?: array<string, list<string>>, question?: array<string, mixed>}>
     */
    public function everyLine(): array
    {
        $asks = fn (string $model): bool => in_array($this->engines->row($model)['company'] ?? null, (array) config('madad.MA-04d.rights.'.EveryLine::ID.'.engines'), true);
        $open = fn (array $models): array => array_values(array_filter($this->openModels($models), $asks));
        $named = EveryLine::named();
        $models = $open($named['models']);
        $by = array_map($open, $named['by_direction']);
        $most = max(array_map(count(...), [$models, ...array_values($by)]));
        $limits = self::limits(EveryLine::ID, EveryLine::limits($most));
        $question = $most === 0 ? null : EveryLine::question();
        // A question is for the first model of those for every line. Without one it would be asked of nobody.
        $is_shut = $most === 0 || in_array(null, $limits, true) || $question === false || ($question !== null && $models === []) || ! $this->calls->on();
        $row = ['models' => $models, ...$limits, ...($by === [] ? [] : ['by_direction' => $by]), ...($question === null ? [] : ['question' => $question])];

        return $is_shut ? [] : [EveryLine::ID => $row];
    }

    /**
     * For a question of this server itself, right before it is sent: the models and the time limit, or null, and then it is not
     * sent. Reads the switch and the company's key again each time, because a job can run for minutes, and asks nothing of a
     * company that told us to wait (CompanyRoom). It trusts [$asks] and [$cents]: count first, then ask (docs/MADAD_API.md).
     *
     * @param  int  $asks  how often this call was asked for this before
     * @param  float  $cents  what that has cost
     * @param  float  $next  the most this question can cost
     * @return array{models: list<string>, timeout_ms: int|null, most_asks: int|null, most_cents: int|null, fast?: true}|null
     */
    public function ask(string $id, int $asks, float $cents, float $next): ?array
    {
        $this->settings->flush();
        $this->vault->flush();
        if (! in_array($id, self::OURS, true) || ! $this->isOn($id)) {
            return null;
        }
        $row = (array) $this->row($id);
        $counts = $asks >= 0 && $cents >= 0.0 && $next >= 0.0 && is_finite($cents + $next);

        if (! $counts || $asks >= $row['most_asks'] || $cents >= $row['most_cents'] || $cents + $next > $row['most_cents']) {
            return null;
        }
        $asked = $this->asked($row);
        $asked['models'] = array_values(array_filter($asked['models'], fn (string $model): bool => $this->room->of((string) ($this->engines->row($model)['company'] ?? ''))['wait_seconds'] === 0));

        return $asked['models'] === [] ? null : $asked;
    }

    /**
     * @param  list<string>  $models
     * @return list<string> those that are open in Engines
     */
    public function openModels(array $models): array
    {
        return array_values(array_filter($models, fn (string $model): bool => ($this->engines->row($model)['kind'] ?? null) === 'model' && $this->engines->missing($model) === []));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{models: list<string>, timeout_ms: int|null, most_asks: int|null, most_cents: int|null, fast?: true}
     */
    private function asked(array $row): array
    {
        return ['models' => $this->openModels($row['models']), 'timeout_ms' => $row['timeout_ms'], 'most_asks' => $row['most_asks'], 'most_cents' => $row['most_cents'], ...($row['fast'] ? ['fast' => true] : [])];
    }

    /** @return array<string, mixed> */
    private function start(string $id): array
    {
        $all = config('madad.MM-14b.asks');

        return is_array($all) && is_array($all[$id] ?? null) ? $all[$id] : [];
    }

    /**
     * Each number when it is a whole one within its range, else null, and the row is off.
     *
     * @param  array<string, mixed>  $of
     * @return array{timeout_ms: int|null, most_asks: int|null, most_cents: int|null}
     */
    private static function limits(string $id, array $of): array
    {
        $within = static fn (string $name, int $least, int $most): ?int => is_int($of[$name] ?? null) && $of[$name] >= $least && $of[$name] <= $most ? $of[$name] : null;

        return [
            'timeout_ms' => $within('timeout_ms', self::MIN_MS, self::longest($id)),
            'most_asks' => $within('most_asks', 1, self::MAX_ASKS),
            'most_cents' => $within('most_cents', 1, self::MAX_CENTS),
        ];
    }

    /** The longest time limit a kind may have. */
    public static function longest(string $id): int
    {
        return self::LONGER_MS[$id] ?? self::MAX_MS;
    }
}
