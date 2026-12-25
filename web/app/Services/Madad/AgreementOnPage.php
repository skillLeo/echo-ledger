<?php

declare(strict_types=1);

namespace App\Services\Madad;

use Closure;

/**
 * All that the client's page may hold of an agreement: what its newest sent version shows in each language, the
 * fingerprint of that text, and one answer to it. The page is open to whoever has the link, so the door to a project's
 * facts gives it this and never opens for it: no fact, no topic, no line of the call, no rule and no other agreement can
 * be reached from here.
 *
 * @phpstan-type Shown array<string, array{from: string, when: string, points: list<array{0: string, 1: string}>}>
 */
final readonly class AgreementOnPage
{
    /**
     * @param  string  $id  of this version
     * @param  Shown  $shown  by language, in the order of the card
     * @param  string  $fingerprint  the button sends it back: the text this page showed
     * @param  string|null  $answer  yes | different: the last thing that was said to this version
     * @param  Closure(string, string, ?string): bool  $save
     */
    public function __construct(
        public string $id,
        public int $version,
        public array $shown,
        public string $fingerprint,
        public ?string $answer,
        private Closure $save,
    ) {}

    /**
     * The client's answer: "yes", or "different" with their own words. [$fingerprint] is the one that came back with the
     * button. False, and nothing is written, when it is not the text that stands there now: nobody says yes to words they
     * did not see. The first yes is kept with its time, whatever is said after it.
     */
    public function answer(string $fingerprint, string $answer, ?string $words = null): bool
    {
        return ($this->save)($fingerprint, $answer, $words);
    }
}
