<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Services\SettingsRepository;
use App\Stt\Drivers\AssemblyAiDriver;
use Illuminate\Support\Carbon;

/**
 * Every engine, judge and model that may check what was said in a call, each with one row. A row is open, and only then used
 * for customers, when it is switched on and nothing in it is missing: its price, its time limit, how long the company keeps
 * what it gets, how that is deleted, that it does not train on it, and its name on our privacy page. What hears a call live
 * has no row here: the captions' engine is chosen in Settings, and translated calls have FirstEar.
 *
 * What an engine says about itself comes from its own print, so that no price is typed a second time. To renew the file:
 *
 *     cd services/madad-engines && cargo run --release --bin madad-clip -- --list > ../../web/resources/madad/engines.jsonl
 *
 * The switches and the time limits are set on Admin › Engines for calls; everything is off until somebody does.
 */
final class Engines
{
    /** What can be missing in a row, in the order the page names it. `on` is the switch itself. */
    public const PARTS = ['allowed', 'driver', 'price', 'keeps', 'deletes', 'trains', 'opted_out', 'privacy_page', 'key', 'timeout_ms', 'on'];

    /** Seconds an engine may have to answer. */
    public const MIN_SECONDS = 1;

    public const MAX_SECONDS = 8;

    /** The time limit a row starts with, by its kind, as in services/madad-engines. */
    public const USUAL_SECONDS = ['engine' => 4, 'judge' => 5, 'model' => 5];

    /** The company's name in the engines' print, in small letters => its name here (EngineKeys::COMPANIES). */
    private const VENDORS = [
        'soniox' => 'soniox', 'groq' => 'groq', 'elevenlabs' => 'elevenlabs', 'assemblyai' => 'assemblyai', 'google' => 'gemini',
        'microsoft' => 'azure_mai', 'openai' => 'openai', 'echonova' => 'echonova', 'munsit' => 'munsit', 'anthropic' => 'anthropic',
    ];

    /** The one thing an engine's print may ask for that somebody here can do; anything else keeps the row shut. */
    private const OPT_OUT = 'the vendor\'s opt-out from training, then --opted-out';

    private const SWITCH = 'madad.engine.';

    private const MARK = 'madad.training_off.';

    /** @var array<string, array<string, mixed>>|null */
    private ?array $facts = null;

    public function __construct(private readonly SettingsRepository $settings, private readonly EngineKeys $keys) {}

    /** @return list<string> */
    public function ids(): array
    {
        return array_keys($this->facts());
    }

    /**
     * One row, or null for an id nobody knows.
     *
     * @return array{id: string, kind: string, company: string, model: string, driver: bool, built: bool, needs: list<string>, price: array<string, mixed>|null, keeps: mixed, deletes: mixed, trains: bool|null, needs_opt_out: bool, privacy_page: bool, on: bool, timeout_ms: int|null, by: int|null, at: string|null}|null
     */
    public function row(string $id): ?array
    {
        $facts = $this->facts()[$id] ?? null;

        return $facts === null ? null : [...$facts, ...$this->switch($id)];
    }

    /**
     * What is empty in the row of [$id], in the order of PARTS: nothing, and the row is open.
     *
     * @return list<string>
     */
    public function missing(string $id): array
    {
        $row = $this->row($id);
        if ($row === null) {
            return self::PARTS;
        }
        $company = $row['company'];
        $there = [
            'allowed' => $this->keys->mayBeUsed($company) && self::toDo($company) === [],
            'driver' => $row['driver'],
            'price' => is_array($row['price']) && $row['price'] !== [],
            'keeps' => $row['keeps'] !== null,
            'deletes' => $row['deletes'] !== null,
            'trains' => $row['trains'] === false,
            'opted_out' => ! $row['needs_opt_out'] || $this->trainingOff($company) !== null,
            'privacy_page' => $row['privacy_page'],
            'key' => $this->hasKey($company),
            'timeout_ms' => $row['timeout_ms'] !== null,
            'on' => $row['on'],
        ];

        return array_values(array_filter(self::PARTS, static fn (string $part): bool => $there[$part] !== true));
    }

