<?php

declare(strict_types=1);

namespace App\Services\Assist\Http\Ai;

use Anthropic\Client;
use Anthropic\Core\Contracts\BaseStream;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\APITimeoutException;
use Anthropic\ErrorType;
use App\Services\Assist\AssistRoutes;
use App\Services\Assist\Http\Pricing;
use App\Services\Assist\Http\Prompt\Prompt;
use App\Services\CredentialVault;
use App\Services\Madad\CompanyRoom;
use App\Services\Usage\AiRest;
use App\Services\Usage\AiResting;
use Psr\Http\Client\ClientInterface;

/**
 * Anthropic's Messages API, streamed, through the SDK (services/assist-relay/src/provider/anthropic.rs is the
 * reference). The system segments go in `system`, the rest in one user message, block by block, with a cache
 * breakpoint after each segment the prompt marks (at most 3); the Now block (the settings and the task) goes after it
 * as a mid-conversation system message, so the cached prefix is untouched and nothing in the call's text can pose as
 * it. The key comes from the credential vault and goes nowhere else: never logged, never in an error.
 *
 * API facts relied on: `output_config.effort` is set explicitly for every model; Haiku takes `thinking: disabled`,
 * Sonnet `between_tools` (no other field), Opus no thinking option, Go deeper `adaptive`; no request carries
 * temperature, top_p or top_k; a `refusal` stop reason is a failed attempt (Declined), found one event before the end
 * of the stream. Go deeper's route adds `fallbacks: "default"` with the `server-side-fallback-2026-07-01` beta: a
 * decline goes on on the fallback model in the same stream (a `fallback` content block marks the handoff), and the last
 * `message_delta`'s `usage.iterations` lists every attempt, each billed; its `cache_ttl` (`1h`) goes on the breakpoints,
 * never as a field. Thinking is never shown: its events only tell that the model is working. The input side counted at
 * `message_start` is passed on at once (`opened`), so a cancelled answer is charged a cache read, not fresh input.
 */
class AnthropicModels
{
    /** The pause before each quick try again of a busy provider (429, 5xx, 529), and only when its retry-after fits. */
    private const RETRY_MS = [100, 200];

    /** Seconds between two `working` events while the model thinks (they keep Go deeper's one-at-a-time lock). */
    private const WORKING_EVERY = 2.0;

    /** @param  ClientInterface|null  $transport  replaces the real transport (tests send no request) */
    public function __construct(private readonly CredentialVault $vault, private readonly ?ClientInterface $transport = null) {}

