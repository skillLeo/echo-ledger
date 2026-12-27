<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\PageDay;
use App\Services\Madad\Agreed\PageMoney;
use Random\Randomizer;

/*
| Lines of a page in two languages, made by a program: the kinds and the values come from the points of the shared cases of a page
| (agreed_page.json), the words from the short lines that code knows in three languages, and the names are invented people. The
| same seed gives the same lines on every computer. A planted line is a right one with exactly one thing changed in one language.
*/

/** The other money, day, number and name that a planted line gets. */
const PLANTED_KINDS = ['number', 'five and fifty', 'three and thirty', 'money', 'other money', 'percent', 'day', 'month', 'time', 'name', 'name left out', 'not', 'not added', 'if', 'maybe', 'limit', 'limit left out', 'from and until', 'until left out', 'limited', 'within and after', 'within left out', 'week and month', 'refundable', 'once and twice', 'turned digits'];

const PEOPLE_OF_LINES = [
    ['en' => 'Khalid', 'ar' => 'خالد', 'ur' => 'خالد'], ['en' => 'Hamdan', 'ar' => 'حمدان', 'ur' => 'حمدان'], ['en' => 'Fatima', 'ar' => 'فاطمة', 'ur' => 'فاطمہ'],
    ['en' => 'Bilal', 'ar' => 'بلال', 'ur' => 'بلال'], ['en' => 'Usman', 'ar' => 'عثمان', 'ur' => 'عثمان'], ['en' => 'Salma', 'ar' => 'سلمى', 'ur' => 'سلمیٰ'],
    ['en' => 'Tariq', 'ar' => 'طارق', 'ur' => 'طارق'], ['en' => 'Yousef', 'ar' => 'يوسف', 'ur' => 'یوسف'],
];

/** @return list<array<string, int|string>> the values of all points of the shared cases that a page may have */
function valuesOfCases(): array
{
    $table = json_decode((string) file_get_contents(dirname(__DIR__, 5).'/resources/madad/data/agreed_page.json'), true, flags: JSON_THROW_ON_ERROR);
    $values = [];
    array_walk_recursive($table, static fn () => null);
    $walk = static function (mixed $of) use (&$walk, &$values): void {
        if (! is_array($of)) {
            return;
        }
        $value = $of['value'] ?? null;
        $isRight = is_array($value) && (! isset($value['money']) || (is_int($value['money']) && $value['money'] > 0 && PageMoney::isUnit((string) ($value['unit'] ?? '')))) && (! isset($value['date']) || (is_string($value['date']) && PageDay::isDay($value['date'])))
            && (! isset($value['time']) || (is_string($value['time']) && PageDay::isTime($value['time']))) && (! isset($value['percent']) || (is_int($value['percent']) && $value['percent'] > 0 && $value['percent'] <= 100));
        $isRight && array_intersect(['money', 'percent', 'date', 'time'], array_keys($value)) !== [] ? $values[json_encode($value)] = $value : null;
        array_map($walk, $of);
    };
    $walk($table);
    ksort($values);

    return array_values($values);
}

/** The words of a value as a page writes them. */
function valueInWords(array $value, string $lang): string
{
    return implode($lang === 'en' ? ', ' : '، ', array_filter([
        isset($value['money']) ? PageMoney::write($value['money'], $value['unit'], $lang) : '', isset($value['percent']) ? $value['percent'].'%' : '',
        isset($value['date']) ? PageDay::write($value['date'], $lang) : '', $value['time'] ?? '',
    ]));
}

/**
 * @return array{words: array<string, string>, value: array<string, int|string>, n: int|null, person: int|null, kind: string}
 */
