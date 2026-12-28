<?php

declare(strict_types=1);

namespace App\Stt;

use App\Http\Controllers\Api\SttTokenController;
use App\Models\Device;
use App\Models\Setting;
use App\Models\SttRefusal;
use App\Services\SettingsRepository;
use App\Stt\Drivers\AssemblyAiDriver;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Live sessions AssemblyAI refused (ADM-01): counted per day, kind and source when an app reports one
 * (POST /api/v1/stt/refusals) or the server's own token request is refused (AssemblyAiDriver). No credit and a bad key
 * are the admin's to fix: while one happened in the last 24 hours the admin console shows a red banner (on the
 * dashboard and on Settings) until someone says it is fixed, and stt:refusal-alert emails the super admins at most once
 * a calendar day while new ones happen. The table keeps counts only: no provider text, no audio, nothing about a
 * person. Which accounts reported a no-credit or bad-key refusal is kept apart, in the cache for two days, so a report
 * that was not true can be traced to its account.
 *
 * Soniox has a note of its own here, apart from all that: only when it last said that our account has no credit or budget
 * left (HTTP 402). The same command mails the super admins about it, at most once in 24 hours while Soniox says it.
 */
final class SttRefusals
{
    public const KINDS = ['no_credit', 'bad_key', 'too_many', 'other'];

    /** Live Translate runs on another engine, so its refusals are not this alert's and it is not a source. */
    public const SOURCES = ['captions', 'assist', 'dictation', 'phone'];

    /** The kinds only the admin can fix; the others pass on their own (too many at once) or are noted only. */
    public const ALERT_KINDS = ['no_credit', 'bad_key'];

    public const REPORTER_APP = 'app';

    public const REPORTER_SERVER = 'server';

    /** AssemblyAI's dashboard: credit is added under Workspace › Settings › Billing, and keys are made there. */
    public const DASHBOARD_URL = 'https://www.assemblyai.com/dashboard/home';

    /** Setting: when the admin said it was fixed, and each count of the last two days then ({at, base}). */
    public const CLEARED = 'stt_refusals.cleared';

    /** Setting: when the last alert email went out. */
    public const MAILED = 'stt_refusals.mailed_at';

    /** Cache, with the day in the console's time zone: that day's email went out (or is going out right now). */
    public const MAILED_DAY = 'stt-refusals:mailed:';

    /** Cache: an email was tried in the last hour; a mailer that fails is tried again an hour later. */
    public const MAIL_TRIED = 'stt-refusals:mail-tried';

    /**
     * How long a device's reports count after the server gave it an AssemblyAI streaming token: as long as a recording
     * may still get one (SttTokenController::MAX_SESSION_HOURS, 4 hours, more than the 3 hours one token's live session
     * lasts) and the minute to redeem it, so a refusal at the end of the longest session still counts.
     */
    public const GRANT_SECONDS = SttTokenController::MAX_SESSION_HOURS * 3600 + AssemblyAiDriver::REDEEM_SECONDS;

    /** Setting: when Soniox last said that our account has no credit or budget left. */
    public const SONIOX_EMPTY = 'stt_refusals.soniox_empty_at';

    /** Setting: when the last email about that went out. */
    public const SONIOX_MAILED = 'stt_refusals.soniox_mailed_at';

    /** Cache: an email about that was tried in the last hour (as MAIL_TRIED). */
    public const SONIOX_TRIED = 'stt-refusals:soniox-tried';

    /** How long the accounts that reported on one day are kept. */
    public const REPORTERS_HOURS = 48;

    /** Cache, with the device's id: it was given an AssemblyAI streaming token in the last GRANT_SECONDS. */
    private const GRANTED = 'stt-refusals:granted:';

    /** Cache, with the day: the accounts that reported a no-credit or bad-key refusal that day, and when last. */
    private const REPORTERS = 'stt-refusals:reporters:';

    /**
     * Settings: the first no-credit or bad-key refusal after the alert was last hidden, {cleared_at, first_at}. A day's
     * row adds up refusals from both sides of that moment, so its own first time is not the first one that counts. In the
     * database, so a deploy that empties the cache keeps it; written once per hide, by the first refusal after it.
     */
    public const FIRST_AFTER = 'stt_refusals.first_after';

    public function __construct(private readonly SettingsRepository $settings) {}

