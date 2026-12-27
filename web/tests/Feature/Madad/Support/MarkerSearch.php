<?php

declare(strict_types=1);

namespace Tests\Feature\Madad\Support;

use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Mail\Transport\LogTransport;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Session\NullSessionHandler;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\Fake;
use Illuminate\Testing\TestResponse;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LogicException;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Sentry\Event;
use Sentry\Serializer\PayloadSerializer;
use Sentry\State\HubInterface;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\RawMessage;
use ZipArchive;

/**
 * Looks for marker words everywhere this server keeps something or says something: every table (the waiting and the
 * failed jobs too), the disks, the caches, the sessions, the mails, the log and the error reports. A marker is a word made
 * for one test (TwoOfEverything), so a place that holds it holds that test's words.
 *
 *     $search = MarkerSearch::listen();                                    // before the test's work
 *     expect($search->gone($words, fn () => $delete($file)))->toBe([]);    // there before, nowhere after
 *
 * A value is read as a person could read it: what is encrypted with the app's key is opened, and so are JSON, ZIP and
 * Office files and packed values; \u codes, %-codes and base64 are read wherever they stand. RAW_ONLY leaves encrypted
 * values shut, for "nobody who reads the database sees it".
 *
 * What it cannot look into is never passed over: it throws a LogicException that names the place. A test that knows such
 * a place leaves it out by name ($except) and says why. Three things it does not know: what was sent to an engine
 * (Http::recorded()), files outside the disks, and what is in a recording or a picture, which are encrypted in a format of
 * their own. kept() names every file that is still there, those too.
 *
 * MarkerSearchTest plants a marker in each place and finds it; without that, "nothing found" would mean nothing.
 */
final class MarkerSearch
{
    public const RAW_ONLY = true;

    /** How many layers are opened, one in another (an encrypted job in a JSON payload is 2). A list in a list is no layer. */
    private const LAYERS = 6;

    /** Shorter codes than this could stand in any base64 by chance. */
    private const BASE64_LETTERS = 8;

    private const BASE64 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';

    /** @param  TransportInterface&object{events: list<Event>}  $reports */
    private function __construct(private readonly TestHandler $log, private readonly object $reports) {}

    /** Starts to listen: every log channel and the error reports are searched from here on. Call it before the test's work. */
    public static function listen(): self
    {
        $log = new TestHandler;
        // As the log file writes it, an exception's message and trace included.
        $log->setFormatter(new LineFormatter(null, null, true, true, true));
        foreach (array_keys((array) config('logging.channels')) as $channel) {
            config(["logging.channels.{$channel}" => ['driver' => 'custom', 'via' => fn (): Logger => new Logger('marker-search', [$log])]]);
            Log::forgetChannel($channel);
        }

        return new self($log, self::reportsKept());
    }

    /**
     * The proof that something is deleted: every one of [$markers] is there first, then [$delete] runs, and this is what
     * is left of them. A word that was never there proves nothing, so that is an error.
     *
     * @param  list<string>  $markers
     * @param  list<string>  $except
     * @return list<string>
     */
    public function gone(array $markers, Closure $delete, bool $rawOnly = false, array $except = []): array
    {
        $before = $this->find($markers, $rawOnly, $except);
        $never = array_filter($markers, static fn (string $marker): bool => array_filter($before, static fn (string $found): bool => str_ends_with($found, ': '.$marker)) === []);
        if ($never !== []) {
            throw new LogicException('Not there before the deletion, so its absence proves nothing: '.implode(', ', $never));
        }
        $delete();

        return $this->find($markers, $rawOnly, $except);
    }

    /**
     * Every place that holds one of [$markers], as "table client_facts.quote: MARK…"; an empty list is the proof.
     *
     * @param  list<string>  $markers
     * @param  list<string>  $except  places a test looks at by itself, each with a reason in the test: "table users", "file local:a.pdf", "mail"
     * @return list<string>
     */
    public function find(array $markers, bool $rawOnly = false, array $except = []): array
    {
        return array_values(array_unique([
            ...$this->tables($markers, $rawOnly, $except),
            ...$this->files($markers, $rawOnly, $except),
            ...$this->cache($markers, $rawOnly, $except),
            ...$this->sessions($markers, $rawOnly, $except),
            ...$this->mails($markers, $rawOnly, $except),
            ...$this->said($markers, $rawOnly, $except),
        ]));
    }

