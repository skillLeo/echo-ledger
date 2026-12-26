<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;

/**
 * A row of a table as DocumentLines writes it: "Item: Monthly care | Price SAR: 750". A model that points at "750" points at a cell,
 * and what the number means stands at the head of its column. So the gates get both: they see that it is riyals, and a head
 * that says something else ("Discount") speaks against it.
 */
final class Cell
{
    /** What stands between two cells of a row (DocumentLines::cells). */
    private const BETWEEN = ' | ';

    /** The kinds whose value a head can say something about. */
    private const VALUES = ['price', 'payment', 'quantity', 'date'];

    /** The claim with the head of its cell in its quote; as it is when it is no cell, has the head already, or could mean two cells. */
    public static function withHead(Claim $claim, ?Line $line): Claim
    {
        $quote = trim($claim->quote);
        if ($line === null || $quote === '' || ! in_array($claim->kind, self::VALUES, true) || ! str_contains($line->text, self::BETWEEN)) {
            return $claim;
        }
        $found = [];
        foreach (explode(self::BETWEEN, $line->text) as $cell) {
            // A head has no number of its own but a year in brackets, else nobody knows which of the two is meant.
            if (preg_match('/^((?:[^:\p{Nd}]|\(\p{Nd}{4}\))+: )(.+)$/u', $cell, $parts) === 1
                && preg_match('/^(.*?(?<![\p{L}\p{Nd}.,٬٫]))'.preg_quote($quote, '/').'(?![\p{L}\p{Nd}]|[.,٬٫]\p{Nd})/u', $parts[2], $upTo) === 1) {
                $found[] = $parts[1].$upTo[0];
            }
        }

        return count($found) !== 1 ? $claim : new Claim($claim->ref, $found[0], $claim->kind, $claim->status, $claim->use, $claim->topic, $claim->topicWords, $claim->yesRef, $claim->yesQuote);
    }
}
