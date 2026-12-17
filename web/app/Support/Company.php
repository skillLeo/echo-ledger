<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * The company behind the product (since v2.1, config/echoledger.php `site`), as the website's Contact, About, Refund,
 * the legal pages and the footer state it: its legal name, registration numbers, address, the support address and
 * WhatsApp. One place, so a new support address or address changes every page at once.
 */
final class Company
{
    public static function legalName(): string
    {
        return (string) config('echoledger.site.company.legal_name');
    }

    public static function cuin(): string
    {
        return (string) config('echoledger.site.company.cuin');
    }

    public static function ntn(): string
    {
        return (string) config('echoledger.site.company.ntn');
    }

    public static function pseb(): string
    {
        return (string) config('echoledger.site.company.pseb');
    }

    public static function city(): string
    {
        return (string) config('echoledger.site.company.city');
    }

    /** The date of incorporation, as written in the page's language ("19 March 2026"). */
    public static function incorporated(): string
    {
        return Carbon::parse((string) config('echoledger.site.company.incorporated'))->locale(app()->getLocale())->translatedFormat('j F Y');
    }

    /** @return list<string> the registered address, one line each */
    public static function address(): array
    {
        return array_values(array_map('strval', (array) config('echoledger.site.company.address', [])));
    }

    public static function addressLine(): string
    {
        return implode(', ', self::address());
    }

    /** Where support, payments and refunds are written to. */
    public static function supportEmail(): string
    {
        return (string) config('echoledger.site.support_email');
    }

    /** The WhatsApp number as people read it ("+92 310 1111571"). */
    public static function whatsapp(): string
    {
        return (string) config('echoledger.site.whatsapp');
    }

    /** The number's chat link (wa.me takes the digits only). */
    public static function whatsappLink(): string
    {
        return 'https://wa.me/'.preg_replace('/\D+/', '', self::whatsapp());
    }

    /** Days after the first payment in which it is refunded in full. */
    public static function refundDays(): int
    {
        return (int) config('echoledger.site.refund_days', 14);
    }
}
