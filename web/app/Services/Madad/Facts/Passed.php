<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

/** What the gates let through of one source, and how many they threw away, by reason. */
final readonly class Passed
{
    /**
     * @param  list<Found>  $facts
     * @param  array<string, int>  $dropped  Refusal => how many; counts only
     */
    public function __construct(public array $facts, public array $dropped) {}
}
