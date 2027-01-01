<?php

declare(strict_types=1);

use Anthropic\Core\Exceptions\RateLimitException;
use App\Services\Usage\Deadline;
use App\Services\Usage\PaidCall;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Sleep;

/*
 * One limit of time for everything that is done for one answer (App\Services\Usage\Deadline).
 */

beforeEach(fn () => $this->freezeTime());

it('counts down, never grows inside another one, and is gone afterwards, also after an error', function () {
    expect(Deadline::left())->toBeNull()->and(Deadline::allows(1000))->toBeTrue();
    Deadline::within(50, function (): void {
        $this->travel(10)->seconds();
        expect(Deadline::left())->toBe(40.0)->and(Deadline::allows(40))->toBeTrue()->and(Deadline::allows(41))->toBeFalse();
        Deadline::within(5, fn () => expect(Deadline::left())->toBe(5.0));
        Deadline::within(300, fn () => expect(Deadline::left())->toBe(40.0));
        $this->travel(60)->seconds();
        expect(Deadline::left())->toBe(0.0);
    });
    expect(Deadline::left())->toBeNull()
        ->and(fn () => Deadline::within(5, fn () => throw new RuntimeException('x')))->toThrow(RuntimeException::class)
        ->and(Deadline::left())->toBeNull();
});

it('does not wait for a company longer than what is left', function (?float $seconds, int $tries) {
    Sleep::fake();
    $asked = 0;
    $busy = function () use (&$asked): never {
        $asked++;
        throw RateLimitException::from(new Request('POST', 'https://api.anthropic.com'), new Response(429, ['retry-after' => '10'], '{}'));
    };
    $send = fn () => PaidCall::send($busy, 'client_ask', 'claude', 'claude-haiku-5-5', [0.1, 0.5], 1, 1);

    expect(fn () => $seconds === null ? $send() : Deadline::within($seconds, $send))->toThrow(RateLimitException::class)->and($asked)->toBe($tries);
})->with(['as before without a limit' => [null, 3], 'time enough' => [60.0, 3], 'eight seconds left' => [8.0, 1]]);
