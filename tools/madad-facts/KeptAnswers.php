<?php

declare(strict_types=1);

use App\Services\ClientAi\ClaudeClientAi;
use GuzzleHttp\Client as Http;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** No question goes out any more; the message says why, and never holds a word of a call or a key. */
final class NoMoreQuestions extends RuntimeException {}

/**
 * The line between the product's own ClaudeFactModel (and whatever else of it asks Claude) and the company, for measuring: every answer is kept as it came, byte by
 * byte, and the same question gets the kept one. So a question is paid once, whatever is read with it later.
 *
 * What a question can cost at most is written down before it goes out, and counts until its answer is there. When the next one
 * could go over the highest cost, nothing goes out any more. A question whose answer never came counts with the most it can have
 * cost, and it is not asked again by itself.
 */
final class KeptAnswers
{
    /** What the product is given as its key. The real one is put in its place on the way out, and stands nowhere else. */
    public const NO_KEY = 'no-key-of-anybody';

    /** The product waits no longer than this for an answer (ClaudeFactModel). */
    private const SECONDS = 290;

    private const TRIES = 6;

    /** The most tokens of a picture; the product counts 3,136 for one (PageQuestion). */
    private const PICTURE = 4800;

    /** The call that is read now, for the name of its file. */
    public string $call = '';

    /** Why the call that is read now got no answer; null: it got one. */
    public ?string $why = null;

    /** Questions that went out in this run. */
    public int $asked = 0;

    /** Why nothing goes out any more; the product gives every error one fixed word, so it is kept here. */
    public ?string $stopped = null;

    /** Where the answer to the last question is kept. */
    private string $file = '';

    /** @var resource */
    private $lock;

