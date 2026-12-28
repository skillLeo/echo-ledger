<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use App\Services\Madad\AgreementOnPage;

/**
 * A page after a call as the short lines an agreement shows: who it is from, when the call was, and one line for each point in
 * every language of the page. Code writes every date, time and amount, and in a line from right to left each of them keeps its own
 * direction. A point without words in one language shows the words it has: whoever reads the other language never misses one.
 *
 * @phpstan-import-type Shown from AgreementOnPage
 */
final class PageCard
{
    /**
     * @param  array<string, mixed>  $body  from Body::checked
     * @return Shown
     */
    public static function of(array $body, string $owner): array
    {
        $names = array_column($body['people'] ?? [], 'name', 'id');
        if (! isset($names[$owner])) {
            throw new Refused(Reason::WhoAnswers);
        }
        $shown = [];
        foreach (self::languages($body, $names[$owner]) as $lang) {
            $shown[$lang] = [
                'from' => self::in($names[$owner], $lang),
                'when' => self::day($body['call']['day'] ?? throw new Refused(Reason::BadValue), $body['call']['time'] ?? '', $lang),
                'points' => array_map(static fn (array $line): array => self::line($line, $names, $lang), $body['points']),
            ];
        }

        return $shown;
    }

    /**
     * The languages of the page: those of its title, else those of its owner's name.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $name
     * @return non-empty-list<string>
     */
    private static function languages(array $body, array $name): array
    {
        $has = $body['title'] ?? $name;

        return array_values(array_filter(Body::LANGUAGES, static fn (string $lang): bool => isset($has[$lang]))) ?: throw new Refused(Reason::BadText);
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<string, array<string, string>>  $names
     * @return array{0: string, 1: string}
     */
    private static function line(array $line, array $names, string $lang): array
    {
        $group = array_column(self::words(), 'group_'.$line['group'], 'code');
        $about = $line['label'] ?? $names[$line['who'] ?? ''] ?? $group;
        $value = $line['value'] ?? [];
        $says = implode(' · ', array_filter([
            isset($value['money']) ? self::apart(PageMoney::write((int) $value['money'], (string) $value['unit'], $lang), $lang) : '',
            isset($value['percent']) ? self::apart($value['percent'].'%', $lang) : '',
            isset($line['text']) ? self::in($line['text'], $lang) : '',
            self::day((string) ($value['date'] ?? ''), (string) ($value['time'] ?? ''), $lang),
        ]));
        // Under a name or a person it would read as a part of the deal: "Hosting, 800 SAR".
        if ($line['group'] === 'not_included' && $about !== $group) {
            $says = self::in($group, $lang).($says === '' ? '' : ' · '.$says);
        }
        // A line that only has a label says it twice rather than nothing.
        $says = $says === '' ? self::in($about, $lang) : $says;

        return [self::in($about, $lang), $line['group'] === 'open' ? str_replace(':what', $says, self::words()[$lang]['still_open']) : $says];
    }

    /** "Thursday 14 January 2027, 16:00"; one of the two alone, or nothing. */
    private static function day(string $day, string $time, string $lang): string
    {
        return implode($lang === 'en' ? ', ' : '، ', array_map(static fn (string $part): string => self::apart($part, $lang), array_filter([$day === '' ? '' : PageDay::write($day, $lang), $time])));
    }

    /** Beside a name in other letters "5,000 ريال" would be cut in two, and "16:00" turned round (as PageLook has it). */
    private static function apart(string $text, string $lang): string
    {
        return $lang === 'en' ? $text : "\u{2068}{$text}\u{2069}";
    }

    /** @return array<string, array<string, string>> the page's own words, by language */
    private static function words(): array
    {
        static $words = null;

        return $words ??= require resource_path('views/agreement/words.php');
    }

    /** @param  array<string, string>  $words */
    private static function in(array $words, string $lang): string
    {
        return $words[$lang] ?? $words['en'] ?? array_values($words)[0];
    }
}
