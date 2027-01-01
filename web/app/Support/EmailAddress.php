<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/**
 * One spelling for an email address, used before every lookup and every save. A domain with letters beyond A to Z is
 * kept in its ASCII form (punycode: `exämple.test` is `xn--exmple-cua.test`), the form mail is delivered by, so the
 * database never compares it to a plain domain it looks like. The part before the @ is left as typed (lower case).
 */
final class EmailAddress
{
    /** [$email] trimmed, in lower case, with its domain in ASCII. */
    public static function normalize(string $email): string
    {
        return self::asciiDomain(Str::lower(trim($email)));
    }

    /** [$email] with only its domain changed: to ASCII when it has other letters. An ASCII domain stays as it is. */
    public static function asciiDomain(string $email): string
    {
        if (! str_contains($email, '@')) {
            return $email;
        }

        return Str::beforeLast($email, '@').'@'.self::domain(Str::afterLast($email, '@'));
    }

    /** A domain in ASCII (lower case when it had other letters); one that cannot be converted stays as it is. */
    public static function domain(string $domain): string
    {
        if (self::isAscii($domain)) {
            return $domain;
        }
        $ascii = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

        return is_string($ascii) && $ascii !== '' ? $ascii : $domain;
    }

    /**
     * Every spelling [$email] may have been saved under: the ASCII form, the domain's own letters (an address saved
     * before the ASCII form was), and as typed. For lookups of rows saved before; compare the result with User::sameAddress().
     *
     * @return list<string>
     */
    public static function spellings(string $email): array
    {
        $ascii = self::normalize($email);
        $domain = Str::afterLast($ascii, '@');
        $unicode = str_contains($ascii, '@') ? idn_to_utf8($domain, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46) : false;

        return array_values(array_unique(array_filter([$ascii, is_string($unicode) && $unicode !== '' ? Str::beforeLast($ascii, '@').'@'.$unicode : '', Str::lower(trim($email))])));
    }

    /**
     * Finds [$email] in a text as a whole address, in any case: "ali@example.test" is not in "kali@example.test", nor in
     * "ali@example.test.pk".
     */
    public static function whole(string $email): string
    {
        return '/(?<![\p{L}\p{M}\p{N}.!#$%&\'*+\/=?^_`{|}~-])'.preg_quote($email, '/').'(?![\p{L}\p{M}\p{N}-]|\.[\p{L}\p{N}])/iu';
    }

    /** Whether the address is ASCII throughout once its domain is: what a new account's address must be. */
    public static function isAscii(string $email): bool
    {
        return preg_match('/^[\x00-\x7F]*$/', str_contains($email, '@') ? self::asciiDomain($email) : $email) === 1;
    }
}
