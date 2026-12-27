<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Text;

/**
 * "غير مجاني", "non-free", "far from included", "مفت تھوڑی ہے": words that say the contrary of what stands beside them and are no
 * "not" for the readers of numbers. Arabic says "other than" with the same word: "كل شي غير التوصيل مجاني". And a "not" that a pause
 * cuts off from its word: "it is not, um, free".
 */
final class UnWords
{
    /** It stands right in front of the words, and nothing between. */
    public const RIGHT = 'right';

    /** It is there, and nobody can tell what it is for. */
    public const OPEN = 'open';

    /** What a person says while they look for the word. */
    private const PAUSE = ['filler', 'harmless', 'take_back'];

    /** "غير هذا", "غير اللي قلته" points at another thing; "غير محدود" only says how something is. */
    private const POINTS = ['this_one', 'with_yes', 'which_of'];

    /**
     * How such a word stands to [$words].
     *
     * @param  array<int, array{0: string, 1: int, 2: int}>  $found  the phrases of our lists in the sentence: "من غير رسوم" has its own already
     */
    public static function at(Span $words, array $found): ?string
    {
        [$line, $lang] = [$words->line, $words->line->lang()];
        $phrases = array_map(static fn (array $one): array => [$one[1], $one[2]], $found);
        $isInFront = static fn (array $one): bool => $one[1] <= $words->from && Nearby::isOnly(['links', 'filler'], mb_substr($line->text, $one[1], $words->from - $one[1], 'UTF-8'), $lang);
        // "Rarely free", "تقريبا مجاني", "ولا مجاني". In "مجاني، ولا لا؟" it only asks.
        $tags = Words::spans('tag_ends', $line->text, $lang);
        $isOpen = self::isCutOff($words) || self::isBehind($words)
            || array_any(Words::spans('un_sure', $line->text, $lang), static fn (array $one): bool => $isInFront($one) && ! Nearby::isInside($one[0], $one[1], $tags));
        foreach (Words::spans('un_words', $line->text, $lang) as [$from, $to]) {
            if (Nearby::isInside($from, $to, $phrases)) {
                continue;
            }
            if ($to <= $words->from && Nearby::words($line, $to, $words->from) === 0 && $words->clause()->holds($from, $to)) {
                return self::RIGHT;
            }
            $isOpen = $isOpen || $isInFront([$from, $to])
                || (preg_match('/\p{Arabic}/u', mb_substr($line->text, $from, 1, 'UTF-8')) === 1 && $lang === 'ar' && self::isOther($words, $from, $to, $phrases));
        }

        return $isOpen ? self::OPEN : null;
    }

    /**
     * "Everything other than the delivery is free", "free, other than the delivery", "the delivery not, and the rest is free". It is
     * harmless where the next word says how a thing is not ("عدد غير محدود"), but not right behind the words: "مجاني غير صحيح".
     *
     * @param  list<array{0: int, 1: int}>  $phrases
     */
    private static function isOther(Span $words, int $from, int $to, array $phrases): bool
    {
        $line = $words->line;
        $part = (new Span($line, $from, $to))->clause();
        $next = Nearby::wordAfter($part, $to);
        if ($next === null) {
            return $to <= $words->from && $words->sentence(PHP_INT_MAX)->holds($from, $to);
        }
        if (! $part->holds($words->from, $words->to) || Nearby::isInside($next[0], $next[1], $phrases)) {
            return false;
        }
        if ($from >= $words->to && Nearby::words($line, $words->to, $from) === 0) {
            return true;
        }
        $points = array_merge(...array_map(static fn (string $list): array => Words::spans($list, $line->text, 'ar'), self::POINTS));

        return ! Nearby::isInside($next[0], $next[1], Words::spans('not_what', $line->text, 'ar')) || Nearby::isInside($next[0], $next[1], $points);
    }

    /** "مفت تھوڑی ہے" is "it is hardly free", "free na hogi" is "it will not be free". */
    private static function isBehind(Span $words): bool
    {
        $line = $words->line;

        return array_any(Words::spans('un_behind', $line->text, $line->lang()), static fn (array $un): bool => $un[0] >= $words->to
            && Nearby::isOnly(['links', 'filler'], mb_substr($line->text, $words->to, $un[0] - $words->to, 'UTF-8'), $line->lang()));
    }

    /**
     * "It is not, um, free", "It is not... free", "التوصيل مو، يعني، مجاني". "No, free" and "of course not, free" are answers, and in "it's
     * not, it is free" the next part begins anew. Urdu says its "not" behind the word.
     */
    private static function isCutOff(Span $words): bool
    {
        [$line, $lang, $clause] = [$words->line, $words->line->lang(), $words->clause()];
        $text = static fn (int $from, int $to): string => mb_substr($line->text, $from, max(0, $to - $from), 'UTF-8');
        if ($lang === 'ur' || ! Nearby::isOnly(self::PAUSE, $text($clause->from, $words->from), $lang)) {
            return false;
        }
        foreach (array_reverse(Sentences::parts($line->text)) as [$from, $to]) {
            if ($from >= $clause->from || Nearby::isOnly(self::PAUSE, $text($from, $to), $lang)) {
                continue;
            }

            return array_any(Nearby::nots(new Span($line, $from, $to)), static fn (array $not): bool => ! self::isUrdu($line, $not) && Nearby::isOnly(['links', 'filler', 'any'], $text($not[1], $to), $lang)
                && ! self::isAnswer($not, new Span($line, $from, $to)));
        }

        return false;
    }

    /**
     * "نہیں", "nahi": Urdu ends a sentence with its "not", in both writings, so nothing is cut off behind it.
     *
     * @param  array{0: int, 1: int}  $not
     */
    public static function isUrdu(Line $line, array $not): bool
    {
        $lang = $line->lang();
        $word = Text::fold(mb_substr($line->text, $not[0], $not[1] - $not[0], 'UTF-8'), $lang);

        return in_array($lang, ['ur', 'ur-Latn'], true) && ! Book::for('en')->has('not', $word) && ! Book::for('ar')->has('not', $word);
    }

    /**
     * "No", "of course not": this "not" answers what was said before.
     *
     * @param  array{0: int, 1: int}  $not
     */
    public static function isAnswer(array $not, Span $part): bool
    {
        [$line, $lang] = [$part->line, $part->line->lang()];
        $front = mb_substr($line->text, $part->from, $not[0] - $part->from, 'UTF-8');
        if (! Nearby::isOnly(['filler', 'with_yes', 'thanks', 'links'], $front, $lang) || Words::has('is_words', $front, $lang)) {
            return false;
        }

        return Nearby::isInside($not[0], $not[1], Answers::no($line->text, $lang)) || $lang === 'en';
    }
}
