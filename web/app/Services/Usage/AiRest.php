<?php

declare(strict_types=1);

namespace App\Services\Usage;

use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\ErrorType;
use App\Exceptions\ApiError;
use App\Services\Health\AlarmKind;
use App\Services\Health\Alarms;
use App\Services\Health\ErrorAlerts;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The AI company takes no request of our account for now: its credit is used up, or a spend limit of the account is
 * reached. Every question would get the same refusal, so after one of them nobody asks for PAUSE_SECONDS, then one
 * question tries again, and the first answer ends it for everybody. Recordings, transcripts and captions never wait for
 * this. People read one calm sentence (SENTENCES) that names no company and no money; the admin console says what to do
 * (AiRestBanner), once, however many questions were refused.
 *
 * Kept in the cache alone: when it is emptied, the next question is refused once and everything is known again.
 */
final class AiRest
{
    public const PAUSE_SECONDS = 300;

    /** How long the one question that tries again keeps the others waiting, when its answer never comes. */
    private const TRY_SECONDS = 60;

    /** `reason` of a `403 turned_off`, and of a report without the AI's part (`ai.reason`), that is this. */
    public const REASON = 'resting';

    /** The credit is used up, or the payment did not work. */
    public const NO_CREDIT = 'no_credit';

    /** A spend limit is reached: the one set in the account, or the account's own. */
    public const LIMIT = 'limit';

    public const KINDS = [self::NO_CREDIT, self::LIMIT];

    public const VIEWS = 'Views are paused for now. Your recording and transcript are safe: try again later.';

    public const AI = 'AI is paused for now. Your recordings and transcripts are safe: try again later.';

    public const SUGGESTIONS = 'Suggestions are paused for now. Your recording and captions go on.';

    public const PRACTICE = 'Practice is paused for now. Your recordings are safe: try again later.';

    public const GET_READY = 'Get ready is paused for now. Your recordings are safe: try again later.';

    public const REPORT = 'The AI is paused for now, so its part of this report comes later by itself. Your recording is safe, and the rest is below.';

    public const SENTENCES = [self::VIEWS, self::AI, self::SUGGESTIONS, self::PRACTICE, self::GET_READY, self::REPORT];

    /** What is known of it until an answer comes: {kind, since, last_at}, the times in milliseconds. */
    private const STATE = 'ai.rest';

    private const PAUSED = 'ai.rest.paused';

    private const TRYING = 'ai.rest.trying';

    /** Whether a new question would be refused here now, without asking. */
    public static function on(): bool
    {
        return Cache::has(self::PAUSED) || Cache::has(self::TRYING);
    }

    /**
     * What is wrong with the account, until the first answer after it.
     *
     * @return array{kind: string, since: int, last_at: int}|null
     */
    public static function open(): ?array
    {
        $state = Cache::get(self::STATE);

        return is_array($state) ? $state : null;
    }

    /** Refuses a new paid action while it is on: `403 turned_off` with `reason: "resting"`, saying [$sentence]. */
    public static function refuse(string $sentence): void
    {
        if (self::on()) {
            throw self::refusal($sentence);
        }
    }

    public static function refusal(string $sentence): ApiError
    {
        return new ApiError(403, AiOff::CODE, __($sentence), ['reason' => self::REASON]);
    }

    /**
     * Sends one question, [$call], unless nobody asks now.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     *
     * @throws AiResting|Throwable AiResting when it was not sent, or was refused for the account; else what [$call] throws
     */
    public static function ask(Closure $call): mixed
    {
        $asked = self::begin();
        try {
            $answer = $call();
        } catch (Throwable $e) {
            throw self::failed($e) ? new AiResting : $e;
        }
        self::answered($asked);

        return $answer;
    }

    /**
     * A question is about to be sent; returns when, for answered().
     *
     * @throws AiResting while nobody asks
     */
    public static function begin(): int
    {
        // Known to be refused, and the pause is over: one question tries, the others wait for what it hears.
        if (Cache::has(self::PAUSED) || (Cache::has(self::STATE) && ! Cache::add(self::TRYING, true, self::TRY_SECONDS))) {
            throw new AiResting;
        }

        return self::now();
    }

    /** The question asked at [$asked] got an answer: the account works again, unless one asked later was refused. */
    public static function answered(int $asked): void
    {
        ErrorAlerts::companyWorks('anthropic', intdiv($asked, 1000));
        $state = self::open();
        if ($state !== null && $state['last_at'] < $asked) {
            self::forget();
        }
    }

    /** Whether [$e] is the account's refusal; it is then kept. Any other failure lets the next question try. */
    public static function failed(Throwable $e): bool
    {
        $kind = self::kind($e);
        if ($kind === null) {
            if (($problem = self::problem($e)) !== null) {
                ErrorAlerts::company('anthropic', $problem);
            }
            Cache::forget(self::TRYING);

            return false;
        }
        self::refused($kind);

        return true;
    }

    /** The company refused a question for the account, here or at the live help's relay: nobody asks for the pause. */
    public static function refused(string $kind): void
    {
        Log::warning('The AI company takes no request of our account: nobody asks for a while', ['why' => $kind, 'seconds' => self::PAUSE_SECONDS]);
        $now = self::now();
        Cache::put(self::PAUSED, true, self::PAUSE_SECONDS);
        Cache::forever(self::STATE, ['kind' => $kind, 'since' => self::open()['since'] ?? $now, 'last_at' => $now]);
        Cache::forget(self::TRYING);
        ErrorAlerts::company('anthropic', $kind === self::NO_CREDIT ? AlarmKind::NoCredit : AlarmKind::SpendLimit);
    }

    /**
     * NO_CREDIT or LIMIT when [$e] says that the account gets no answers, null for anything else. An empty account and
     * a reached limit of its own both come as a 400 like a mistake in the request, told apart only by their words.
     */
    public static function kind(Throwable $e): ?string
    {
        if (! $e instanceof APIStatusException) {
            return null;
        }
        $said = $e->getMessage();

        return match (true) {
            $e->status === 402, $e->type === ErrorType::BILLING_ERROR, stripos($said, 'credit balance is too low') !== false => self::NO_CREDIT,
            $e->status === 400 && preg_match('/reached your specified (?:workspace )?API usage limits/i', $said) === 1,
            $e->status === 429 && str_contains($said, 'enforced_spend_limit_reached') => self::LIMIT,
            default => null,
        };
    }

    /** What [$e] says is wrong with our account for the owner's mail (ErrorAlerts), a key that is not accepted too; null for anything else. */
    public static function problem(Throwable $e): ?AlarmKind
    {
        $kind = $e instanceof AiResting ? (self::open()['kind'] ?? null) : self::kind($e);

        return match (true) {
            $kind !== null => $kind === self::NO_CREDIT ? AlarmKind::NoCredit : AlarmKind::SpendLimit,
            $e instanceof APIStatusException && (in_array($e->status, [401, 403], true) || in_array($e->type, [ErrorType::AUTHENTICATION_ERROR, ErrorType::PERMISSION_ERROR], true)) => AlarmKind::BadKey,
            default => null,
        };
    }

    private static function forget(): void
    {
        foreach ([self::STATE, self::PAUSED, self::TRYING] as $key) {
            Cache::forget($key);
        }
        foreach ([AlarmKind::NoCredit, AlarmKind::SpendLimit] as $kind) {
            ErrorAlerts::over(Alarms::companyKey('anthropic', $kind), now: false);
        }
    }

    private static function now(): int
    {
        return (int) now()->getTimestampMs();
    }
}