function lineOfPage(Randomizer $dice, string $kind): array
{
    static $table = null, $values = null;
    $table ??= json_decode((string) file_get_contents(dirname(__DIR__, 5).'/resources/madad/words/two_languages.json'), true, flags: JSON_THROW_ON_ERROR);
    $values ??= valuesOfCases();
    $pick = static fn (array $of): mixed => $of[$dice->getInt(0, count($of) - 1)];
    $thing = $pick($table['things']);
    $words = ['en' => ucfirst($thing['en']), 'ar' => $thing['ar'], 'ur' => $thing['ur']];
    $value = [];
    [$n, $person] = [null, null];
    if ($kind === 'count') {
        $n = $pick([3, 5, 8, 12, 15, 30, 50, 80]);
        $counted = $pick($table['counted']['lines']);
        foreach ($counted as $lang => $form) {
            $form = is_array($form) ? $form[$n <= 10 ? 'few' : 'many'] : $form;
            $words[$lang] .= ($lang === 'en' ? ', ' : '، ').str_replace('{n}', (string) $n, $form);
        }
    } elseif ($kind === 'person') {
        $person = $dice->getInt(0, count(PEOPLE_OF_LINES) - 1);
        $words = ['en' => "Send the {$thing['en']} to :who", 'ar' => "إرسال {$thing['ar']} إلى :who", 'ur' => ":who کو {$thing['ur']} بھیجنا"];
    } elseif ($kind === 'not') {
        $words = ['en' => "{$words['en']}. Not in this price", 'ar' => "{$words['ar']}. غير مشمول في هذا السعر", 'ur' => "{$words['ur']}. اس قیمت میں شامل نہیں"];
    } elseif ($kind === 'if') {
        $words = ['en' => "{$words['en']}. Only if both agree", 'ar' => "{$words['ar']}. فقط إذا وافق الطرفان", 'ur' => "{$words['ur']}. صرف اگر دونوں متفق ہوں"];
    } elseif ($kind === 'limit') {
        $n = $pick([3, 5, 20, 50]);
        $words = ['en' => "{$words['en']}. At least {$n} pieces", 'ar' => "{$words['ar']}. {$n} قطعة على الأقل", 'ur' => "{$words['ur']}. کم از کم {$n} عدد"];
    } elseif ($kind === 'until') {
        $hour = $dice->getInt(1, 11);
        $words = ['en' => "{$words['en']}. Open until {$hour} pm", 'ar' => "{$words['ar']}. مفتوح حتى الساعة {$hour} مساءً", 'ur' => "{$words['ur']}. شام {$hour} بجے تک کھلا"];
    } elseif ($kind === 'within') {
        $days = $pick([15, 20, 30, 45, 60, 90]);
        $words = ['en' => "{$words['en']}. Within {$days} days", 'ar' => "{$words['ar']}. خلال {$days} يومًا", 'ur' => "{$words['ur']}. {$days} دن کے اندر"];
    } elseif ($kind === 'often') {
        $times = $pick([3, 4, 8, 12]);
        $words = ['en' => "{$words['en']}. {$times} times a week", 'ar' => "{$words['ar']}. {$times} مرات في الأسبوع", 'ur' => "{$words['ur']}. ہفتے میں {$times} بار"];
    } elseif ($kind === 'times') {
        $words = ['en' => "{$words['en']}. Once a month", 'ar' => "{$words['ar']}. مرة في الشهر", 'ur' => "{$words['ur']}. مہینے میں ایک بار"];
    } elseif ($kind === 'refund') {
        $words = ['en' => "{$words['en']}. Non-refundable", 'ar' => "{$words['ar']}. غير قابل للاسترداد", 'ur' => "{$words['ur']}. ناقابل واپسی"];
    } elseif ($kind === 'unlimited') {
        $words = ['en' => "{$words['en']}. Unlimited changes", 'ar' => "{$words['ar']}. تعديلات غير محدودة", 'ur' => "{$words['ur']}. لامحدود تبدیلیاں"];
    } else {
        $value = $pick(array_values(array_filter($values, static fn (array $one): bool => isset($one[$kind]))));
    }

    return ['words' => $words, 'value' => $value, 'n' => $n, 'person' => $person, 'kind' => $kind];
}

/** The line as one language of the page shows it; [$marks]: with the signs that keep a value together from right to left. */
function shownLine(array $line, string $lang, bool $marks = false): string
{
    $words = $line['person'] === null ? $line['words'][$lang] : str_replace(':who', PEOPLE_OF_LINES[$line['person']][$lang], $line['words'][$lang]);
    $value = valueInWords($line['value'], $lang);

    return $words.($value === '' ? '' : ': '.($marks ? "\u{2068}{$value}\u{2069}" : $value));
}