    /**
     * The server gave [$device] an AssemblyAI streaming token (SttTokenController): for a while its reports count, as a
     * refusal follows the token at once. Another engine's token does not count.
     */
    public function noteGrant(Device $device): void
    {
        Cache::put(self::GRANTED.$device->id, true, now()->addSeconds(self::GRANT_SECONDS));
    }

    /** Whether [$device] was given an AssemblyAI streaming token in the last GRANT_SECONDS. */
    public function hadGrant(Device $device): bool
    {
        return Cache::has(self::GRANTED.$device->id);
    }

    /**
     * One more refusal of [$kind] from [$source], today; atomic, so reports at the same moment all count. [$userId]: the
     * account whose device reported it, noted for the alert's "Reported by" when the kind is one the admin must fix.
     */
    public function record(string $kind, string $source, string $reporter = self::REPORTER_APP, ?int $userId = null): void
    {
        $now = now();
        DB::table('stt_refusals')->upsert(
            [['day' => $now->toDateString(), 'kind' => $kind, 'source' => $source, 'reporter' => $reporter, 'total' => 1,
                'last_at' => $now, 'created_at' => $now, 'updated_at' => $now]],
            ['day', 'kind', 'source', 'reporter'],
            ['total' => DB::raw('stt_refusals.total + 1'), 'last_at' => $now, 'updated_at' => $now],
        );
        if (! in_array($kind, self::ALERT_KINDS, true)) {
            return;
        }
        $cleared = $this->cleared();
        if ($cleared !== null) {
            $this->noteFirstAfter($cleared['at'], $now);
        }
        if ($userId !== null) {
            $this->noteReporter($userId, $now);
        }
    }

    /**
     * The open alert, or null: a no-credit or bad-key refusal in the last 24 hours that came after the admin last said
     * it was fixed. Only those refusals' rows say which kinds are open and whether the server's own request was refused
     * (`server`, the kinds it saw itself); `count` and `kinds` count each such row's refusals since `since` (the start of
     * the earliest day shown, or the moment it was cleared), `first_at` is the first of those refusals and `last_at` the
     * newest, `accounts` the ids of the accounts that reported one since `since`, the latest first.
     *
     * @return array{count: int, kinds: array<string, int>, since: Carbon, first_at: Carbon, last_at: Carbon, server: list<string>, accounts: list<int>}|null
     */
    public function alert(): ?array
    {
        $cleared = $this->cleared();
        $floor = now()->subDay();
        if ($cleared !== null && $cleared['at']->greaterThan($floor)) {
            $floor = $cleared['at'];
        }
        $recent = SttRefusal::query()->whereIn('kind', self::ALERT_KINDS)->where('last_at', '>', $floor)->get();
        if ($recent->isEmpty()) {
            return null;
        }
        $firstDay = $recent->min(fn (SttRefusal $row): string => $row->day->toDateString());
        $since = Carbon::parse((string) $firstDay)->startOfDay();
        if ($cleared !== null && $cleared['at']->greaterThan($since)) {
            $since = $cleared['at'];
        }
        $firstAfter = $cleared !== null ? $this->firstAfter($cleared['at']) : null;
        $kinds = [];
        $server = [];
        $first = null;
        foreach ($recent as $row) {
            // Refusals before it was cleared do not count; the rest of the day's do.
            $before = $cleared['base'][self::key($row)] ?? 0;
            $after = $row->total - $before;
            if ($after <= 0) {
                continue;
            }
            $kinds[$row->kind] = ($kinds[$row->kind] ?? 0) + $after;
            if ($row->reporter === self::REPORTER_SERVER) {
                $server[] = $row->kind;
            }
            // When the row's counted refusals began: its own first, or the first after it was cleared.
            $began = match (true) {
                $before === 0 => $row->created_at,
                $after === 1 => $row->last_at,
                default => $firstAfter ?? $cleared['at'],
            };
            $first = $first === null || $began->lessThan($first) ? Carbon::instance($began) : $first;
        }
        if ($kinds === [] || $first === null) {
            return null;
        }
        /** @var Carbon $last */
        $last = $recent->max('last_at');

        return ['count' => array_sum($kinds), 'kinds' => $kinds, 'since' => $since, 'first_at' => $first, 'last_at' => $last,
            'server' => array_values(array_unique($server)), 'accounts' => $this->accounts($since)];
    }