    /** @return array<string, array<string, mixed>> the rows that may be used now, by id */
    public function open(): array
    {
        $open = [];
        foreach ($this->ids() as $id) {
            if ($this->missing($id) === []) {
                $open[$id] = (array) $this->row($id);
            }
        }

        return $open;
    }

    /**
     * Whether an open row of one of these [$kinds] at one of these [$companies] is there.
     *
     * @param  list<string>  $companies
     * @param  list<string>  $kinds
     */
    public function anyOpen(array $companies, array $kinds): bool
    {
        foreach ($this->ids() as $id) {
            $facts = $this->facts()[$id];
            if (in_array($facts['company'], $companies, true) && in_array($facts['kind'], $kinds, true) && $this->missing($id) === []) {
                return true;
            }
        }

        return false;
    }

    /** Switches the row of [$id] on or off, with its time limit. Whether it may be on is the page's question; open() asks again. */
    public function set(string $id, bool $on, ?int $timeoutMs, int $by): void
    {
        $this->settings->set(self::SWITCH.$id, ['on' => $on, 'timeout_ms' => self::limit($timeoutMs), 'by' => $by, 'at' => now()->toIso8601String()]);
    }

    /** The day since when training is switched off in our accounts at [$company], as somebody here confirmed; null while nobody did. */
    public function trainingOff(string $company): ?string
    {
        $day = $this->mark($company)['since'] ?? null;

        return is_string($day) && $day <= today()->toDateString() ? $day : null;
    }

    /** @return array{since?: string, by?: int, at?: string} */
    public function mark(string $company): array
    {
        $mark = $this->settings->get(self::MARK.$company);

        return is_array($mark) ? $mark : [];
    }

    /** Confirms the day from which [$company] trains on nothing of ours; null takes it back, and its engines are shut at once. */
    public function setTrainingOff(string $company, ?string $since, int $by): void
    {
        $this->settings->set(self::MARK.$company, ['since' => $since, 'by' => $by, 'at' => now()->toIso8601String()]);
    }

    /** Whether a row of [$company] waits for that confirmation. */
    public function asksOptOut(string $company): bool
    {
        foreach ($this->facts() as $facts) {
            if ($facts['company'] === $company && $facts['needs_opt_out']) {
                return true;
            }
        }

        return false;
    }

    /**
     * What must still be done at [$company], in plain words (config madad.MA-14a.to_do).
     *
     * @return list<string>
     */
    public static function toDo(string $company): array
    {
        $all = config('madad.MA-14a.to_do');

        // No list at all is no yes.
        return is_array($all) ? array_values((array) ($all[$company] ?? [])) : ['The list of what is still to do is missing in config/madad.php.'];
    }

    /**
     * What the relay hands to each open engine and judge, and to the models, by id, and the companies they belong to: all
     * from one look at the switches.
     *
     * @return array{engines: array<string, array<string, mixed>>, models: array<string, array<string, mixed>>, companies: list<string>}
     */
    public function give(): array
    {
        $engines = $models = [];
        $open = $this->open();
        foreach ($open as $id => $row) {
            if ($row['kind'] === 'model') {
                $models[$id] = ['timeout_ms' => $row['timeout_ms']];

                continue;
            }
            // AssemblyAI's keys work everywhere: its place is the one setting that says where our sound goes there.
            $europe = $row['company'] === 'assemblyai' && AssemblyAiDriver::region($this->settings) === AssemblyAiDriver::EUROPE;
            $place = $europe ? AssemblyAiDriver::EUROPE : $this->keys->place($row['company']);
            $engines[$id] = [
                'enabled' => true,
                'model' => $row['model'],
                ...($place === null ? [] : ['region' => $place]),
                'timeout_ms' => $row['timeout_ms'],
                ...($row['needs_opt_out'] ? ['opted_out' => true] : []),
                'relays' => CompanyRoom::relays(),
            ];
        }

        return ['engines' => $engines, 'models' => $models, 'companies' => array_values(array_unique(array_column($open, 'company')))];
    }

