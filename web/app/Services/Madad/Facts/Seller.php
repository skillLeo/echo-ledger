<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

/**
 * Who of the two sells. "The soil is on you" says two opposite things, by who says it, and nobody tells us who is the
 * seller: it is read from the whole source. In a call one side asks what it costs and wants it cheaper, the other one gives a
 * price. A page is the seller's when it is an offer or speaks of "the client". Where that is not clear, nobody is.
 */
final class Seller
{
    /** So many signs at the least, and so many times as many as for the other side. */
    private const CLEAR = 2;

    /** @param  list<Line>  $lines  the whole source; each line then knows whether its own side sells */
    public static function mark(array $lines): void
    {
        $seller = self::of($lines);
        foreach ($lines as $line) {
            $line->sells = $line->written ? self::isOffer($lines) : ($seller === null || $line->side === null ? null : $line->side === $seller);
        }
    }

    /** @param  list<Line>  $lines */
    private static function of(array $lines): ?string
    {
        $signs = ['me' => 0, 'them' => 0];
        foreach ($lines as $line) {
            if ($line->side === null || $line->written) {
                continue;
            }
            $signs[$line->side] += count(Nearby::free('seller_says', $line));
            $signs[$line->side === 'me' ? 'them' : 'me'] += count(Nearby::free('buyer_says', $line));
        }
        [$more, $less] = $signs['me'] >= $signs['them'] ? ['me', 'them'] : ['them', 'me'];

        return $signs[$more] >= self::CLEAR && $signs[$more] >= self::CLEAR * $signs[$less] ? $more : null;
    }

    /**
     * @param  list<Line>  $lines
     * @return true|null never false: a page that is no offer can be a contract, written by nobody of the two
     */
    private static function isOffer(array $lines): ?bool
    {
        $has = static fn (string $list): bool => array_filter($lines, static fn (Line $line): bool => $line->written && Words::has($list, $line->text, $line->lang())) !== [];

        return $has('seller_paper') && ! $has('buyer_paper') ? true : null;
    }
}