    /**
     * @param  list<string>  $markers
     * @param  list<string>  $except
     * @return list<string>
     */
    public function tables(array $markers, bool $rawOnly = false, array $except = []): array
    {
        self::noFake(Queue::class, Bus::class);
        $found = [];
        foreach (Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false) as $table) {
            foreach (DB::table($table)->get() as $row) {
                foreach ((array) $row as $column => $value) {
                    $found = [...$found, ...self::at("table {$table}.{$column}", $value, $markers, $rawOnly, $except)];
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * The names and the contents of every file on the disks.
     *
     * @param  list<string>  $markers
     * @param  list<string>  $except
     * @return list<string>
     */
    public function files(array $markers, bool $rawOnly = false, array $except = []): array
    {
        $found = [];
        foreach (self::disks() as $name => $disk) {
            foreach ($disk->allFiles() as $path) {
                $found = [...$found, ...self::at("file {$name}:{$path}", fn (): array => [$path, $disk->get($path)], $markers, $rawOnly, $except)];
            }
        }

        return $found;
    }

    /**
     * Every file that is there, as "recordings:12/a.bin": a deleted recording or picture is gone when this list is as it
     * was before it came.
     *
     * @return list<string>
     */
    public function kept(): array
    {
        $kept = [];
        foreach (self::disks() as $name => $disk) {
            $kept = [...$kept, ...array_map(static fn (string $path): string => "{$name}:{$path}", $disk->allFiles())];
        }
        sort($kept);

        return $kept;
    }

    /**
     * Every cache this test used (the error alerts have one of their own), the names of its locks too. A cache in the
     * database is among the tables.
     *
     * @param  list<string>  $markers
     * @param  list<string>  $except
     * @return list<string>
     */
    public function cache(array $markers, bool $rawOnly = false, array $except = []): array
    {
        Cache::store();
        $found = [];
        foreach (self::made(Cache::getFacadeRoot(), 'stores') as $name => $cache) {
            $store = $cache->getStore();
            $entries = match (true) {
                $store instanceof ArrayStore => [...$store->all(false), ...array_map(static fn (): string => 'a lock', $store->locks)],
                $store instanceof FileStore => self::filesIn($store->getDirectory()),
                $store instanceof DatabaseStore, $store instanceof NullStore => [],
                default => throw new LogicException("cache {$name}: this search cannot look into a ".$store::class),
            };
            foreach ($entries as $key => $entry) {
                // A key that is a hash (the limits count under one) tells nobody a word, but holds any four digits by chance.
                $says = preg_replace('/^(?:[0-9a-f]{32}|[0-9a-f]{40}|[0-9a-f]{64})(?=:|$)/', 'a hash', (string) $key);
                // The stamp of a person's library is 16 random hex digits (LibraryFacets), and holds any four digits by chance too.
                $holds = str_starts_with((string) $key, 'library-facets:stamp:') && is_string($entry['value'] ?? null) && preg_match('/^[0-9a-f]{16}$/D', $entry['value']) === 1 ? 'a stamp' : $entry;
                $found = [...$found, ...self::at("cache {$key}", [$says, $holds], $markers, $rawOnly, $except)];
            }
        }

        return $found;
    }

    /**
     * The sessions of the website, of everyone who came in this test. Sessions in the database are among the tables.
     *
     * @param  list<string>  $markers
     * @param  list<string>  $except
     * @return list<string>
     */
    public function sessions(array $markers, bool $rawOnly = false, array $except = []): array
    {
        $handler = Session::driver()->getHandler();
        $kept = match (true) {
            $handler instanceof ArraySessionHandler => self::made($handler, 'storage'),
            $handler instanceof DatabaseSessionHandler, $handler instanceof NullSessionHandler => [],
            default => throw new LogicException('session: this search cannot look into a '.$handler::class),
        };

        return self::at('session', [Session::all(), $kept], $markers, $rawOnly, $except);
    }

    /**
     * Every mail this test sent: to whom, the subject, both texts and the attached files.
     *
     * @param  list<string>  $markers
     * @param  list<string>  $except
     * @return list<string>
     */
    public function mails(array $markers, bool $rawOnly = false, array $except = []): array
    {
        self::noFake(Mail::class, Notification::class);
        Mail::mailer();
        $found = [];
        foreach (self::made(Mail::getFacadeRoot(), 'mailers') as $name => $mailer) {
            $transport = $mailer->getSymfonyTransport();
            if ($transport instanceof LogTransport) {
                continue; // its mails stand in the log
            }
            if (! $transport instanceof ArrayTransport) {
                throw new LogicException("mail: this search cannot look into what \"{$name}\" sent, a ".$transport::class);
            }
            foreach ($transport->messages() as $sent) {
                $found = [...$found, ...self::at('mail', self::mail($sent->getOriginalMessage()), $markers, $rawOnly, $except)];
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * What the log and the error reports said since listen().
     *
     * @param  list<string>  $markers
     * @param  list<string>  $except
     * @return list<string>
     */
    public function said(array $markers, bool $rawOnly = false, array $except = []): array
    {
        self::noFake(Exceptions::class);
        $found = [];
        foreach ($this->log->getRecords() as $record) {
            $found = [...$found, ...self::at('log', (string) $record->formatted, $markers, $rawOnly, $except)];
        }
        foreach ($this->reports->events as $event) {
            $report = (new PayloadSerializer(app(HubInterface::class)->getClient()->getOptions()))->serialize($event);
            $found = [...$found, ...self::at('error report', $report, $markers, $rawOnly, $except)];
        }

        return array_values(array_unique($found));
    }

    /**
     * The markers [$value] holds, whatever it is wrapped in: a text, a list, an object, or the whole answer of a request.
     *
     * @param  list<string>  $markers
     * @return list<string>
     */
    public static function in(mixed $value, array $markers, bool $rawOnly = false): array
    {
        if ($markers === []) {
            throw new LogicException('No word to look for: nothing found would prove nothing.');
        }
        $read = implode("\n", self::texts($value, $rawOnly));
        $small = mb_strtolower($read);
        $codes = strtr($read, '-_', '+/');
        // A number is looked for beside whole fingerprints, not in them: a random code of 64 signs holds any four digits by chance.
        // Only one of its full length with a letter in it counts as such, so a long number of digits alone is still read.
        $numbers = (string) preg_replace('/(?<![0-9a-z])(?=[0-9]*[a-f])(?:[0-9a-f]{32}|[0-9a-f]{40}|[0-9a-f]{64})(?![0-9a-z])/', 'a hash', $small);

        return array_values(array_filter($markers, static fn (string $marker): bool => str_contains(preg_match('/^[\d.,]+$/', $marker) === 1 ? $numbers : $small, mb_strtolower($marker)) || self::inBase64($codes, $marker)));
    }

    /**
     * What [$value] says at [$place], as "place: MARK…". A Closure is read only when the place is not left out.
     *
     * @param  list<string>  $markers
     * @param  list<string>  $except
     * @return list<string>
     */
    private static function at(string $place, mixed $value, array $markers, bool $rawOnly, array $except): array
    {
        // "table users" is that table, not "table users_old"; "file local:a.txt" is that file, not "a.txt.old".
        $ends = str_starts_with($place, 'table ') ? ['.'] : [':', '/'];
        foreach ($except as $left) {
            if ($place === $left || (str_starts_with($place, $left) && (str_ends_with($left, ':') || in_array($place[strlen($left)], $ends, true)))) {
                return [];
            }
        }
        try {
            $found = self::in($value instanceof Closure ? $value() : $value, $markers, $rawOnly);
        } catch (LogicException $shut) {
            throw new LogicException("{$place}: {$shut->getMessage()}", previous: $shut);
        }

        return array_map(static fn (string $marker): string => "{$place}: {$marker}", $found);
    }

    /**
     * Every text in [$value]: itself, and what it says once it is opened.
     *
     * @return list<string>
     */
    private static function texts(mixed $value, bool $rawOnly, int $layer = 0): array
    {
        if ($value === null || is_bool($value)) {
            return [];
        }
        if ($layer > self::LAYERS) {
            throw new LogicException('more than '.self::LAYERS.' layers, one packed in another: open it in the test');
        }
        if ($value instanceof TestResponse || $value instanceof Response) {
            $value = self::answer($value instanceof TestResponse ? $value : TestResponse::fromBaseResponse($value));
        }
        if (is_object($value)) {
            $value = serialize($value);
        }
        if (is_array($value)) {
            $texts = [];
            foreach ($value as $key => $inner) {
                array_push($texts, ...self::texts((string) $key, $rawOnly, $layer), ...self::texts($inner, $rawOnly, $layer));
            }

            return $texts;
        }
        $text = (string) $value;
        $plain = self::plain($text);
        $texts = [mb_scrub($text), mb_scrub($plain)];
        foreach (self::opened($text, $plain, $rawOnly) as $inner) {
            array_push($texts, ...self::texts($inner, $rawOnly, $layer + 1));
        }

        return $texts;
    }

    /** The text with its \u codes and %-codes as letters, also in the middle of a line (JSON in a log line, a link). */
    private static function plain(string $text): string
    {
        $letters = preg_replace_callback('/(?:\\\\++u[0-9a-fA-F]{4})++/', static fn (array $codes): string => (string) (json_decode('"'.preg_replace('/\\\\+u/', '\\u', $codes[0]).'"') ?? $codes[0]), $text);
        $slashes = $letters === null ? null : preg_replace('/\\\\++\//', '/', $letters);

        return rawurldecode($slashes ?? throw new LogicException('a text that cannot be read: '.preg_last_error_msg()));
    }

    /**
     * What is packed in a text. What looks packed and does not open is an error: it could hold anything.
     *
     * @return list<mixed>
     */
    private static function opened(string $text, string $plain, bool $rawOnly): array
    {
        $opened = [];
        if (in_array(ltrim($text)[0] ?? '', ['{', '[', '"'], true)) {
            $opened[] = json_decode($text, true);
            if (json_last_error() === JSON_ERROR_DEPTH) {
                throw new LogicException('JSON that is too deep to be read');
            }
        }
        // A queued job is a JSON payload with a serialized command in it; an encrypted one stands there as one word.
        if (! $rawOnly && preg_match_all('/eyJ[A-Za-z0-9+\/]{60,}={0,2}/', $plain, $words) > 0) {
            array_push($opened, ...array_map(self::decrypted(...), array_unique($words[0])));
        }
        if (str_starts_with($text, "\x1f\x8b")) {
            $opened[] = ($unpacked = @gzdecode($text)) === false ? throw new LogicException('a gzip that does not open') : $unpacked;
        }
        if (strlen($text) > 2 && (ord($text[0]) & 0x0F) === 8 && (ord($text[0]) * 256 + ord($text[1])) % 31 === 0) {
            $opened[] = @gzuncompress($text) ?: null; // two letters can look like this too, so it may well be a plain text
        }
        if (str_starts_with($text, "PK\x03\x04")) {
            $opened[] = self::unzipped($text);
        }
        if (str_starts_with($text, '%PDF')) {
            throw new LogicException('the words of a PDF cannot be read here: look with kept() whether it is there, and leave it out by name');
        }

        return $opened;
    }

    private static function decrypted(string $word): ?string
    {
        $sealed = json_decode((string) base64_decode($word, true), true);
        if (! is_array($sealed) || ! isset($sealed['iv'], $sealed['value'], $sealed['mac'])) {
            return null;
        }
        try {
            return Crypt::decryptString($word);
        } catch (DecryptException) {
            throw new LogicException("an encrypted value that the app's key does not open");
        }
    }

    /**
     * The names and the contents of a ZIP (a Word, Excel or PowerPoint file is one).
     *
     * @return array<string, string>
     */
    private static function unzipped(string $bytes): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'marker');
        $zip = new ZipArchive;
        try {
            file_put_contents($path, $bytes);
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new LogicException('a ZIP that does not open');
            }
            $files = ['comment' => (string) $zip->getArchiveComment()];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $content = $zip->getFromIndex($i);
                $files[(string) $zip->getNameIndex($i)] = $content === false ? throw new LogicException('a file in a ZIP that does not open') : $content;
            }
            $zip->close();

            return $files;
        } finally {
            @unlink($path);
        }
    }

    /**
     * Whether [$marker] stands in a base64 code: its letters depend on how many bytes come before it, so all three ways.
     * Its last bits can share a letter with what follows, so of that letter only those bits count: without them
     * MARKFACTA1X and MARKFACTA1Y would be one word. Where the code is cut off there, the word counts as found.
     */
    private static function inBase64(string $codes, string $marker): bool
    {
        foreach ([0, 1, 2] as $before) {
            $code = rtrim(base64_encode(str_repeat('x', $before).$marker), '=');
            $from = (int) ceil($before * 8 / 6);
            $bits = ($before + strlen($marker)) * 8;
            $letters = intdiv($bits, 6) - $from;
            if ($letters < self::BASE64_LETTERS) {
                continue;
            }
            $sure = substr($code, $from, $letters);
            $free = 6 - $bits % 6;
            for ($at = strpos($codes, $sure); $at !== false; $at = strpos($codes, $sure, $at + 1)) {
                $next = strpos(self::BASE64, $codes[$at + $letters] ?? '=');
                if ($free === 6 || $next === false || $next >> $free === strpos(self::BASE64, $code[$from + $letters]) >> $free) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * An answer as the app gets it: its headers and its body, a download's too.
     *
     * @param  TestResponse<Response>  $answer
     * @return list<string>
     */
    private static function answer(TestResponse $answer): array
    {
        $response = $answer->baseResponse;

        return [(string) $response->headers, (string) match (true) {
            $response instanceof BinaryFileResponse => file_get_contents($response->getFile()->getPathname()),
            $response instanceof StreamedResponse => $answer->streamedContent(),
            default => $response->getContent(),
        }];
    }

    /** @return list<mixed> */
    private static function mail(RawMessage $mail): array
    {
        if (! $mail instanceof Email) {
            return [$mail->toString()];
        }

        return [
            $mail->getHeaders()->toString(), $mail->getSubject(),
            array_map(static fn (Address $address): string => $address->getName().' '.$address->getAddress(), [...$mail->getFrom(), ...$mail->getReplyTo(), ...$mail->getTo(), ...$mail->getCc(), ...$mail->getBcc()]),
            $mail->getTextBody(), $mail->getHtmlBody(), html_entity_decode((string) $mail->getHtmlBody()),
            array_map(static fn (DataPart $file): array => [$file->getFilename(), $file->getBody()], $mail->getAttachments()),
        ];
    }

    /**
     * The disks of this computer, and those a test put in place of another one. A disk far away that was used is an error.
     *
     * @return array<string, FilesystemAdapter>
     */
    private static function disks(): array
    {
        $local = array_filter((array) config('filesystems.disks'), static fn (mixed $settings): bool => ($settings['driver'] ?? null) === 'local');
        $disks = [];
        foreach (array_keys([...$local, ...self::made(Storage::getFacadeRoot(), 'disks')]) as $name) {
            $disk = Storage::disk($name);
            if (! $disk instanceof FilesystemAdapter || ! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
                throw new LogicException("file {$name}: this disk is not on this computer, so the search cannot look at it; give the test one that is");
            }
            $disks[$name] = $disk;
        }

        return $disks;
    }

    /** @return array<string, string> */
    private static function filesIn(string $directory): array
    {
        $files = [];
        foreach (is_dir($directory) ? (new Filesystem)->allFiles($directory, true) : [] as $file) {
            $files[$file->getFilename()] = (string) @file_get_contents($file->getPathname());
        }

        return $files;
    }

    /**
     * What a manager of the framework made in this test (its caches, disks, mailers), by name; it has no question for it.
     *
     * @return array<string, mixed>
     */
    private static function made(object $manager, string $what): array
    {
        return (fn (): array => $this->{$what})->call($manager);
    }

    /** A fake takes what the server would keep or send, so nothing would be found where it should have been. */
    private static function noFake(string ...$facades): void
    {
        foreach ($facades as $facade) {
            if ($facade::getFacadeRoot() instanceof Fake) {
                throw new LogicException(class_basename($facade).'::fake() takes away what this search looks for: leave it out of this test.');
            }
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
