<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\QuoteGate;
use App\Services\Madad\Facts\Span;
use App\Services\Madad\KeyFacts\KeyFacts;

/**
 * What a model points at in a paper, before the gates look at it.
 *
 * A row of a table as DocumentLines writes it: "Item: Monthly care | Price SAR: 750". A model that points at "750" points at a cell,
 * and what the number means stands at the head of its column. So the gates get both: they see that it is riyals, and a head
 * that says something else ("Discount") speaks against it.
 */
final class Cell
{
    /** What stands between two cells of a row (DocumentLines::cells). */
    private const BETWEEN = ' | ';

    /** The most letters of a row that is kept as one rule. */
    private const ROW = 300;

    /** The kinds whose value a head can say something about. */
    private const VALUES = ['price', 'payment', 'quantity', 'date'];

    /**
     * "30 percent more", "10% on the whole order": a share of a price is no price, and the gates throw it away as one. On a paper it is a rule
     * of the deal, so it is kept as its words, a row of a table with all of them: "Work: Rush job | Price: 30 percent more". A
     * price beside it in the same words stays a price.
     */
    public static function asRule(Claim $claim, ?Line $line): Claim
    {
        if ($claim->kind !== 'price' || $line === null || ! $line->written || ! QuoteGate::find($line, $claim->quote) instanceof Span) {
            return $claim;
        }
        $kinds = array_column(KeyFacts::read($claim->quote, $line->lang()), 'kind');
        $isShare = in_array('percent', $kinds, true) && array_diff($kinds, ['percent', 'not', 'per']) === [];

        return ! $isShare ? $claim : new Claim($claim->ref, str_contains($line->text, self::BETWEEN) && mb_strlen($line->text) <= self::ROW ? $line->text : $claim->quote, 'condition', $claim->status, $claim->use,
            $claim->topic, $claim->topicWords, $claim->yesRef, $claim->yesQuote);
    }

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
