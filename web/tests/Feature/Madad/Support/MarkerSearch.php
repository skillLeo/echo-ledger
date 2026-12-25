<?php

declare(strict_types=1);

namespace Tests\Feature\Madad\Support;

use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Sentry\Event;
use Sentry\Serializer\PayloadSerializer;
use Sentry\State\HubInterface;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

/**
 * Looks for marker words everywhere this server can keep or send something: every table (the waiting and the failed jobs
 * too), the disks, the cache, the log and the error reports. A marker is a word made for one test (TwoOfEverything), so
 * a place that holds it holds that test's words.
 *
 * A value is read as a person could read it: what is encrypted with the app's key is opened, JSON and its \u codes and a
 * packed value too. RAW_ONLY leaves encrypted values shut, for "nobody who reads the database sees it". Recordings and
 * pictures are encrypted in a format of their own: files() tells that one is still there, not what it says.
 *
 * MarkerSearchTest plants a marker in each place and finds it; without that, "nothing found" would mean nothing.
 */
final class MarkerSearch
{
    public const RAW_ONLY = true;

    /** How deep a value inside a value is opened (an encrypted job in a JSON payload in a row is 3). */
    private const DEPTH = 6;

    private ?TestHandler $log = null;

    /** @var (TransportInterface&object{events: list<Event>})|null */
    private ?object $reports = null;

    /** Starts to listen: the log and the error reports are searched from here on. Call it before the test's work. */
    public static function listen(): self
    {
        $search = new self;
        $search->log = new TestHandler;
        // As the log file writes it, an exception's message and trace included.
        $search->log->setFormatter(new LineFormatter(null, null, true, true, true));
        config(['logging.channels.marker-search' => ['driver' => 'custom', 'via' => fn (): Logger => new Logger('marker-search', [$search->log])],
            'logging.default' => 'marker-search']);
        Log::forgetChannel('marker-search');
        $search->reports = self::reportsKept();

        return $search;
    }

    /**
     * Every place that holds one of [$markers], as "table client_facts.quote: MARK…"; an empty list is the proof.
     *
     * @param  list<string>  $markers
     * @return list<string>
     */
    public function find(array $markers, bool $rawOnly = false): array
    {
        return array_values(array_unique([...$this->tables($markers, $rawOnly), ...$this->files($markers), ...$this->cache($markers, $rawOnly), ...$this->said($markers)]));
    }

    /**
     * @param  list<string>  $markers
     * @param  list<string>  $except  tables a test looks at by itself, each with a reason in the test
     * @return list<string>
     */
    public function tables(array $markers, bool $rawOnly = false, array $except = []): array
    {
        $found = [];
        foreach (array_diff(Schema::getTableListing(schemaQualified: false), $except) as $table) {
            foreach (DB::table($table)->get() as $row) {
                foreach ((array) $row as $column => $value) {
                    foreach (self::in($value, $markers, $rawOnly) as $marker) {
                        $found[] = "table {$table}.{$column}: {$marker}";
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * The names and the contents of every file on the disks of this computer.
     *
     * @param  list<string>  $markers
     * @return list<string>
     */
    public function files(array $markers): array
    {
        $found = [];
        foreach ((array) config('filesystems.disks') as $disk => $settings) {
            if (($settings['driver'] ?? null) !== 'local') {
                continue;
            }
            foreach (Storage::disk($disk)->allFiles() as $path) {
                foreach (self::in([$path, Storage::disk($disk)->get($path)], $markers) as $marker) {
                    $found[] = "file {$disk}:{$path}: {$marker}";
                }
            }
        }

        return $found;
    }

    /**
     * The tests' cache (a list in memory; a cache in the database is among the tables).
     *
     * @param  list<string>  $markers
     * @return list<string>
     */
    public function cache(array $markers, bool $rawOnly = false): array
    {
        $store = Cache::store()->getStore();
        $found = [];
        foreach ($store instanceof ArrayStore ? $store->all(false) : [] as $key => $entry) {
            foreach (self::in([$key, $entry], $markers, $rawOnly) as $marker) {
                $found[] = "cache {$key}: {$marker}";
            }
        }

        return $found;
    }

    /**
     * What the log and the error reports said since listen().
     *
     * @param  list<string>  $markers
     * @return list<string>
     */
    public function said(array $markers): array
    {
        $found = [];
        foreach ($this->log?->getRecords() ?? [] as $record) {
            foreach (self::in((string) $record->formatted, $markers) as $marker) {
                $found[] = "log: {$marker}";
            }
        }
        foreach ($this->reports->events ?? [] as $event) {
            foreach (self::in((new PayloadSerializer(app(HubInterface::class)->getClient()->getOptions()))->serialize($event), $markers) as $marker) {
                $found[] = "error report: {$marker}";
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * The markers [$value] holds, whatever it is wrapped in.
     *
     * @param  list<string>  $markers
     * @return list<string>
     */
    public static function in(mixed $value, array $markers, bool $rawOnly = false): array
    {
        $text = mb_strtolower(implode("\n", self::texts($value, $rawOnly)));

        return array_values(array_filter($markers, static fn (string $marker): bool => str_contains($text, mb_strtolower($marker))));
    }

    /**
     * Every text in [$value]: itself, and what it says once it is opened.
     *
     * @return list<string>
     */
    private static function texts(mixed $value, bool $rawOnly, int $depth = 0): array
    {
        if ($depth > self::DEPTH || $value === null || is_bool($value)) {
            return [];
        }
        if (is_object($value)) {
            $value = serialize($value);
        }
        if (is_array($value)) {
            $texts = [];
            foreach ($value as $key => $inner) {
                $texts = [...$texts, (string) $key, ...self::texts($inner, $rawOnly, $depth + 1)];
            }

            return $texts;
        }
        $text = (string) $value;
        $opened = [];
        if ($text !== '' && ($text[0] === '{' || $text[0] === '[' || $text[0] === '"')) {
            $opened[] = json_decode($text, true);
        }
        if (! $rawOnly && str_starts_with($text, 'eyJ')) {
            $opened[] = self::decrypted($text);
        }
        // A queued job is a JSON payload with a serialized command in it; an encrypted one stands there as one word.
        if (! $rawOnly && preg_match_all('/eyJ[A-Za-z0-9+\/]{60,}={0,2}/', $text, $words) > 0) {
            $opened = [...$opened, ...array_map(self::decrypted(...), array_diff($words[0], [$text]))];
        }
        if (str_starts_with($text, "\x1f\x8b")) {
            $opened[] = @gzdecode($text) ?: null;
        }

        return [mb_scrub($text), ...array_merge([], ...array_map(static fn (mixed $inner): array => self::texts($inner, $rawOnly, $depth + 1), $opened))];
    }

    private static function decrypted(string $text): ?string
    {
        try {
            return Crypt::decryptString($text);
        } catch (DecryptException) {
            return null;
        }
    }

    /** The error reports go to a list in place of Sentry, cleaned as on a server (config/sentry.php). */
    private static function reportsKept(): object
    {
        $transport = new class implements TransportInterface
        {
            /** @var list<Event> */
            public array $events = [];

            public function send(Event $event): Result
            {
                $this->events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };
        config(['sentry.dsn' => 'https://public@o0.ingest.sentry.invalid/1', 'sentry.transport' => $transport]);
        app()->forgetInstance(HubInterface::class);
        app(HubInterface::class);

        return $transport;
    }
}