    /** "I've added credit" or "I've fixed the key": the banner goes until the next refusal, which counts from now. */
    public function clear(): void
    {
        $now = now();
        $base = SttRefusal::query()->whereIn('kind', self::ALERT_KINDS)->where('day', '>=', $now->copy()->subDay()->toDateString())->get()
            ->mapWithKeys(fn (SttRefusal $row): array => [self::key($row) => $row->total])->all();
        $this->settings->set(self::CLEARED, ['at' => $now->toIso8601String(), 'base' => $base]);
    }

    /** When the last alert email went out, or null. */
    public function mailedAt(): ?Carbon
    {
        $at = $this->settings->get(self::MAILED);

        return is_string($at) ? Carbon::parse($at) : null;
    }

    public function markMailed(): void
    {
        $this->settings->set(self::MAILED, now()->toIso8601String());
    }

    /** The cache key of today's email: one key per calendar day in the console's time zone. */
    public function mailDayKey(): string
    {
        return self::MAILED_DAY.now($this->settings->displayTimezone())->toDateString();
    }

    /**
     * [$alert] (SttRefusals::alert) if an email should go out for it now, or null: none yet today (in the console's time
     * zone), and a refusal came after the last one. Today's email is known by its cache key and by when it went out (kept in the settings),
     * so a deploy that empties the cache does not send a second one the same day.
     *
     * @param  array{count: int, kinds: array<string, int>, since: Carbon, first_at: Carbon, last_at: Carbon, server: list<string>, accounts: list<int>}  $alert
     * @return array{count: int, kinds: array<string, int>, since: Carbon, first_at: Carbon, last_at: Carbon, server: list<string>, accounts: list<int>}|null
     */
    public function mailDue(array $alert): ?array
    {
        if (Cache::has($this->mailDayKey())) {
            return null;
        }
        $mailed = $this->mailedAt();
        $zone = $this->settings->displayTimezone();
        if ($mailed !== null && $mailed->copy()->setTimezone($zone)->isSameDay(now($zone))) {
            return null;
        }
        if ($mailed !== null && ! $alert['last_at']->greaterThan($mailed)) {
            return null;
        }

        return $alert;
    }

    /**
     * Soniox just said that our account is empty. A recording is on its way to the next engine here: nothing is sent, and a
     * note that cannot be written is only logged (report() would send a mail).
     */
    public function noteSonioxEmpty(): void
    {
        try {
            $this->settings->set(self::SONIOX_EMPTY, now()->toIso8601String());
        } catch (Throwable $e) {
            Log::warning('The speech provider answered that our account is empty, and that could not be noted', ['provider' => 'soniox', 'error' => $e::class]);
        }
    }

    /**
     * When Soniox last said that our account is empty, if an email should go out for it now, else null: it said so in the
     * last 24 hours, and at least 24 hours after the last email. A refusal from the first day never sends a second one:
     * Soniox may work again since then.
     */
    public function sonioxMailDue(): ?Carbon
    {
        [$empty, $mailed] = array_map(function (string $key): ?Carbon {
            $at = $this->settings->get($key);

            return is_string($at) ? Carbon::parse($at) : null;
        }, [self::SONIOX_EMPTY, self::SONIOX_MAILED]);

        return $empty !== null && $empty->greaterThan(now()->subDay()) && ($mailed === null || $empty->greaterThanOrEqualTo($mailed->addDay())) ? $empty : null;
    }

    public function markSonioxMailed(): void
    {
        $this->settings->set(self::SONIOX_MAILED, now()->toIso8601String());
    }

    /**
     * [$at] as the admin console shows times: in its time zone and 12-hour format (Settings › Time zone), the year only
     * when it is not this year, the zone named by its abbreviation or else its name, never an offset such as +00:00.
     * [$date] and [$zone] false leave those out.
     */
    public function shown(Carbon $at, bool $date = true, bool $zone = true): string
    {
        $local = $at->copy()->setTimezone($this->settings->displayTimezone());
        $format = ($date ? 'M j'.($local->year === now($local->getTimezone())->year ? '' : ', Y').', ' : '').'g:i A';

        return $local->format($format).($zone ? ' '.$this->zoneName($local) : '');
    }

