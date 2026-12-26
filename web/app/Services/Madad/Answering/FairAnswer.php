<?php

declare(strict_types=1);

namespace App\Services\Madad\Answering;

/**
 * A fair answer to changes that were asked for: one fixed sentence for each, with what stands on the page and nothing else. No
 * model writes a word of it. The owner reads it, changes it or leaves it out before it goes, in the language of the other side.
 *
 * @phpstan-type Marked array{id: string, kind: string, about: string, old: string, new: string}
 */
final class FairAnswer
{
    /** What needs a reason stands first, and what is accepted goes first when there is no room for all of it. */
    private const ORDER = ['keep', 'offer', 'accept'];

    /**
     * The sentence for each answer to [$mark]. In the one for an offer stands ":new", which is known only when it was typed.
     *
     * @param  Marked  $mark  in the language [$lang]
     * @param  bool  $wasSaid  the call has the old value, clearly, and not the new one
     * @return array{accept: string, keep: string, offer: string}
     */
    public static function sentences(array $mark, bool $wasSaid, string $lang): array
    {
        $kind = in_array($mark['kind'], ['add', 'remove'], true) ? $mark['kind'] : 'change';
        $what = static fn (string $says): string => implode(': ', array_filter([$mark['about'], $says]));
        $say = static fn (string $key, array $with = []): string => AnswerWords::say($lang, $key, array_map(static fn (string $value): string => "\u{2068}".$value."\u{2069}", $with));

        return [
            'accept' => $say('fair_accept_'.$kind, ['what' => $what($kind === 'remove' ? $mark['old'] : $mark['new'])]),
            'keep' => $say('fair_keep_'.$kind.($kind === 'change' && $wasSaid ? '_said' : ''), ['what' => $what($kind === 'add' ? $mark['new'] : $mark['old'])]),
            'offer' => implode('', [$mark['about'] === '' ? '' : "\u{2068}".$mark['about']."\u{2069}: ", $say('fair_offer')]),
        ];
    }

    /**
     * The whole answer: the sentences that fit into what an answer may have.
     *
     * @param  array<string, array{accept: string, keep: string, offer: string}>  $sentences  by the id of the change
     * @param  array<string, string>  $chosen  'accept', 'keep' or 'offer', by the id of the change
     * @param  array<string, string>  $offers  what is offered, as it is written, by the id of the change
     */
    public static function text(array $sentences, array $chosen, array $offers, int $letters): string
    {
        $text = '';
        foreach (self::ORDER as $how) {
            foreach (array_keys($chosen, $how, true) as $id) {
                $one = str_replace(':new', "\u{2068}".($offers[$id] ?? '')."\u{2069}", $sentences[$id][$how] ?? '');
                if ($one !== '' && mb_strlen($text.' '.$one) <= $letters) {
                    $text = ltrim($text.' '.$one);
                }
            }
        }

        return $text;
    }
}
