<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Models\User;
use App\Services\MailSettings;
use App\Support\Brand;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * The open problems of the server, and the mails about them: one mail when a problem starts and one when it is over, with
 * exactly three lines each (AlarmKind). ErrorAlerts is the door to it. A problem has a key: the same key is the same problem,
 * however often it is met. It is over when whoever watches it says so (over()), when the server itself sees that it works
 * again (PROBES), or when it did not come back for a day (QUIET_SECONDS).
 *
 * A webhook, where one is set, hears of the same two moments, with the technical words that a mail leaves out.
 *
 * Kept in a file of their own (ReservedFileStore), which works while the database is away or the disk is full, and which a
 * deploy does not empty. `echoledger:alarms` runs every minute: it sends what waits (a mail that did not go, one past the hour's count, one of
 * a place that must not wait for a mail) and ends what is quiet.
 *
 * @phpstan-type Problem array{kind: string, with: array<string, scalar>, title: string, lines: list<string>, number: string, since: int, seen: int, tried: int|null, told: int|null, ending: string|null, over: int|null, last: int|null}
 */
final class Alarms
{
    /** A problem that nobody met for so long is over: a day, and two hours more for what runs once a night. */
    public const QUIET_SECONDS = 26 * 3600;

    /** A mail that did not go is tried again after this long. */
    public const RETRY_SECONDS = 600;

    /** The server looks itself whether these work again, once nobody met the problem for PROBE_AFTER_SECONDS. */
    private const PROBES = [AlarmKind::Database, AlarmKind::DiskFull];

    private const PROBE_AFTER_SECONDS = 600;

    /** These come from counts, of a week or of the money that is left: over when the counts are good again, not when somebody says so. */
    private const COUNTED = [AlarmKind::CallsLost, AlarmKind::CallsUnmarked, AlarmKind::LowCredit];

    /** More open problems than this are one big one: the log has them all. */
    private const MOST = 200;

    /** An open problem that is met again and again is written down at most this often. */
    public const SEEN_EVERY_SECONDS = 300;

    private const STATE = 'alarms:problems';

    private const HOUR = 'alarms:hour:';

    private const LOCK = 'alarms:lock';

    /** Written with each run of the minute: whether something can be kept at all. */
    private const RUN = 'alarms:run';

    private const WORKS = 'works';

    private const QUIET = 'quiet';

    private const REPAIRED = 'repaired';

    /** The key of what [$kind] says of our account at [$company], the same wherever it is met: one account, one problem. */
    public static function companyKey(string $company, AlarmKind $kind): string
    {
        return "company:{$company}:{$kind->value}";
    }

    /**
     * The problem [$key] is there. [$title] and [$lines] are the technical words, for the webhook, the log and the list of
     * open problems. With [$now] false nothing is sent here: the run of the next minute does it. That is for places where a
     * person waits, or where a row is locked.
     *
     * @param  array<string, scalar>  $with  what the kind's sentences need
     * @param  list<string>  $lines
     * @return bool whether somebody has been told of it
     */
    public function raise(string $key, AlarmKind $kind, array $with = [], string $title = '', array $lines = [], bool $now = true): bool
    {
        $at = now()->getTimestamp();
        $known = $this->problems()[$key] ?? null;
        if ($known !== null && $known['over'] === null && $known['ending'] === null && $at - $known['seen'] < self::SEEN_EVERY_SECONDS && ($known['told'] !== null || ! $now)) {
            return $known['told'] !== null;
        }
        if ($this->recipients($kind) === [] && $this->webhook() === null) {
            return false;
        }
        $this->change(function (array &$problems) use ($key, $kind, $with, $title, $lines, $at): void {
            $problem = $problems[$key] ?? null;
            if (($problem === null || $problem['over'] !== null) && count(array_filter($problems, static fn (array $one): bool => $one['over'] === null)) >= self::MOST) {
                return;
            }
            if ($problem === null || $problem['over'] !== null) {
                $problem = ['kind' => $kind->value, 'with' => $with, 'title' => $title, 'lines' => $lines, 'number' => strtoupper(bin2hex(random_bytes(2))),
                    'since' => $at, 'seen' => $at, 'tried' => null, 'told' => null, 'ending' => null, 'over' => null, 'last' => $problem['last'] ?? null];
                self::log(fn () => Log::warning('A problem of the server: '.($title !== '' ? $title : $kind->value), ['number' => $problem['number'], 'kind' => $kind->value]));
            }
            // Back before the mail that it is over went out: then it never was over.
            $problems[$key] = [...$problem, 'seen' => $at, 'ending' => null];
        }, wait: $now);

        return $now ? $this->tell($key) : false;
    }

