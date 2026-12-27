<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\ErrorType;
use Anthropic\Lib\Streaming\MessageAccumulator;
use App\Services\Assist\Http\Ai\Deadline;
use App\Services\Assist\Http\Ai\TimedTransport;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\CredentialVault;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CompanyRoom;
use App\Services\Usage\AiResting;
use App\Services\Usage\PaidCall;
use App\Services\Usage\UnusableAnswer;
use Closure;
use GuzzleHttp\Client as Http;
use Throwable;

/**
 * Asks Claude what stands in a part of a call or a paper. The answer is streamed: it takes minutes, and a request that says
 * nothing for so long is cut on the way. Only an answer that ended by itself counts. Everything else ends as one fixed word
 * (NotRead), after what it cost is booked; an error can hold a line of the call, so its text goes nowhere. After a refusal no
 * other model is asked: only the models of config madad.MA-14a get the words of a call.
 *
 * @phpstan-import-type Worst from FactModel
 */
final class ClaudeFactModel implements FactModel
{
    /** The most tokens of an answer, with what the model thinks before it: more than it can write in the time. */
    private const int ROOM = 24_000;

    /** The longest an answer may take, whatever Admin says: the job ends after ReadForFactsJob::SECONDS, and PaperReader looks at the pages before. */
    private const float SECONDS = 290.0;

    /** A connection that is silent for so long is gone: while the model thinks, it says at least that it is still there. */
    private const float SILENCE = 45.0;

    /** @param  Http|null  $http  replaces the real connection (tests send no request) */
    public function __construct(private readonly CredentialVault $vault, private readonly AiSteps $steps, private readonly ?Http $http = null) {}

    public function version(): string
    {
        return FactPrompt::VERSION;
    }

    public function read(string $source, array $lines, array $topics, Closure $pay): Claims
    {
        $prompt = new FactPrompt($source, $lines, $topics);
        $data = $prompt->data();
        $model = $this->steps->row(Paying::STEP)['models'][0] ?? throw new NotRead('key', later: true, asked: false);
        $worst = ['input_tokens' => PaidCall::tokensOf(FactPrompt::INSTRUCTION, $data, (string) json_encode(FactPrompt::schema())), 'output_tokens' => self::ROOM, 'model' => $model];
        try {
            $answer = $pay($worst, fn (int $ms): array => $this->ask($data, $worst, min(self::SECONDS, $ms / 1000)))['answer'];
        } catch (UnusableAnswer $e) {
            throw new NotRead($e->getMessage(), later: $e->getMessage() === 'busy');
        } catch (AnthropicException $e) {
            throw self::turnedAway($e);
        }

        return $prompt->claims($answer);
    }

    /**
     * @param  Worst  $worst
     * @return array{answer: array<array-key, mixed>, input_tokens: int, output_tokens: int, model: string}
     *
     * @throws UnusableAnswer whose message is the fixed word
     */
    private function ask(string $data, array $worst, float $seconds): array
    {
        $key = $this->vault->get('anthropic', 'api_key');
        if ($key === null || $key === '') {
            throw new NotRead('key', later: true, asked: false);
        }
        $end = microtime(true) + $seconds;
        $deadline = new Deadline(self::SILENCE, self::SILENCE);
        $stream = PaidCall::send(function () use ($key, $data, $worst, $end, &$deadline) {
            $deadline = new Deadline(self::SILENCE, self::SILENCE, $end - microtime(true));

            return $this->client($key, $deadline)->beta->messages->createStream(
                maxTokens: $worst['output_tokens'],
                messages: [['role' => 'user', 'content' => $data]],
                model: $worst['model'],
                outputConfig: ['effort' => 'high', 'format' => ['type' => 'json_schema', 'schema' => FactPrompt::schema()]],
                system: [['type' => 'text', 'text' => FactPrompt::INSTRUCTION]],
            );
        }, Paying::STEP, 'claude', $worst['model'], ClaudeClientAi::price($worst['model'], $worst['input_tokens']), $worst['input_tokens'], $worst['output_tokens']);
        $whole = MessageAccumulator::forBetaMessages();
        try {
            foreach ($stream as $event) {
                $deadline->working(); // From its first sign on only silence counts, and the end.
                $whole->accumulate($event);
            }
        } catch (Throwable) {
            // What is not whole counts for nothing.
        } finally {
            $stream->close();
        }
        if (! $whole->isComplete()) {
            // It is paid, and nobody says how much of it was written.
            throw new UnusableAnswer(microtime(true) >= $end ? 'time' : 'busy', $worst);
        }
        $message = $whole->message();
        $usage = ['model' => $worst['model']] + UnusableAnswer::usageOf($message);
        $answer = json_decode(implode('', array_map(static fn ($block): string => ($block->type ?? null) === 'text' ? $block->text : '', $message->content)), true);
        $why = match (true) {
            $message->stopReason === 'refusal' => 'refused',
            $message->stopReason !== 'end_turn' => 'cut',
            ! is_array($answer) => 'shape',
            default => null,
        };
        if ($why !== null) {
            throw new UnusableAnswer($why, $usage);
        }

        return ['answer' => $answer, ...$usage];
    }

    /** No answer began. */
    private static function turnedAway(AnthropicException $e): NotRead
    {
        // AiResting: the company takes nothing of our account for now, so it is no better than without a key.
        $isOurs = $e instanceof AiResting || $e instanceof APIStatusException && (in_array($e->status, [401, 402, 403], true) || in_array($e->type, [ErrorType::AUTHENTICATION_ERROR, ErrorType::PERMISSION_ERROR, ErrorType::BILLING_ERROR], true));

        return match (true) {
            // Nobody has looked at the question, so it was no try.
            $isOurs => new NotRead('key', later: true, asked: false),
            PaidCall::unworked($e) => new NotRead('busy', later: true, asked: false),
            $e instanceof APIConnectionException, $e instanceof APIStatusException && $e->status >= 500 => new NotRead('busy', later: true),
            default => new NotRead('refused'),
        };
    }

    private function client(string $key, Deadline $deadline): Client
    {
        $transport = new TimedTransport($deadline, $this->http);

        return new Client(apiKey: $key, requestOptions: ['transporter' => $transport, 'streamingTransporter' => $transport, 'maxRetries' => 0, 'middleware' => [CompanyRoom::listener()]]);
    }
}
