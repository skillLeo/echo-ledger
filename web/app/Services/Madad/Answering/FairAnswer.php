<?php

declare(strict_types=1);

namespace App\Services\Madad\Answering;

/**
 * A fair answer to changes that were asked for: one fixed sentence for each, with what stands on the page and nothing else. No
 * model writes a word of it. The owner reads it, changes it or leaves it out before it goes, in the language of the other side.
 *
 * It never says that something was said in the call. Code finds a number there and does not know what it was about, nor whether
 * somebody said "not": only the owner can write that.
 *
 * @phpstan-type Marked array{id: string, kind: string, about: string, old: string, new: string}
 */
final class FairAnswer
{
    /**
     * The sentence for each answer to [$mark]. In the one for an offer stands ":new", which is known only when it was typed.
     *
     * @param  Marked  $mark  in the language [$lang]
     * @return array{accept: string, keep: string, offer: string}
     */
    public static function sentences(array $mark, string $lang): array
    {
        $kind = in_array($mark['kind'], ['add', 'remove'], true) ? $mark['kind'] : 'change';
        $what = static fn (string $says): string => implode(': ', array_filter([$mark['about'], $says]));
        $say = static fn (string $key, array $with = []): string => AnswerWords::say($lang, $key, array_map(static fn (string $value): string => "\u{2068}".$value."\u{2069}", $with));

        return [
            'accept' => $say('fair_accept_'.$kind, ['what' => $what($kind === 'remove' ? $mark['old'] : $mark['new'])]),
            'keep' => $say('fair_keep_'.$kind, ['what' => $what($kind === 'add' ? $mark['new'] : $mark['old'])]),
            'offer' => implode('', [$mark['about'] === '' ? '' : "\u{2068}".$mark['about']."\u{2069}: ", $say('fair_offer')]),
        ];
    }
}
