<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\ClientAgreementLink;
use App\Services\Madad\Sending\How;
use App\Services\Madad\Sending\SendWords;
use App\Support\Brand;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\SentMessage;
use Throwable;

/**
 * The link to a page after a call, by email (docs/MADAD_API.md, AG-06): from our own address in the name of the person whose page
 * it is, and an answer goes to them. It holds their message, one button and nothing of the page. There is no "yes" in it: mail
 * programs open links by themselves.
 */
final class PageAfterCallMail extends AccountMail
{
    public function __construct(
        public readonly string $language,
        public readonly string $ownerName,
        public readonly string $ownerEmail,
        public readonly string $words,
        public readonly string $url,
        public readonly string $linkId,
        public readonly int $sentAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), SendWords::say($this->language, 'mail_from', ['name' => $this->ownerName, 'app' => Brand::name()])),
            replyTo: [new Address($this->ownerEmail, $this->ownerName)],
            subject: $this->subjectLine(),
        );
    }

    /** Nothing goes to an address that can have no mailbox (App\Support\ReservedAddress), and that is no error: its owner is told all the same. */
    public function send($mailer): ?SentMessage
    {
        $sent = parent::send($mailer);
        if ($sent === null) {
            $this->tellTheOwner();
        }

        return $sent;
    }

    /** The mail server said no each time. */
    public function failed(Throwable $e): void
    {
        $this->tellTheOwner();
    }

    /** The page "Send" says that the email did not go out, unless they have sent the link once more since. */
    private function tellTheOwner(): void
    {
        $link = ClientAgreementLink::acrossPeople()->find($this->linkId);
        if ($link?->sent_by === How::Email && $link->last_sent_at->getTimestamp() === $this->sentAt) {
            $link->update(['mail_failed_at' => now()]);
        }
    }

    protected function subjectLine(): string
    {
        return SendWords::say($this->language, 'mail_subject');
    }

    protected function template(): string
    {
        return 'mail.page-after-call';
    }

    /** @return array<string, mixed> */
    protected function data(): array
    {
        return ['says' => SendWords::unlinked($this->words), 'say' => fn (string $key): string => SendWords::say($this->language, $key, ['name' => SendWords::unlinked($this->ownerName)])];
    }
}
