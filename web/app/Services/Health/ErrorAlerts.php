<?php

declare(strict_types=1);

namespace App\Services\Health;

use Closure;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * The door through which the server's problems are told off this server (QA-H10): an error the app reports, a queued job that
 * failed for good, or a problem somebody found (a backup that did not finish, a company that refuses us). Alarms keeps them:
 * one mail when a problem starts and one when it is over, in three plain lines (AlarmKind), to ERROR_ALERT_EMAIL, and for the
 * server's own problems to the super admins too. A webhook (ERROR_ALERT_WEBHOOK_URL: ntfy, Discord, Slack or any URL that takes
 * JSON) gets the technical words: the kind of error, a short message with addresses and long numbers taken out, the file and
 * line, and the route: never a request body, a person's data, a token or a stack trace.
 *
 * Nothing here ever throws: an alarm never breaks what is already failing.
 */
final class ErrorAlerts
{
    private const MESSAGE_CHARS = 240;

    /** Set while an alarm is being sent: an error in sending it is never sent again (no loop). */
    private static bool $sending = false;

    /** @var WeakMap<Throwable, true>|null errors told of elsewhere: a queued job's by failedJob(), a company's by companyRefused() */
    private static ?WeakMap $elsewhere = null;

    /** From the exception handler: an error the app reported. */
    public static function exception(Throwable $e): void
    {
        if (isset(self::$elsewhere[$e])) {
            return;
        }
        self::safely(static function (Alarms $alarms) use ($e): void {
            $where = self::where($e);
            [$key, $kind, $with] = AlarmKind::ofError($e) ?? ['error:'.$e::class.':'.$where, AlarmKind::Unknown, []];
            $alarms->raise($key, $kind, $with, class_basename($e).' on '.self::host(),
                array_filter([class_basename($e).': '.self::clean($e->getMessage()), 'At '.$where, self::route()]));
        });
    }

    /** From the queue: a job's try did not work. The error is the job's: whether it is told of is said when the job gives up. */
    public static function jobError(Throwable $e): void
    {
        self::$elsewhere ??= new WeakMap;
        self::$elsewhere[$e] = true;
    }

    /** From the queue: a job that failed for good (its last try). */
    public static function failedJob(string $job, Throwable $e): void
    {
        self::jobError($e);
        self::safely(static function (Alarms $alarms) use ($job, $e): void {
            $name = class_basename(str_replace('\\', '/', $job));
            [$key, $kind, $with] = AlarmKind::ofError($e) ?? ['job:'.$job.':'.$e::class, AlarmKind::ofJob($job), []];
            $alarms->raise($key, $kind, $with, 'A queued job failed on '.self::host(),
                ['Job: '.$name, class_basename($e).': '.self::clean($e->getMessage()), 'At '.self::where($e)]);
        });
    }

    /**
     * A problem somebody found: [$key] is the same as long as it is the same problem, [$kind] and [$with] make the three lines
     * of the mail, [$title] and [$lines] are the technical words. [$now] false: a person waits here, or a row is locked, so the
     * mail goes with the next run of `echoledger:alarms`. Returns whether somebody has been told.
     *
     * @param  list<string>  $lines
     * @param  array<string, scalar>  $with
     */
    public static function problem(string $key, string $title, array $lines = [], AlarmKind $kind = AlarmKind::Unknown, array $with = [], bool $now = true): bool
    {
        return self::safely(static fn (Alarms $alarms): bool => $alarms->raise($key, $kind, $with, $title.' on '.self::host(), $lines, $now)) ?? false;
    }

    /** The problem [$key] is gone: one mail says so, if one said that it was there. */
    public static function over(string $key, bool $now = true, ?int $seenBy = null): void
    {
        self::safely(static fn (Alarms $alarms) => $alarms->over($key, $now, $seenBy));
    }

    /** Whether the problem [$key] is there and not over. */
    public static function isOpen(string $key): bool
    {
        return self::safely(static fn (Alarms $alarms): bool => isset($alarms->open()[$key])) ?? false;
    }

