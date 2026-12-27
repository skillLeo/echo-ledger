<?php

declare(strict_types=1);

namespace App\Services\Usage;

use App\Models\Device;
use App\Models\LiveTokenAnswer;
use App\Services\Workspaces\PlanLimits;
use App\Support\AppVersionHeader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Since 2.0.0-ca: what the server answered when an app asked for a live session's key (POST /api/stt/token and
 * /api/live-translate/token, App\Http\Middleware\LogLiveTokenAnswer), so staff see within minutes whether a release-day
 * switch (`streaming.require_reports_all`, `streaming.short_grants`) turns people away: Admin › Settings › Monthly limit,
 * and docs/runbooks/RELEASE_DAY_COSTS.md.
 *
 * One row an answer (LiveTokenAnswer): the kind, given or the reason it was refused, the app and version that asked
 * (X-App-Version, else the device's), and whether the account is on a paid plan. No person, device or words: the account
 * is a keyed hash, only to count accounts refused. Kept 7 days. A failure here is reported, never answered.
 */
final class LiveTokenAnswers
{
    public const GRANTED = 'granted';

    /** `403 not_allowed`: the app does not report every live session while the server asks for it (SttGrants::requireReports). */
    public const REPORTS_ALL = 'reports_all';

    /** `429 live_sessions_open`: the person started their hourly share of live sessions (SttGrants::assertRoom). */
    public const HOURLY = 'hourly';

    /** `429 live_sessions_open`: too many of the person's live sessions have no usage report yet. */
    public const OPEN = 'open';

    /** A monthly limit: the server's, the person's plan minutes, the Live Translate or the practice budget. */
    public const MONTHLY = 'monthly';

    /** `403 feature_not_in_plan`: the person's plan has no live captions or dictation on the server's engines (Free, 2.0.0-ch). */
    public const PLAN = 'plan';

    /** `429 streaming_busy`, `429 engines_full`: many new sessions this minute, or no engine has room; the app asks again by itself. */
    public const BUSY = 'busy';

    public const OTHER = 'other';

    /** Every outcome, in the order the panel lists them. */
    public const OUTCOMES = [self::GRANTED, self::REPORTS_ALL, self::HOURLY, self::OPEN, self::MONTHLY, self::PLAN, self::BUSY, self::OTHER];

    /** Codes of a monthly limit (old apps get budget_exceeded, v1.6 and later limit_reached; a practice budget_exhausted). */
    private const MONTHLY_CODES = ['budget_exceeded', 'limit_reached', 'budget_exhausted'];

    /** The request attribute a refusal names its reason in, where its code alone does not tell (because()). */
    private const REASON = 'live_token_refusal';

    /** Rule of thumb for switching "Only apps that report every live session" back off (RELEASE_DAY_COSTS.md). */
    public const ALERT_PAID_ACCOUNTS = 5;

    public const ALERT_MINUTES = 30;

    /** App and version rows the panel shows, most answers first. */
    private const APP_ROWS = 20;

    /** Names the reason of the refusal about to be thrown, for the answer's log line. */
    public static function because(string $reason): void
    {
        request()->attributes->set(self::REASON, $reason);
    }

    /** Keeps the answer to [$request] for a live session of [$kind] (captions turned off on the server is no key: not kept). */
    public function record(Request $request, Response $response, string $kind): void
    {
        $device = $request->user();
        if (! $device instanceof Device) {
            return;
        }
        $outcome = $this->outcome($request, $response);
        if ($outcome === null) {
            return;
        }
        LiveTokenAnswer::query()->create([
            'answered_at' => now(),
            'kind' => $kind,
            'outcome' => $outcome,
            'platform' => $device->platform->value,
            'app_version' => AppVersionHeader::of($request) ?? (is_string($device->app_version) ? substr($device->app_version, 0, AppVersionHeader::MAX_LENGTH) : null),
            'account' => substr(hash_hmac('sha256', 'live-token-answers:'.$device->user_id, (string) config('app.key')), 0, 16),
            'paid' => ! app(PlanLimits::class)->plan((int) $device->workspace_id)->costsNothing(),
        ]);
    }

    /** Given, the reason of a refusal, or null for an answer that is no key either way (captions turned off). */
    public function outcome(Request $request, Response $response): ?string
    {
        $body = $response instanceof JsonResponse ? $response->getData(true) : null;
        $body = is_array($body) ? $body : [];
        if ($response->isSuccessful()) {
            return ($body['mode'] ?? null) === 'off' ? null : self::GRANTED;
        }
        $named = $request->attributes->get(self::REASON);
        if (is_string($named) && in_array($named, self::OUTCOMES, true)) {
            return $named;
        }
        $code = $body['code'] ?? null;

        return match (true) {
            in_array($code, self::MONTHLY_CODES, true) => self::MONTHLY,
            $code === 'feature_not_in_plan' => self::PLAN,
            in_array($code, ['streaming_busy', 'engines_full'], true) => self::BUSY,
            $code === 'live_sessions_open' => self::OPEN,
            default => self::OTHER,
        };
    }

    /**
     * The panel's numbers: answers by outcome and accounts refused in the last hour and the last 24 hours, the paying
     * accounts refused for not reporting every session in the last ALERT_MINUTES, and the last 24 hours by app and version.
     *
     * @return array{hour: array<string, mixed>, day: array<string, mixed>, alert: array{paid_accounts: int, minutes: int, over: int, raised: bool}, apps: list<array<string, mixed>>}
     */
    public function summary(): array
    {
        $paid = LiveTokenAnswer::query()->where('answered_at', '>=', now()->subMinutes(self::ALERT_MINUTES))
            ->where('outcome', self::REPORTS_ALL)->where('paid', true)->distinct()->count('account');

        return [
            'hour' => $this->window(now()->subHour()),
            'day' => $this->window(now()->subDay()),
            'alert' => ['paid_accounts' => $paid, 'minutes' => self::ALERT_MINUTES, 'over' => self::ALERT_PAID_ACCOUNTS, 'raised' => $paid > self::ALERT_PAID_ACCOUNTS],
            'apps' => $this->apps(now()->subDay()),
        ];
    }

    /** @return array{answers: array<string, int>, refused: int, accounts: int, paid_accounts: int} */
    private function window(Carbon $since): array
    {
        $answers = array_fill_keys(self::OUTCOMES, 0);
        $rows = LiveTokenAnswer::query()->where('answered_at', '>=', $since)->selectRaw('outcome, count(*) as answers')->groupBy('outcome')->get();
        foreach ($rows as $row) {
            $outcome = (string) $row->getAttribute('outcome');
            $answers[array_key_exists($outcome, $answers) ? $outcome : self::OTHER] += (int) $row->getAttribute('answers');
        }
        $refused = LiveTokenAnswer::query()->where('answered_at', '>=', $since)->where('outcome', '!=', self::GRANTED);

        return [
            'answers' => $answers,
            'refused' => array_sum($answers) - $answers[self::GRANTED],
            'accounts' => (clone $refused)->distinct()->count('account'),
            'paid_accounts' => (clone $refused)->where('paid', true)->distinct()->count('account'),
        ];
    }

    /** @return list<array{platform: string, version: string, answers: array<string, int>, total: int}> */
    private function apps(Carbon $since): array
    {
        $apps = [];
        $rows = LiveTokenAnswer::query()->where('answered_at', '>=', $since)
            ->selectRaw('platform, app_version, outcome, count(*) as answers')->groupBy('platform', 'app_version', 'outcome')->get();
        foreach ($rows as $row) {
            $platform = (string) ($row->getAttribute('platform') ?? '');
            $version = (string) ($row->getAttribute('app_version') ?? '');
            $key = $platform."\n".$version;
            $apps[$key] ??= ['platform' => $platform, 'version' => $version, 'answers' => array_fill_keys(self::OUTCOMES, 0), 'total' => 0];
            $outcome = (string) $row->getAttribute('outcome');
            $count = (int) $row->getAttribute('answers');
            $apps[$key]['answers'][array_key_exists($outcome, $apps[$key]['answers']) ? $outcome : self::OTHER] += $count;
            $apps[$key]['total'] += $count;
        }
        usort($apps, fn (array $a, array $b): int => [$b['total'], $a['platform'], $a['version']] <=> [$a['total'], $b['platform'], $b['version']]);

        return array_slice($apps, 0, self::APP_ROWS);
    }
}
