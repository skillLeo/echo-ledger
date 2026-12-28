<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Exceptions\ApiError;
use App\Models\Client;
use App\Models\Device;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Services\Assist\RelayHealth;
use App\Services\Assist\RelaySecret;
use App\Services\Entitlements\Entitlements;
use App\Services\Madad\Pack\CallPack;
use App\Services\SettingsRepository;
use App\Services\Usage\AiPause;
use DateTimeZone;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Try a sentence" (docs/MADAD_API.md, MM-15): the card a call would show if the other side said this. The relay decides
 * it with the checks of a call; no rule of them stands here. This server sends it the call pack of the person's own project and the
 * words they typed.
 *
 * The words are kept nowhere: not in the database, not in a log and not in an error. What it cost is in the month of the
 * person, apart from the money of their calls.
 */
final class TrySentence
{
    /** The relay's door for it (services/assist-relay/src/checks/try_it.rs). */
    public const PATH = '/v1/madad/try';

    /** The usage ledger's name for it. Not that of the checks in calls: their month's money is counted by it. */
    public const USE_CASE = 'sentence_tries';

    public const MAX_LETTERS = 300;

    /** `off`: only a check that is off for this person had something to say. */
    public const ANSWERS = ['card', 'quiet', 'not_checked', 'off'];

    /** The relay asks its model at most twice, 1.2 seconds each. */
    private const TIMEOUT_SECONDS = 6;

    private const CONNECT_SECONDS = 3;

    /** More than one try can cost; an answer that says more is not believed. */
    private const MOST_MICRO_USD = 100_000;

    public function __construct(
        private readonly CallRights $rights,
        private readonly CallSwitch $calls,
        private readonly RelayHealth $relay,
        private readonly RelaySecret $secret,
        private readonly SettingsRepository $settings,
        private readonly Spending $spending,
        private readonly CheckSwitches $switches,
    ) {}

    /** @return array{answer: string, card: array<string, mixed>|null} */
    public function ask(Client $file, Device $device, string $text): array
    {
        $user = $device->user;
        $this->mayAsk($user, (int) $device->workspace_id);
        if ($this->spending->isUsedUp($file)) {
            throw new ApiError(402, 'budget_exhausted', Spending::USED_UP, ['reason' => 'month']);
        }
        $host = $this->host();
        self::count((int) $user->id);
        $answer = $this->send($host, $this->body($file, $device, $text));
        if ($answer['micro_usd'] > 0) {
            self::book($device, $answer['micro_usd']);
        }

        return ['answer' => $answer['answer'], 'card' => $answer['card']];
    }

    /** What a call's ticket asks before it gives the right `checks` (CallTicket), with the same answers. */
    private function mayAsk(User $user, int $workspaceId): void
    {
        if (! in_array('checks', $this->rights->switchedOn($user, $workspaceId), true)) {
            throw new ApiError(403, 'turned_off', 'Checks are turned off for now.', ['feature' => 'call_checks']);
        }
        $this->calls->check();
        if ($this->rights->inPlan(['checks'], $user, $workspaceId) === []) {
            throw Entitlements::locked((string) config('madad.MA-04d.rights.checks.feature'));
        }
        if (AiPause::on()) {
            throw new ApiError(402, 'budget_exhausted', AiPause::AI, ['reason' => AiPause::REASON]);
        }
        if ($this->rights->withEngine(['checks']) === []) {
            throw self::unavailable();
        }
    }

    /** The relay's host, when it takes calls now. */
    private function host(): string
    {
        $host = $this->relay->host();
        if ($host === null || ! CallTicket::takesCalls($this->relay->recent() ?? $this->relay->check())) {
            throw self::unavailable();
        }

        return $host;
    }

