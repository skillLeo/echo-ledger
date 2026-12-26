<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Phrases;
use App\Services\Madad\KeyFacts\Text;

/** What the words of a line say besides their values: a "not", an "if", a "maybe". For the rules that prepare a page. */
final class Said
{
    /** @var array<string, Phrases> */
    private static array $phrases = [];

    /** Is one of the phrases of page_words.json [$list] in the text? Whole words, in every way of writing them. */
    public static function has(string $list, string $text, string $lang): bool
    {
        $lang = self::known($lang);
        $all = PageWords::table()[$list][$lang] ?? [];

        return $all !== [] && self::isAny($list.'|'.$lang, $all, $text, $lang);
    }

    /** @param  array<string, list<string>>  $phrases  by language */
    public static function hasOf(string $name, array $phrases, string $text, string $lang): bool
    {
        $lang = self::known($lang);

        return ($phrases[$lang] ?? []) !== [] && self::isAny($name.'|'.$lang, $phrases[$lang], $text, $lang);
    }

    /** @param  list<string>  $all */
    private static function isAny(string $key, array $all, string $text, string $lang): bool
    {
        $phrases = self::$phrases[$key] ??= new Phrases(array_fill_keys($all, true), $lang, Book::data()['not_in']);
        $words = Text::tokens($text, $lang);

        return array_any(array_keys($words), static fn (int $at): bool => $phrases->at($words, $at) !== null || ($lang === 'ar' && $phrases->at($words, $at, strip: true) !== null));
    }

    public static function isMaybe(string $text, string $lang): bool
    {
        $lang = self::known($lang);

        return self::has('maybe', $text, $lang) || Words::has('maybe', $text, $lang);
    }

    public static function isIf(string $text, string $lang): bool
    {
        $lang = self::known($lang);

        return Words::has('condition', $text, $lang) || Words::has('only_if', $text, $lang);
    }

    public static function isAbout(string $text, string $lang): bool
    {
        return Words::has('roughly', $text, self::known($lang));
    }

    /** A "not" that turns something round; the "no" that only answers ("No, we can") is none. */
    public static function isNot(string $text, string $lang): bool
    {
        return array_any(KeyFacts::read($text, self::known($lang)), static fn (Fact $fact): bool => self::turns($fact, $text));
    }

    /** The reader also takes the last word of یہ قیمت میں شامل نہیں for an answer: one that answers begins its sentence. */
    public static function turns(Fact $fact, string $text): bool
    {
        return $fact->kind === 'not' && (! $fact->reply || preg_match('/(?:^|[.!?؟;؛،,۔:\n])'.Text::SPACE.'*$/u', mb_substr($text, 0, $fact->start, 'UTF-8')) !== 1);
    }

    /**
     * The part of the line, between two marks, in which the quote stands: whoever copies "the logo is 800" out of "maybe the logo
     * is 800" lost a word that counts. The comma of "5,000" is no mark. An "if" holds beyond the next comma, so for it the whole
     * [$sentence] counts.
     */
    public static function around(string $line, string $quote, bool $sentence = false): string
    {
        $at = mb_strpos($line, $quote, 0, 'UTF-8');
        if ($at === false) {
            return $quote;
        }
        $mark = $sentence ? '/[.!?؟;؛۔\n](?!\d)/u' : '/[.!?؟;؛،,۔:\n](?!\d)/u';
        $before = mb_substr($line, 0, $at, 'UTF-8');
        $behind = mb_substr($line, $at + mb_strlen($quote, 'UTF-8'), null, 'UTF-8');
        $parts = preg_split($mark, $before) ?: [''];

        return end($parts).$quote.(preg_split($mark, $behind, 2) ?: [''])[0];
    }

    /** One way to write spaces and letters: a quote is the same one with two spaces in it. */
    public static function squeezed(string $text): string
    {
        $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;

        return trim(preg_replace('/'.Text::SPACE.'+/u', ' ', $text) ?? $text);
    }

    /** The language whose lists read this text. What an engine calls by another name, or not at all, is told from the letters. */
    public static function language(string $text, ?string $lang): string
    {
        return (new Line(ref: '', text: $text, language: $lang === null ? null : Book::language($lang)))->lang();
    }

    private static function known(string $lang): string
    {
        $lang = Book::language($lang);

        return in_array($lang, ['ar', 'ur', 'ur-Latn', 'en'], true) ? $lang : 'en';
    }
}
