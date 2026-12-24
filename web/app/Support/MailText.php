<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * A value as plain text inside a Markdown email: every character but letters, marks, numbers and spaces becomes a
 * character reference, which Markdown and mail apps show as the character itself. So no link, image, emphasis, heading
 * or HTML can be built from what someone typed, and it reads exactly as typed. The emails' own encoding
 * (Markdown::withSecuredEncoding) passes an Htmlable as it is: a Markdown escape added before it would be escaped again
 * and show as a stray backslash. The plain-text part decodes the references back.
 */
final class MailText
{
    public static function of(?string $value): ?HtmlString
    {
        return $value === null ? null : new HtmlString(self::references($value));
    }

    /** [$value] with every character but letters, marks, numbers and spaces as a character reference. */
    public static function references(string $value): string
    {
        return (string) preg_replace_callback('/[^\p{L}\p{M}\p{N} ]/u', fn (array $m): string => '&#'.mb_ord($m[0]).';', $value);
    }
}