    /**
     * When [$count] refusals were, as the banner and the email say it after "refused": " at …" for one (or for several in
     * the same minute), else ", the first at … and the last at …", the last one's date left out on the first one's day
     * and the zone said once.
     */
    public function when(Carbon $first, Carbon $last, int $count): string
    {
        if ($count === 1 || $this->shown($first) === $this->shown($last)) {
            return ' at '.$this->shown($last);
        }
        $zone = $this->settings->displayTimezone();
        $from = $first->copy()->setTimezone($zone);
        $to = $last->copy()->setTimezone($zone);

        return ', the first at '.$this->shown($first, zone: $this->zoneName($from) !== $this->zoneName($to))
            .' and the last at '.$this->shown($last, date: ! $from->isSameDay($to));
    }

    /** The zone of [$local] by its abbreviation (PKT), or else its name (Asia/Dubai), never an offset. */
    private function zoneName(Carbon $local): string
    {
        $abbreviation = $local->format('T');

        return preg_match('/^[A-Za-z]+$/', $abbreviation) === 1 ? $abbreviation : $local->getTimezone()->getName();
    }

    /**
     * [$now] is the first refusal after the hide at [$clearedAt], unless one came before it. One writer at a time, and
     * never the hide's own setting, which clear() writes.
     */
    private function noteFirstAfter(Carbon $clearedAt, Carbon $now): void
    {
        if ($this->firstAfter($clearedAt) !== null) {
            return;
        }
        try {
            Cache::lock(self::FIRST_AFTER.':lock', 10)->block(3, function () use ($clearedAt, $now): void {
                if ($this->firstAfter($clearedAt) === null) {
                    $this->settings->set(self::FIRST_AFTER, ['cleared_at' => $clearedAt->toIso8601String(), 'first_at' => $now->toIso8601String()]);
                }
            });
        } catch (LockTimeoutException $e) {
            // The count is kept; the alert names the hide's moment as the first until the next refusal notes one.
            report($e);
        }
    }

    /** The first refusal after the hide at [$clearedAt], as stored (read afresh, not from the settings' memory), or null. */
    private function firstAfter(Carbon $clearedAt): ?Carbon
    {
        $raw = Setting::query()->where('key', self::FIRST_AFTER)->value('value');
        if (! is_array($raw) || ! is_string($raw['cleared_at'] ?? null) || ! is_string($raw['first_at'] ?? null)
            || ! Carbon::parse($raw['cleared_at'])->equalTo($clearedAt)) {
            return null;
        }

        return Carbon::parse($raw['first_at']);
    }

    /** Notes that [$userId] reported a refusal at [$now]; one change at a time, so reports at once all stay. */
    private function noteReporter(int $userId, Carbon $now): void
    {
        $key = self::REPORTERS.$now->toDateString();
        try {
            Cache::lock($key.':lock', 10)->block(3, function () use ($key, $userId, $now): void {
                /** @var array<int, int> $reporters */
                $reporters = Cache::get($key, []);
                $reporters[$userId] = $now->getTimestamp();
                Cache::put($key, $reporters, $now->copy()->addHours(self::REPORTERS_HOURS));
            });
        } catch (LockTimeoutException $e) {
            // The count is kept; only this account is missing from the alert's list.
            report($e);
        }
    }

    /** @return list<int> the accounts that reported a no-credit or bad-key refusal since [$since], the latest first */
    private function accounts(Carbon $since): array
    {
        $seen = [];
        for ($day = $since->copy()->setTimezone(now()->getTimezone())->startOfDay(); $day->lessThanOrEqualTo(now()); $day->addDay()) {
            foreach ((array) Cache::get(self::REPORTERS.$day->toDateString(), []) as $userId => $at) {
                if ((int) $at > $since->getTimestamp()) {
                    $seen[(int) $userId] = max((int) $at, $seen[(int) $userId] ?? 0);
                }
            }
        }
        arsort($seen);

        return array_keys($seen);
    }

    /** @return array{at: Carbon, base: array<string, int>}|null */
    private function cleared(): ?array
    {
        $raw = $this->settings->get(self::CLEARED);
        if (! is_array($raw) || ! is_string($raw['at'] ?? null)) {
            return null;
        }
        $base = is_array($raw['base'] ?? null) ? array_map('intval', $raw['base']) : [];

        return ['at' => Carbon::parse($raw['at']), 'base' => $base];
    }

    private static function key(SttRefusal $row): string
    {
        return $row->day->toDateString().'|'.$row->kind.'|'.$row->source.'|'.$row->reporter;
    }
}