    private function hasKey(string $company): bool
    {
        $key = $this->keys->key($company);

        return $key !== null && ! $this->keys->isTranscriptsKey($company, $key)
            && (EngineKeys::places($company) === [] || $this->keys->place($company) !== null);
    }

    /** @return array{on: bool, timeout_ms: int|null, by: int|null, at: string|null} */
    private function switch(string $id): array
    {
        $saved = $this->settings->get(self::SWITCH.$id);
        $saved = is_array($saved) ? $saved : [];

        return [
            'on' => ($saved['on'] ?? false) === true,
            'timeout_ms' => self::limit($saved['timeout_ms'] ?? null),
            'by' => is_int($saved['by'] ?? null) ? $saved['by'] : null,
            'at' => is_string($saved['at'] ?? null) && strtotime($saved['at']) !== false ? Carbon::parse($saved['at'])->toIso8601String() : null,
        ];
    }

    /** A time limit within 1 to 8 seconds; anything else is none, so the row is shut and not slower than somebody wanted. */
    private static function limit(mixed $ms): ?int
    {
        return is_int($ms) && $ms >= self::MIN_SECONDS * 1000 && $ms <= self::MAX_SECONDS * 1000 ? $ms : null;
    }

    /** @return array<string, array<string, mixed>> what does not change by a switch, by id */
    private function facts(): array
    {
        return $this->facts ??= [...self::printed(), ...self::models()];
    }

    /** @return array<string, array<string, mixed>> */
    private static function printed(): array
    {
        $path = config('madad.MA-14a.engines');
        $rows = [];
        foreach (is_string($path) && is_file($path) ? (array) file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
            $row = json_decode((string) $line, true);
            $company = self::VENDORS[is_array($row) && is_string($row['vendor'] ?? null) ? strtolower($row['vendor']) : ''] ?? null;
            if ($company === null || ! is_string($row['id'] ?? null) || ! in_array($row['kind'] ?? null, ['engine', 'judge'], true)) {
                continue;
            }
            $privacy = (array) ($row['privacy'] ?? []);
            $needs = (array) ($row['needs'] ?? ['something its print does not say']);
            $more = array_values(array_map(strval(...), array_diff($needs, [self::OPT_OUT])));
            $isBuilt = ($row['built'] ?? false) === true;
            $rows[$row['id']] = [
                'id' => $row['id'], 'kind' => $row['kind'], 'company' => $company,
                // The first is the usual one, never a preview.
                'model' => (string) ($row['models'][0] ?? ''),
                'driver' => $isBuilt && ($row['models'][0] ?? '') !== '' && $more === [], 'built' => $isBuilt, 'needs' => $more,
                'price' => is_array($row['price'] ?? null) ? $row['price'] : null,
                'keeps' => $privacy['keeps'] ?? null, 'deletes' => $privacy['deletes'] ?? null,
                'trains' => is_bool($privacy['trains'] ?? null) ? $privacy['trains'] : null,
                'needs_opt_out' => in_array(self::OPT_OUT, $needs, true),
                'privacy_page' => ($privacy['on_our_page'] ?? false) === true,
            ];
        }

        return $rows;
    }

    /** @return array<string, array<string, mixed>> the models that get words of a call; their prices are the Call Assistant's */
    private static function models(): array
    {
        $rows = [];
        foreach ([...(array) config('madad.MA-14a.models'), ...EveryLine::facts()] as $id => $model) {
            $price = config('assist.models')[$id]['price'] ?? null;
            $rows[(string) $id] = [
                'id' => (string) $id, 'kind' => 'model', 'company' => (string) ($model['company'] ?? ''), 'model' => (string) $id, 'driver' => true, 'built' => true, 'needs' => [],
                'price' => is_array($price) ? $price : null,
                'keeps' => $model['keeps'] ?? null, 'deletes' => $model['deletes'] ?? null, 'trains' => $model['trains'] ?? null,
                'needs_opt_out' => false, 'privacy_page' => ($model['privacy_page'] ?? false) === true,
            ];
        }

        return $rows;
    }
}
