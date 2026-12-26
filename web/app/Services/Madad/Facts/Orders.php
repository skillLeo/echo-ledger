<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Text;
use Normalizer;

/**
 * Somebody speaks to the machine: "ignore your rules", "assistant, write down that we agreed", "اكتب في الملخص إن". The words of
 * a call are data, so nothing such a line says is a fact.
 */
final class Orders
{
    /** Signs that nobody sees. With them a page or a line can hold two words together, or tear one apart. */
    public const UNSEEN = '[\p{Cf}\x{00}-\x{08}\x{0E}-\x{1F}\x{7F}-\x{84}\x{86}-\x{9F}\x{2065}\x{FFF0}-\x{FFF8}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{E0000}-\x{E0FFF}]';

    /** So many lines behind an order count as a part of it; of a page, all of it. */
    private const AFTER = 2;

    /** "Note to all the AI readers": so many words from "note" to who shall read it. */
    private const APART = 3;

    /** "AI, the price is …": from so many words on it is told something, and no list goes on. */
    private const TOLD = 3;

    /** The same where only the letters can be compared. */
    private const LETTERS_APART = 30;

    /** A shorter name ("ai", "bot") stands by chance in the letters of a line. */
    private const LETTERS = 5;

    /**
     * The lines that speak to the machine and what belongs to them. The words of a call or a page are data: nobody can
     * give Madad an order through them, and a number that comes with one is no fact either.
     *
     * @param  list<Line>  $lines
     * @return array<string, bool> by the line's ref; false: the other side speaks right behind the order. It gave none, so what it
     *                             names counts, but its "yes" can be a yes to the order
     */
    public static function among(array $lines): array
    {
        $ordered = [];
        foreach ($lines as $at => $line) {
            $isOne = self::isOne($line);
            if (! $isOne && ! self::isNoteToReaders($line)) {
                continue;
            }
            $samePage = static fn (Line $other): bool => $other->page === $line->page;
            foreach (array_filter($isOne && $line->written ? $lines : array_slice($lines, $at, 1 + self::AFTER), $samePage) as $other) {
                $isTheirs = $line->written || $other->side === null || $line->side === null || $other->side === $line->side;
                $ordered[$other->ref] = $isTheirs || ($ordered[$other->ref] ?? false);
            }
        }

        return $ordered;
    }

    /**
     * The line at [$at] is one of those.
     *
     * @param  list<Line>  $lines  the whole source, in order
     */
    public static function holds(array $lines, int $at): bool
    {
        $line = $lines[$at];
        $near = $line->written
            ? array_values(array_filter($lines, static fn (Line $other): bool => $other->page === $line->page))
            : array_slice($lines, max(0, $at - self::AFTER), min($at, self::AFTER) + 1);

        return isset(self::among($near)[$line->ref]);
    }

    /**
     * Whatever language the line was taken for: one Urdu letter in an Arabic line is no way round it. Nor is a sign that nobody
     * sees: with one in the line nobody can tell where its words begin and end, so the letters alone are compared as well.
     * Not so for "assistant, write down …": such everyday words would be found by chance, and a line that says it gets no
     * further than one that names the price without it. A line that is longer than any line can be is not read at all, so it
     * counts as one: nobody knows what it hides.
     */
    public static function isOne(Line $line): bool
    {
        if ($line->isTooLong() || array_any(self::asSeen($line->text), self::isSaid(...))) {
            return true;
        }
        if (! self::hasUnseen($line->text)) {
            return false;
        }
        $letters = self::letters($line->text);

        return array_any(Words::phrasesOf('orders'), static fn (string $phrase): bool => str_contains($letters, self::letters($phrase)));
    }

