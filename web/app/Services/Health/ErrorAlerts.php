<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Support\Brand;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Server errors told somewhere off this server (QA-H10): an error the app reports, a queued job that failed for good, or
 * a problem a scheduled task found (a backup that did not finish) goes to a webhook (ntfy, Discord, Slack or any URL
 * that takes JSON) and/or an email address, both set in .env (ERROR_ALERT_WEBHOOK_URL, ERROR_ALERT_EMAIL). Neither
 * set: nothing is sent. The same error is sent once per ERROR_ALERT_REPEAT_MINUTES, and at most ERROR_ALERT_PER_HOUR
 * alerts go in an hour; the next one says how many were held back. An alert names the kind of error, a short message
 * with addresses and long numbers taken out, the file and line, and the route: never a request body, a person's data,
 * a token or a stack trace. The counts live in the file cache, so they still work when the database is down.
 */
final class ErrorAlerts
{
    private const SEEN = 'error-alerts:seen:';

    private const HOUR = 'error-alerts:hour:';

    private const HELD = 'error-alerts:held';

    private const MESSAGE_CHARS = 240;

    /** Set while an alert is being sent: an error in sending it is never sent again (no loop). */
    private static bool $sending = false;

    public static function enabled(): bool
    {
        return self::webhook() !== null || self::email() !== null;
    }

    /** From the exception handler: an error the app reported. */
    public static function exception(Throwable $e): void
    {
        if (! self::enabled() || self::$sending) {
            return;
        }
        $where = self::where($e);
        $route = self::route();
        self::safely(fn () => app(self::class)->send(
            'error:'.$e::class.':'.$where,
            class_basename($e).' on '.self::host(),
            array_filter([class_basename($e).': '.self::clean($e->getMessage()), 'At '.$where, $route]),
        ));
    }

    /** From the queue: a job that failed for good (its last try). */
    public static function failedJob(string $job, Throwable $e): void
    {
        if (! self::enabled() || self::$sending) {
            return;
        }
        $name = class_basename(str_replace('\\', '/', $job));
        self::safely(fn () => app(self::class)->send(
            'job:'.$job.':'.$e::class,
            'A queued job failed on '.self::host(),
            ['Job: '.$name, class_basename($e).': '.self::clean($e->getMessage()), 'At '.self::where($e)],
        ));
    }

    /**
     * A problem a scheduled task found ([$key] tells problems apart for the repeat limit), in plain words.
     *
     * @param  list<string>  $lines
     */
    public static function problem(string $key, string $title, array $lines = []): void
    {
        if (! self::enabled() || self::$sending) {
            return;
        }
        self::safely(fn () => app(self::class)->send('problem:'.$key, $title.' on '.self::host(), $lines));
    }

    /**
     * Sends one alert unless the same one went within the repeat time or the hour's count is used up.
     *
     * @param  list<string>  $lines
     */
    public function send(string $fingerprint, string $title, array $lines): bool
    {
        $cache = self::cache();
        $repeat = max(1, (int) config('echoledger.alerts.repeat_minutes', 60));
        if (! $cache->add(self::SEEN.sha1($fingerprint), true, now()->addMinutes($repeat))) {
            return false;
        }
        $hour = self::HOUR.now()->format('YmdH');
        $cache->add($hour, 0, now()->addHours(2));
        if ((int) $cache->increment($hour) > max(1, (int) config('echoledger.alerts.per_hour', 10))) {
            $cache->increment(self::HELD);

            return false;
        }
        $held = $cache->pull(self::HELD);
        $held = is_numeric($held) ? (int) $held : 0;
        if ($held > 0) {
            $lines[] = $held === 1 ? '1 more alert was held back in the last hour (see the log).' : "{$held} more alerts were held back in the last hour (see the log).";
        }
        $lines[] = 'Time: '.now()->utc()->format('Y-m-d H:i:s').' UTC';

        self::$sending = true;
        try {
            $url = self::webhook();
            $to = self::email();
            // Both are tried, whatever the first did.
            $posted = $url !== null && $this->postWebhook($url, $title, $lines);
            $mailed = $to !== null && $this->mail($to, $title, $lines);

            return $posted || $mailed;
        } finally {
            self::$sending = false;
        }
    }

