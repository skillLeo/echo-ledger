<?php

declare(strict_types=1);

namespace App\Services\Madad\Checking;

use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use RuntimeException;

/** A press on "Check" that changed nothing. [$word] is the sentence for it in views/madad/check/words.php, [$field] where it belongs, [$status] what a script gets. */
final class CannotCheck extends RuntimeException
{
    public function __construct(public readonly string $word, public readonly ?string $field = null, public readonly int $status = 422)
    {
        parent::__construct($word);
    }

    /** What the rules of a page refused, as a sentence. */
    public static function by(Refused $refused): self
    {
        return new self(match ($refused->reason) {
            Reason::PartsAreMore => 'parts_more',
            Reason::PriceIsNeeded, Reason::BadValue, Reason::UnknownLine => 'price_needed',
            Reason::WordsDiffer => 'only_words',
            Reason::TooMuch, Reason::TooBig => 'long',
            Reason::EmptyPage => 'empty',
            Reason::BadText, Reason::BadLine => 'no_words',
            default => 'not_now',
        });
    }
}
