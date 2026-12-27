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
 * @phpstan-type Marked array{id: string, kind: string, about: string, old: string, new: string, name?: string}
 * @phpstan-type Sentences array{accept: string, keep: string, offer: string}
 * @phpstan-type Chosen array{how: string, says: string, typed: string}
 */
final class FairAnswer
{
    /**
     * The sentence for each answer to [$mark]. In the one for an offer stands ":new", which is known only when it was typed. It says
     * the `name` of the line: "First payment, 50%" is no name any more when the percent is what changes.
     *
     * @param  Marked  $mark  in the language [$lang]
     * @return Sentences
     */
    public static function sentences(array $mark, string $lang): array
    {
        $kind = in_array($mark['kind'], ['add', 'remove'], true) ? $mark['kind'] : 'change';
        $what = static fn (string $says): string => implode(': ', array_filter([$mark['about'], $says]));
        $say = static fn (string $key, array $with = []): string => AnswerWords::say($lang, $key, array_map(static fn (string $value): string => "\u{2068}".$value."\u{2069}", $with));

        return [
            'accept' => $say('fair_accept_'.$kind, ['what' => $what($kind === 'remove' ? $mark['old'] : $mark['new'])]),
            'keep' => $say('fair_keep_'.$kind, ['what' => $what($kind === 'add' ? $mark['new'] : $mark['old'])]),
            'offer' => implode('', [($name = $mark['name'] ?? $mark['about']) === '' ? '' : "\u{2068}".$name."\u{2069}: ", $say('fair_offer')]),
        ];
    }

    /**
     * [$note] as it is saved, so that no sentence of the app says something else than what was chosen last.
     *
     * A text that fits is never touched. One that is made of nothing but sentences of the app is written again from the last choice,
     * and what the owner took out of it stays out. In a text with words of their own nothing is changed behind their back: when one of
     * these sentences does not fit, the answer is null, and it is not sent.
     *
     * @param  array<string, Sentences>  $sentences  by the id of the change
     * @param  array<string, Chosen>  $now  what was chosen: `says` is its sentence, `typed` the same with the offer as it was typed
     */
    public static function follow(string $note, array $sentences, array $now, int $letters): ?string
    {
        [$found, $rest] = self::parts($note, $sentences);
        $right = array_merge(array_column($now, 'says'), array_column($now, 'typed'));
        if (array_all($found, static fn (array $part): bool => in_array($part['text'], $right, true))) {
            return $note;
        }
        if (trim($rest) !== '') {
            return null;
        }
        // Two lines can have one sentence. Each place is for one of them: the one it is right for, then one with this answer, then any.
        $ids = [];
        foreach ([static fn (array $part, string $id): bool => in_array($part['text'], [$now[$id]['says'], $now[$id]['typed']], true), static fn (array $part, string $id): bool => $part['of'][$id] === $now[$id]['how'], static fn (): bool => true] as $isFor) {
            foreach ($found as $at => $part) {
                $id = array_find(array_keys($part['of']), static fn (string $id): bool => ! in_array($id, $ids, true) && $isFor($part, $id));
                if ($id !== null) {
                    $ids[] = $id;
                    unset($found[$at]);
                }
            }
        }
        $text = '';
        foreach (['keep', 'offer', 'accept'] as $how) {
            foreach ($now as $id => $chosen) {
                $next = trim($text.' '.$chosen['says']);
                $text = $chosen['how'] === $how && in_array($id, $ids, true) && mb_strlen($next) <= $letters ? $next : $text;
            }
        }

        return $text;
    }

    /**
     * The sentences of the app in [$note], from its start to its end and none inside another one, and what is left of it.
     *
     * @param  array<string, Sentences>  $sentences
     * @return array{0: list<array{text: string, of: array<string, string>}>, 1: string} `of`: the answer it is, by the id of the change
     */
    private static function parts(string $note, array $sentences): array
    {
        [$found, $rest, $at] = [[], '', 0];
        while (true) {
            $next = null;
            foreach ($sentences as $id => $says) {
                foreach ($says as $how => $sentence) {
                    $place = self::place($sentence, $how === 'offer', $note, $at);
                    if ($place === null || ($next !== null && ($place[0] > $next[0] || ($place[0] === $next[0] && $place[1] < $next[1])))) {
                        continue;
                    }
                    // The first one, and of two that begin together the longer one: a short sentence can stand in one with a name.
                    $next = $next !== null && [$next[0], $next[1]] === $place ? [...$place, [...$next[2], $id => $how]] : [...$place, [$id => $how]];
                }
            }
            if ($next === null) {
                return [$found, $rest.substr($note, $at)];
            }
            [$start, $length, $of] = $next;
            $rest .= substr($note, $at, $start - $at);
            $found[] = ['text' => substr($note, $start, $length), 'of' => $of];
            $at = $start + $length;
        }
    }

    /** @return array{0: int, 1: int}|null where [$sentence] stands in [$note] from [$at] on, and how long it is there; an offer with any value */
    private static function place(string $sentence, bool $isOffer, string $note, int $at): ?array
    {
        $gap = $isOffer ? strrpos($sentence, ':new') : false;
        if ($gap === false) {
            $start = strpos($note, $sentence, $at);

            return $start === false ? null : [$start, strlen($sentence)];
        }
        [$before, $after] = [substr($sentence, 0, $gap)."\u{2068}", "\u{2069}".substr($sentence, $gap + 4)];
        while (($start = strpos($note, $before, $at)) !== false) {
            $end = strpos($note, "\u{2069}", $start + strlen($before));
            if ($end !== false && substr($note, $end, strlen($after)) === $after) {
                return [$start, $end + strlen($after) - $start];
            }
            $at = $start + 1;
        }

        return null;
    }
}
