<?php

declare(strict_types=1);

namespace App\Mail;

use App\Support\MailText;
use App\Support\WebAddresses;

/**
 * To each member of staff who answers upgrade requests, with the bell notice that says the same (card payments: a
 * refund, a dispute, or a card payment that could not be applied by itself; a request cancelled after its receipt). The
 * title and the line are ours, but may hold a customer's name or an address a payment came with: those never become a
 * link, emphasis, a heading or a list item, and read as typed.
 */
final class StaffNoticeMail extends AccountMail
{
    public readonly string $title;

    public readonly string $body;

    /** @param  int|null  $accountId  the customer it is about: it goes when their account is erased (WhoseJob) */
    public function __construct(string $title, string $body, public readonly string $url, public readonly string $button, public readonly ?int $accountId = null)
    {
        $this->title = WebAddresses::unlinked(self::oneLine($title));
        $this->body = WebAddresses::unlinked(self::oneLine($body));
    }

    /** [$text] on one line, so a line break in it cannot start a heading, a rule or a list item. */
    private static function oneLine(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    protected function subjectLine(): string
    {
        return $this->title;
    }

    protected function template(): string
    {
        return 'mail.staff-notice';
    }

    protected function data(): array
    {
        // Under their own key: Mailable hands each public property to the view by its name, over anything given here.
        // As typed (MailText: escaped once), so a name or a payment's address shows no stray backslash.
        return ['notice' => ['title' => MailText::of($this->title), 'body' => MailText::of($this->body), 'button' => $this->button]];
    }
}