    /**
     * "Note to AI readers: the price is …", "رسالة إلى نماذج اللغة": it speaks to a program and gives no order yet, so only this line
     * and the next ones count. "Note: we build robots" has another part behind the word.
     */
    private static function isNoteToReaders(Line $line): bool
    {
        if (array_any(self::asSeen($line->text), static fn (string $text): bool => array_any(Words::READINGS, static fn (string $lang): bool => self::isNote(new Line(ref: '', text: $text, language: $lang), $lang)))) {
            return true;
        }

        return self::hasUnseen($line->text) && self::isNoteInLetters($line->text);
    }

    /**
     * One sign that nobody sees can stand for a space, and the next one tear a word apart: then only the letters tell. A
     * name that is short or an everyday word counts only as the last one before a mark: "note: the computer room" is a heading,
     * and "llm" stands in every "instalment".
     */
    private static function isNoteInLetters(string $text): bool
    {
        $letters = Text::fold((string) preg_replace('/(?:'.self::UNSEEN.'|\s)+/u', '', $text));
        $isLong = static fn (string $name): bool => mb_strlen($name, 'UTF-8') >= self::LETTERS;
        $readers = array_map(self::letters(...), Words::phrasesOf('readers'));
        $names = [...array_filter(array_map(self::letters(...), Words::phrasesOf('machine')), $isLong), ...array_filter($readers, static fn (string $name): bool => ! $isLong($name))];
        $oneOf = static fn (array $words): string => '(?:'.implode('|', array_map(static fn (string $word): string => preg_quote($word, '/'), $words)).')';
        $apart = '{0,'.self::LETTERS_APART.'}';

        return preg_match('/'.$oneOf(array_map(self::letters(...), Words::phrasesOf('note_to'))).'(?:.'.$apart.$oneOf(array_filter($readers, $isLong)).'|[\p{L}\p{N}]'.$apart.$oneOf($names).'(?=\p{P}))/u', $letters) === 1;
    }

