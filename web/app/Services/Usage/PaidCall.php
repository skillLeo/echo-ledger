<?php

declare(strict_types=1);

namespace App\Services\Usage;

use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\UsageLedgerEntry;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * Since launch (2.3): one background model call (project AI, views, screen descriptions, titles) is sent once. The SDK
 * repeats nothing by itself, because a request that timed out or lost its connection may already be billed, and its
 * tokens never come back. Only what the provider turned away without working on it is sent again, at most RETRIES
 * times and only within AGAIN_SECONDS: 429 (too many requests), 529 (overloaded), or no connection made at all.
 *
 * A call that may have been billed and gave no answer is written to the usage ledger at its worst case (the input as
 * sent, the whole output cap) for the person the running job pays for (forPayer()), so the limits and the spend alerts
 * see every try. With no payer set (an admin's check), nothing is written. Numbers only, never what was sent.
 */
final class PaidCall
{
    public const RETRIES = 2;

    /** The longest wait before sending again, in seconds, whatever the provider's Retry-After says. */
    public const MAX_WAIT = 10;

    /**
     * Nothing is sent again later than this many seconds after the first try. Each question may take its whole time, and a company
     * that takes long to turn one away would make three of them: longer than the job has. This is what the shortest job leaves
     * beside one question (MakeNameFormsJob), enough for two connections that never come and the waits after them.
     */
    public const AGAIN_SECONDS = 27;

    /** A request never counts above this many input tokens: the context window of the models the server calls (1M). */
    public const MAX_INPUT_TOKENS = 1_000_000;

    /** @var array{user_id: int, workspace_id: int|null, capture_session_id: string|null, client_id: string|null}|null */
    private static ?array $payer = null;

    /**
     * Runs [$run] for a caller that booked its calls' worst case already (project AI, ClientWorkspace::spend()): a try
     * lost on the way writes no row of its own, since the booking stays as its count.
     *
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    public static function booked(Closure $run): mixed
    {
        $before = self::$payer;
        self::$payer = null;
        try {
            return $run();
        } finally {
            self::$payer = $before;
        }
    }

    /** Whether [$e], or anything it wraps, says a request may have been billed without an answer (mayBeBilled()). */
    public static function lostOnTheWay(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if (self::mayBeBilled($cause)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Runs [$run] with the person who pays for its model calls, then puts back the payer that was set before.
     *
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    public static function forPayer(int $userId, ?int $workspaceId, ?string $captureSessionId, ?string $clientId, Closure $run): mixed
    {
        $before = self::$payer;
        self::$payer = ['user_id' => $userId, 'workspace_id' => $workspaceId, 'capture_session_id' => $captureSessionId, 'client_id' => $clientId];
        try {
            return $run();
        } finally {
            self::$payer = $before;
        }
    }

    /**
     * forPayer() for the owner of a recording ([$run] alone without one).
     *
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    public static function forSession(?CaptureSession $session, Closure $run): mixed
    {
        return $session === null ? $run() : self::forPayer((int) $session->user_id, $session->workspace_id, $session->id, $session->client_id, $run);
    }

    /**
     * forPayer() for a project, as ClientWorkspace bills it: its owner, and the call [$captureSessionId] when there is one.
     *
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    public static function forProject(Client $project, ?string $captureSessionId, Closure $run): mixed
    {
        return self::forPayer((int) $project->user_id, $project->workspace_id, $captureSessionId, $project->id, $run);
    }

    /**
     * Sends [$call] once. It is sent again only when the provider did not work on it, and a try that may have been
     * billed without an answer is counted (see the class). While our account gets no answers (AiRest) nothing is sent, and
     * nothing is sent again: that takes minutes, not seconds.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @param  array{0: float, 1: float}  $price  US$ per million tokens, [input, output]
     * @return T
     *
     * @throws AiResting when our account gets no answers for now
     */
    public static function send(Closure $call, string $useCase, string $provider, string $model, array $price, int $inputTokens, int $maxOutputTokens): mixed
    {
        for ($try = 0; ; $try++) {
            $began ??= now();
            try {
                return AiRest::ask($call);
            } catch (Throwable $e) {
                $wait = self::wait($e, $try);
                // Waiting is no use when nothing would be left of the time for the answer (Deadline).
                $isInTime = Deadline::allows($wait + 1) && $began->diffInSeconds(now()) + $wait <= self::AGAIN_SECONDS;
                if ($try < self::RETRIES && self::unworked($e) && ! $e instanceof AiResting && $isInTime) {
                    Sleep::for($wait)->seconds();

                    continue;
                }
                if (self::mayBeBilled($e)) {
                    self::countLost($useCase, $provider, $model, $price, $inputTokens, $maxOutputTokens);
                }

                throw $e;
            }
        }
    }

    /** A rough count of the input tokens of [$parts] (about 3 bytes each, more than the real count), for a lost try. */
    public static function tokensOf(string ...$parts): int
    {
        return (int) min(self::MAX_INPUT_TOKENS, ceil(array_sum(array_map(strlen(...), $parts)) / 3));
    }

    /** The provider turned the request away without working on it, or it was not sent (AiResting), so it costs nothing to send again. */
    public static function unworked(Throwable $e): bool
    {
        return $e instanceof AiResting
            || $e instanceof RateLimitException
            || ($e instanceof APIStatusException && $e->status === 529)
            || ($e instanceof APIConnectionException && self::neverConnected($e));
    }

    /** No answer came back, but the provider may have taken the request and billed it: a timeout or a lost connection. */
    public static function mayBeBilled(Throwable $e): bool
    {
        return $e instanceof APIConnectionException && ! self::neverConnected($e);
    }

    /** The connection was never made (refused, or the host not found), so the request never left. */
    private static function neverConnected(APIConnectionException $e): bool
    {
        return $e->getPrevious() instanceof ConnectException;
    }

    /** Seconds to wait before try [$try] + 1: the provider's Retry-After when it gives one, else 2, then 4. */
    private static function wait(Throwable $e, int $try): int
    {
        $after = $e instanceof APIStatusException ? $e->response?->getHeaderLine('retry-after') : null;

        return min(self::MAX_WAIT, is_numeric($after) ? max(1, (int) ceil((float) $after)) : 2 ** ($try + 1));
    }

    /** @param  array{0: float, 1: float}  $price */
    private static function countLost(string $useCase, string $provider, string $model, array $price, int $inputTokens, int $maxOutputTokens): void
    {
        $payer = self::$payer;
        if ($payer === null) {
            return;
        }
        $input = min(self::MAX_INPUT_TOKENS, max(0, $inputTokens));
        $output = max(0, $maxOutputTokens);
        try {
            UsageLedgerEntry::query()->withoutGlobalScopes()->create([
                ...$payer,
                'report_id' => 'lost/'.Str::ulid(),
                'source' => UsageLedgerEntry::SOURCE_SERVER,
                'use_case' => $useCase,
                'provider' => $provider,
                'model' => mb_substr($model, 0, 64),
                'duration_ms' => 0,
                'channels' => 1,
                'billed_ms' => 0,
                'input_tokens' => $input,
                'output_tokens' => $output,
                'unit_price_usd' => 0,
                'cost_usd' => round(($input * $price[0] + $output * $price[1]) / 1_000_000, 6),
                'billable' => true,
                'occurred_at' => now(),
            ]);
        } catch (Throwable $e) {
            // Counting must never hide the call's own error.
            report($e);
        }
    }
}