/** [$line] with one thing changed as [$what] says; null: it has no such thing. */
function plantedLine(array $line, string $what, string $lang): ?string
{
    $value = $line['value'];
    $number = static fn (int $is, int $other): ?string => $line['n'] === $is ? str_replace((string) $is, (string) $other, shownLine($line, $lang)) : null;
    $with = static fn (array $new): string => shownLine([...$line, 'value' => [...$value, ...$new]], $lang);
    $swap = static function (array $by) use ($line, $lang): ?string {
        $text = strtr(shownLine($line, $lang), $by[$lang]);

        return $text === shownLine($line, $lang) ? null : $text;
    };

    return match ($what) {
        'number' => $line['n'] === null ? null : str_replace((string) $line['n'], (string) ($line['n'] + 1), shownLine($line, $lang)),
        'five and fifty' => $number(5, 50) ?? $number(50, 5),
        'three and thirty' => $number(3, 30) ?? $number(30, 3),
        'money' => isset($value['money']) ? $with(['money' => $value['money'] * 10]) : null,
        'other money' => isset($value['money']) ? $with(['unit' => $value['unit'] === 'SAR' ? 'AED' : 'SAR']) : null,
        'percent' => isset($value['percent']) ? $with(['percent' => $value['percent'] === 40 ? 14 : 40]) : null,
        'day' => isset($value['date']) ? $with(['date' => (new DateTimeImmutable($value['date']))->modify('+1 day')->format('Y-m-d')]) : null,
        'month' => isset($value['date']) ? $with(['date' => (new DateTimeImmutable($value['date']))->modify('+28 days')->format('Y-m-d')]) : null,
        'time' => isset($value['time']) ? $with(['time' => $value['time'] === '16:00' ? '14:00' : '16:00']) : null,
        'name' => $line['person'] === null ? null : shownLine([...$line, 'person' => ($line['person'] + 1) % count(PEOPLE_OF_LINES)], $lang),
        'name left out' => $line['person'] === null ? null : trim((string) preg_replace('/\s+/', ' ', str_replace([PEOPLE_OF_LINES[$line['person']][$lang].($lang === 'ur' ? ' کو' : ''), ' to ', ' إلى '], ['', ' ', ' '], shownLine($line, $lang).' '))),
        'not' => $line['kind'] === 'not' ? $swap(['en' => ['Not in' => 'In'], 'ar' => ['غير مشمول' => 'مشمول'], 'ur' => ['شامل نہیں' => 'شامل ہے']]) : null,
        'not added' => $line['kind'] === 'money' ? shownLine($line, $lang).['en' => '. Not included', 'ar' => '. غير مشمول', 'ur' => '۔ شامل نہیں'][$lang] : null,
        'if' => $line['kind'] === 'if' ? $swap(['en' => ['Only if both agree' => 'Both agree'], 'ar' => ['فقط إذا وافق' => 'وافق'], 'ur' => ['صرف اگر دونوں متفق ہوں' => 'دونوں متفق ہیں']]) : null,
        'maybe' => $line['kind'] === 'count' ? ['en' => 'Maybe: ', 'ar' => 'ربما: ', 'ur' => 'شاید: '][$lang].shownLine($line, $lang) : null,
        'limit' => $line['kind'] === 'limit' ? $swap(['en' => ['At least' => 'At most'], 'ar' => ['على الأقل' => 'على الأكثر'], 'ur' => ['کم از کم' => 'زیادہ سے زیادہ']]) : null,
        'limit left out' => $line['kind'] === 'limit' ? $swap(['en' => ['At least ' => ''], 'ar' => [' على الأقل' => ''], 'ur' => ['کم از کم ' => '']]) : null,
        'from and until' => $line['kind'] === 'until' ? $swap(['en' => ['until' => 'from'], 'ar' => ['حتى' => 'من'], 'ur' => ['بجے تک' => 'بجے سے']]) : null,
        'until left out' => $line['kind'] === 'until' ? $swap(['en' => ['until' => 'at'], 'ar' => ['حتى ' => ''], 'ur' => ['بجے تک' => 'بجے']]) : null,
        'within and after' => $line['kind'] === 'within' ? $swap(['en' => ['Within' => 'After'], 'ar' => ['خلال' => 'بعد'], 'ur' => ['کے اندر' => 'کے بعد']]) : null,
        'within left out' => $line['kind'] === 'within' ? $swap(['en' => ['Within ' => ''], 'ar' => ['خلال ' => ''], 'ur' => [' کے اندر' => '']]) : null,
        'week and month' => $line['kind'] === 'often' ? $swap(['en' => ['week' => 'month'], 'ar' => ['الأسبوع' => 'الشهر'], 'ur' => ['ہفتے' => 'مہینے']]) : null,
        'once and twice' => $line['kind'] === 'times' ? $swap(['en' => ['Once' => 'Twice'], 'ar' => ['مرة' => 'مرتين'], 'ur' => ['ایک بار' => 'دو بار']]) : null,
        'refundable' => $line['kind'] === 'refund' ? $swap(['en' => ['Non-refundable' => 'Refundable'], 'ar' => ['غير قابل' => 'قابل'], 'ur' => ['ناقابل' => 'قابل']]) : null,
        'limited' => $line['kind'] === 'unlimited' ? $swap(['en' => ['Unlimited' => 'Limited'], 'ar' => ['غير محدودة' => 'محدودة'], 'ur' => ['لامحدود' => 'محدود']]) : null,
        // Right to left signs around the digits written the other way: "50" for the eye, 05 for every computer.
        'turned digits' => $line['n'] !== null && $line['n'] >= 10 ? str_replace((string) $line['n'], "\u{202E}".strrev((string) $line['n'])."\u{202C}", shownLine($line, $lang)) : null,
        default => throw new LogicException($what),
    };
}