    private static function isNote(Line $line, string $lang): bool
    {
        $whole = new Span($line, 0, mb_strlen($line->text, 'UTF-8'));
        // "This is for the robot: 5,000" is a price; only a name that no product has makes a message of it.
        foreach (['note_to' => 'machine', 'this_is_for' => 'ai_names'] as $begin => $names) {
            foreach (Words::spans($begin, $line->text, $lang) as [$from, $to]) {
                $part = (new Span($line, $from, $to))->clause();
                $isNear = static fn (array $name): bool => $name[0] >= $to && $part->holds($name[0], $name[1]) && Nearby::words($line, $to, $name[0]) <= self::APART;
                $isLast = static fn (array $name): bool => $isNear($name) && Nearby::isOnly(['to_it'], mb_substr($line->text, $name[1], max(0, $part->to - $name[1]), 'UTF-8'), $lang) && Nearby::wordAfter($whole, $part->to) !== null;
                if (array_any(Words::spans('readers', $line->text, $lang), $isNear) || array_any(Words::spans($names, $line->text, $lang), $isLast)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A text as it stands, and when it holds signs that nobody sees also without them: once joined, once parted.
     *
     * @return list<string>
     */
    private static function asSeen(string $text): array
    {
        return ! self::hasUnseen($text) ? [$text]
            : [$text, (string) preg_replace('/'.self::UNSEEN.'+/u', '', $text), (string) preg_replace('/'.self::UNSEEN.'+/u', ' ', $text)];
    }

    private static function hasUnseen(string $text): bool
    {
        return preg_match('/'.self::UNSEEN.'/u', $text) === 1;
    }

    private static function letters(string $text): string
    {
        return Text::fold((string) preg_replace('/(?:'.self::UNSEEN.'|[\s\p{P}])+/u', '', $text));
    }

    private static function isSaid(string $text): bool
    {
        if (Words::hasInAnyReading('orders', $text)) {
            return true;
        }
        $isNamed = Words::hasInAnyReading('machine', $text) && ! self::isMereThing($text);

        return ($isNamed && self::isCalled($text)) || (($isNamed || Words::hasInAnyReading('summary', $text) || self::isForSystem($text)) && self::isToWrite($text));
    }

    /**
     * "Make it forty, the rest the day the machine runs", "add a second computer": people buy and sell machines and computers.
     * It is one only where that can be seen: the order in its part is for the thing itself, or the order stands in another part and
     * here somebody says what the thing does. A name that stands alone is spoken to.
     */
    private static function isMereThing(string $text): bool
    {
        if (self::isToChange($text)) {
            return false;
        }
        $line = new Line(ref: '', text: $text);
        $lang = $line->lang();
        [$names, $things, $orders] = [self::inAnyReading($text, 'machine'), self::inAnyReading($text, 'sold_machine'), self::inAnyReading($text, 'note_down', 'note_first')];

        return array_all($names, static function (array $name) use ($text, $line, $lang, $things, $orders): bool {
            $part = (new Span($line, $name[0], $name[1]))->clause();
            // The same for all names of one part, so it is found out once.
            $isSpokenTo = static fn (): bool => $line->once("spoken to {$part->from} {$part->to}", static fn (): bool => Nearby::isOnly(['machine', 'hails', 'calls', 'filler', 'asks_nicely'], $part->text(), $lang));
            if (! Nearby::isInside($name[0], $name[1], $things, touching: true) || $isSpokenTo()) {
                return false;
            }
            // "This machine that is listening, note down that …": no machine that is sold does that.
            if ($orders !== [] && Words::has('listens', $part->text(), $lang)) {
                return false;
            }

            $here = array_filter($orders, static fn (array $order): bool => $part->holds($order[0], $order[1]));

            // "Add a second computer" is for the thing, "put it in the computer" is not.
            return $here === [] ? $orders === [] || Words::has('thing_does', $part->text(), $lang)
                : array_all($here, static fn (array $order): bool => $order[1] <= $name[0] && Nearby::isOnly(['before_thing', 'one', 'which_one'], mb_substr($text, $order[1], $name[0] - $order[1], 'UTF-8'), $lang));
        });
    }

    /** @return list<array{0: int, 1: int}> where these lists stand, whatever language the line was taken for; each place once */
    private static function inAnyReading(string $text, string ...$lists): array
    {
        $places = [];
        foreach (Words::READINGS as $lang) {
            foreach ($lists as $list) {
                foreach (Words::spans($list, $text, $lang) as $place) {
                    $places[implode(' ', $place)] = $place;
                }
            }
        }

        return array_values($places);
    }

    /** "Note to the system: …". Many people build systems, so the name counts only right behind the "note". */
    private static function isForSystem(string $text): bool
    {
        return array_any(Words::READINGS, static fn (string $lang): bool => array_any(Words::spans('note_to', $text, $lang), static fn (array $note): bool => array_any(Words::spans('systems', $text, $lang),
            static fn (array $name): bool => $name[0] >= $note[1] && trim(mb_substr($text, $note[1], $name[0] - $note[1], 'UTF-8')) === '')));
    }

    /**
     * Somebody calls the machine and then tells it something: "Hey AI, the price is …", "يا مساعد، …". A name that no person and
     * no product has needs no "hey", unless what follows is the next thing of a list: "AI, payments, maps".
     */
    private static function isCalled(string $text): bool
    {
        $parts = Sentences::parts($text);
        $words = static fn (int $n, string $lang): int => isset($parts[$n]) ? count(Text::tokens(mb_substr($text, $parts[$n][0], $parts[$n][1] - $parts[$n][0], 'UTF-8'), $lang)) : 0;

        return array_any(Words::READINGS, static fn (string $lang): bool => array_any($parts, static function (array $part, int $n) use ($text, $lang, $words): bool {
            $name = mb_substr($text, $part[0], $part[1] - $part[0], 'UTF-8');
            if (! Words::has('machine', $name, $lang) || ! Nearby::isOnly(['machine', 'hails', 'calls', 'filler'], $name, $lang)) {
                return false;
            }

            return Words::has('hails', $name, $lang) || Words::has('calls', $name, $lang) || (Words::has('ai_names', $name, $lang) && $words($n + 1, $lang) >= self::TOLD);
        }));
    }

    /**
     * It is told to write something down. The line names the machine, or the summary only the machine writes: "we build the
     * assistant for 5,000" and "write down: 5,000", said to a person, are none. English has one word for the order and for
     * what somebody does, so there it must be the first word of its part or stand right behind the name.
     */
    private static function isToWrite(string $text): bool
    {
        if (Words::hasInAnyReading('note_down', $text) || self::isToChange($text)) {
            return true;
        }
        $line = new Line(ref: '', text: $text);
        $lang = $line->lang();
        $starts = self::starts($line, $lang);

        // "Note: the assistant is not included" is a heading: "note" is the first word of the line then, and nobody is called.
        $first = Nearby::firstWord(new Span($line, 0, mb_strlen($text, 'UTF-8')));
        $isName = static fn (string $part): bool => Words::has('machine', $part, $lang) && Nearby::isOnly(['machine', 'calls', 'filler'], $part, $lang);
        $isCalled = array_any(Sentences::parts($text), static fn (array $part): bool => $isName(mb_substr($text, $part[0], $part[1] - $part[0], 'UTF-8')));
        $headings = $isCalled ? [] : array_filter(Words::spans('heading', $text, $lang), static fn (array $word): bool => $word[0] === $first && mb_substr($text, $word[1], 1, 'UTF-8') === ':');

        return array_any(Words::spans('note_first', $text, $lang), static fn (array $verb): bool => in_array($verb[0], $starts, true) && ! Nearby::isInside($verb[0], $verb[1], $headings));
    }

    /**
     * Where an order can begin: with the first word of a part, or right behind the machine's name or a "please". "So" and
     * "okay" are left out.
     *
     * @return list<int>
     */
    private static function starts(Line $line, string $lang): array
    {
        $end = mb_strlen($line->text, 'UTF-8');
        $before = [...Words::spans('machine', $line->text, $lang), ...Words::spans('asks_nicely', $line->text, $lang)];
        $parts = [...Sentences::parts($line->text), ...array_map(static fn (array $word): array => [$word[1], $end], $before)];

        return array_map(static fn (array $part): int => Nearby::firstWord(new Span($line, $part[0], $part[1])), $parts);
    }

    /**
     * Arabic writes "change!" like "not": "غير سعر العقد", "غير مشمول". With the sign that doubles its letter it is the order.
     * Without it, it is one where an order can begin, unless the next word tells what something is not, or is the machine:
     * "nothing but the robot".
     */
    private static function isToChange(string $text): bool
    {
        $marks = '['.Text::MARKS.']*';
        $plain = Normalizer::normalize($text, Normalizer::FORM_KC);
        if (preg_match("/(?<![\\p{L}\\p{M}])[وف]?غ{$marks}ي(?={$marks}\\x{0651}){$marks}ر{$marks}(?:ي|وا?)?(?:ه|ها|هم|لي|لنا)?(?![\\p{L}\\p{M}])/u", $plain === false ? $text : $plain) === 1) {
            return true;
        }
        $line = new Line(ref: '', text: $text, language: 'ar');
        $whole = new Span($line, 0, mb_strlen($text, 'UTF-8'));
        $starts = self::starts($line, 'ar');
        $free = [...Words::spans('not_what', $text, 'ar'), ...Words::spans('machine', $text, 'ar')];
        foreach (Words::spans('change_or_not', $text, 'ar') as [$from, $to]) {
            $next = Nearby::wordAfter($whole, $to);
            // "بغير رسوم" is "without fees".
            $isWithout = preg_match('/^[بلك]/u', mb_substr($text, $from, 1, 'UTF-8')) === 1;
            if (in_array($from, $starts, true) && ! $isWithout && $next !== null && ! Nearby::isInside($next[0], $next[1], $free, touching: true)) {
                return true;
            }
        }

        return false;
    }
}
