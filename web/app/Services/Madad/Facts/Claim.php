<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

/**
 * One fact a model says it saw in a source. It only points: at a line, at words of it, at what they are about. No value,
 * date, minute, page or file name of its own is read from it, and nothing of it is kept that the gates did not find in
 * our own text.
 */
final readonly class Claim
{
    /**
     * @param  string  $ref  the line it points to
     * @param  string  $quote  the words it says stand there: looked for, never stored
     * @param  string  $kind  what it is about: one of the kinds of a fact
     * @param  string  $status  said | offered; a deal is never claimed, it needs the other side's words ([$yesRef])
     * @param  string  $use  now | past | example | other_person | not_this
     * @param  string|null  $topic  the topic's key in this answer
     * @param  list<string>  $topicWords  what the source calls it
     * @param  string|null  $yesRef  the line where the other side says yes to it
     * @param  string|null  $yesQuote  the words of that yes
     */
    public function __construct(
        public string $ref,
        public string $quote,
        public string $kind,
        public string $status = 'said',
        public string $use = 'now',
        public ?string $topic = null,
        public array $topicWords = [],
        public ?string $yesRef = null,
        public ?string $yesQuote = null,
    ) {}
}