    /** One more try of this person, on whatever device. */
    private static function count(int $userId): void
    {
        foreach (['an_hour' => 3600, 'a_day' => 86_400] as $limit => $seconds) {
            $key = "madad-try:{$limit}:{$userId}";
            $most = (int) config("madad.MM-15b.{$limit}");
            // Counted first and then compared, so that tries at the same moment never go past it.
            if (RateLimiter::hit($key, $seconds) > $most) {
                throw new ApiError(429, 'rate_limited', $limit === 'a_day' ? "You can try {$most} sentences a day. Try again tomorrow." : "You can try {$most} sentences an hour. Try again later.",
                    ['most' => $most, 'in' => $limit], ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
            }
        }
    }

    private function body(Client $file, Device $device, string $text): string
    {
        $user = $device->user;
        $zone = $this->settings->timezoneFor($user);
        $pack = CallPack::of($file);

        return json_encode([
            'text' => $text,
            'pack' => $pack,
            'wall' => now()->setTimezone($zone)->toIso8601String(),
            'me' => array_filter(['lang' => $user->preferredLocale(), 'tz' => $zone, 'country' => self::countryOf($zone)]),
            // The relay takes the language from the words.
            'them' => ['lang' => 'en', ...array_filter(array_intersect_key($pack['them'] ?? [], ['tz' => 0, 'country' => 0, 'city' => 0]))],
            // As in the ticket of a call: a check that is off for this person shows no card here either.
            ...$this->switches->told($user, (int) $device->workspace_id),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** The country a time zone is in ("Asia/Riyadh": SA), as a computer in it would say. */
    private static function countryOf(string $zone): ?string
    {
        $country = (new DateTimeZone($zone))->getLocation()['country_code'] ?? '';

        return preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : null;
    }

    /** @return array{answer: string, card: array<string, mixed>|null, micro_usd: int} */
    private function send(string $host, string $body): array
    {
        $secret = $this->secret->signing() ?? throw self::unavailable();
        // Only to a public server, and to the address that was looked at, as the relay's health check does.
        $ips = RelayHealth::resolve($host);
        if ($ips === [] || array_filter($ips, static fn (string $ip): bool => ! RelayHealth::isPublic($ip)) !== []) {
            throw self::unavailable();
        }
        $time = (string) now()->getTimestamp();
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)->connectTimeout(self::CONNECT_SECONDS)->acceptJson()
                ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["{$host}:443:".(str_contains($ips[0], ':') ? "[{$ips[0]}]" : $ips[0])]]])
                ->withHeaders(['X-Assist-Timestamp' => $time, 'X-Assist-Signature' => hash_hmac('sha256', "{$time}\nPOST\n".self::PATH."\n{$body}", $secret)])
                ->withBody($body, 'application/json')->post("https://{$host}".self::PATH);
        } catch (Throwable) {
            throw self::unavailable();
        }

        return self::read($response) ?? throw self::unavailable();
    }

    /**
     * What the relay answered, or null for anything that is not one of its answers.
     *
     * @return array{answer: string, card: array<string, mixed>|null, micro_usd: int}|null
     */
    private static function read(Response $response): ?array
    {
        $said = $response->status() === 200 ? json_decode($response->body(), true) : null;
        $answer = is_array($said) ? ($said['answer'] ?? null) : null;
        $card = is_array($said) ? ($said['card'] ?? null) : null;
        $cost = is_array($said) ? ($said['micro_usd'] ?? null) : null;
        $fits = in_array($answer, self::ANSWERS, true) && ($answer === 'card' ? is_array($card) && isset($card['check'], $card['title_key']) : $card === null)
            && is_int($cost) && $cost >= 0 && $cost <= self::MOST_MICRO_USD;

        return $fits ? ['answer' => $answer, 'card' => $card, 'micro_usd' => $cost] : null;
    }

    private static function book(Device $device, int $microUsd): void
    {
        UsageLedgerEntry::query()->create([
            'workspace_id' => $device->workspace_id,
            'user_id' => $device->user_id,
            'device_id' => $device->id,
            // The `/` keeps the apps from claiming one.
            'report_id' => 'tries/'.strtolower((string) Str::ulid()),
            'source' => UsageLedgerEntry::SOURCE_SERVER,
            'use_case' => self::USE_CASE,
            'provider' => 'anthropic',
            'duration_ms' => 0,
            'channels' => 1,
            'billed_ms' => 0,
            'unit_price_usd' => 0,
            'cost_usd' => $microUsd / 1_000_000,
            'billable' => true,
            'occurred_at' => now(),
        ]);
    }

    private static function unavailable(): ApiError
    {
        return new ApiError(503, 'relay_unavailable', 'This does not work right now. Try again in a minute.', headers: ['Retry-After' => '60']);
    }
}