    /** @return \Generator<int, ModelEvent> */
    public function stream(ModelRequest $request): \Generator
    {
        $key = $this->vault->get('anthropic', 'api_key');
        if ($key === null) {
            throw new ModelFailure(ModelFailure::NOT_CONFIGURED);
        }
        try {
            $asked = AiRest::begin();
        } catch (AiResting) {
            throw new ModelFailure(ModelFailure::RESTING);
        }
        $deadline = new Deadline($request->firstTokenSeconds, $request->stallSeconds);
        $stream = $this->open($this->client($key, $this->transport ?? new TimedTransport($deadline)), $request);
        // Closes the response once this generator ends or is destroyed. Not a `finally`: PHP 8.3.30+ and 8.4.17+ can
        // crash when they destroy a suspended generator that has one.
        $closer = new class($stream)
        {
            public function __construct(private readonly object $stream) {}

            public function __destruct()
            {
                try {
                    $this->stream->close();
                } catch (\Throwable) {
                    // Already closed.
                }
            }
        };
        $usage = ['input' => null, 'cached' => null, 'written' => null, 'minutes' => null, 'output' => null];
        $hour = AssistRoutes::cachesAnHour($request->options);
        try {
            $attempts = null;
            // Thinking shows nothing: the engine hears it is still working at most every WORKING_EVERY seconds.
            $workingAt = 0.0;
            $working = function () use (&$workingAt): bool {
                $now = microtime(true);
                if ($now - $workingAt < self::WORKING_EVERY) {
                    return false;
                }
                $workingAt = $now;

                return true;
            };
            foreach ($stream as $event) {
                switch ($event->type) {
                    case 'message_start':
                        AiRest::answered($asked);
                        $usage = self::merge($usage, $event->message->usage);

                        yield ModelEvent::opened([...self::counts($usage, $hour), 'output' => 0]);
                        break;
                    case 'content_block_start':
                        $type = $event->contentBlock->type ?? null;
                        if ($type === 'thinking' || $type === 'redacted_thinking') {
                            $deadline->working();
                            if ($working()) {
                                yield ModelEvent::working();
                            }
                        } elseif ($type === 'fallback') {
                            // Declined, and the provider's fallback model goes on from the words so far: the next attempt,
                            // billed at its own model's price even when the answer is cut short.
                            $deadline->working();

                            yield ModelEvent::refused(self::category($event->contentBlock->trigger->category ?? null));
                            $to = $event->contentBlock->to->model ?? null;

                            yield ModelEvent::handoff(is_string($to) ? $to : '');
                        }
                        break;
                    case 'content_block_delta':
                        $delta = $event->delta->type ?? null;
                        if ($delta === 'text_delta' && $event->delta->text !== '') {
                            $deadline->wordSeen();

                            yield ModelEvent::text($event->delta->text);
                        } elseif ($delta === 'thinking_delta' || $delta === 'signature_delta') {
                            $deadline->working();
                            if ($working()) {
                                yield ModelEvent::working();
                            }
                        }
                        break;
                    case 'message_delta':
                        $usage = self::merge($usage, $event->usage);
                        $attempts = self::attempts($event->usage->iterations ?? null, $hour) ?? $attempts;
                        // The refusal is known here, one event before the end: fail the attempt now, with its counts (every
                        // attempt the provider made is billed, each at its own model).
                        if ($event->delta->stopReason === 'refusal') {
                            yield ModelEvent::usage(self::total(self::counts($usage, $hour), $attempts), $attempts);

                            throw new ModelFailure(ModelFailure::DECLINED);
                        }
                        break;
                    case 'message_stop':
                        yield ModelEvent::usage(self::total(self::counts($usage, $hour), $attempts), $attempts);

                        return;
                }
            }
        } catch (ModelFailure $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw self::failure($e);
        }
        unset($closer);
    }

    /**
     * What the SDK's create-stream call takes: the prompt cut into `system` and one user message.
     *
     * @return array<string, mixed>
     */
    public static function params(ModelRequest $request): array
    {
        $ttl = is_string($request->options['cache_ttl'] ?? null) ? $request->options['cache_ttl'] : null;
        $system = self::blocks($request->prompt, 'system', $ttl);
        $user = self::blocks($request->prompt, 'user', $ttl);
        $now = self::blocks($request->prompt, 'now', $ttl);
        $messages = [['role' => 'user', 'content' => $user]];
        if ($now !== []) {
            // The Now block after the user turn, ending the messages: a system instruction that leaves the cache alone.
            $messages[] = ['role' => 'system', 'content' => $now];
        }
        $params = ['maxTokens' => $request->maxOutputTokens, 'messages' => $messages, 'model' => $request->model];
        if ($system !== []) {
            $params['system'] = $system;
        }
        // The same options for every request, so each hits one cache entry. Sampling parameters are a 400 on every
        // model from anthropic-version 2026-10-21 and are never sent, whatever the catalog says.
        if (is_string($request->options['effort'] ?? null)) {
            $params['outputConfig'] = ['effort' => $request->options['effort']];
        }
        if (is_string($request->options['thinking'] ?? null)) {
            $params['thinking'] = ['type' => $request->options['thinking']];
        }
        // Server-side fallback for refusals (Go deeper), with its beta header.
        if (is_string($request->options['fallbacks'] ?? null) && $request->options['fallbacks'] !== 'none') {
            $params['fallbacks'] = $request->options['fallbacks'];
        }
        if ($request->betas !== []) {
            $params['betas'] = $request->betas;
        }

        return $params;
    }