    /**
     * The problem [$key] is gone: somebody saw that it works again. Nothing happens when there is none, or when it was met
     * after [$seenBy]. [$now] as in raise().
     */
    public function over(string $key, bool $now = true, ?int $seenBy = null): void
    {
        $known = $this->problems()[$key] ?? null;
        if ($known === null || $known['over'] !== null || ($seenBy !== null && $known['seen'] > $seenBy)) {
            return;
        }
        $this->end($key, self::WORKS, $now);
    }

    /**
     * Whether what was met at [$at] is known of the problem [$key]: it is open and was met since, or it ended since. For
     * whoever looks at a list of what was, which must not open again what is over.
     *
     * @return array{told: bool}|null null: it is news. `told`: nobody has to be told of it any more
     */
    public function knows(string $key, int $at): ?array
    {
        $problem = $this->problems()[$key] ?? null;
        if ($problem === null || max($problem['seen'], $problem['over'] ?? 0) < $at) {
            return null;
        }

        return ['told' => $problem['told'] !== null || $problem['over'] !== null];
    }

    /**
     * Somebody repaired the open problem with this [$number]: it is over, and the next time is a new one. False: there is none,
     * or it comes from a count, which stays what it is (COUNTED).
     */
    public function repaired(string $number): bool
    {
        foreach ($this->open() as $key => $problem) {
            if (strcasecmp($problem['number'], trim($number)) === 0 && ! in_array(AlarmKind::tryFrom($problem['kind']), self::COUNTED, true)) {
                $this->end($key, self::REPAIRED);

                return true;
            }
        }

        return false;
    }

    /**
     * Every open problem whose key begins with [$start] is gone, but those of [$still].
     *
     * @param  list<string>  $still
     */
    public function overExcept(string $start, array $still): void
    {
        foreach (array_keys($this->open()) as $key) {
            if (str_starts_with($key, $start) && ! in_array($key, $still, true)) {
                $this->over($key);
            }
        }
    }

    /** @return array<string, Problem> the problems that are not over, by key, the oldest first */
    public function open(): array
    {
        $open = array_filter($this->problems(), static fn (array $problem): bool => $problem['over'] === null);
        uasort($open, static fn (array $a, array $b): int => $a['since'] <=> $b['since']);

        return $open;
    }

    /** The run of each minute: ends what is over, and sends what waits. False when nothing can be kept (withoutMemory). */
    public function sweep(): bool
    {
        $now = now()->getTimestamp();
        if (! $this->store()->forever(self::RUN, $now)) {
            $this->withoutMemory();

            return false;
        }
        $this->change(static fn (): null => null); // makes the file of the lock now, while there is room for one
        $works = [];
        foreach ($this->open() as $key => $problem) {
            $kind = AlarmKind::tryFrom($problem['kind']) ?? AlarmKind::Unknown;
            $quiet = $now - $problem['seen'];
            if ($problem['ending'] !== null) {
                $this->end($key, $problem['ending']);
            } elseif (in_array($kind, self::PROBES, true) && $quiet >= self::PROBE_AFTER_SECONDS && ($works[$kind->value] ??= self::works($kind))) {
                $this->end($key, self::WORKS);
            } elseif ($quiet >= self::QUIET_SECONDS) {
                $this->end($key, self::QUIET);
            } elseif ($problem['told'] === null) {
                $this->tell($key);
            }
        }
        // What is over is remembered as long as it can hold back the next mail about the same thing, or as somebody may still
        // look at a list that it stands in (knows()); the newest of them only, without their technical words.
        $over = array_filter($this->problems(), static fn (array $problem): bool => $problem['over'] !== null);
        uasort($over, static fn (array $a, array $b): int => $b['over'] <=> $a['over']);
        $old = $now - max(self::QUIET_SECONDS, $this->repeatSeconds());
        $kept = array_filter(array_slice($over, 0, self::MOST, true), static fn (array $problem): bool => $problem['over'] >= $old);
        if (count($kept) < count($over) || array_filter($kept, static fn (array $problem): bool => $problem['lines'] !== []) !== []) {
            $this->change(static function (array &$problems) use ($over, $kept): void {
                foreach ($over as $key => $was) {
                    if (($problems[$key]['over'] ?? null) !== $was['over']) {
                        continue; // It came back since.
                    }
                    if (isset($kept[$key])) {
                        $problems[$key]['lines'] = [];
                    } else {
                        unset($problems[$key]);
                    }
                }
            });
        }

        return true;
    }

