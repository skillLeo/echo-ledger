<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\PageWords;

/**
 * What the question after a call shows first, and why. Counted by code from what was said. The owner can press another button.
 *
 * keep: "Keep it for me" · none: no question · confirm: "Summary to confirm" · agreement: "Agreement to sign" · look: no button is
 * marked, and the owner ticks every line.
 *
 * @phpstan-type Spoken array{side: string|null, lang: string, text: string}
 * @phpstan-type Call array{lines?: list<Spoken>, price?: array{0: int, 1: string}|null, date?: bool, task?: bool, private?: bool, about?: string|null, office?: bool, country?: string|null}
 */
final class WhatNow
{
    /** Subjects that nobody sends on: the page stays with its owner. */
    public const PRIVATE_SUBJECTS = ['health', 'a court case', 'bank codes', 'a family matter'];

    /** The answer for a call about one of them (PrivateSubject), or that nobody can read. */
    public const PRIVATE_SUBJECT = ['keep', 'private subject'];

    /**
     * @param  Call  $call
     * @return array{0: 'keep'|'none'|'confirm'|'agreement'|'look', 1: string}
     */
    public static function for(array $call): array
    {
        $lines = $call['lines'] ?? [];
        $sides = array_column($lines, 'side');
        $price = $call['price'] ?? null;
        $big = PageWords::table()['big_amount'][$call['country'] ?? ''] ?? null;

        return match (true) {
            ($call['private'] ?? false) === true => ['keep', 'private call'],
            in_array($call['about'] ?? null, [...self::PRIVATE_SUBJECTS, PrivateSubject::UNREAD], true) => self::PRIVATE_SUBJECT,
            $price === null && ! ($call['date'] ?? false) && ! ($call['task'] ?? false) => ['none', 'no price, date or task'],
            $lines !== [] && ! (in_array('me', $sides, true) && in_array('them', $sides, true)) => ['look', 'only one side was recorded'],
            ($call['office'] ?? false) || self::office($lines) !== null => ['confirm', 'needs an official office to sign'],
            array_any($lines, self::wantsToSign(...)) => ['agreement', 'you talked about signing'],
            is_array($big) && $price !== null && $price[1] === $big['unit'] && $price[0] >= $big['from'] * 10 ** PageMoney::places($big['unit']) => ['agreement', 'big amount'],
            default => ['confirm', $price !== null || ($call['date'] ?? false) ? 'price or date' : 'a task'],
        };
    }

    /**
     * House, land, family, a will, power of attorney, cheques: nobody is ever offered to sign these here.
     *
     * @param  list<Spoken>  $lines
     */
    public static function office(array $lines): ?string
    {
        foreach (array_filter(PageWords::table()['official_office'], is_array(...)) as $subject => $words) {
            foreach ($lines as $line) {
                $lang = Said::language($line['text'], $line['lang']);
                if (Said::hasOf("office {$subject}", $words, $line['text'], $lang)) {
                    return $subject;
                }
            }
        }

        return null;
    }

    /** @param  Spoken  $line */
    private static function wantsToSign(array $line): bool
    {
        $lang = Said::language($line['text'], $line['lang']);

        return Said::has('wants_to_sign', $line['text'], $lang) && ! Said::isNot($line['text'], $lang);
    }
}