    /**
     * The blocks of one part of the prompt: `system`, `user` (the user segments but the Now block) or `now`. Empty
     * segments are left out (the API refuses an empty text block); a breakpoint on one moves to the block before it.
     *
     * @return list<array<string, mixed>>
     */
    private static function blocks(Prompt $prompt, string $part, ?string $ttl): array
    {
        $cache = $ttl !== null ? ['type' => 'ephemeral', 'ttl' => $ttl] : ['type' => 'ephemeral'];
        $blocks = [];
        foreach ($prompt->segments as $segment) {
            $of = $segment['role'] === 'system' ? 'system' : ($segment['kind'] === 'now' ? 'now' : 'user');
            if ($of !== $part) {
                continue;
            }
            if ($segment['text'] === '') {
                if ($segment['cache'] && $blocks !== []) {
                    $blocks[array_key_last($blocks)]['cacheControl'] = $cache;
                }

                continue;
            }
            $block = ['type' => 'text', 'text' => $segment['text']];
            if ($segment['cache']) {
                $block['cacheControl'] = $cache;
            }
            $blocks[] = $block;
        }

        return $blocks;
    }

    /**
     * The counts to bill: the provider's, or with server-side fallback every attempt's added up (each priced by its own
     * model from `attempts`).
     *
     * @param  array{input: int, cached: int, written: int, output: int, written_hour?: int}  $counts
     * @param  list<array{model: string|null, tokens: array{input: int, cached: int, written: int, output: int, written_hour?: int}}>|null  $attempts
     * @return array{input: int, cached: int, written: int, output: int, written_hour?: int}
     */
    private static function total(array $counts, ?array $attempts): array
    {
        if ($attempts === null) {
            return $counts;
        }

        return array_reduce(array_column($attempts, 'tokens'), Pricing::sum(...), ['input' => 0, 'cached' => 0, 'written' => 0, 'output' => 0]);
    }

    /**
     * Each attempt's model and counts from `usage.iterations`, when the server-side fallback made more than one (the
     * first attempt names no model: the request's); null otherwise.
     *
     * @return list<array{model: string|null, tokens: array{input: int, cached: int, written: int, output: int, written_hour?: int}}>|null
     */
    private static function attempts(mixed $iterations, bool $hour): ?array
    {
        if (! is_array($iterations) || count($iterations) < 2) {
            return null;
        }
        $out = [];
        foreach ($iterations as $item) {
            if (! is_object($item)) {
                continue;
            }
            $model = $item->model ?? null;
            $out[] = ['model' => is_string($model) && $model !== '' ? $model : null, 'tokens' => self::counts(self::merge(['input' => null, 'cached' => null, 'written' => null, 'minutes' => null, 'output' => null], $item), $hour)];
        }

        return count($out) >= 2 ? $out : null;
    }

    /** A refusal's category for the counts: lower case letters, digits and `_`, at most 32 characters, else `unspecified`. */
    public static function category(mixed $category): string
    {
        $category = $category instanceof \BackedEnum ? (string) $category->value : $category;

        return is_string($category) && preg_match('/^[a-z0-9_]{1,32}$/', $category) === 1 ? $category : 'unspecified';
    }

    protected function client(string $key, ClientInterface $transport): Client
    {
        return new Client(apiKey: $key, requestOptions: ['transporter' => $transport, 'streamingTransporter' => $transport, 'maxRetries' => 0, 'middleware' => [CompanyRoom::listener()]]);
    }