    /**
     * Nothing can be kept, not even in the room taken beforehand: then nobody knows what was told, and one mail each full hour
     * is better than none.
     */
    private function withoutMemory(): void
    {
        if (now()->minute !== 0) {
            return;
        }
        $kind = self::works(AlarmKind::DiskFull) ? AlarmKind::Unknown : AlarmKind::DiskFull;
        $words = $kind->words();
        $this->send($kind, 'Problem: '.$words['subject'], [$words['broken'], $words['customer'], $words['we']],
            'The alarms cannot be kept on '.ErrorAlerts::host(), ['Look at the folder storage/framework/alerts and at the room on the disk.', 'Until then this comes every hour.']);
    }

    /** Sends the mail that [$key] is broken, if it is due. True once somebody has been told, now or before. */
    private function tell(string $key): bool
    {
        $told = false;
        // Before it counts as tried and takes its place in the hour: what is held back goes as soon as mail works again.
        $can = $this->canTell();
        $problem = $this->change(function (array &$problems) use ($key, $can, &$told): ?array {
            $problem = $problems[$key] ?? null;
            if ($problem === null || $problem['over'] !== null) {
                return null;
            }
            $told = $problem['told'] !== null;
            $now = now()->getTimestamp();
            if ($told || ! $can || ! $this->mayTry($problem) || ($problem['last'] !== null && $now - $problem['last'] < $this->repeatSeconds()) || ! $this->takeOneOfTheHour()) {
                return null;
            }
            $problems[$key]['tried'] = $now;

            return $problem;
        });
        if ($problem === null) {
            return $told;
        }
        $kind = AlarmKind::tryFrom($problem['kind']) ?? AlarmKind::Unknown;
        $words = $kind->words($problem['with']);
        $sent = $this->send($kind, "Problem {$problem['number']}: {$words['subject']}", [$words['broken'], $words['customer'], $words['we']],
            $problem['title'] !== '' ? $problem['title'] : ucfirst($words['subject']), $problem['lines']);
        if ($sent) {
            $this->change(static function (array &$problems) use ($key): void {
                if (isset($problems[$key])) {
                    $problems[$key]['told'] = $problems[$key]['last'] = now()->getTimestamp();
                    $problems[$key]['tried'] = null;
                }
            });
        } else {
            $this->notSent($key);
        }

        return $sent;
    }

    /** [$key] is over, [$why]. Only somebody who heard that it was broken hears that it is over. */
    private function end(string $key, string $why, bool $send = true): void
    {
        $can = $this->canTell();
        $problem = $this->change(function (array &$problems) use ($key, $why, $send, $can): ?array {
            $problem = $problems[$key] ?? null;
            if ($problem === null || $problem['over'] !== null) {
                return null;
            }
            $now = now()->getTimestamp();
            if ($problem['told'] === null) {
                // Its mail may be on its way this moment: then it is ended by the next one who asks.
                if ($problem['tried'] === null || $now - $problem['tried'] >= 60) {
                    $problems[$key] = [...$problem, 'over' => $now];
                }

                return null;
            }
            $problems[$key]['ending'] = $why;
            if (! $send || ! $can || ! $this->mayTry($problem)) {
                return null;
            }
            $problems[$key]['tried'] = $now;

            return $problem;
        }, wait: $send);
        if ($problem === null) {
            return;
        }
        $kind = AlarmKind::tryFrom($problem['kind']) ?? AlarmKind::Unknown;
        $words = $kind->words($problem['with']);
        // Quiet is not repaired: what one failure left behind, a payment or a recording, may still wait for somebody.
        [$over, $three] = match ($why) {
            self::QUIET => ['Quiet', ['It did not happen again for a day. It was: '.$words['broken'], 'What went wrong then may still be open. Nobody has said that it is repaired.',
                'We look at what is left of it on the server. If it happens again, you get a new mail.']],
            self::REPAIRED => ['Over', ['Nothing any more. It was: '.$words['broken'], 'It works again.', 'Nothing more to do. We repaired it.']],
            default => ['Over', ['Nothing any more. It was: '.$words['broken'], 'It works again.', 'Nothing more to do. It lasted '.self::lasted(now()->getTimestamp() - $problem['since']).'.']],
        };
        $sent = $this->send($kind, "{$over} {$problem['number']}: {$words['subject']}", $three, $over.': '.($problem['title'] !== '' ? $problem['title'] : $words['subject']), []);
        if ($sent) {
            $this->change(static function (array &$problems) use ($key): void {
                if (isset($problems[$key])) {
                    $now = now()->getTimestamp();
                    // It came back while this mail was on its way: then it is open, and nobody has been told of that yet.
                    $back = $problems[$key]['ending'] === null;
                    $problems[$key] = [...$problems[$key], 'last' => $now, 'tried' => null, 'ending' => null, ...($back ? ['told' => null] : ['over' => $now])];
                }
            });
        } else {
            $this->notSent($key);
        }
    }

