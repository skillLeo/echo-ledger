<?php

declare(strict_types=1);

namespace App\Stt;

use App\Models\SttRefusal;
use App\Services\SettingsRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Live sessions AssemblyAI refused (ADM-01): counted per day, kind and source when an app reports one
 * (POST /api/v1/stt/refusals) or the server's own token request is refused (AssemblyAiDriver). No credit and a bad key
 * are the admin's to fix: while one happened in the last 24 hours the admin console shows a red banner (on the
 * dashboard and on Settings) until someone says the credit was added, and stt:refusal-alert emails the super admins at
 * most once a day while new ones happen. Counts only: no provider text, no audio, nothing about a person.
 */
final class SttRefusals
{
    public const KINDS = ['no_credit', 'bad_key', 'too_many', 'other'];

    public const SOURCES = ['captions', 'live_translate', 'assist', 'dictation', 'phone'];

    /** The kinds only the admin can fix; the others pass on their own (too many at once) or are noted only. */
    public const ALERT_KINDS = ['no_credit', 'bad_key'];

    public const REPORTER_APP = 'app';

    public const REPORTER_SERVER = 'server';

    /** Where the AssemblyAI account adds credit: its dashboard, then Workspace › Settings › Billing. */
    public const BILLING_URL = 'https://www.assemblyai.com/dashboard/home';

    /** Setting: when the admin said the credit was added, and each count of the last two days then ({at, base}). */
    public const CLEARED = 'stt_refusals.cleared';

    /** Setting: when the last alert email went out. */
    public const MAILED = 'stt_refusals.mailed_at';

    public function __construct(private readonly SettingsRepository $settings) {}

    /** One more refusal of [$kind] from [$source], today; atomic, so reports at the same moment all count. */
    public function record(string $kind, string $source, string $reporter = self::REPORTER_APP): void
    {
        $now = now();
        DB::table('stt_refusals')->upsert(
            [['day' => $now->toDateString(), 'kind' => $kind, 'source' => $source, 'reporter' => $reporter, 'total' => 1,
                'last_at' => $now, 'created_at' => $now, 'updated_at' => $now]],
            ['day', 'kind', 'source', 'reporter'],
            ['total' => DB::raw('stt_refusals.total + 1'), 'last_at' => $now, 'updated_at' => $now],
        );
    }

    /**
     * The open alert, or null: a no-credit or bad-key refusal in the last 24 hours that came after the admin last said
     * the credit was added. `count` and `kinds` count every such refusal since `since` (the start of the earliest day
     * shown, or the moment it was cleared), `last_at` is the newest.
     *
     * @return array{count: int, kinds: array<string, int>, since: Carbon, last_at: Carbon, server: bool}|null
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
        $rows = SttRefusal::query()->whereIn('kind', self::ALERT_KINDS)->where('day', '>=', $firstDay)->get();
        $since = Carbon::parse((string) $firstDay)->startOfDay();
        if ($cleared !== null && $cleared['at']->greaterThan($since)) {
            $since = $cleared['at'];
        }
        $kinds = [];
        $server = false;
        foreach ($rows as $row) {
            // Refusals before it was cleared do not count; the rest of the day's do.
            $after = $row->total - ($cleared['base'][self::key($row)] ?? 0);
            if ($after <= 0) {
                continue;
            }
            $kinds[$row->kind] = ($kinds[$row->kind] ?? 0) + $after;
            $server = $server || $row->reporter === self::REPORTER_SERVER;
        }
        /** @var Carbon $last */
        $last = $recent->max('last_at');

        return ['count' => array_sum($kinds), 'kinds' => $kinds, 'since' => $since, 'last_at' => $last, 'server' => $server];
    }

    /** "I've added credit": the banner goes until the next refusal, which counts from now. */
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

    /**
     * The alert an email should go out for now, or null: at most one email a day, and only when a refusal came after
     * the last one.
     *
     * @return array{count: int, kinds: array<string, int>, since: Carbon, last_at: Carbon, server: bool}|null
     */
    public function mailDue(): ?array
    {
        $alert = $this->alert();
        $mailed = $this->mailedAt();
        if ($alert === null || ($mailed !== null && ($mailed->greaterThan(now()->subDay()) || ! $alert['last_at']->greaterThan($mailed)))) {
            return null;
        }

        return $alert;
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