    /**
     * @param  string|null  $key  without one nothing goes out
     * @param  float  $most  US$ for everything in the folder, the answers of earlier runs too
     * @param  int|null  $room  the most tokens an answer may have, when that is less than the product allows
     * @param  list<string>  $again  calls whose question may go out once more although no whole answer came to it
     * @param  (Closure(RequestInterface, array<string, mixed>): ResponseInterface)|null  $send  the real connection when null
     * @param  (Closure(int): void)|null  $sleep
     */
    public function __construct(private readonly string $folder, private readonly ?string $key, private readonly float $most, private readonly ?int $room = null, private readonly array $again = [],
        private ?Closure $send = null, private ?Closure $sleep = null)
    {
        is_dir($folder) || mkdir($folder, 0o700, true);
        $this->lock = fopen("{$folder}/.lock", 'c') ?: throw new NoMoreQuestions('The folder of the answers cannot be written.');
        // Two at once would each see only half of what was spent.
        flock($this->lock, LOCK_EX | LOCK_NB) || throw new NoMoreQuestions('Another run uses this folder.');
        $this->send ??= static fn (RequestInterface $request, array $options): ResponseInterface => (new Http)->send($request, $options);
        $this->sleep ??= static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /** Another run may use the folder now. */
    public function close(): void
    {
        fclose($this->lock);
    }

    /**
     * The answer came whole, and still the product had given up: it waits 45 seconds for the first word, and here an answer is handed on only when all of it is
     * there. That is no fault of the product, so the call is read once more, from the kept answer.
     */
    public function isOnlyLate(?string $why): bool
    {
        return $why === 'busy' && $this->why === null && $this->file !== '' && self::read($this->file)['whole'];
    }

    /** How long the answer to the last question took, in seconds. */
    public function seconds(): float
    {
        return (float) self::read($this->file)['seconds'];
    }

    /** What stands in the folder: how many questions, how many without a whole answer, and US$. */
    public function sum(): array
    {
        $kept = array_map(self::read(...), glob("{$this->folder}/*.json") ?: []);

        return ['questions' => count($kept), 'not_whole' => count(array_filter($kept, static fn (array $one): bool => ! $one['whole'])), 'usd' => array_sum(array_column($kept, 'usd')),
            'in' => array_sum(array_column($kept, 'in')), 'out' => array_sum(array_column($kept, 'out')), 'seconds' => array_sum(array_column($kept, 'seconds'))];
    }

    /** As a handler of Guzzle. @param  array<string, mixed>  $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $question = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $room = min($question['max_tokens'], $this->room ?? PHP_INT_MAX);
        // How much room an answer has is no part of the question: the model does not see it.
        $name = hash('sha256', (string) json_encode(array_diff_key($question, ['max_tokens' => 0]), JSON_THROW_ON_ERROR));
        $file = $this->file = "{$this->folder}/{$this->call}-".substr($name, 0, 12).'.json';
        $kept = is_file($file) ? self::read($file) : null;
        if ($kept !== null && ($kept['whole'] || $this->key === null || ! in_array($this->call, $this->again, true))) {
            $this->why = $kept['whole'] ? null : 'its answer never came whole';

            // An answer that was cut off on the way is played as it was: the product takes nothing from it either.
            return self::reply($question, $kept['answer']);
        }
        $this->why = 'not asked yet';
        if ($this->key === null || $this->stopped !== null) {
            throw new NoMoreQuestions($this->stopped ?? 'There is no key.');
        }
        $body = (string) json_encode([...$question, 'max_tokens' => $room], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // Rather too many tokens: half of the bytes (a third was too few for 4 of 11 papers), and what the company adds to a question with a
        // fixed form. A picture is no letters.
        $most = (int) (strlen(preg_replace('/"data":"[^"]++"/', '', $body, count: $pictures) ?? $body) / 2) + $pictures * self::PICTURE + 500;
        [$in, $out] = ClaudeClientAi::price($question['model'], $most);
        $worst = ($most * $in + $room * $out) / 1e6;
        $before = $kept['usd'] ?? 0.0;
        $spent = $this->sum()['usd'];
        $spent + $worst <= $this->most || throw $this->stop(sprintf('The highest cost is near: US$%.4f of %.2f are spent, and the next question can cost %.4f.', $spent, $this->most, $worst));
        $save = static function (array $now) use ($file, $question, $before, $worst): void {
            $row = ['question' => $question, 'whole' => false, 'answer' => '', 'in' => 0, 'out' => 0, 'seconds' => 0.0, 'at' => gmdate('c'), ...$now];
            file_put_contents("{$file}.new", json_encode([...$row, 'usd' => $before + ($now['usd'] ?? $worst)], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            rename("{$file}.new", $file);
        };
        $undo = function () use ($file, $kept): void {
            $this->why = 'not asked yet';
            $kept === null ? unlink($file) : file_put_contents($file, json_encode($kept, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        };
        $save([]);
        $this->why = 'its answer never came whole';
        $request = $request->withBody(Utils::streamFor($body))->withoutHeader('Content-Length');
        foreach ($request->getHeaders() as $header => $values) {
            $request = str_contains(implode('', $values), self::NO_KEY) ? $request->withHeader($header, str_replace(self::NO_KEY, $this->key, $values)) : $request;
        }
        $at = microtime(true);
        $answer = $this->answer($request, $undo, $at, self::isStream($question));
        $usage = self::usage($answer);
        $whole = self::isStream($question) ? str_contains($answer, 'event: message_stop') : isset(json_decode($answer, true)['stop_reason']);
        // What was read and written stands in the answer itself. Of one that is not whole nobody knows it.
        $save(['whole' => $whole, 'answer' => $answer, ...$usage, 'seconds' => round(microtime(true) - $at, 1), ...($whole ? ['usd' => ($usage['in'] * $in + $usage['out'] * $out) / 1e6] : [])]);
        $this->why = $whole ? null : 'its answer never came whole';

        return self::reply($question, $answer);
    }

    /** Whether the answer comes word by word, or all of it at the end. @param  array<string, mixed>  $question */
    private static function isStream(array $question): bool
    {
        return ($question['stream'] ?? false) === true;
    }

    /** @param  array<string, mixed>  $question */
    private static function reply(array $question, string $answer): PromiseInterface
    {
        return Create::promiseFor(new Response(200, ['Content-Type' => self::isStream($question) ? 'text/event-stream' : 'application/json'], $answer));
    }

    /** After this no question goes out in this run. */
    private function stop(string $why): NoMoreQuestions
    {
        return new NoMoreQuestions($this->stopped = $why);
    }

    /** What the company sends, to the end or as far as it came. An answer that says no costs nothing. */
    private function answer(RequestInterface $request, Closure $undo, float &$at, bool $isStream): string
    {
        // Of an answer that comes all at once the line is silent until it is there.
        $silent = $isStream ? ['read_timeout' => 60] : ['timeout' => self::SECONDS, 'read_timeout' => self::SECONDS];
        for ($try = 1; ; $try++) {
            $at = microtime(true);
            try {
                $reply = ($this->send)($request, ['stream' => true, 'http_errors' => false, 'allow_redirects' => false, 'connect_timeout' => 10, ...$silent]);
            } catch (ConnectException) {
                // It never left (with `stream` Guzzle says this only then). The text of the error can hold the request, and that one holds the key.
                $undo();
                throw $this->stop('The company cannot be reached.');
            } catch (Throwable) {
                throw $this->stop('The line broke while a question was on its way. It counts with the most it can have cost.');
            }
            $this->asked += $try === 1 ? 1 : 0;
            $code = $reply->getStatusCode();
            if ($code === 200) {
                break;
            }
            $error = json_decode((string) $reply->getBody(), true)['error'] ?? [];
            $type = is_string($error['type'] ?? null) ? (string) preg_replace('/\W+/', ' ', $error['type']) : 'no word why';
            if (in_array($code, [401, 402, 403], true) || $type === 'billing_error' || str_contains((string) ($error['message'] ?? ''), 'credit')) {
                $undo();
                throw $this->stop("STOP ALL TESTS: the key or its credit is refused ({$code}, {$type}).");
            }
            if (in_array($code, [429, 529], true) && $try < self::TRIES) {
                ($this->sleep)(min(120, max(5 * $try, (int) $reply->getHeaderLine('retry-after'))));

                continue;
            }
            // Of an error of its own nobody knows whether it was worked on: then the most it can cost stays in the books.
            $code >= 500 && $code !== 529 ?: $undo();
            throw $this->stop("The company says {$code} ({$type}).");
        }
        $answer = '';
        try {
            for ($body = $reply->getBody(); ! $body->eof() && microtime(true) - $at < self::SECONDS;) {
                $answer .= $body->read(8192);
            }
        } catch (Throwable) {
            // As far as it came.
        }

        return $answer;
    }

    /** @return array{in: int, out: int} the tokens as the company counted them */
    private static function usage(string $answer): array
    {
        [$in, $out] = [0, 0];
        preg_match_all('/^data: (.+)$/m', $answer, $events);
        foreach ($events[1] === [] ? [$answer] : $events[1] as $event) {
            $event = json_decode($event, true);
            $usage = $event['message']['usage'] ?? $event['usage'] ?? [];
            $in = max($in, ($usage['input_tokens'] ?? 0) + ($usage['cache_read_input_tokens'] ?? 0) + ($usage['cache_creation_input_tokens'] ?? 0));
            $out = max($out, $usage['output_tokens'] ?? 0);
        }

        return ['in' => $in, 'out' => $out];
    }

    /** The last answer in its fixed form, for a list of what was claimed; null when there is none. */
    public function said(): ?array
    {
        preg_match_all('/^data: (.+)$/m', self::read($this->file)['answer'], $events);
        $said = json_decode(implode('', array_map(static fn (string $event): string => (string) (json_decode($event, true)['delta']['text'] ?? ''), $events[1])), true);

        return is_array($said) ? $said : null;
    }

    /** @return array<string, mixed> */
    private static function read(string $file): array
    {
        return json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    }
}