    /**
     * The mail, with exactly these three lines, and the webhook. Both are tried, whatever the first did; one is enough.
     *
     * @param  array{0: string, 1: string, 2: string}  $three
     * @param  list<string>  $technical
     */
    private function send(AlarmKind $kind, string $subject, array $three, string $title, array $technical): bool
    {
        return ErrorAlerts::whileSending(function () use ($kind, $subject, $three, $title, $technical): bool {
            $sent = ($url = $this->webhook()) !== null && self::postWebhook($url, $title, [...$technical, 'Time: '.now()->utc()->format('Y-m-d H:i:s').' UTC']);
            $text = "What is broken: {$three[0]}\nWhat the customer sees: {$three[1]}\nWhat we do: {$three[2]}\n";
            $from = '['.Brand::name().(app()->environment('production') ? '' : ', test server').'] ';
            foreach ($this->recipients($kind) as $to) {
                $sent = $this->mail($to, $from.$subject, $text) || $sent;
            }

            return $sent;
        });
    }

    /**
     * One mail: through the mailbox of the site, and when that one does not take it through the one of the .env, which is ours
     * alone. Whether one of them took it.
     */
    private function mail(string $to, string $subject, string $text): bool
    {
        $watch = app(MailWatch::class);
        $tried = [];
        $why = null;
        while (($way = array_values(array_diff($watch->ways(), $tried))[0] ?? null) !== null) {
            $tried[] = $way;
            try {
                // Sent now, not queued, and as plain text: the queue, or the disk that a page is made on, may be what is broken.
                if ($way === MailSettings::ENV) {
                    if (app(MailSettings::class)->sendByEnv($to, $subject, $text)) {
                        return true;
                    }

                    continue;
                }
                Mail::raw($text, fn ($message) => $message->to($to)->subject($subject));

                return true;
            } catch (Throwable $e) {
                $why = $e;
                if ($way === MailSettings::ENV && $e instanceof TransportExceptionInterface) {
                    $watch->envFailed($e);
                }
            }
        }
        if ($why !== null) {
            self::log(fn () => Log::error('The mail about a problem of the server could not be sent.', ['error' => $why::class]));
        }

        return false;
    }

    /** Whether anybody can be told now. Not while every mailbox that we could use refuses our sign-in (MailWatch). */
    private function canTell(): bool
    {
        return $this->webhook() !== null || app(MailWatch::class)->ways() !== [];
    }

    /** The mail about [$key] did not go. Refused by every mailbox it is held back: then it goes as soon as one takes us again. */
    private function notSent(string $key): void
    {
        if (! $this->canTell()) {
            $this->change(static function (array &$problems) use ($key): void {
                if (isset($problems[$key])) {
                    $problems[$key]['tried'] = null;
                }
            });
        }
    }

