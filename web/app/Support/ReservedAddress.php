<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\MailSettings;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;

/**
 * Addresses that can have no mailbox, because their names are kept for examples and tests (RFC 2606 and 6761). Our own test
 * accounts have them. A mail server refuses such a mail each time it is tried, so it is not sent at all, and that is no
 * error: from a mail to several people only these addresses are left out.
 *
 * A test mail (MailSettings::TEST_MAILER) goes out as it is: whoever sends one wants the mail server's own answer.
 */
final class ReservedAddress
{
    private const NAMES = ['example.com', 'example.org', 'example.net', 'example', 'test', 'invalid', 'localhost'];

    /** Called once at boot. */
    public static function listen(): void
    {
        Event::listen(MessageSending::class, static fn (MessageSending $event): ?bool => self::leavesNobody($event) ? false : null);
    }

    public static function is(string $address): bool
    {
        $at = strrpos($address, '@');
        $domain = $at === false ? '' : rtrim(strtolower(substr($address, $at + 1)), '.');
        foreach (self::NAMES as $name) {
            if ($domain === $name || str_ends_with($domain, '.'.$name)) {
                return true;
            }
        }

        return false;
    }

    /** Takes the reserved addresses out of the mail. True when it goes to nobody then. */
    private static function leavesNobody(MessageSending $event): bool
    {
        $mailer = (string) ($event->data['mailer'] ?? config('mail.default'));
        // `array` and `log` send nothing to anybody, so nobody can refuse it.
        if ($mailer === MailSettings::TEST_MAILER || in_array(config("mail.mailers.{$mailer}.transport"), ['array', 'log'], true)) {
            return false;
        }
        $message = $event->message;
        $left = 0;
        $out = 0;
        foreach (['To' => $message->getTo(), 'Cc' => $message->getCc(), 'Bcc' => $message->getBcc()] as $header => $people) {
            $real = array_values(array_filter($people, static fn (Address $person): bool => ! self::is($person->getAddress())));
            $left += count($real);
            if (count($real) === count($people)) {
                continue;
            }
            $out += count($people) - count($real);
            $message->getHeaders()->remove($header);
            if ($real !== []) {
                $message->getHeaders()->addMailboxListHeader($header, $real);
            }
        }
        if ($out > 0) {
            // A warning, because the live server writes nothing below that: no mail is held back in silence.
            Log::warning('A mail was not sent to addresses that can have no mailbox', ['left out' => $out, 'sent to' => $left]);
        }

        return $out > 0 && $left === 0;
    }
}
