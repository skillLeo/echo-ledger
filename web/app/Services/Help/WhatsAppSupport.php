<?php

declare(strict_types=1);

namespace App\Services\Help;

/**
 * WhatsApp support (PR-H09): the number in config/support.php as people read it, and its wa.me link (digits only, the
 * form WhatsApp's links take). Both null when the setting is empty or has no digits, and the apps hide the item then.
 */
final class WhatsAppSupport
{
    /** The number as written, e.g. "+92 310 1111571"; null when there is none. */
    public static function number(): ?string
    {
        $number = trim((string) config('support.whatsapp'));

        return self::digits($number) === '' ? null : $number;
    }

    /** "https://wa.me/923101111571", or null when there is no number. */
    public static function url(): ?string
    {
        $number = self::number();

        return $number === null ? null : 'https://wa.me/'.self::digits($number);
    }

    /** @return array{whatsapp: string|null, whatsapp_url: string|null} GET /api/config's `support` */
    public static function payload(): array
    {
        return ['whatsapp' => self::number(), 'whatsapp_url' => self::url()];
    }

    private static function digits(string $number): string
    {
        return (string) preg_replace('/\D+/', '', $number);
    }
}