    /** @param  list<string>  $lines */
    private static function postWebhook(string $url, string $title, array $lines): bool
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
                default => $request->post($url, ['title' => $title, 'text' => $text, 'lines' => $lines, 'app' => Brand::name(), 'host' => ErrorAlerts::host(),
                    'environment' => (string) config('app.env')]),
            };

            return $response->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Who gets the mails about [$kind]: the address of the alarms (ERROR_ALERT_EMAIL), and for the server's own problems the
     * super admins too. Nobody twice.
     *
     * @return list<string>
     */
    private function recipients(AlarmKind $kind): array
    {
        $to = trim((string) config('echoledger.alerts.email'));
        $all = filter_var($to, FILTER_VALIDATE_EMAIL) !== false ? [strtolower($to) => $to] : [];
        if ($kind->forAdmins()) {
            try {
                foreach (User::query()->where('is_super_admin', true)->whereNull('suspended_at')->orderBy('id')->pluck('email') as $email) {
                    $all[strtolower((string) $email)] ??= (string) $email;
                }
            } catch (Throwable) {
                // The database is away: the address of the alarms is left.
            }
        }

        return array_values($all);
    }

    private function webhook(): ?string
    {
        $url = trim((string) config('echoledger.alerts.webhook_url'));

        return str_starts_with($url, 'https://') || str_starts_with($url, 'http://') ? $url : null;
    }

    /** @param  Problem  $problem */
    private function mayTry(array $problem): bool
    {
        return $problem['tried'] === null || now()->getTimestamp() - $problem['tried'] >= self::RETRY_SECONDS;
    }

    /** One of the hour's mails about something new (ERROR_ALERT_PER_HOUR), or false when they are used up: it waits. */
    private function takeOneOfTheHour(): bool
    {
        $key = self::HOUR.now()->format('YmdH');
        $used = (int) $this->store()->get($key, 0);
        if ($used >= max(1, (int) config('echoledger.alerts.per_hour', 10))) {
            return false;
        }
        $this->store()->put($key, $used + 1, 7200);

        return true;
    }

    private function repeatSeconds(): int
    {
        return max(1, (int) config('echoledger.alerts.repeat_minutes', 60)) * 60;
    }

    private static function works(AlarmKind $kind): bool
    {
        try {
            if ($kind === AlarmKind::Database) {
                return DB::select('select 1 as ok') !== [];
            }
            // More than the few bytes that fit into a full disk's last corner.
            $file = storage_path('framework/alarm-'.bin2hex(random_bytes(4)));
            $written = @file_put_contents($file, str_repeat('x', 1024 * 1024));
            @unlink($file);

            return $written === 1024 * 1024;
        } catch (Throwable) {
            return false;
        }
    }

    private static function lasted(int $seconds): string
    {
        [$count, $unit] = match (true) {
            $seconds < 5400 => [max(1, (int) round($seconds / 60)), 'minute'],
            $seconds < 172800 => [(int) round($seconds / 3600), 'hour'],
            default => [(int) round($seconds / 86400), 'day'],
        };

        return $count.' '.$unit.($count === 1 ? '' : 's');
    }

    /** @return array<string, Problem> */
    private function problems(): array
    {
        $problems = $this->store()->get(self::STATE);

        return is_array($problems) ? $problems : [];
    }

    /**
     * Changes the kept problems, one at a time. Without [$wait] a change that meets another one is left out: the next one who
     * meets the problem writes it down.
     *
     * @template T
     *
     * @param  Closure(array<string, Problem>&): T  $change
     * @return T|null
     */
    private function change(Closure $change, bool $wait = true): mixed
    {
        $store = $this->store()->getStore();
        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The store of the alarms has no locks.');
        }
        $lock = $store->lock(self::LOCK, 10);
        if (! ($wait ? $lock->block(3) : $lock->get())) {
            return null;
        }
        try {
            $before = $problems = $this->problems();
            $result = $change($problems);
            if ($problems !== $before && ! $this->store()->forever(self::STATE, $problems)) {
                // Told now and not kept, it would be told again and again.
                throw new RuntimeException('The open problems could not be kept.');
            }

            return $result;
        } finally {
            $lock->release();
        }
    }

    /** A log that cannot be written, on a full disk, never keeps a mail from going. */
    private static function log(Closure $write): void
    {
        try {
            $write();
        } catch (Throwable) {
        }
    }

    private function store(): Repository
    {
        return Cache::store((string) config('echoledger.alerts.cache_store', 'alerts'));
    }
}
