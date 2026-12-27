<?php

declare(strict_types=1);

namespace App\Services\Madad\Signing;

/** One signature as it was kept, after it was checked against the press in the page's chain (Signatures). */
final readonly class Signature
{
    /**
     * @param  string  $how  one of Signatures::HOW
     * @param  string|null  $to  where the code went, with most of its letters covered
     */
    public function __construct(
        public string $person,
        public string $name,
        public int $version,
        public int $at,
        public Handwriting $hand,
        public string $how,
        public ?string $to,
        public ?string $ip,
        public string $agreement,
    ) {}
}
