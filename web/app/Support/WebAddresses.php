<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Text that a mail app may turn into a link (SW-17): a web address with a scheme or www., an email address, an IP
 * address, or a dotted name ending in letters ("pay.com", "evil.example/pay"). Mail apps link such text even when the
 * email escapes it, so automatic titles leave it out and the transcript emails make it unlinkable. A few names that
 * only look like one ("Node.js") stay as they are; "v1.2" and "3.5" never match. Since SW-34 also with an
 * international ending ("xn--p1ai", "भारत"), marks in a name, and invisible characters next to a dot, which a mail
 * app or a later clean-up may drop. The ideographic and full-width dots (。．｡), which browsers read as dots in an
 * address, count as dots too; before the ending only with a Latin or xn-- one, so a full stop in Chinese or Japanese
 * prose is no address.
 */
final class WebAddresses
{
    /** A dot or a dot look-alike, with any invisible format characters (zero-width space, soft hyphen, word joiner…) next to it. */
    private const DOT = '\p{Cf}*[.。．｡]\p{Cf}*';

    /** The dot look-alikes browsers read as a dot in an address: ideographic, full-width and half-width ideographic. */
    private const LOOK_ALIKE_DOTS = ['。', '．', '｡'];

    /** One part of a dotted name: letters with their marks, digits and hyphens. */
    private const LABEL = '[\p{L}\p{M}\p{N}\-]+';

    /** The ending: two or more letters (with their marks, invisible characters between them), or an xn-- one. */
    private const ENDING = '(?:\p{L}(?:\p{Cf}*[\p{L}\p{M}])+|xn--[a-z0-9\-]+)';

    /** The last dot and the ending: after a dot look-alike only a Latin or xn-- ending. */
    private const LAST = '(?:\p{Cf}*\.\p{Cf}*'.self::ENDING.'|\p{Cf}*[。．｡]\p{Cf}*(?:[a-z](?:\p{Cf}*[a-z])+|xn--[a-z0-9\-]+))';

    private const PATTERN = '~[a-z][a-z0-9+.\-]*://\S*|\bwww[.。．｡]\S*|[^\s@]+@[^\s@]+'.self::LAST.'|\b\d{1,3}(?:'.self::DOT.'\d{1,3}){3}\b\S*'
        .'|(?<![\p{L}\p{M}\p{N}\-])'.self::LABEL.'(?:'.self::DOT.self::LABEL.')*'.self::LAST.'(?![\p{L}\p{M}\p{N}\-])\S*~iu';

    /** Names that look like an address but are not one, and that titles about work use. */
    private const NOT_ADDRESSES = ['node.js', 'vue.js', 'next.js', 'nuxt.js', 'react.js', 'express.js', 'asp.net'];

    /** Whether [$word] holds such text. An unreadable word (not UTF-8) counts as one. */
    public static function in(string $word): bool
    {
        $bare = preg_replace('/^[\s\p{P}]+|[\s\p{P}]+$/u', '', $word);
        if ($bare === null) {
            return true;
        }
        if (in_array(mb_strtolower($bare), self::NOT_ADDRESSES, true)) {
            return false;
        }

        return preg_match(self::PATTERN, $bare) !== 0;
    }

    /**
     * [$text] with every such address made unlinkable: its dots read as one-dot leaders, its @ as a full-width @ and its
     * :// with a full-width colon, so it reads the same and no mail app links it. Unreadable text comes back empty.
     */
    public static function unlinked(string $text): string
    {
        $out = preg_replace_callback(self::PATTERN, function (array $m): string {
            $match = $m[0];
            if (in_array(mb_strtolower(rtrim($match, '.,;:!?')), self::NOT_ADDRESSES, true)) {
                return $match;
            }

            return str_replace(['://', '.', ...self::LOOK_ALIKE_DOTS, '@'], ['：//', '․', '․', '․', '․', '＠'], $match);
        }, $text);

        return $out ?? '';
    }

    /** [$text] with what unlinked() wrote in other letters as it was typed, to look for an address in it. */
    public static function asTyped(string $text): string
    {
        return str_replace(['：//', '․', '＠'], ['://', '.', '@'], $text);
    }
}
