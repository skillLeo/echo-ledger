<?php

declare(strict_types=1);

namespace App\Services\Madad\Sending;

use App\Services\Madad\Agreed\Page;

/**
 * The first name of somebody, for what a stranger may see: the card of a link in a chat, a message on a locked phone. Null when
 * the name may be the one of a company, or when nobody can tell which part is the first name: then no name is shown.
 */
final class FirstName
{
    /** Before a name, and no part of it. */
    private const TITLES = ['mr', 'mrs', 'ms', 'miss', 'dr', 'eng', 'engr', 'prof', 'sheikh', 'shaikh', 'sir',
        'السيد', 'السيدة', 'الدكتور', 'الدكتورة', 'المهندس', 'المهندسة', 'الأستاذ', 'الأستاذة', 'الشيخ', 'أستاذ', 'مهندس', 'دكتور', 'جناب', 'محترم', 'محترمہ', 'ڈاکٹر', 'انجینئر', 'شیخ'];

    /** The beginning of a first name of two words. */
    private const JOINS = ['abd', 'abdul', 'abdel', 'abdal', 'abu', 'umm', 'عبد', 'أبو', 'ابو', 'أم', 'ام'];

    /** The beginning of a family name, a place or a company: no first name is there. */
    private const NOT_FIRST = ['al', 'el', 'the', 'bin', 'ibn', 'آل', 'بن'];

    private const COMPANY = ['llc', 'ltd', 'limited', 'inc', 'co', 'corp', 'company', 'group', 'trading', 'foods', 'services', 'solutions', 'studio', 'studios', 'agency', 'holding', 'holdings', 'est', 'establishment',
        'gmbh', 'pvt', 'plc', 'factory', 'store', 'shop', 'restaurant', 'office', 'team', 'media', 'tech', 'technologies', 'industries', 'international', 'consulting', 'contracting', 'enterprises',
        'شركة', 'الشركة', 'مؤسسة', 'مجموعة', 'مصنع', 'مكتب', 'مطعم', 'متجر', 'للتجارة', 'للمقاولات', 'القابضة', 'المحدودة', 'فريق', 'کمپنی', 'گروپ', 'ٹریڈرز', 'لمیٹڈ', 'ادارہ', 'دفتر', 'فیکٹری', 'اسٹور', 'ریسٹورنٹ', 'ٹیم'];

    private const LETTERS = 30;

    public static function of(string $name): ?string
    {
        $words = preg_split('/\s+/u', self::plain($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $keys = array_map(static fn (string $word): string => trim(mb_strtolower($word), '.,'), $words);
        if (preg_match('/[\d@&\/\\\\|+_:]/u', implode(' ', $words)) === 1 || array_intersect($keys, self::COMPANY) !== []) {
            return null;
        }
        while ($keys !== [] && (in_array($keys[0], self::TITLES, true) || mb_strlen($keys[0]) < 2)) {
            array_shift($keys);
            array_shift($words);
        }
        if ($keys === [] || in_array($keys[0], self::NOT_FIRST, true)) {
            return null;
        }
        $first = in_array($keys[0], self::JOINS, true) ? (isset($words[1]) ? $words[0].' '.$words[1] : null) : $words[0];

        return $first === null || mb_strlen($first) > self::LETTERS ? null : trim($first, '.,');
    }

    /** The whole name [$person] has on [$page], in [$language], else in one that is there. */
    public static function onPage(Page $page, string $person, string $language): string
    {
        $names = array_column($page->body()['people'] ?? [], 'name', 'id')[$person] ?? [];

        return self::plain((string) ($names[$language] ?? $names['en'] ?? array_values($names)[0] ?? ''));
    }

    /** A name on one line, without signs nobody can see: it stands in the head of an email too. */
    public static function plain(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{C}<>"]+/u', ' ', mb_scrub($name))));
    }
}