    /** @param  list<string>  $lines */
    private function postWebhook(string $url, string $title, array $lines): bool
    {
        $text = $title."\n".implode("\n", $lines);
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $request = Http::timeout(5)->connectTimeout(3);
        try {
            $response = match (true) {
                // ntfy (the free phone app): the message as plain text, the title as a header.
                str_contains($host, 'ntfy') => $request->withHeaders(['Title' => $title, 'Priority' => 'high', 'Tags' => 'warning'])
                    ->withBody(implode("\n", $lines), 'text/plain')->post($url),
                str_ends_with($host, 'discord.com') || str_ends_with($host, 'discordapp.com') => $request->post($url, ['content' => Str::limit($text, 1900)]),
                str_ends_with($host, 'slack.com') => $request->post($url, ['text' => $text]),
                default => $request->post($url, ['title' => $title, 'text' => $text, 'lines' => $lines, 'app' => Brand::name(), 'host' => self::host(),
                    'environment' => (string) config('app.env')]),
            };

            return $response->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /** @param  list<string>  $lines */
    private function mail(string $to, string $title, array $lines): bool
    {
        try {
            // Sent now, not queued: the queue may be what is failing.
            Mail::raw(implode("\n", $lines)."\n\nThe server's log has the details.", fn ($message) => $message->to($to)->subject('['.Brand::name().'] '.$title));

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private static function safely(callable $send): void
    {
        try {
            $send();
        } catch (Throwable) {
            // An alert never breaks the request or the job that is already failing; the log has the error.
        }
    }

    private static function webhook(): ?string
    {
        $url = trim((string) config('echoledger.alerts.webhook_url'));

        return str_starts_with($url, 'https://') || str_starts_with($url, 'http://') ? $url : null;
    }

    private static function email(): ?string
    {
        $to = trim((string) config('echoledger.alerts.email'));

        return filter_var($to, FILTER_VALIDATE_EMAIL) !== false ? $to : null;
    }

    private static function cache(): Repository
    {
        return Cache::store((string) config('echoledger.alerts.cache_store', 'file'));
    }

    private static function host(): string
    {
        return (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'the server');
    }

    /** The file and line inside the app (vendor files name the first app frame instead), relative to the app's folder. */
    private static function where(Throwable $e): string
    {
        $base = base_path().DIRECTORY_SEPARATOR;
        $file = $e->getFile();
        $line = $e->getLine();
        if (str_contains($file, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)) {
            foreach ($e->getTrace() as $frame) {
                $f = (string) ($frame['file'] ?? '');
                if ($f !== '' && ! str_contains($f, DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR)) {
                    [$file, $line] = [$f, (int) ($frame['line'] ?? 0)];
                    break;
                }
            }
        }

        return str_replace($base, '', $file).':'.$line;
    }

    /** The route's pattern (never the address with its ids and query) or the command, when there is one. */
    private static function route(): ?string
    {
        $route = request()->route();
        if ($route instanceof Route) {
            return request()->method().' /'.ltrim($route->uri(), '/');
        }
        $argv = $_SERVER['argv'] ?? [];

        return app()->runningInConsole() && is_array($argv) && isset($argv[1]) && is_string($argv[1]) ? 'Command: '.Str::limit($argv[1], 60) : null;
    }

    /**
     * The message with what could be a person's data taken out: a database error loses its SQL (with the values in it),
     * then email addresses, links, IP addresses, long numbers and every quoted text go, and it is cut short.
     */
    public static function clean(string $message): string
    {
        $message = (string) preg_replace('/\s*\(Connection: .*$/s', '', $message);
        $message = (string) preg_replace('/[^\s@,;:<>()"\']+@[^\s@,;:<>()"\']+\.[a-z]{2,}/i', '[email]', $message);
        $message = (string) preg_replace('#https?://\S+#i', '[link]', $message);
        // IP addresses: IPv4, then IPv6 written with "::" or in eight groups and holding a digit, so a time (10:15:30)
        // or a Class::method stays.
        $message = (string) preg_replace('/(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?![\w.])/', '[ip]', $message);
        $message = (string) preg_replace('/(?<![\w:])(?=[0-9a-f:]*\d)(?=[0-9a-f:]*::|(?:[0-9a-f]{1,4}:){7})(?:[0-9a-f]{0,4}:){2,7}[0-9a-f]{0,4}(?![\w:])/i', '[ip]', $message);
        $message = (string) preg_replace('/\d{5,}/', '[number]', $message);
        // Every quoted string, however short: a client or a project is often named in quotes ('Ali Khan'). A quote
        // inside a word (can't) opens nothing, and one inside the quoted name ('Ali Khan's project') does not close it:
        // the quote that closes is the first one not followed by a letter. It may run over several lines (s), and one
        // that never closes hides the rest of the message.
        $message = (string) preg_replace('/(?<![\p{L}\p{N}])(["\'])(?:.)*?(?:\1(?![\p{L}\p{N}])|\z)/su', '$1…$1', $message);
        $message = (string) preg_replace('/“[^”]*(?:”|\z)/u', '“…”', $message);
        $message = (string) preg_replace('/‘[^’]*(?:’|\z)/u', '‘…’', $message);
        $message = trim((string) preg_replace('/\s+/u', ' ', $message));

        return $message === '' ? '(no message)' : Str::limit($message, self::MESSAGE_CHARS);
    }
}
