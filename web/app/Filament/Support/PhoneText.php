<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Illuminate\Support\HtmlString;

/**
 * A phone number as the page shows it. Digits, "+" and spaces have no direction of their own, so a right-to-left page
 * shows the groups of a bare number in the opposite order ("1234567 300 92+"). In its own left-to-right <bdi> it reads
 * as it is dialled, in every language. Nothing is added to the text itself: what is copied is the number as stored.
 */
final class PhoneText
{
    /** The number (or an email that stands in its place), escaped. */
    public static function html(string $number): HtmlString
    {
        return new HtmlString('<bdi dir="ltr">'.e($number).'</bdi>');
    }

    /**
     * Text with phone numbers in it, for a hint or a note: no number is parted at the end of a line. The hyphen stays the
     * usual one with a joiner behind it: the Urdu letters have no unbreakable hyphen, and another font's hangs too low.
     */
    public static function unbroken(string $text): string
    {
        return (string) preg_replace_callback('/\+?\d[\d -]{5,}\d/', static fn (array $number): string => strtr($number[0], [' ' => "\u{00A0}", '-' => "-\u{2060}"]), $text);
    }

    /** Who a recording was with: "Ahmed (+92 300 1234567)", the name alone, the number alone in brackets, or ''. */
    public static function caller(?string $name, ?string $number): HtmlString|string
    {
        $name = trim((string) $name);
        $number = trim((string) $number);
        if ($number === '') {
            return $name;
        }

        return new HtmlString(($name !== '' ? e($name).' ' : '').'('.self::html($number)->toHtml().')');
    }
}