    /**
     * Our account at [$company] (an engine's key, or `anthropic`) is refused or full, as [$kind] says. One account is one
     * problem, wherever it is met. Never sent from here: a person or a recording may be waiting. [$live]: it was met when we
     * asked for the key of a live stream.
     */
    public static function company(string $company, AlarmKind $kind, string $why = '', bool $live = false): void
    {
        self::problem(Alarms::companyKey($company, $kind), AlarmKind::company($company)['company'].': '.str_replace('_', ' ', $kind->value),
            $why === '' ? [] : [self::clean($why)], $kind, [...AlarmKind::company($company), 'live' => $live], now: false);
    }

    /**
     * [$company] refused with [$e] what we asked it for outside of a job: a result that is ready, or the delete of a copy.
     * No credit or no key is our account's: that is the one problem (company()), and the log has the rest. Anything else is an
     * error like others, also "too many at once", which is over at the next try. [$thing] is what we asked for, in one word:
     * each at each company is a problem of its own. [$what] says it without the company's words.
     */
    public static function companyRefused(string $company, string $thing, Throwable $e, string $what): void
    {
        $kind = $e instanceof RequestException ? AlarmKind::ofStatus($e->response->status()) : null;
        if (! in_array($kind, [AlarmKind::NoCredit, AlarmKind::BadKey], true)) {
            // The place in the code is the same for all of them, so exception() would take them for one problem.
            $error = new RuntimeException($what);
            self::jobError($error);
            report($error);
            self::problem("refused:{$company}:{$thing}", class_basename($error), [self::clean($what)]);

            return;
        }
        Log::error($what);
        self::company($company, $kind, $what);
    }

    /** [$company] did what we asked it for at [$askedAt], and took our key and our credit for it. */
    public static function companyWorks(string $company, int $askedAt): void
    {
        self::safely(static function (Alarms $alarms) use ($company, $askedAt): void {
            foreach ([AlarmKind::NoCredit, AlarmKind::BadKey] as $kind) {
                $alarms->over(Alarms::companyKey($company, $kind), now: false, seenBy: $askedAt - Alarms::SEEN_EVERY_SECONDS);
            }
        });
    }

    /**
     * What [$company] answered when we asked it for the key of a live stream. A no to our account is a problem. A yes says that
     * it knows our key; that there is credit too only when it was this question that had been refused for it: a company may
     * give keys to an empty account.
     */
    public static function liveAnswer(string $company, Response $answer): void
    {
        if (! $answer->successful()) {
            if (($kind = AlarmKind::ofStatus($answer->status())) !== null) {
                self::company($company, $kind, 'It answered HTTP '.$answer->status().' when asked for the key of a live stream.', live: true);
            }

            return;
        }
        self::safely(static function (Alarms $alarms) use ($company): void {
            $by = now()->getTimestamp() - Alarms::SEEN_EVERY_SECONDS;
            $alarms->over(Alarms::companyKey($company, AlarmKind::BadKey), now: false, seenBy: $by);
            $credit = Alarms::companyKey($company, AlarmKind::NoCredit);
            if (($alarms->open()[$credit]['with']['live'] ?? false) === true) {
                $alarms->over($credit, now: false, seenBy: $by);
            }
        });
    }

    /**
     * Runs [$send] with the alarms' own errors kept out of the alarms.
     *
     * @param  Closure(): bool  $send
     */
    public static function whileSending(Closure $send): bool
    {
        self::$sending = true;
        try {
            return $send();
        } finally {
            self::$sending = false;
        }
    }

    /**
     * @template T
     *
     * @param  Closure(Alarms): T  $do
     * @return T|null
     */
    public static function safely(Closure $do): mixed
    {
        if (self::$sending) {
            return null;
        }
        try {
            return $do(app(Alarms::class));
        } catch (Throwable) {
            // An alarm never breaks the request or the job that is already failing; the log has the error.
            return null;
        }
    }

    public static function host(): string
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