    /**
     * Opens the stream, trying again quickly while the provider is busy and says it will be back within a second.
     *
     * @return BaseStream<mixed>
     */
    private function open(Client $client, ModelRequest $request): BaseStream
    {
        $params = self::params($request);
        for ($attempt = 0; ; $attempt++) {
            try {
                return $client->beta->messages->createStream(
                    maxTokens: $params['maxTokens'], messages: $params['messages'], model: $params['model'], fallbacks: $params['fallbacks'] ?? null,
                    outputConfig: $params['outputConfig'] ?? null, system: $params['system'] ?? null, thinking: $params['thinking'] ?? null,
                    betas: $params['betas'] ?? null, requestOptions: ['maxRetries' => 0],
                );
            } catch (APIStatusException $e) {
                $after = $e->response?->getHeaderLine('retry-after');
                $busy = AiRest::kind($e) === null && ($e->status === 429 || ($e->status ?? 0) >= 500);
                if ($busy && $attempt < count(self::RETRY_MS) && ($after === null || $after === '' || (float) $after <= 1.0)) {
                    usleep(self::RETRY_MS[$attempt] * 1000);

                    continue;
                }
                throw self::failure($e);
            } catch (\Throwable $e) {
                throw self::failure($e);
            }
        }
    }

    private static function failure(\Throwable $e): ModelFailure
    {
        if ($e instanceof ModelFailure) {
            return $e;
        }
        if (AiRest::failed($e)) {
            return new ModelFailure(ModelFailure::RESTING);
        }
        if ($e instanceof APIStatusException) {
            $status = $e->status ?? 0;
            $reason = match (true) {
                $status === 401 || $status === 403 || in_array($e->type, [ErrorType::AUTHENTICATION_ERROR, ErrorType::PERMISSION_ERROR, ErrorType::BILLING_ERROR], true) => ModelFailure::NOT_CONFIGURED,
                $status === 429 || $e->type === ErrorType::RATE_LIMIT_ERROR => ModelFailure::RATE_LIMITED,
                $status >= 500 || in_array($e->type, [ErrorType::OVERLOADED_ERROR, ErrorType::API_ERROR, ErrorType::TIMEOUT_ERROR], true) => ModelFailure::UNAVAILABLE,
                default => ModelFailure::PROTOCOL,
            };

            return new ModelFailure($reason);
        }
        // A dropped connection, or anything else the SDK or the transport throws: the provider may have the request.
        // One that ran out of time, anywhere in the chain of causes, is a timeout.
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof APITimeoutException || preg_match('/time[ds]? ?out/i', $cause::class.' '.$cause->getMessage()) === 1) {
                return new ModelFailure(ModelFailure::TIMEOUT);
            }
        }

        return new ModelFailure(ModelFailure::UNAVAILABLE);
    }

    /**
     * The counts to bill. When the request asked for an hour's cache ([$hour]), everything written counts as kept for an
     * hour, except what the provider says it keeps for five minutes: only the start of a stream tells the two apart.
     *
     * @param  array{input: int|null, cached: int|null, written: int|null, minutes: int|null, output: int|null}  $usage
     * @return array{input: int, cached: int, written: int, output: int, written_hour?: int}
     */
    private static function counts(array $usage, bool $hour): array
    {
        $counts = ['input' => $usage['input'] ?? 0, 'cached' => $usage['cached'] ?? 0, 'written' => $usage['written'] ?? 0, 'output' => $usage['output'] ?? 0];
        $kept = $hour ? max(0, $counts['written'] - ($usage['minutes'] ?? 0)) : 0;

        return $kept > 0 ? [...$counts, 'written_hour' => $kept] : $counts;
    }

    /**
     * Fields a later event sends replace the earlier ones (`message_delta` carries the final output count).
     *
     * @param  array{input: int|null, cached: int|null, written: int|null, minutes: int|null, output: int|null}  $usage
     * @return array{input: int|null, cached: int|null, written: int|null, minutes: int|null, output: int|null}
     */
    private static function merge(array $usage, object $later): array
    {
        return [
            'input' => $later->inputTokens ?? $usage['input'],
            'cached' => $later->cacheReadInputTokens ?? $usage['cached'],
            'written' => $later->cacheCreationInputTokens ?? $usage['written'],
            // Those of `written` the provider keeps for five minutes only, when it tells them apart. The last event of a
            // stream has no such field, and the SDK throws when one is read that an object does not have.
            'minutes' => (property_exists($later, 'cacheCreation') ? $later->cacheCreation->ephemeral5mInputTokens ?? null : null) ?? $usage['minutes'],
            'output' => $later->outputTokens ?? $usage['output'],
        ];
    }
}
